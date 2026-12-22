<?php

/**
 * Turns one normalised store order (from ShopifyClient or WooCommerceClient) into an OrderPilot order.
 *
 * Rules: the same store order is never imported twice (external id "{connection id}:{store id}" is unique);
 * prices and totals come from the store; stock is reduced for products we know, never for ones we create;
 * a store cancellation cancels the order here while it is not shipped.
 */
class OrderImporter
{
    /** @return string created | skipped | cancelled | exists | failed:reason */
    public static function import(PDO $db, int $integrationId, string $source, array $o): string
    {
        $externalId = $integrationId . ':' . $o['external_id'];

        $find = $db->prepare('SELECT id, status FROM orders WHERE source = ? AND external_order_id = ?');
        $find->execute([$source, $externalId]);
        $existing = $find->fetch();

        $db->beginTransaction();

        try {
            if ($existing) {
                $result = self::updateExisting($db, $existing, $o);
                self::adoptTracking($db, (int) $existing['id'], $o);
                $db->commit();

                return $result;
            }

            if ($o['cancelled'] || !self::wantedStatus($o)) {
                $db->rollBack();

                return 'skipped';
            }

            if (!$o['items']) {
                throw new InvalidArgumentException('order has no items');
            }

            $orderId = self::create($db, $integrationId, $source, $externalId, $o);
            self::adoptTracking($db, $orderId, $o);
            $db->commit();

            return 'created';
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            return 'failed:' . $o['reference'] . ' ' . $exception->getMessage();
        }
    }

    /** Picks up a Delhivery AWB the store already holds (see ShipmentService::adopt). */
    private static function adoptTracking(PDO $db, int $orderId, array $o): void
    {
        if (!empty($o['tracking']) && !$o['cancelled']) {
            ShipmentService::adopt($db, $orderId, $o['tracking']);
        }
    }

    /** WooCommerce orders are only imported in the statuses chosen in settings; Shopify orders always. */
    private static function wantedStatus(array $o): bool
    {
        return !isset($o['status']) || in_array($o['status'], $o['import_statuses'] ?? ['processing', 'on-hold'], true);
    }

    /**
     * Gives store orders the store's own order number (the Shopify name, for example BZ_9551) instead of our OP-number,
     * so an order has one number everywhere: Shopify, Delhivery and here. A number that is already taken is left alone.
     * Pass an order id for one order, or nothing to fix every store order still on an OP- number.
     */
    public static function alignNumbers(PDO $db, ?int $orderId = null): void
    {
        $db->prepare(
            "UPDATE IGNORE orders SET order_number = external_ref
             WHERE source IN ('shopify', 'woocommerce') AND external_ref IS NOT NULL AND external_ref <> ''
               AND CHAR_LENGTH(external_ref) <= 50 AND order_number <> external_ref" . ($orderId ? ' AND id = ?' : '')
        )->execute($orderId ? [$orderId] : []);
    }

    private static function updateExisting(PDO $db, array $existing, array $o): string
    {
        if ($o['cancelled'] && !in_array($existing['status'], ['cancelled', 'returned', 'delivered'], true)) {
            try {
                OrderService::changeStatus($db, (int) $existing['id'], 'cancelled', ['note' => 'Cancelled in the store']);

                return 'cancelled';
            } catch (InvalidArgumentException $exception) {
                $db->prepare('UPDATE orders SET notes = ? WHERE id = ?')
                   ->execute([mb_substr('Cancelled in the store but not here: ' . $exception->getMessage(), 0, 500), $existing['id']]);
            }
        }

        // Orders imported earlier as prepaid that are really cash on delivery (fixed rule): correct the payment, only while nothing is paid
        if (($o['payment_method'] ?? '') === 'cod') {
            $fix = $db->prepare("UPDATE payments SET method = 'cod' WHERE order_id = ? AND method = 'prepaid' AND status = 'pending'");
            $fix->execute([$existing['id']]);
        }

        return 'exists';
    }

    private static function create(PDO $db, int $integrationId, string $source, string $externalId, array $o): int
    {
        $customerId = self::customer($db, $o);
        $ship       = $o['shipping'];

        $subtotal = 0.0;
        foreach ($o['items'] as $item) {
            $subtotal += $item['unit_price'] * $item['quantity'];
        }
        $subtotal = round($subtotal, 2);

        // What our own formula says the total should be, to spot differences (store fees, rounding)
        $expected = $subtotal + $o['shipping_charge'] - $o['discount'] + ($o['taxes_included'] ? 0 : $o['tax']);
        $notes    = [];

        if (abs($expected - $o['total']) > 1) {
            $notes[] = 'Store total ' . money($o['total']) . ' differs from items minus discount plus shipping by ' . money($o['total'] - $expected) . '.';
        }

        if ($o['note'] !== '') {
            $notes[] = 'Customer note: ' . $o['note'];
        }

        $status = !empty($o['fulfilled']) ? 'shipped' : 'pending';

        $db->prepare(
            'INSERT INTO orders (order_number, customer_id, source, integration_id, external_order_id, external_ref, status,
                shipping_name, shipping_phone, shipping_address, shipping_city, shipping_state, shipping_pincode,
                subtotal, shipping_charge, discount, gst_amount, prices_include_gst, total, dispatched_at, notes, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            uniqid('TMP-'), $customerId, $source, $integrationId, $externalId, mb_substr($o['reference'], 0, 100), $status,
            self::text($ship['name'] ?: $o['customer']['name'], 150, 'Customer'),
            self::phone($ship['phone']),
            self::text($ship['address'], 255, '-'), self::text($ship['city'], 100, '-'), self::text($ship['state'], 100, '-'), self::text($ship['pincode'], 10, '-'),
            $subtotal, $o['shipping_charge'], $o['discount'], $o['tax'], $o['taxes_included'] ? 1 : 0, $o['total'],
            $status === 'shipped' ? $o['created_at'] : null,
            $notes ? mb_substr(implode(' ', $notes), 0, 500) : null,
            $o['created_at'],
        ]);
        $orderId = (int) $db->lastInsertId();

        foreach ($o['items'] as $item) {
            $variant = self::variant($db, $item, $integrationId);

            $db->prepare('INSERT INTO order_items (order_id, variant_id, product_name, sku, quantity, unit_price) VALUES (?, ?, ?, ?, ?, ?)')
               ->execute([$orderId, $variant['id'], mb_substr($item['title'], 0, 200), $variant['sku'], $item['quantity'], $item['unit_price']]);

            if (!$variant['created']) {
                // Stock may go below zero when the store sold something we thought was out. That is a signal, not an error.
                $db->prepare('UPDATE product_variants SET stock = stock - ? WHERE id = ?')->execute([$item['quantity'], $variant['id']]);
                InventoryService::log($db, (int) $variant['id'], -(int) $item['quantity'], 'sync', ['order_id' => $orderId]);
            }
        }

        $db->prepare('UPDATE orders SET order_number = ? WHERE id = ?')->execute(['OP-' . (1000 + $orderId), $orderId]);
        self::alignNumbers($db, $orderId);   // store orders carry the store's own number (BZ_9551), the same one Delhivery shows

        $paid = $o['paid'] && $o['payment_method'] === 'prepaid';
        $db->prepare('INSERT INTO payments (order_id, method, status, amount, paid_at) VALUES (?, ?, ?, ?, ?)')
           ->execute([$orderId, $o['payment_method'], $paid ? 'paid' : 'pending', $o['total'], $paid ? $o['created_at'] : null]);

        $db->prepare('INSERT INTO order_status_history (order_id, new_status, note) VALUES (?, ?, ?)')
           ->execute([$orderId, $status, 'Imported from ' . $source . ' ' . $o['reference']]);

        return $orderId;
    }

    private static function text(?string $value, int $max, string $fallback): string
    {
        $value = trim((string) $value);

        return $value !== '' ? mb_substr($value, 0, $max) : $fallback;
    }

    private static function phone(?string $value): string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return $digits !== '' ? substr($digits, -10) : '0000000000';
    }

    /** Finds the customer by the last 10 digits of the phone, or creates one. */
    private static function customer(PDO $db, array $o): int
    {
        $phone = self::phone($o['shipping']['phone'] ?: $o['customer']['phone']);
        $ship  = $o['shipping'];

        if ($phone !== '0000000000') {
            $find = $db->prepare("SELECT id FROM customers WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '-', ''), 10) = ? ORDER BY id LIMIT 1");
            $find->execute([$phone]);

            if ($id = $find->fetchColumn()) {
                return (int) $id;
            }
        }

        $db->prepare('INSERT INTO customers (name, phone, email, address, city, state, pincode) VALUES (?, ?, ?, ?, ?, ?, ?)')
           ->execute([
               self::text($ship['name'] ?: $o['customer']['name'], 150, 'Customer'), $phone,
               self::text($o['customer']['email'], 150, '') ?: null,
               self::text($ship['address'], 255, '') ?: null, self::text($ship['city'], 100, '') ?: null,
               self::text($ship['state'], 100, '') ?: null, self::text($ship['pincode'], 10, '') ?: null,
           ]);

        return (int) $db->lastInsertId();
    }

    /**
     * Matches a store line to one of our variants by SKU, or creates a product and variant for it.
     *
     * @return array{id: int, sku: string, created: bool}
     */
    private static function variant(PDO $db, array $item, int $integrationId): array
    {
        $sku = $item['sku'];
        $vid = (int) ($item['variant_id'] ?? 0);

        if ($vid) {   // the store's own variant ID is the surest match, and the only one for variants without a SKU
            $byId = $db->prepare('SELECT id, sku FROM product_variants WHERE shopify_variant_id = ? LIMIT 1');
            $byId->execute([$vid]);

            if ($row = $byId->fetch()) {
                return ['id' => (int) $row['id'], 'sku' => $row['sku'], 'created' => false];
            }
        }

        if ($sku !== '') {
            $find = $db->prepare('SELECT id, sku, shopify_variant_id FROM product_variants WHERE sku = ?');
            $find->execute([$sku]);

            if ($row = $find->fetch()) {
                if ($vid && $row['shopify_variant_id'] === null) {
                    $db->prepare('UPDATE product_variants SET shopify_variant_id = ? WHERE id = ?')->execute([$vid, $row['id']]);
                }

                return ['id' => (int) $row['id'], 'sku' => $row['sku'], 'created' => false];
            }
        } else {
            $sku = $vid ? 'SHOP-' . $vid : 'AUTO-' . $integrationId . '-' . substr(md5($item['title']), 0, 10);

            $find = $db->prepare('SELECT id, sku FROM product_variants WHERE sku = ?');
            $find->execute([$sku]);

            if ($row = $find->fetch()) {
                return ['id' => (int) $row['id'], 'sku' => $row['sku'], 'created' => true];
            }
        }

        $db->prepare('INSERT INTO products (name, description) VALUES (?, ?)')
           ->execute([mb_substr($item['title'], 0, 200), 'Created automatically from a store order. Check the SKU, price and GST.']);
        $productId = (int) $db->lastInsertId();

        $db->prepare('INSERT INTO product_variants (product_id, sku, shopify_variant_id, price, stock) VALUES (?, ?, ?, ?, 0)')
           ->execute([$productId, mb_substr($sku, 0, 100), $vid ?: null, $item['unit_price']]);

        return ['id' => (int) $db->lastInsertId(), 'sku' => mb_substr($sku, 0, 100), 'created' => true];
    }
}
