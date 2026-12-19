<?php

/**
 * Sends stock changes made in OrderPilot to Shopify.
 *
 * Every change is first written to the stock_push queue (inside the same database transaction as the
 * stock change itself), then sent to Shopify as a DELTA ("+20"), never as an absolute number, so a sale
 * that happened in Shopify in the meantime is not overwritten. A failed push stays in the queue and is
 * retried by the worker or the "Retry now" button. Changes that came FROM Shopify are never sent back.
 */
class StockPush
{
    /** Stock reasons that are pushed. Shopify orders ('sync') and the Shopify product import ('shopify') are not. */
    private const REASONS = ['manual', 'bulk', 'import', 'undo'];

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

        return self::$enabled = $shop !== null && ($shop['config']['push_stock'] ?? 'on') !== 'off';
    }

    /** Called by InventoryService::log() for every stock change that is already written. */
    public static function consider(PDO $db, int $variantId, int $delta, string $reason, ?int $orderId): void
    {
        if ($delta === 0 || !self::enabled()) {
            return;
        }

        if (in_array($reason, ['order', 'restock'], true)) {
            // only orders created in OrderPilot; Shopify orders already changed the stock in Shopify
            $source = $orderId ? $db->prepare('SELECT source FROM orders WHERE id = ?') : null;
            if ($source) {
                $source->execute([$orderId]);
            }
            if (!$source || $source->fetchColumn() !== 'manual') {
                return;
            }
        } elseif (!in_array($reason, self::REASONS, true)) {
            return;
        }

        self::enqueue($db, $variantId, $delta);
    }

    public static function enqueue(PDO $db, int $variantId, int $delta): void
    {
        if ($delta === 0) {
            return;
        }

        $db->prepare('INSERT INTO stock_push (variant_id, delta) VALUES (?, ?)')->execute([$variantId, $delta]);
        self::flushAtShutdown();
    }

    /** For changes written by raw SQL (bulk edit, undo): queue every ledger line of that batch. */
    public static function enqueueBatch(PDO $db, string $batch): void
    {
        if (!self::enabled()) {
            return;
        }

        $db->prepare(
            "INSERT INTO stock_push (variant_id, delta)
             SELECT variant_id, change_qty FROM stock_movements WHERE batch = ? AND change_qty <> 0 AND reason IN ('bulk','undo')"
        )->execute([$batch]);

        self::flushAtShutdown();
    }

    /** Sends the queue after the page has been answered, so saving is never slowed down or broken by Shopify. */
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
                // stays queued; the banner on the Inventory page shows it
            }
        });
    }

    /** @return array{pending: int, failed: int, error: ?string} */
    public static function status(PDO $db): array
    {
        $row = $db->query(
            'SELECT COUNT(DISTINCT variant_id) AS n, COALESCE(MAX(attempts), 0) AS tries FROM stock_push WHERE pushed_at IS NULL'
        )->fetch();

        $error = $db->query('SELECT last_error FROM stock_push WHERE pushed_at IS NULL AND last_error IS NOT NULL ORDER BY id DESC LIMIT 1')->fetchColumn();

        return [
            'pending' => (int) $row['n'],
            'failed'  => (int) $row['tries'] >= self::MAX_ATTEMPTS ? (int) $row['n'] : 0,
            'error'   => $error === false ? null : (string) $error,
        ];
    }

    /**
     * Sends everything waiting. $force also retries lines that gave up after five attempts.
     * @return array{sent: int, failed: int, message: string}
     */
    public static function flush(PDO $db, bool $force = false): array
    {
        $none = ['sent' => 0, 'failed' => 0, 'message' => 'Nothing to send.'];

        if (!self::enabled()) {
            return $none;
        }

        $got = $db->query("SELECT GET_LOCK('orderpilot_stock_push', 0)")->fetchColumn();
        if ((int) $got !== 1) {
            return ['sent' => 0, 'failed' => 0, 'message' => 'Another push is already running.'];
        }

        try {
            if ($force) {
                $db->exec('UPDATE stock_push SET attempts = 0 WHERE pushed_at IS NULL');
            }

            $rows = $db->query(
                'SELECT q.id, q.variant_id, q.delta, v.sku, v.shopify_item_id FROM stock_push q LEFT JOIN product_variants v ON v.id = q.variant_id
                 WHERE q.pushed_at IS NULL AND q.attempts < ' . self::MAX_ATTEMPTS . ' ORDER BY q.id LIMIT 2000'
            )->fetchAll();

            if (!$rows) {
                return $none;
            }

            // one net change per variant
            $groups = [];
            foreach ($rows as $row) {
                $groups[(int) $row['variant_id']]['ids'][] = (int) $row['id'];
                $groups[(int) $row['variant_id']]['sku']   = $row['sku'];
                $groups[(int) $row['variant_id']]['item']  = $row['shopify_item_id'] ? 'gid://shopify/InventoryItem/' . (int) $row['shopify_item_id'] : null;
                $groups[(int) $row['variant_id']]['delta'] = ($groups[(int) $row['variant_id']]['delta'] ?? 0) + (int) $row['delta'];
            }

            $firstError = null;
            $mark = static function (array $ids, ?string $error) use ($db, &$firstError) {
                $in = implode(',', array_map('intval', $ids));
                if ($error === null) {
                    $db->exec("UPDATE stock_push SET pushed_at = NOW(), last_error = NULL WHERE id IN ($in)");
                } else {
                    $firstError ??= $error;
                    $db->prepare("UPDATE stock_push SET attempts = attempts + 1, last_error = ? WHERE id IN ($in)")->execute([mb_substr($error, 0, 250)]);
                }
            };

            $todo = [];
            foreach ($groups as $variantId => $group) {
                if ($group['delta'] === 0 || $group['sku'] === null) {
                    $mark($group['ids'], null);   // nets to nothing, or the variant was deleted
                } else {
                    $todo[$variantId] = $group;
                }
            }

            if (!$todo) {
                return ['sent' => 0, 'failed' => 0, 'message' => 'Nothing to send.'];
            }

            $shop   = Integrations::active('shopify');
            $client = new ShopifyClient($shop['id'], $shop['config']);
            $sent   = $failed = 0;

            try {
                $location = $client->locationId();
                $items    = $client->inventoryItemIdsBySku(array_column(array_filter($todo, fn ($g) => $g['item'] === null), 'sku'));
            } catch (Throwable $exception) {
                foreach ($todo as $group) {
                    $mark($group['ids'], $exception->getMessage());
                    $failed++;
                }

                return ['sent' => 0, 'failed' => $failed, 'message' => $exception->getMessage()];
            }

            $changes = [];
            foreach ($todo as $variantId => $group) {
                $item = $group['item'] ?? ($items[strtolower($group['sku'])] ?? null);

                if ($item === null) {
                    $mark($group['ids'], 'SKU ' . $group['sku'] . ' was not found in Shopify.');
                    $failed++;
                } elseif ($item === false) {
                    $mark($group['ids'], 'SKU ' . $group['sku'] . ' exists more than once in Shopify, so it cannot be matched.');
                    $failed++;
                } else {
                    $changes[$variantId] = ['inventoryItemId' => $item, 'locationId' => $location, 'delta' => $group['delta']];
                }
            }

            foreach (array_chunk($changes, 100, true) as $chunk) {
                $ids = [];
                foreach (array_keys($chunk) as $variantId) {
                    array_push($ids, ...$todo[$variantId]['ids']);
                }

                try {
                    $client->adjustInventory(array_values($chunk), md5(implode(',', $ids) . '|' . json_encode($chunk)));
                    $mark($ids, null);
                    $sent += count($chunk);
                } catch (Throwable $exception) {
                    $mark($ids, $exception->getMessage());
                    $failed += count($chunk);
                }
            }

            if ($sent) {
                logActivity('shopify_stock_push', 'integration', $shop['id'], "$sent variant(s) sent to Shopify");
            }

            return ['sent' => $sent, 'failed' => $failed, 'message' => $failed ? "$sent sent, $failed could not be sent" . ($firstError ? ': ' . $firstError : '.') : "$sent sent to Shopify."];
        } finally {
            $db->query("SELECT RELEASE_LOCK('orderpilot_stock_push')")->fetchColumn();
        }
    }
}
