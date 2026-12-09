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
                shipping_address, shipping_city, shipping_state, shipping_pincode)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            uniqid('TMP-'), $customer['id'], $customer['name'], $customer['phone'],
            $customer['address'], $customer['city'], $customer['state'], $customer['pincode'],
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
     * Moves an order to a new status and records the matching date
     * (dispatch, delivered or RTO). Cancelling or returning puts the stock back.
     */
    public static function changeStatus(PDO $db, int $orderId, string $newStatus): void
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

        $dates = match ($newStatus) {
            'shipped'   => ', dispatched_at = COALESCE(dispatched_at, NOW())',
            'delivered' => ', dispatched_at = COALESCE(dispatched_at, NOW()), delivered_at = NOW()',
            'returned'  => ', rto_at = NOW()',
            default     => '',
        };

        // Moving back from delivered (a mistake) clears the delivered date
        if ($oldStatus === 'delivered' && $newStatus !== 'returned') {
            $dates .= ', delivered_at = NULL';
        }

        $db->prepare('UPDATE orders SET status = ?' . $dates . ' WHERE id = ?')->execute([$newStatus, $orderId]);

        if (in_array($newStatus, ['cancelled', 'returned'], true)) {
            $items   = $db->prepare('SELECT variant_id, quantity FROM order_items WHERE order_id = ? AND variant_id IS NOT NULL');
            $restock = $db->prepare('UPDATE product_variants SET stock = stock + ? WHERE id = ?');
            $items->execute([$orderId]);

            foreach ($items->fetchAll() as $item) {
                $restock->execute([$item['quantity'], $item['variant_id']]);
            }
        }

        // Cash on delivery is collected when the parcel is delivered
        if ($newStatus === 'delivered') {
            $db->prepare("UPDATE payments SET status = 'paid', paid_at = NOW()
                          WHERE order_id = ? AND method = 'cod' AND status = 'pending'")->execute([$orderId]);
        }

        $db->prepare('INSERT INTO order_status_history (order_id, old_status, new_status, changed_by) VALUES (?, ?, ?, ?)')
           ->execute([$orderId, $oldStatus, $newStatus, $_SESSION['admin_id'] ?? null]);
    }
}
