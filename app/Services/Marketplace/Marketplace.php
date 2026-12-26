<?php

/**
 * Flipkart and Amazon for the three companies. Each company has its own seller account on each marketplace,
 * so there is one connection per (marketplace, company). Shopify is a single shared store.
 * Listing checks only READ from the marketplace and match by SKU; nothing is changed there.
 */
final class Marketplace
{
    public const COMPANIES = ['aakirti' => 'Aakirti', 'aggarwal' => 'Aggarwal', 'shiv-printing' => 'Shiv Printing'];
    public const CHANNELS  = ['flipkart' => 'Flipkart', 'amazon' => 'Amazon'];
    public const STATUSES  = ['listed' => 'Listed', 'inactive' => 'Inactive', 'not_listed' => 'Not listed', 'error' => 'Problem', 'unchecked' => 'Not checked'];

    /** Creates what the PIM needs on an older database (same statements as migration 012). */
    public static function ensureSchema(PDO $db): void
    {
        static $done = false;

        if ($done) {
            return;
        }

        $ready = $db->query("SELECT
              (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'channel_listings')
            + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'products' AND column_name = 'image_url')
            + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'integrations' AND column_name = 'provider' AND column_type LIKE '%amazon%')
            + (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'product_images')")->fetchColumn();

        if ((int) $ready < 4) {
            $sql = (string) file_get_contents(ROOT_PATH . '/database/migrations/012_marketplaces.sql')
                 . (string) file_get_contents(ROOT_PATH . '/database/migrations/013_product_images.sql');
            $sql = preg_replace('/^--.*$/m', '', $sql);

            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $db->exec($statement);
            }
        }

        $done = true;
    }

    /** The active connection of one company on one marketplace, or null. */
    public static function connection(string $channel, string $company): ?array
    {
        foreach (Integrations::activeOfProvider($channel) as $id) {
            $config = Integrations::config((int) $id);

            if (($config['company'] ?? '') === $company) {
                return ['id' => (int) $id, 'config' => $config, 'row' => Integrations::row((int) $id)];
            }
        }

        return null;
    }

    public static function client(string $channel, int $id): FlipkartClient|AmazonClient
    {
        return $channel === 'flipkart' ? new FlipkartClient($id) : new AmazonClient($id);
    }

    /**
     * Asks the marketplace about the SKUs checked longest ago (never-checked first) and saves the answers.
     * Stops after $seconds so the page never hangs; press the button again to continue.
     *
     * @return array{checked: int, listed: int, remaining: int}
     */
    public static function check(PDO $db, string $channel, string $company, int $limit = 100, int $seconds = 60): array
    {
        $connection = self::connection($channel, $company);

        if (!$connection) {
            throw new RuntimeException(self::CHANNELS[$channel] . ' is not connected for ' . self::COMPANIES[$company] . '.');
        }

        $client = self::client($channel, $connection['id']);
        $limit  = max(1, min(500, $limit));
        $select = $db->prepare(
            "SELECT v.id, v.sku FROM product_variants v
             LEFT JOIN channel_listings l ON l.variant_id = v.id AND l.channel = ? AND l.company = ?
             ORDER BY l.checked_at IS NOT NULL, l.checked_at, v.id LIMIT $limit"
        );
        $select->execute([$channel, $company]);

        $save = $db->prepare(
            'INSERT INTO channel_listings (variant_id, channel, company, status, external_id, price, note, checked_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE status = VALUES(status), external_id = VALUES(external_id), price = VALUES(price), note = VALUES(note), checked_at = NOW()'
        );

        $started = time();
        $checked = $listed = 0;

        foreach (array_chunk($select->fetchAll(), 10) as $chunk) {
            $answers = $client->lookup(array_column($chunk, 'sku'));

            foreach ($chunk as $variant) {
                $a = $answers[$variant['sku']] ?? ['status' => 'error', 'note' => 'No answer for this SKU'];
                $save->execute([$variant['id'], $channel, $company, $a['status'], $a['external_id'] ?? null, $a['price'] ?? null, isset($a['note']) ? mb_substr($a['note'], 0, 255) : null]);
                $checked++;
                $listed += $a['status'] === 'listed' ? 1 : 0;
            }

            if (time() - $started >= $seconds) {
                break;
            }
        }

        $left = $db->prepare('SELECT COUNT(*) FROM product_variants v WHERE NOT EXISTS
            (SELECT 1 FROM channel_listings l WHERE l.variant_id = v.id AND l.channel = ? AND l.company = ?)');
        $left->execute([$channel, $company]);

        return ['checked' => $checked, 'listed' => $listed, 'remaining' => (int) $left->fetchColumn()];
    }

    /** Variant counts by status for one company on one marketplace. */
    public static function counts(PDO $db, string $channel, string $company): array
    {
        $statement = $db->prepare(
            "SELECT COALESCE(l.status, 'unchecked') AS s, COUNT(*) AS n FROM product_variants v
             LEFT JOIN channel_listings l ON l.variant_id = v.id AND l.channel = ? AND l.company = ?
             GROUP BY COALESCE(l.status, 'unchecked')"
        );
        $statement->execute([$channel, $company]);
        $counts = array_fill_keys(array_keys(self::STATUSES), 0);

        foreach ($statement->fetchAll() as $row) {
            $counts[$row['s']] = (int) $row['n'];
        }

        return $counts;
    }

    public static function variants(PDO $db, string $channel, string $company, string $q, string $status, int $page, int $per = 25): array
    {
        $from = 'FROM product_variants v JOIN products p ON p.id = v.product_id
                 LEFT JOIN channel_listings l ON l.variant_id = v.id AND l.channel = ? AND l.company = ?
                 WHERE 1 = 1';
        $args = [$channel, $company];

        if ($status === 'unchecked') {
            $from .= ' AND l.variant_id IS NULL';
        } elseif (isset(self::STATUSES[$status])) {
            $from  .= ' AND l.status = ?';
            $args[] = $status;
        }

        if ($q !== '') {
            $from .= ' AND (LOCATE(?, v.sku) > 0 OR LOCATE(?, p.name) > 0)';
            array_push($args, $q, $q);
        }

        $count = $db->prepare("SELECT COUNT(*) $from");
        $count->execute($args);
        $total  = (int) $count->fetchColumn();
        $pages  = max(1, (int) ceil($total / $per));
        $page   = max(1, min($pages, $page));
        $offset = ($page - 1) * $per;

        $rows = $db->prepare(
            "SELECT v.id, v.product_id, p.name, p.image_url, v.sku, v.size, v.colour, v.price,
                    l.status, l.external_id, l.price AS channel_price, l.note, l.checked_at
             $from ORDER BY p.name, v.id LIMIT $per OFFSET $offset"
        );
        $rows->execute($args);

        return ['rows' => $rows->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * For a list of products: [product id][channel][company] => ['state' => listed|partial|inactive|none|error|unchecked, 'listed' => n, 'variants' => n].
     */
    public static function forProducts(PDO $db, array $productIds): array
    {
        if (!$productIds) {
            return [];
        }

        $in    = implode(',', array_fill(0, count($productIds), '?'));
        $total = $db->prepare("SELECT product_id, COUNT(*) FROM product_variants WHERE product_id IN ($in) GROUP BY product_id");
        $total->execute($productIds);
        $variants = $total->fetchAll(PDO::FETCH_KEY_PAIR);

        $statement = $db->prepare(
            "SELECT v.product_id, l.channel, l.company, SUM(l.status = 'listed') AS listed,
                    SUM(l.status = 'inactive') AS inactive, SUM(l.status = 'error') AS problems
             FROM channel_listings l JOIN product_variants v ON v.id = l.variant_id
             WHERE v.product_id IN ($in) GROUP BY v.product_id, l.channel, l.company"
        );
        $statement->execute($productIds);
        $found = [];

        foreach ($statement->fetchAll() as $row) {
            $found[$row['product_id']][$row['channel']][$row['company']] = $row;
        }

        $result = [];

        foreach ($productIds as $id) {
            foreach (self::CHANNELS as $channel => $unused) {
                foreach (self::COMPANIES as $company => $name) {
                    $row    = $found[$id][$channel][$company] ?? null;
                    $listed = (int) ($row['listed'] ?? 0);
                    $all    = (int) ($variants[$id] ?? 0);
                    $state  = match (true) {
                        !$row => 'unchecked',
                        $listed > 0 && $listed >= $all => 'listed',
                        $listed > 0 => 'partial',
                        (int) $row['inactive'] > 0 => 'inactive',
                        (int) $row['problems'] > 0 => 'error',
                        default => 'none',
                    };
                    $result[$id][$channel][$company] = ['state' => $state, 'listed' => $listed, 'variants' => $all];
                }
            }
        }

        return $result;
    }
}
