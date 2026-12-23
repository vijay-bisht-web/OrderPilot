<?php

require_once __DIR__ . '/../Services/OrderService.php';

class OrderController
{
    /** Builds the WHERE part shared by the list and the export from the filter form. */
    private function filters(): array
    {
        $where  = ['1=1'];
        $params = [];

        $q = trim($_GET['q'] ?? '');
        if ($q !== '') {
            $where[] = '(o.order_number LIKE ? OR c.name LIKE ? OR o.shipping_phone LIKE ? OR o.external_ref LIKE ?
                         OR EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.awb_number LIKE ?))';
            array_push($params, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%");
        }

        if (in_array($_GET['status'] ?? '', OrderService::STATUSES, true)) {
            $where[]  = 'o.status = ?';
            $params[] = $_GET['status'];
        }

        // "Waiting to ship": everything the dashboard counts as pending dispatch
        if (($_GET['status'] ?? '') === 'dispatch') {
            $where[] = "o.status IN ('pending','confirmed','packed')";
        }

        if (in_array($_GET['payment'] ?? '', ['cod', 'prepaid'], true)) {
            $where[]  = '(SELECT method FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) = ?';
            $params[] = $_GET['payment'];
        }

        if (in_array($_GET['source'] ?? '', ['manual', 'shopify', 'woocommerce'], true)) {
            $where[]  = 'o.source = ?';
            $params[] = $_GET['source'];
        }

        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if ($date = dateParam((string) ($_GET[$key] ?? ''))) {
                $where[]  = "DATE(o.created_at) $operator ?";
                $params[] = $date;
            }
        }

        return [implode(' AND ', $where), $params];
    }

    /**
     * Orders that can still get a courier shipment and match the filter in $_GET: used by "select all pages" on Orders.
     *
     * @return int[]
     */
    public function shippableIds(int $limit): array
    {
        [$where, $params] = $this->filters();
        $statement = getConnection()->prepare(
            "SELECT o.id FROM orders o JOIN customers c ON c.id = o.customer_id
             WHERE $where AND o.status IN ('pending', 'confirmed', 'packed')
               AND NOT EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.cancelled_at IS NULL AND s.delivered_at IS NULL AND s.rto_status = 'none')
             ORDER BY o.id DESC LIMIT " . (int) $limit
        );
        $statement->execute($params);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function index(): void
    {
        $db = getConnection();
        [$where, $params] = $this->filters();

        $count = $db->prepare("SELECT COUNT(*) FROM orders o JOIN customers c ON c.id = o.customer_id WHERE $where");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $per   = perPage();
        [$page, $offset, $pages] = paginate($total, $per);

        $statement = $db->prepare(
            "SELECT o.*, c.name AS customer_name,
                (SELECT method FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_method,
                (SELECT awb_number FROM shipments WHERE order_id = o.id AND cancelled_at IS NULL ORDER BY id DESC LIMIT 1) AS awb_number,
                (SELECT " . ShipmentService::stageCase('sh') . " FROM shipments sh WHERE sh.order_id = o.id AND sh.cancelled_at IS NULL ORDER BY sh.id DESC LIMIT 1) AS courier_stage,
                (SELECT COUNT(*) FROM shipments WHERE order_id = o.id AND cancelled_at IS NULL AND delivered_at IS NULL AND rto_status = 'none') AS active_shipments
             FROM orders o
             JOIN customers c ON c.id = o.customer_id
             WHERE $where
             ORDER BY o.id DESC LIMIT $per OFFSET $offset"
        );
        $statement->execute($params);
        $orders = $statement->fetchAll();

        $items = [];
        $statement = $db->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');

        foreach ($orders as $order) {
            $statement->execute([$order['id']]);
            $items[$order['id']] = $statement->fetchAll();
        }

        $company       = require __DIR__ . '/../../config/company.php';
        $statuses      = OrderService::STATUSES;
        $delhiveryReady = (bool) Integrations::active('delhivery');

        $this->render('orders', compact('orders', 'items', 'company', 'statuses', 'page', 'pages', 'delhiveryReady', 'total', 'per'));
    }

    /** One order with its items, payment, shipment tracking and history. */
    public function show(): void
    {
        $db   = getConnection();
        $id   = (int) ($_GET['id'] ?? 0);

        $statement = $db->prepare(
            'SELECT o.*, c.name AS customer_name, c.email AS customer_email,
                    (SELECT method FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_method
             FROM orders o JOIN customers c ON c.id = o.customer_id WHERE o.id = ?'
        );
        $statement->execute([$id]);
        $order = $statement->fetch();

        if (!$order) {
            flash('danger', 'Order not found.');
            redirect('/orders');
        }

        $fetch = function (string $sql) use ($db, $id): array {
            $statement = $db->prepare($sql);
            $statement->execute([$id]);

            return $statement->fetchAll();
        };

        $items     = $fetch('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');
        $payments  = $fetch('SELECT * FROM payments WHERE order_id = ? ORDER BY id');
        $shipments = $fetch('SELECT * FROM shipments WHERE order_id = ? ORDER BY id DESC');
        $history   = $fetch('SELECT h.*, a.name AS admin_name FROM order_status_history h LEFT JOIN admins a ON a.id = h.changed_by WHERE h.order_id = ? ORDER BY h.id DESC');
        $refunds   = $fetch('SELECT * FROM refunds WHERE order_id = ? ORDER BY id DESC');
        $returns   = $fetch('SELECT * FROM returns WHERE order_id = ? ORDER BY id DESC');

        $scans = [];
        if ($shipments) {
            $scanStatement = $db->prepare('SELECT * FROM shipment_scans WHERE shipment_id = ? ORDER BY scanned_at DESC LIMIT 60');
            $scanStatement->execute([$shipments[0]['id']]);
            $scans = $scanStatement->fetchAll();
        }

        $delhivery = Integrations::active('delhivery');
        $trackUrl  = $delhivery['config']['tracking_url'] ?? 'https://www.delhivery.com/track/package/{awb}';
        $statuses  = OrderService::STATUSES;
        $refunded  = array_sum(array_column($refunds, 'amount'));

        $this->render('order_view', compact('order', 'items', 'payments', 'shipments', 'history', 'refunds', 'returns', 'scans', 'delhivery', 'trackUrl', 'statuses', 'refunded'));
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

        // One-time token: a double-click, refresh or Back-and-resubmit cannot create the same order twice
        $orderToken = bin2hex(random_bytes(16));
        $_SESSION['order_tokens'][$orderToken] = time();
        $_SESSION['order_tokens'] = array_slice($_SESSION['order_tokens'], -20, null, true);

        $this->render('order_new', compact('customers', 'variants', 'error', 'company', 'orderToken'));
    }

    public function store(): void
    {
        checkCsrf();
        $db = getConnection();

        $token = (string) ($_POST['order_token'] ?? '');

        if ($token === '' || !isset($_SESSION['order_tokens'][$token])) {
            flash('info', 'That order form was already used or has expired, so nothing new was saved. Check the list below.');
            header('Location: /orders');
            exit;
        }

        unset($_SESSION['order_tokens'][$token]);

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

            $newOrderId = OrderService::create(
                $db,
                $customer,
                $lines,
                ($_POST['method'] ?? '') === 'prepaid' ? 'prepaid' : 'cod',
                max(0, (float) ($_POST['shipping_charge'] ?? 0)),
                max(0, (float) ($_POST['discount'] ?? 0))
            );

            $db->commit();
            logActivity('order_created', 'order', $newOrderId, count($lines) . ' line(s)');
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
        $db      = getConnection();
        $orderId = (int) ($_POST['order_id'] ?? 0);
        $status  = $_POST['status'] ?? '';

        try {
            $db->beginTransaction();
            $hadShipment = OrderService::hasActiveShipment($db, $orderId);
            OrderService::changeStatus($db, $orderId, $status, ['note' => 'Changed by hand']);
            $db->commit();

            logActivity('order_status', 'order', $orderId, $status);

            if ($status === 'returned' && $hadShipment) {
                flash('info', 'Marked as returned. Stock goes back when you confirm the parcel arrived on the RTO page.');
            }
        } catch (InvalidArgumentException $exception) {
            $db->rollBack();
            flash('danger', $exception->getMessage());
        }

        redirect(backTo('/orders'));
    }

    /** Downloads orders as CSV. Uses the same filters as the list (search, status, payment, source, dates). */
    public function export(): void
    {
        logActivity('export', 'orders');
        $db = getConnection();
        [$where, $params] = $this->filters();

        $statement = $db->prepare(
            "SELECT o.*, c.email AS customer_email,
                (SELECT method FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_method,
                (SELECT status FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_status,
                (SELECT awb_number FROM shipments WHERE order_id = o.id AND cancelled_at IS NULL ORDER BY id DESC LIMIT 1) AS awb_number,
                (SELECT status FROM shipments WHERE order_id = o.id ORDER BY id DESC LIMIT 1) AS shipment_status,
                (SELECT COALESCE(SUM(amount), 0) FROM refunds WHERE order_id = o.id) AS refunded
             FROM orders o
             JOIN customers c ON c.id = o.customer_id
             WHERE $where
             ORDER BY o.id"
        );
        $statement->execute($params);
        $orders = $statement->fetchAll();

        $statement = $db->prepare(
            "SELECT i.* FROM order_items i JOIN orders o ON o.id = i.order_id JOIN customers c ON c.id = o.customer_id WHERE $where ORDER BY i.id"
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
                $order['awb_number'],
                $order['shipment_status'],
                $order['refunded'],
                $order['shipping_address'],
                $order['shipping_city'],
                $order['shipping_state'],
                $order['shipping_pincode'],
            ];
        }

        csvDownload('orders-' . date('Y-m-d') . '.csv', [
            'Order number', 'Order date', 'Dispatch date', 'Delivered date', 'RTO date', 'Status', 'Source',
            'Customer', 'Phone', 'Products', 'Total quantity', 'Products total', 'Shipping', 'Discount', 'GST',
            'Final amount', 'Payment method', 'Payment status', 'AWB', 'Shipment status', 'Refunded', 'Address', 'City', 'State', 'Pincode',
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
