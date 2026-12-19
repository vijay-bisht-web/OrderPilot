<?php

/**
 * Sends product title, description and SEO text (meta title, meta description) edited in OrderPilot to Shopify.
 *
 * What is sent is only what changed, and only values that are not empty (an empty box never wipes Shopify's text).
 * The URL handle is never sent, because changing it would break links to the product.
 * Changes wait in the product_push queue, are sent after the page has answered, and are retried by the worker or "Retry now".
 * Imports from Shopify never queue anything, so nothing bounces back and forth.
 */
class ProductPush
{
    /** OrderPilot column => what it is called in the queue */
    private const FIELDS = ['name' => 'title', 'description' => 'description', 'meta_title' => 'seo_title', 'meta_description' => 'seo_description'];

    private const MAX_ATTEMPTS = 5;

    private static ?bool $enabled = null;
    private static bool $shutdownSet = false;

    public static function reset(): void
    {
        self::$enabled     = null;
        self::$shutdownSet = false;
    }

    public static function enabled(): bool
    {
        if (self::$enabled !== null) {
            return self::$enabled;
        }

        $shop = Integrations::active('shopify');

        return self::$enabled = $shop !== null && ($shop['config']['push_products'] ?? 'on') !== 'off';
    }

    /** The four editable values of a product, as they are now. */
    public static function snapshot(PDO $db, int $productId): array
    {
        $stmt = $db->prepare('SELECT name, description, meta_title, meta_description FROM products WHERE id = ?');
        $stmt->execute([$productId]);

        return $stmt->fetch() ?: [];
    }

    /** Call after saving a product: queues whatever differs from $before. */
    public static function queueIfChanged(PDO $db, int $productId, array $before): void
    {
        if (!self::enabled() || !$before) {
            return;
        }

        $now     = self::snapshot($db, $productId);
        $changed = [];

        foreach (self::FIELDS as $column => $field) {
            if (trim((string) ($before[$column] ?? '')) !== trim((string) ($now[$column] ?? ''))) {
                $changed[] = $field;
            }
        }

        if (!$changed) {
            return;
        }

        $db->prepare(
            "INSERT INTO product_push (product_id, fields) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE
                fields = IF(pushed_at IS NULL, CONCAT_WS(',', fields, VALUES(fields)), VALUES(fields)),
                pushed_at = NULL, attempts = 0, last_error = NULL, queued_at = NOW()"
        )->execute([$productId, implode(',', $changed)]);

        self::flushAtShutdown();
    }

    private static function flushAtShutdown(): void
    {
        if (self::$shutdownSet || PHP_SAPI === 'cli') {
            return;
        }

        self::$shutdownSet = true;
        register_shutdown_function(static function () {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            try {
                self::flush(getConnection());
            } catch (Throwable $exception) {
                // stays queued; the banner on the Products page shows it
            }
        });
    }

    /** @return array{pending: int, error: ?string} */
    public static function status(PDO $db): array
    {
        $n     = (int) $db->query('SELECT COUNT(*) FROM product_push WHERE pushed_at IS NULL')->fetchColumn();
        $error = $db->query('SELECT last_error FROM product_push WHERE pushed_at IS NULL AND last_error IS NOT NULL ORDER BY queued_at DESC LIMIT 1')->fetchColumn();

        return ['pending' => $n, 'error' => $error === false ? null : (string) $error];
    }

    /** Plain text from the description box -> simple HTML paragraphs. */
    public static function html(string $text): string
    {
        $paragraphs = preg_split('/\R{2,}/', trim($text)) ?: [];

        return implode('', array_map(
            static fn ($p) => '<p>' . str_replace(["\r\n", "\r", "\n"], '<br>', htmlspecialchars(trim($p), ENT_QUOTES, 'UTF-8')) . '</p>',
            array_filter($paragraphs, static fn ($p) => trim($p) !== '')
        ));
    }

    /** @return array{sent: int, failed: int, message: string} */
    public static function flush(PDO $db, bool $force = false): array
    {
        $none = ['sent' => 0, 'failed' => 0, 'message' => 'Nothing to send.'];

        if (!self::enabled()) {
            return $none;
        }

        if ((int) $db->query("SELECT GET_LOCK('orderpilot_product_push', 0)")->fetchColumn() !== 1) {
            return ['sent' => 0, 'failed' => 0, 'message' => 'Another push is already running.'];
        }

        try {
            if ($force) {
                $db->exec('UPDATE product_push SET attempts = 0 WHERE pushed_at IS NULL');
            }

            $queue = $db->query(
                'SELECT q.product_id, q.fields, p.name, p.description, p.meta_title, p.meta_description, p.shopify_product_id
                 FROM product_push q JOIN products p ON p.id = q.product_id
                 WHERE q.pushed_at IS NULL AND q.attempts < ' . self::MAX_ATTEMPTS . ' ORDER BY q.queued_at LIMIT 100'
            )->fetchAll();

            if (!$queue) {
                return $none;
            }

            $shop   = Integrations::active('shopify');
            $client = new ShopifyClient($shop['id'], $shop['config']);
            $sent   = $failed = 0;
            $first  = null;

            $done = $db->prepare('UPDATE product_push SET pushed_at = NOW(), last_error = NULL WHERE product_id = ?');
            $fail = $db->prepare('UPDATE product_push SET attempts = attempts + 1, last_error = ? WHERE product_id = ?');

            foreach ($queue as $row) {
                try {
                    $gid = self::shopifyId($db, $client, $row);
                    $has = array_flip(explode(',', (string) $row['fields']));
                    $product = ['id' => $gid];
                    $seo     = [];

                    if (isset($has['title']) && trim((string) $row['name']) !== '') {
                        $product['title'] = trim((string) $row['name']);
                    }
                    if (isset($has['description']) && trim((string) $row['description']) !== '') {
                        $product['descriptionHtml'] = self::html((string) $row['description']);
                    }
                    if (isset($has['seo_title']) && trim((string) $row['meta_title']) !== '') {
                        $seo['title'] = trim((string) $row['meta_title']);
                    }
                    if (isset($has['seo_description']) && trim((string) $row['meta_description']) !== '') {
                        $seo['description'] = trim((string) $row['meta_description']);
                    }
                    if ($seo) {
                        $product['seo'] = $seo;
                    }

                    if (count($product) > 1) {
                        $client->updateProduct($product);
                    }

                    $done->execute([$row['product_id']]);
                    $sent++;
                } catch (Throwable $exception) {
                    $fail->execute([mb_substr($exception->getMessage(), 0, 250), $row['product_id']]);
                    $first ??= $exception->getMessage();
                    $failed++;
                }
            }

            if ($sent) {
                logActivity('shopify_product_push', 'integration', $shop['id'], "$sent product(s) sent to Shopify");
            }

            return ['sent' => $sent, 'failed' => $failed, 'message' => $failed ? "$sent sent, $failed could not be sent" . ($first ? ': ' . $first : '.') : "$sent product(s) updated in Shopify."];
        } finally {
            $db->query("SELECT RELEASE_LOCK('orderpilot_product_push')")->fetchColumn();
        }
    }

    /** The product's Shopify id: stored, or found through one of its variants (and then stored). */
    private static function shopifyId(PDO $db, ShopifyClient $client, array $row): string
    {
        if (!empty($row['shopify_product_id'])) {
            return 'gid://shopify/Product/' . (int) $row['shopify_product_id'];
        }

        $variant = $db->prepare('SELECT shopify_variant_id FROM product_variants WHERE product_id = ? AND shopify_variant_id IS NOT NULL LIMIT 1');
        $variant->execute([$row['product_id']]);
        $vid = $variant->fetchColumn();

        if (!$vid) {
            throw new RuntimeException('This product is not linked to a Shopify product yet. Click "Import from Shopify" on the Inventory page once.');
        }

        $gid = $client->productIdOfVariant((int) $vid);

        if ($gid === null) {
            throw new RuntimeException('Shopify has no product for this variant any more.');
        }

        $db->prepare('UPDATE products SET shopify_product_id = ? WHERE id = ?')->execute([(int) preg_replace('/\D/', '', $gid), $row['product_id']]);

        return $gid;
    }
}
