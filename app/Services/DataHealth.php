<?php

/**
 * Looks for records that disagree with each other (a COD order stored as prepaid, a delivered parcel whose
 * order still says "shipped", a missing delivery date...) and repairs the ones that have only one right answer.
 *
 * scan() only reads. repair() changes data, and only for the "safe" checks: each one is idempotent and is
 * decided by facts already in the database (the courier's own dates and statuses), never by a guess.
 * Checks marked safe = false are report-only: they need a person to decide.
 */
class DataHealth
{
    private const STORE = "o.source IN ('shopify','woocommerce')";

    /** key => [title, what it means, safe to repair automatically] */
    public const CHECKS = [
        'cod_as_prepaid' => ['COD orders saved as prepaid',
            'Store orders marked prepaid but never paid. Stores like GoKwik leave the gateway empty and tag the order COD, which older imports missed. This is what inflates "Prepaid" in reports.', true],
        'cod_delivered_unpaid' => ['Delivered COD orders not marked as collected',
            'The parcel is delivered but the COD payment still says pending, so it never shows under "COD awaiting remittance".', true],
        'delivered_not_synced' => ['Delivered by the courier, order still open',
            'Delhivery shows the parcel delivered but the order status was not moved to Delivered.', true],
        'rto_not_synced' => ['Returning by the courier, order not marked returned',
            'The parcel is on its way back (RTO) but the order status was not moved to Returned.', true],
        'numbers_not_aligned' => ['Orders still on an OP- number',
            'Store orders should carry the store number (for example BZ_9551), the same one Delhivery shows.', true],
        'dates_missing' => ['Delivered or dispatched date missing',
            'Delivered orders with no delivered or dispatch date, although the shipment has them. Reports use these dates.', true],
        'rto_date_missing' => ['Returned orders with no RTO date',
            'Returned orders without an RTO date are left out of the RTO count in reports.', true],
        'no_payment' => ['Orders with no payment record', 'These orders do not appear in COD or prepaid figures. Open the order and check how it was paid.', false],
        'cod_amount_mismatch' => ['COD amount different from the order total', 'The cash to collect does not equal the order total.', false],
        'untracked_items' => ['Order lines not linked to a product', 'Stock is not deducted for these lines. Link or create the product in Products.', false],
        'negative_stock' => ['Variants with negative stock', 'More was sold than the stock says. Add the missing stock or correct the count in Inventory.', false],
        'many_live_parcels' => ['Orders with more than one live parcel', 'An order should have one active shipment at a time. Cancel the extra one.', false],
    ];

    /** SQL that finds the rows of each check: returns id and a label for the samples. */
    private static function query(string $key): string
    {
        $live = 's.cancelled_at IS NULL';

        return match ($key) {
            'cod_as_prepaid' => "SELECT p.id, o.order_number AS label FROM payments p JOIN orders o ON o.id = p.order_id
                                 WHERE p.method = 'prepaid' AND p.status = 'pending' AND " . self::STORE . " AND o.status NOT IN ('cancelled')",
            'cod_delivered_unpaid' => "SELECT p.id, o.order_number AS label FROM payments p JOIN orders o ON o.id = p.order_id
                                       WHERE p.method = 'cod' AND p.status = 'pending' AND o.status = 'delivered'",
            'delivered_not_synced' => "SELECT s.id, o.order_number AS label FROM shipments s JOIN orders o ON o.id = s.order_id
                                       WHERE s.delivered_at IS NOT NULL AND $live AND s.rto_status = 'none' AND o.status IN ('pending','confirmed','packed','shipped')",
            'rto_not_synced' => "SELECT s.id, o.order_number AS label FROM shipments s JOIN orders o ON o.id = s.order_id
                                 WHERE s.rto_status IN ('initiated','in_transit','received') AND $live AND o.status IN ('pending','confirmed','packed','shipped')",
            'numbers_not_aligned' => "SELECT o.id, o.order_number AS label FROM orders o
                                      WHERE " . self::STORE . " AND o.external_ref IS NOT NULL AND o.external_ref <> '' AND CHAR_LENGTH(o.external_ref) <= 50
                                        AND o.order_number <> o.external_ref
                                        AND NOT EXISTS (SELECT 1 FROM orders x WHERE x.order_number = o.external_ref AND x.id <> o.id)",
            'dates_missing' => "SELECT o.id, o.order_number AS label FROM orders o
                                WHERE o.status = 'delivered' AND (
                                    (o.delivered_at IS NULL AND EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.delivered_at IS NOT NULL))
                                 OR (o.dispatched_at IS NULL AND EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.shipped_at IS NOT NULL)))",
            'rto_date_missing' => "SELECT o.id, o.order_number AS label FROM orders o
                                   WHERE o.status = 'returned' AND o.rto_at IS NULL AND EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id)",
            'no_payment' => "SELECT o.id, o.order_number AS label FROM orders o WHERE o.status <> 'cancelled' AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.id)",
            'cod_amount_mismatch' => "SELECT p.id, o.order_number AS label FROM payments p JOIN orders o ON o.id = p.order_id
                                      WHERE p.method = 'cod' AND o.status NOT IN ('cancelled','returned') AND ABS(p.amount - o.total) > 0.5",
            'untracked_items' => "SELECT i.id, o.order_number AS label FROM order_items i JOIN orders o ON o.id = i.order_id WHERE i.variant_id IS NULL AND o.status <> 'cancelled'",
            'negative_stock' => 'SELECT v.id, v.sku AS label FROM product_variants v WHERE v.stock < 0',
            'many_live_parcels' => "SELECT o.id, o.order_number AS label FROM orders o
                                    WHERE (SELECT COUNT(*) FROM shipments s WHERE s.order_id = o.id AND s.cancelled_at IS NULL AND s.delivered_at IS NULL AND s.rto_status = 'none') > 1",
        };
    }

    /** @return array<string, array{title: string, why: string, safe: bool, count: int, samples: string[]}> */
    public static function scan(PDO $db): array
    {
        $result = [];

        foreach (self::CHECKS as $key => [$title, $why, $safe]) {
            $rows = $db->query(self::query($key))->fetchAll();
            $result[$key] = ['title' => $title, 'why' => $why, 'safe' => $safe, 'count' => count($rows),
                             'samples' => array_slice(array_values(array_unique(array_column($rows, 'label'))), 0, 5)];
        }

        return $result;
    }

    /**
     * Repairs the safe checks (or only the keys given). Returns how many records each one changed.
     *
     * @return array<string, int>
     */
    public static function repair(PDO $db, ?array $only = null): array
    {
        $done = [];

        foreach (self::CHECKS as $key => [, , $safe]) {
            if (!$safe || ($only !== null && !in_array($key, $only, true))) {
                continue;
            }

            $done[$key] = self::fix($db, $key);
        }

        return array_filter($done);
    }

    private static function fix(PDO $db, string $key): int
    {
        switch ($key) {
            case 'cod_as_prepaid':
                $ids = $db->query(self::query($key))->fetchAll(PDO::FETCH_COLUMN);

                return self::byIds($db, "UPDATE payments SET method = 'cod' WHERE id IN (%s)", $ids);

            case 'cod_delivered_unpaid':
                $ids = $db->query(self::query($key))->fetchAll(PDO::FETCH_COLUMN);

                return self::byIds($db, "UPDATE payments p JOIN orders o ON o.id = p.order_id
                                         SET p.status = 'paid', p.paid_at = COALESCE(o.delivered_at, NOW()) WHERE p.id IN (%s)", $ids);

            case 'delivered_not_synced':
            case 'rto_not_synced':
                $count = 0;
                foreach ($db->query(
                    'SELECT s.order_id, s.delivered_at, s.last_scan_at, s.created_at FROM shipments s WHERE s.id IN (SELECT id FROM (' . self::query($key) . ') q)'
                )->fetchAll() as $row) {
                    try {
                        $delivered = $key === 'delivered_not_synced';
                        OrderService::changeStatus($db, (int) $row['order_id'], $delivered ? 'delivered' : 'returned', [
                            'courier' => true,
                            'at'      => ($delivered ? $row['delivered_at'] : ($row['last_scan_at'] ?: $row['created_at'])) ?: date('Y-m-d H:i:s'),
                            'note'    => 'Fixed by the data check: the courier shows ' . ($delivered ? 'delivered' : 'a return'),
                        ]);
                        $count++;
                    } catch (InvalidArgumentException $exception) {
                        // an order that cannot move (already final) is left alone
                    }
                }

                return $count;

            case 'numbers_not_aligned':
                $before = (int) $db->query('SELECT COUNT(*) FROM (' . self::query($key) . ') q')->fetchColumn();
                OrderImporter::alignNumbers($db);

                return $before;

            case 'dates_missing':
                $db->exec("UPDATE orders o SET o.delivered_at = (SELECT MAX(s.delivered_at) FROM shipments s WHERE s.order_id = o.id)
                           WHERE o.status = 'delivered' AND o.delivered_at IS NULL AND EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.delivered_at IS NOT NULL)");

                return (int) $db->exec("UPDATE orders o SET o.dispatched_at = (SELECT MIN(s.shipped_at) FROM shipments s WHERE s.order_id = o.id AND s.shipped_at IS NOT NULL)
                                        WHERE o.status = 'delivered' AND o.dispatched_at IS NULL AND EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.shipped_at IS NOT NULL)");

            case 'rto_date_missing':
                return (int) $db->exec("UPDATE orders o SET o.rto_at = (SELECT COALESCE(MAX(s.last_scan_at), MAX(s.created_at)) FROM shipments s WHERE s.order_id = o.id)
                                        WHERE o.status = 'returned' AND o.rto_at IS NULL AND EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id)");
        }

        return 0;
    }

    /** Runs a statement for a list of ids, a few hundred at a time. */
    private static function byIds(PDO $db, string $sql, array $ids): int
    {
        $count = 0;

        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            $count += (int) $db->exec(sprintf($sql, implode(',', $chunk)));
        }

        return $count;
    }
}
