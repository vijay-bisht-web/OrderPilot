<?php

/**
 * All stock changes go through here, so every change is written to the stock_movements ledger
 * (who, why, how many, what the stock became). The ledger powers the History popup and Undo.
 */
class InventoryService
{
    public const REASONS = [
        'manual'  => 'Edited in Inventory',
        'bulk'    => 'Bulk change',
        'import'  => 'CSV import',
        'initial' => 'Opening stock',
        'order'   => 'Order placed',
        'restock' => 'Order cancelled / returned',
        'sync'    => 'Store sync',
    'shopify' => 'Copied from Shopify',
        'undo'    => 'Undo',
    ];

    public static function lowAt(): int
    {
        static $value = null;

        return $value ??= max(0, (int) ((require ROOT_PATH . '/config/inventory.php')['low_stock_at'] ?? 5));
    }

    /** out | low | in */
    public static function status(int $stock): string
    {
        return $stock <= 0 ? 'out' : ($stock <= self::lowAt() ? 'low' : 'in');
    }

    public static function newBatch(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * Writes a ledger line for a change that has ALREADY been made to product_variants.stock
     * (used by orders and syncs, which keep their own UPDATE). Call inside the same transaction.
     */
    public static function log(PDO $db, int $variantId, int $delta, string $reason, array $opts = []): void
    {
        if ($delta === 0) {
            return;
        }

        $stock = $db->prepare('SELECT stock FROM product_variants WHERE id = ?');
        $stock->execute([$variantId]);
        $after = (int) $stock->fetchColumn();

        $db->prepare(
            'INSERT INTO stock_movements (variant_id, change_qty, stock_after, reason, note, batch, order_id, admin_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $variantId, $delta, $after, $reason, isset($opts['note']) ? mb_substr((string) $opts['note'], 0, 255) : null,
            $opts['batch'] ?? null, $opts['order_id'] ?? null, $_SESSION['admin_id'] ?? null,
        ]);

        StockPush::consider($db, $variantId, $delta, $reason, isset($opts['order_id']) ? (int) $opts['order_id'] : null);
    }

    /**
     * Changes one variant's stock by $delta (never below zero) and logs it. Call inside a transaction.
     * @return array{before: int, after: int}
     */
    public static function adjust(PDO $db, int $variantId, int $delta, string $reason, array $opts = []): array
    {
        $lock = $db->prepare('SELECT stock FROM product_variants WHERE id = ? FOR UPDATE');
        $lock->execute([$variantId]);
        $before = $lock->fetchColumn();

        if ($before === false) {
            throw new InvalidArgumentException('That variant no longer exists.');
        }

        $before = (int) $before;
        $after  = max(0, $before + $delta);

        $db->prepare('UPDATE product_variants SET stock = ? WHERE id = ?')->execute([$after, $variantId]);
        self::log($db, $variantId, $after - $before, $reason, $opts);

        return ['before' => $before, 'after' => $after];
    }

    /** Sets stock to an exact number. */
    public static function set(PDO $db, int $variantId, int $stock, string $reason, array $opts = []): array
    {
        $lock = $db->prepare('SELECT stock FROM product_variants WHERE id = ? FOR UPDATE');
        $lock->execute([$variantId]);
        $current = $lock->fetchColumn();

        if ($current === false) {
            throw new InvalidArgumentException('That variant no longer exists.');
        }

        return self::adjust($db, $variantId, max(0, $stock) - (int) $current, $reason, $opts);
    }

    /** Totals for the Inventory header and the dashboard. */
    public static function summary(PDO $db): array
    {
        $low = self::lowAt();
        $row = $db->query(
            "SELECT COUNT(*) AS variants,
                    COALESCE(SUM(v.stock <= 0), 0) AS out_n,
                    COALESCE(SUM(v.stock > 0 AND v.stock <= $low), 0) AS low_n,
                    COALESCE(SUM(v.stock > $low), 0) AS in_n,
                    COALESCE(SUM(GREATEST(v.stock, 0)), 0) AS units,
                    COALESCE(SUM(GREATEST(v.stock, 0) * v.price), 0) AS value
             FROM product_variants v"
        )->fetch();

        return array_map(fn ($n) => is_numeric($n) ? $n + 0 : $n, $row);
    }
}
