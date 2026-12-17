<?php

/**
 * Order rules shared by the New order form, the CSV import and (later) the Shopify/WooCommerce sync.
 * These functions never start or commit a transaction: the caller does that.
 */
class OrderService
{
    public const STATUSES = ['pending', 'confirmed', 'packed', 'shipped', 'delivered', 'cancelled', 'returned'];

    /**
     * Creates an order and its items, takes stock, works out GST, and records the payment and first status.
     *
     * @param array $lines each ['variant_id' => int, 'quantity' => int]
     * @return int the new order id
     */
    public static function create(PDO $db, array $customer, array $lines, string $method, float $shipping, float $discount): int
    {
        if (!$customer['address'] || !$customer['city'] || !$customer['state'] || !$customer['pincode']) {
            throw new InvalidArgumentException('The customer needs a complete address.');
        }

        $pricesIncludeGst = (require __DIR__ . '/../../config/company.php')['prices_include_gst'];

        $db->prepare(
            'INSERT INTO orders (order_number, customer_id, shipping_name, shipping_phone,
                shipping_address, shipping_city, shipping_state, shipping_pincode, prices_include_gst)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            uniqid('TMP-'), $customer['id'], $customer['name'], $customer['phone'],
            $customer['address'], $customer['city'], $customer['state'], $customer['pincode'],
            $pricesIncludeGst ? 1 : 0,
        ]);
        $orderId = (int) $db->lastInsertId();

        $findVariant = $db->prepare(
            'SELECT v.*, p.name AS product_name
             FROM product_variants v
             JOIN products p ON p.id = v.product_id
             WHERE v.id = ?'
        );
        $takeStock  = $db->prepare('UPDATE product_variants SET stock = stock - ? WHERE id = ? AND stock >= ?');
        $insertItem = $db->prepare(
            'INSERT INTO order_items (order_id, variant_id, product_name, sku, quantity, unit_price)
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        $subtotal = 0.0;
        $gst      = 0.0;

        foreach ($lines as $line) {
            $quantity = (int) $line['quantity'];

            $findVariant->execute([(int) $line['variant_id']]);
            $variant = $findVariant->fetch();

            if (!$variant || $quantity < 1) {
                throw new InvalidArgumentException('Check the products and quantities.');
            }

            $takeStock->execute([$quantity, $variant['id'], $quantity]);

            if ($takeStock->rowCount() === 0) {
                throw new InvalidArgumentException('Not enough stock for ' . $variant['sku'] . '.');
            }

            InventoryService::log($db, (int) $variant['id'], -$quantity, 'order', ['order_id' => $orderId]);

            $insertItem->execute([$orderId, $variant['id'], $variant['product_name'], $variant['sku'], $quantity, $variant['price']]);

            $lineTotal = $variant['price'] * $quantity;
            $rate      = (float) $variant['gst_percent'];
            $subtotal += $lineTotal;
            $gst      += $pricesIncludeGst ? $lineTotal * $rate / (100 + $rate) : $lineTotal * $rate / 100;
        }

        if ($subtotal <= 0) {
            throw new InvalidArgumentException('Add at least one product.');
        }

        if ($discount > $subtotal) {
            throw new InvalidArgumentException('The discount is more than the products total.');
        }

        // GST is charged on the price after discount, so scale it down by the discount share
        $gst   = round($gst * (($subtotal - $discount) / $subtotal), 2);
        $total = round($subtotal + $shipping - $discount + ($pricesIncludeGst ? 0 : $gst), 2);

        $db->prepare(
            'UPDATE orders
             SET order_number = ?, subtotal = ?, shipping_charge = ?, discount = ?, gst_amount = ?, total = ?
             WHERE id = ?'
        )->execute(['OP-' . (1000 + $orderId), round($subtotal, 2), $shipping, $discount, $gst, $total, $orderId]);

        $db->prepare('INSERT INTO payments (order_id, method, amount) VALUES (?, ?, ?)')
           ->execute([$orderId, $method, $total]);

        $db->prepare('INSERT INTO order_status_history (order_id, new_status, changed_by) VALUES (?, ?, ?)')
           ->execute([$orderId, 'pending', $_SESSION['admin_id'] ?? null]);

        return $orderId;
    }

    /**
     * Moves an order to a new status and records the matching date (dispatch, delivered or RTO).
     *
     * Options: courier (true when the courier's tracking caused the change, so manual guards are skipped),
     * at (date and time of the event, default now), note (saved in the status history).
     *
     * Stock rules: cancelling always puts stock back. Returning an order that was never delivered while
     * a courier shipment exists starts the RTO flow instead: stock goes back only when you confirm the
     * parcel arrived (markRtoReceived). Returning a delivered order, or one with no shipment, restocks at once.
     */
    public static function changeStatus(PDO $db, int $orderId, string $newStatus, array $opts = []): void
    {
        if (!in_array($newStatus, self::STATUSES, true)) {
            throw new InvalidArgumentException('Unknown status.');
        }

        $statement = $db->prepare('SELECT status FROM orders WHERE id = ? FOR UPDATE');
        $statement->execute([$orderId]);
        $oldStatus = $statement->fetchColumn();

        if ($oldStatus === false) {
            throw new InvalidArgumentException('Order not found.');
        }

        if ($oldStatus === $newStatus) {
            return;
        }

        if (in_array($oldStatus, ['cancelled', 'returned'], true)) {
            throw new InvalidArgumentException('A ' . $oldStatus . ' order cannot be changed.');
        }

        $courier = !empty($opts['courier']);
        $at      = $opts['at'] ?? date('Y-m-d H:i:s');

        if ($newStatus === 'cancelled' && !$courier && self::hasActiveShipment($db, $orderId)) {
            throw new InvalidArgumentException('This order has an active shipment. Cancel the shipment first.');
        }

        $sets   = ['status = ?'];
        $params = [$newStatus];

        if ($newStatus === 'shipped') {
            $sets[] = 'dispatched_at = COALESCE(dispatched_at, ?)';
            $params[] = $at;
        } elseif ($newStatus === 'delivered') {
            $sets[] = 'dispatched_at = COALESCE(dispatched_at, ?)';
            $sets[] = 'delivered_at = ?';
            array_push($params, $at, $at);
        } elseif ($newStatus === 'returned') {
            $sets[] = 'rto_at = ?';
            $params[] = $at;
        }

        // Moving back from delivered (a mistake) clears the delivered date
        if ($oldStatus === 'delivered' && $newStatus !== 'returned') {
            $sets[] = 'delivered_at = NULL';
        }

        $params[] = $orderId;
        $db->prepare('UPDATE orders SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);

        if ($newStatus === 'cancelled') {
            self::restock($db, $orderId);
        }

        if ($newStatus === 'returned') {
            $shipment = self::latestShipment($db, $orderId);
            $viaRto   = $oldStatus !== 'delivered' && $shipment && $shipment['cancelled_at'] === null;

            if ($viaRto) {
                if ($shipment['rto_status'] === 'none') {
                    $db->prepare("UPDATE shipments SET rto_status = 'initiated' WHERE id = ?")->execute([$shipment['id']]);
                }
            } else {
                self::restock($db, $orderId);
            }
        }

        // Cash on delivery is collected when the parcel is delivered
        if ($newStatus === 'delivered') {
            $db->prepare("UPDATE payments SET status = 'paid', paid_at = ?
                          WHERE order_id = ? AND method = 'cod' AND status = 'pending'")->execute([$at, $orderId]);
        }

        $db->prepare('INSERT INTO order_status_history (order_id, old_status, new_status, changed_by, note) VALUES (?, ?, ?, ?, ?)')
           ->execute([$orderId, $oldStatus, $newStatus, $_SESSION['admin_id'] ?? null, $opts['note'] ?? null]);
    }

    /** Puts every item of the order back into stock. */
    public static function restock(PDO $db, int $orderId): void
    {
        $items   = $db->prepare('SELECT variant_id, quantity FROM order_items WHERE order_id = ? AND variant_id IS NOT NULL');
        $restock = $db->prepare('UPDATE product_variants SET stock = stock + ? WHERE id = ?');
        $items->execute([$orderId]);

        foreach ($items->fetchAll() as $item) {
            $restock->execute([$item['quantity'], $item['variant_id']]);
            InventoryService::log($db, (int) $item['variant_id'], (int) $item['quantity'], 'restock', ['order_id' => $orderId]);
        }
    }

    /** The newest shipment of an order (cancelled ones included), or null. */
    public static function latestShipment(PDO $db, int $orderId): ?array
    {
        $statement = $db->prepare('SELECT * FROM shipments WHERE order_id = ? ORDER BY id DESC LIMIT 1');
        $statement->execute([$orderId]);

        return $statement->fetch() ?: null;
    }

    /** True while a shipment exists that is not cancelled, delivered or on its way back. */
    public static function hasActiveShipment(PDO $db, int $orderId): bool
    {
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM shipments WHERE order_id = ? AND cancelled_at IS NULL AND delivered_at IS NULL AND rto_status = 'none'"
        );
        $statement->execute([$orderId]);

        return (int) $statement->fetchColumn() > 0;
    }

    /**
     * You confirm that a returned parcel is physically back: stock is restored, once only.
     * Returns false if it was already confirmed or is not in the RTO flow.
     */
    public static function markRtoReceived(PDO $db, int $shipmentId): bool
    {
        $statement = $db->prepare('SELECT * FROM shipments WHERE id = ? FOR UPDATE');
        $statement->execute([$shipmentId]);
        $shipment = $statement->fetch();

        if (!$shipment || !in_array($shipment['rto_status'], ['initiated', 'in_transit'], true)) {
            return false;
        }

        $db->prepare("UPDATE shipments SET rto_status = 'received', rto_received_at = NOW() WHERE id = ?")->execute([$shipmentId]);
        self::restock($db, (int) $shipment['order_id']);

        $db->prepare('INSERT INTO order_status_history (order_id, old_status, new_status, changed_by, note) VALUES (?, ?, ?, ?, ?)')
           ->execute([$shipment['order_id'], 'returned', 'returned', $_SESSION['admin_id'] ?? null, 'RTO parcel received, stock restored']);

        return true;
    }
}
