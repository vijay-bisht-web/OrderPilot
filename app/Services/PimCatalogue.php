<?php

/**
 * Read-only projection of the shared product catalogue. No writes or external API calls.
 * The order workspace remains the source of stock and existing product identifiers.
 */
final class PimCatalogue
{
    private const NO_DESCRIPTION = "TRIM(COALESCE(p.description, '')) = ''";
    private const NO_SEO = "(TRIM(COALESCE(p.meta_title, '')) = '' OR TRIM(COALESCE(p.meta_description, '')) = '')";
    private const NO_VARIANTS = 'NOT EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id)';
    private const UNMAPPED = 'COALESCE(p.shopify_product_id, 0) = 0';

    public const FILTERS = [
        '' => 'All products',
        'complete' => 'Content complete',
        'missing-description' => 'Missing description',
        'missing-seo' => 'Missing SEO metadata',
        'missing-variants' => 'No variants',
        'unmapped' => 'No Shopify product ID',
        'active' => 'Active products',
        'inactive' => 'Inactive',
    ];

    public function __construct(private PDO $db) {}

    private static function complete(): string
    {
        return 'NOT (' . self::NO_DESCRIPTION . ' OR ' . self::NO_SEO . ' OR ' . self::NO_VARIANTS . ')';
    }

    public function summary(): array
    {
        $fields = [
            'total' => 'COUNT(*)',
            'active' => 'COALESCE(SUM(p.is_active = 1), 0)',
            'complete' => 'COALESCE(SUM(' . self::complete() . '), 0)',
            'missing_description' => 'COALESCE(SUM(' . self::NO_DESCRIPTION . '), 0)',
            'missing_seo' => 'COALESCE(SUM(' . self::NO_SEO . '), 0)',
            'missing_variants' => 'COALESCE(SUM(' . self::NO_VARIANTS . '), 0)',
            'unmapped' => 'COALESCE(SUM(' . self::UNMAPPED . '), 0)',
        ];
        $columns = [];
        foreach ($fields as $key => $expression) {
            $columns[] = "$expression AS `$key`";
        }
        $counts = $this->db->query('SELECT ' . implode(', ', $columns) . ' FROM products p')->fetch();
        $counts['variants'] = $this->db->query('SELECT COUNT(*) FROM product_variants')->fetchColumn();
        return array_map('intval', $counts);
    }

    /** All conditions come from a fixed allowlist; the user query is bound as a value. */
    private function where(string $q, string $filter): array
    {
        $condition = match ($filter) {
            'complete' => self::complete(),
            'missing-description' => self::NO_DESCRIPTION,
            'missing-seo' => self::NO_SEO,
            'missing-variants' => self::NO_VARIANTS,
            'unmapped' => self::UNMAPPED,
            'active' => 'p.is_active = 1',
            'inactive' => 'p.is_active = 0',
            default => '1 = 1',
        };
        $args = [];
        if ($q !== '') {
            $condition .= ' AND (LOCATE(?, p.name) > 0 OR LOCATE(?, p.handle) > 0
                OR EXISTS (SELECT 1 FROM product_variants x WHERE x.product_id = p.id AND LOCATE(?, x.sku) > 0))';
            $args = [$q, $q, $q];
        }
        return [$condition, $args];
    }

    public function products(string $q, string $filter, int $per, int $page): array
    {
        [$condition, $args] = $this->where($q, $filter);
        $count = $this->db->prepare("SELECT COUNT(*) FROM products p WHERE $condition");
        $count->execute($args);
        $total = (int) $count->fetchColumn();
        $per = max(1, min(100, $per));
        $pages = max(1, (int) ceil($total / $per));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $per;
        $complete = self::complete();
        $stmt = $this->db->prepare(
            "SELECT p.id, p.name, p.handle, p.image_url, p.is_active, p.shopify_product_id,
                    (p.shopify_product_id IS NOT NULL OR EXISTS (SELECT 1 FROM product_variants s WHERE s.product_id = p.id AND s.shopify_variant_id IS NOT NULL)) AS on_shopify,
                    (SELECT COUNT(*) FROM product_variants v WHERE v.product_id = p.id) AS variants,
                    ($complete) AS `complete`
             FROM products p WHERE $condition ORDER BY p.id DESC LIMIT $per OFFSET $offset"
        );
        $stmt->execute($args);
        $rows = $stmt->fetchAll();
        $listings = Marketplace::forProducts($this->db, array_column($rows, 'id'));
        foreach ($rows as &$row) {
            $row['listings'] = $listings[$row['id']] ?? [];
        }
        unset($row);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    public function product(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT id, name, handle, image_url, description, meta_title, meta_description, shopify_product_id, is_active FROM products WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function variants(string $q, int $productId, int $per, int $page): array
    {
        $condition = '1 = 1';
        $args = [];
        if ($productId > 0) {
            $condition .= ' AND v.product_id = ?';
            $args[] = $productId;
        }
        if ($q !== '') {
            $condition .= ' AND (LOCATE(?, v.sku) > 0 OR LOCATE(?, p.name) > 0)';
            array_push($args, $q, $q);
        }
        $from = "FROM product_variants v JOIN products p ON p.id = v.product_id WHERE $condition";
        $count = $this->db->prepare("SELECT COUNT(*) $from");
        $count->execute($args);
        $total = (int) $count->fetchColumn();
        $per = max(1, min(100, $per));
        $pages = max(1, (int) ceil($total / $per));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $per;
        $stmt = $this->db->prepare("SELECT v.id, v.product_id, p.name, v.sku, v.size, v.colour, v.price, v.shopify_variant_id, p.image_url $from ORDER BY v.id DESC LIMIT $per OFFSET $offset");
        $stmt->execute($args);
        return ['rows' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    public function attributes(): array
    {
        $groups = [];
        foreach (['size' => 'Size', 'colour' => 'Colour'] as $column => $label) {
            $groups[$label] = $this->db->query(
                "SELECT TRIM(COALESCE($column, '')) AS attribute_value, COUNT(*) AS variants
                 FROM product_variants GROUP BY TRIM(COALESCE($column, '')) ORDER BY variants DESC, attribute_value LIMIT 100"
            )->fetchAll();
        }
        return $groups;
    }

    public function channels(): array
    {
        return $this->db->query("SELECT id, provider, label, is_active, last_synced_at, last_status FROM integrations WHERE provider IN ('shopify','flipkart','amazon','r2') ORDER BY provider, id")->fetchAll();
    }

    public function sync(): array
    {
        return $this->db->query(
            'SELECT q.product_id, p.name, q.fields, q.queued_at, q.pushed_at, q.attempts,
                    (q.last_error IS NOT NULL) AS has_error
             FROM product_push q LEFT JOIN products p ON p.id = q.product_id
             ORDER BY q.queued_at DESC LIMIT 100'
        )->fetchAll();
    }

    public function activity(): array
    {
        return $this->db->query(
            "SELECT l.created_at, l.action, l.entity_id, l.entity, a.name AS admin_name
             FROM activity_logs l LEFT JOIN admins a ON a.id = l.admin_id
             WHERE l.entity IN ('product', 'products') OR l.action = 'shopify_product_push'
             ORDER BY l.id DESC LIMIT 100"
        )->fetchAll();
    }

    public function exportRows(): iterable
    {
        $stmt = $this->db->query(
            "SELECT p.id, p.name, p.handle, p.description, p.meta_title, p.meta_description,
                    p.is_active, p.shopify_product_id, v.sku, v.size, v.colour, v.price,
                    IF(v.shopify_variant_id IS NULL, 'No', 'Yes'),
                    (SELECT GROUP_CONCAT(l.company ORDER BY l.company SEPARATOR ' | ') FROM channel_listings l WHERE l.variant_id = v.id AND l.channel = 'flipkart' AND l.status = 'listed'),
                    (SELECT GROUP_CONCAT(l.company ORDER BY l.company SEPARATOR ' | ') FROM channel_listings l WHERE l.variant_id = v.id AND l.channel = 'amazon' AND l.status = 'listed')
             FROM products p LEFT JOIN product_variants v ON v.product_id = p.id ORDER BY p.id, v.id"
        );
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            yield $row;
        }
    }
}
