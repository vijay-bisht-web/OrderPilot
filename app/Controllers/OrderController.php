<?php

class OrderController
{
    public function index(): void
    {
        $db = getConnection();

        $orders = $db->query(
            'SELECT o.*, c.name AS customer_name,
                (SELECT method FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_method
             FROM orders o
             JOIN customers c ON c.id = o.customer_id
             ORDER BY o.id DESC LIMIT 50'
        )->fetchAll();

        $items = [];
        $statement = $db->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');

        foreach ($orders as $order) {
            $statement->execute([$order['id']]);
            $items[$order['id']] = $statement->fetchAll();
        }

        // Show the clicked order's invoice, or the newest one
        $selected = $orders[0] ?? null;

        foreach ($orders as $order) {
            if ($order['id'] === (int) ($_GET['invoice'] ?? 0)) {
                $selected = $order;
            }
        }

        $company = require __DIR__ . '/../../config/company.php';

        $this->render('orders', compact('orders', 'items', 'selected', 'company'));
    }

    public function create(string $error = ''): void
    {
        $db = getConnection();

        $customers = $db->query('SELECT id, name, phone FROM customers ORDER BY name')->fetchAll();
        $variants  = $db->query(
            'SELECT v.*, p.name AS product_name
             FROM product_variants v
             JOIN products p ON p.id = v.product_id
             WHERE v.stock > 0
             ORDER BY p.name, v.sku'
        )->fetchAll();

        $this->render('order_new', compact('customers', 'variants', 'error'));
    }

    public function store(): void
    {
        checkCsrf();
        $db = getConnection();

        try {
            $db->beginTransaction();

            $statement = $db->prepare('SELECT * FROM customers WHERE id = ?');
            $statement->execute([(int) ($_POST['customer_id'] ?? 0)]);
            $customer = $statement->fetch();

            if (!$customer || !$customer['address'] || !$customer['city'] || !$customer['state'] || !$customer['pincode']) {
                throw new InvalidArgumentException('Choose a customer with a complete address.');
            }

            $method   = ($_POST['method'] ?? '') === 'prepaid' ? 'prepaid' : 'cod';
            $shipping = max(0, (float) ($_POST['shipping_charge'] ?? 0));
            $discount = max(0, (float) ($_POST['discount'] ?? 0));

            $db->prepare(
                'INSERT INTO orders (order_number, customer_id, shipping_name, shipping_phone,
                    shipping_address, shipping_city, shipping_state, shipping_pincode)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                uniqid('TMP-'), $customer['id'], $customer['name'], $customer['phone'],
                $customer['address'], $customer['city'], $customer['state'], $customer['pincode'],
            ]);
            $orderId = (int) $db->lastInsertId();

            $subtotal = 0;

            foreach ($_POST['variant_id'] ?? [] as $row => $variantId) {
                if ($variantId === '') {
                    continue;
                }

                $quantity = (int) ($_POST['quantity'][$row] ?? 0);

                $statement = $db->prepare(
                    'SELECT v.*, p.name AS product_name
                     FROM product_variants v
                     JOIN products p ON p.id = v.product_id
                     WHERE v.id = ?'
                );
                $statement->execute([(int) $variantId]);
                $variant = $statement->fetch();

                if (!$variant || $quantity < 1) {
                    throw new InvalidArgumentException('Check the products and quantities.');
                }

                $update = $db->prepare('UPDATE product_variants SET stock = stock - ? WHERE id = ? AND stock >= ?');
                $update->execute([$quantity, $variant['id'], $quantity]);

                if ($update->rowCount() === 0) {
                    throw new InvalidArgumentException('Not enough stock for ' . $variant['sku']);
                }

                $db->prepare(
                    'INSERT INTO order_items (order_id, variant_id, product_name, sku, quantity, unit_price)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([$orderId, $variant['id'], $variant['product_name'], $variant['sku'], $quantity, $variant['price']]);

                $subtotal += $variant['price'] * $quantity;
            }

            $total = $subtotal + $shipping - $discount;

            if ($subtotal <= 0 || $total < 0) {
                throw new InvalidArgumentException('Add a product and check the discount.');
            }

            $db->prepare(
                'UPDATE orders SET order_number = ?, subtotal = ?, shipping_charge = ?, discount = ?, total = ? WHERE id = ?'
            )->execute(['OP-' . (1000 + $orderId), $subtotal, $shipping, $discount, $total, $orderId]);

            $db->prepare('INSERT INTO payments (order_id, method, amount) VALUES (?, ?, ?)')
               ->execute([$orderId, $method, $total]);

            $db->prepare('INSERT INTO order_status_history (order_id, new_status, changed_by) VALUES (?, ?, ?)')
               ->execute([$orderId, 'pending', $_SESSION['admin_id']]);

            $db->commit();
        } catch (InvalidArgumentException $exception) {
            $db->rollBack();
            $this->create($exception->getMessage());
            return;
        }

        header('Location: /orders');
        exit;
    }

    private function render(string $view, array $data): void
    {
        extract($data);

        ob_start();
        require __DIR__ . '/../Views/' . $view . '.php';
        $content = ob_get_clean();

        require __DIR__ . '/../Views/layouts/main.php';
    }
}