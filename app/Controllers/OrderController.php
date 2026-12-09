<?php

require_once __DIR__ . '/../Services/OrderService.php';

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

        $company  = require __DIR__ . '/../../config/company.php';
        $statuses = OrderService::STATUSES;

        $this->render('orders', compact('orders', 'items', 'company', 'statuses'));
    }

    public function create(string $error = ''): void
    {
        $db = getConnection();

        $customers = $db->query('SELECT * FROM customers ORDER BY name')->fetchAll();
        $variants  = $db->query(
            'SELECT v.*, p.name AS product_name
             FROM product_variants v
             JOIN products p ON p.id = v.product_id
             WHERE v.stock > 0
             ORDER BY p.name, v.sku'
        )->fetchAll();

        $company = require __DIR__ . '/../../config/company.php';

        $this->render('order_new', compact('customers', 'variants', 'error', 'company'));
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

            if (!$customer) {
                throw new InvalidArgumentException('Choose a customer.');
            }

            $lines = [];
            foreach ($_POST['variant_id'] ?? [] as $row => $variantId) {
                if ($variantId !== '') {
                    $lines[] = ['variant_id' => (int) $variantId, 'quantity' => (int) ($_POST['quantity'][$row] ?? 0)];
                }
            }

            OrderService::create(
                $db,
                $customer,
                $lines,
                ($_POST['method'] ?? '') === 'prepaid' ? 'prepaid' : 'cod',
                max(0, (float) ($_POST['shipping_charge'] ?? 0)),
                max(0, (float) ($_POST['discount'] ?? 0))
            );

            $db->commit();
        } catch (InvalidArgumentException $exception) {
            $db->rollBack();
            $this->create($exception->getMessage());
            return;
        }

        header('Location: /orders');
        exit;
    }

    public function updateStatus(): void
    {
        checkCsrf();
        $db = getConnection();

        try {
            $db->beginTransaction();
            OrderService::changeStatus($db, (int) ($_POST['order_id'] ?? 0), $_POST['status'] ?? '');
            $db->commit();
        } catch (InvalidArgumentException $exception) {
            $db->rollBack();
            flash('danger', $exception->getMessage());
        }

        header('Location: /orders');
        exit;
    }

    /** Downloads orders as CSV, optionally between two dates (from and to, as YYYY-MM-DD). */
    public function export(): void
    {
        $db = getConnection();

        $where  = [];
        $params = [];

        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            $date = $_GET[$key] ?? '';
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $where[]  = "DATE(o.created_at) $operator ?";
                $params[] = $date;
            }
        }

        $condition = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $statement = $db->prepare(
            "SELECT o.*, c.email AS customer_email,
                (SELECT method FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_method,
                (SELECT status FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_status
             FROM orders o
             JOIN customers c ON c.id = o.customer_id
             $condition
             ORDER BY o.id"
        );
        $statement->execute($params);
        $orders = $statement->fetchAll();

        $statement = $db->prepare(
            "SELECT i.* FROM order_items i JOIN orders o ON o.id = i.order_id $condition ORDER BY i.id"
        );
        $statement->execute($params);

        $items = [];
        foreach ($statement->fetchAll() as $item) {
            $items[$item['order_id']][] = $item;
        }

        $rows = [];
        foreach ($orders as $order) {
            $lines    = $items[$order['id']] ?? [];
            $products = array_map(fn ($i) => $i['product_name'] . ' (' . $i['sku'] . ') x ' . $i['quantity'] . ' @ ' . $i['unit_price'], $lines);

            $rows[] = [
                $order['order_number'],
                $order['created_at'],
                $order['dispatched_at'],
                $order['delivered_at'],
                $order['rto_at'],
                $order['status'],
                $order['source'],
                $order['shipping_name'],
                $order['shipping_phone'],
                implode(' | ', $products),
                array_sum(array_column($lines, 'quantity')),
                $order['subtotal'],
                $order['shipping_charge'],
                $order['discount'],
                $order['gst_amount'],
                $order['total'],
                $order['payment_method'],
                $order['payment_status'],
                $order['shipping_address'],
                $order['shipping_city'],
                $order['shipping_state'],
                $order['shipping_pincode'],
            ];
        }

        csvDownload('orders-' . date('Y-m-d') . '.csv', [
            'Order number', 'Order date', 'Dispatch date', 'Delivered date', 'RTO date', 'Status', 'Source',
            'Customer', 'Phone', 'Products', 'Total quantity', 'Products total', 'Shipping', 'Discount', 'GST',
            'Final amount', 'Payment method', 'Payment status', 'Address', 'City', 'State', 'Pincode',
        ], $rows);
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
