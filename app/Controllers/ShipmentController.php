<?php

class ShipmentController
{
    /** Shipments booked per press: each one is a real Delhivery booking, so batches stay small. */
    private const BULK_MAX = 50;

    /** Labels printed in one go, whatever the selection. */
    private const LABEL_MAX = 200;

    /** The page filters (search, stage, dates) as SQL. Used by the list and by "select all pages". */
    private function matching(): array
    {
        $q      = trim($_GET['q'] ?? '');
        $filter = $_GET['filter'] ?? '';

        $where  = [];
        $params = [];

        if ($q !== '') {
            $where[]  = '(s.awb_number LIKE ? OR o.order_number LIKE ? OR o.shipping_name LIKE ? OR o.shipping_phone LIKE ?)';
            array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
        }

        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if ($date = dateParam((string) ($_GET[$key] ?? ''))) {
                $where[]  = "DATE(COALESCE(s.last_scan_at, s.created_at)) $operator ?";
                $params[] = $date;
            }
        }

        if (!isset(ShipmentService::STAGES[$filter])) {
            $filter = '';
        }

        // The stage is worked out in SQL (ShipmentService::stageCase) so the filter, the page count and the page agree
        $base = 'SELECT s.*, ' . ShipmentService::stageCase('s') . ' AS stage FROM shipments s JOIN orders o ON o.id = s.order_id'
              . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $pick = '';

        if ($filter !== '') {
            $pick     = ' WHERE x.stage = ?';
            $params[] = $filter;
        }

        return [$base, $pick, $params, $q, $filter];
    }

    public function index(): void
    {
        $db = getConnection();
        [$base, $pick, $params, $q, $filter] = $this->matching();

        $perOptions = pageSizes();
        $per        = perPage();

        $count = $db->prepare('SELECT COUNT(*) FROM (' . $base . ') x' . $pick);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        [$page, $offset, $pages] = paginate($total, $per);

        $statement = $db->prepare(
            'SELECT x.*, o.order_number, o.shipping_name, o.shipping_city, o.shipping_state, o.total,
                    (SELECT method FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_method
             FROM (' . $base . ') x JOIN orders o ON o.id = x.order_id' . $pick
            . ' ORDER BY x.id DESC LIMIT ' . $per . ' OFFSET ' . $offset
        );
        $statement->execute($params);
        $shipments = $statement->fetchAll();

        // how many parcels are in each stage, for the filter menu
        $stageCounts = $db->query('SELECT stage, COUNT(*) AS n FROM (SELECT ' . ShipmentService::stageCase('s') . ' AS stage FROM shipments s) t GROUP BY stage')
                          ->fetchAll(PDO::FETCH_KEY_PAIR);

        // Every status text Delhivery sent, with the stage we put it in: lets you compare with Delhivery's own screen
        $breakdown = $db->query('SELECT status, stage, COUNT(*) AS n FROM (SELECT s.status, ' . ShipmentService::stageCase('s') . ' AS stage FROM shipments s) t GROUP BY status, stage ORDER BY n DESC LIMIT 60')->fetchAll();

        $delhivery = Integrations::active('delhivery');
        $trackUrl  = $delhivery['config']['tracking_url'] ?? 'https://www.delhivery.com/track/package/{awb}';

        view('shipments', compact('shipments', 'q', 'filter', 'page', 'pages', 'delhivery', 'trackUrl', 'stageCounts', 'breakdown', 'total', 'per', 'perOptions'));
    }

    public function create(): void
    {
        checkCsrf();
        [$ok, $message] = ShipmentService::create(getConnection(), (int) ($_POST['order_id'] ?? 0));
        flash($ok ? 'success' : 'danger', $message);
        redirect(backTo('/orders'));
    }

    public function bulkCreate(): void
    {
        checkCsrf();
        $ids       = array_slice(array_map('intval', (array) ($_POST['order_ids'] ?? [])), 0, self::BULK_MAX);
        $remaining = 0;

        if (($_POST['all'] ?? '') === '1') {
            // "Select all pages": every order the Orders filter matches that can still be shipped, a batch at a time
            $_GET = array_intersect_key($_POST, array_flip(['q', 'status', 'payment', 'source', 'from', 'to']));
            $found = (new OrderController())->shippableIds(self::BULK_MAX + 1);
            $ids   = array_slice($found, 0, self::BULK_MAX);
            $remaining = count($found) > self::BULK_MAX ? 1 : 0;
        }

        if (!$ids) {
            flash('warning', ($_POST['all'] ?? '') === '1' ? 'No order in this selection can be shipped (already shipped, cancelled or delivered).' : 'Select at least one order.');
            redirect(backTo('/orders'));
        }

        $done = 0;
        foreach ($ids as $id) {
            [$ok, $message] = ShipmentService::create(getConnection(), $id);
            $done += $ok ? 1 : 0;
            if (!$ok) {
                flash('danger', $message);
            }
        }

        flash($done ? 'success' : 'warning', $done . ' of ' . count($ids) . ' shipment(s) created.' . ($remaining ? ' More orders in your selection are still waiting: press Create shipments again for the next ' . self::BULK_MAX . '.' : ''));
        redirect(backTo('/orders'));
    }

    public function cancel(): void
    {
        checkCsrf();
        [$ok, $message] = ShipmentService::cancel(getConnection(), (int) ($_POST['id'] ?? 0));
        flash($ok ? 'success' : 'danger', $message);
        redirect(backTo('/shipments'));
    }

    public function track(): void
    {
        checkCsrf();
        $db  = getConnection();
        $ids = isset($_POST['id']) ? [(int) $_POST['id']] : null;

        $summary = ShipmentService::refresh($db, $ids);

        // Shipments that live in the Delhivery One account are looked up there, one AWB at a time
        if ($ids !== null && Integrations::active('delhivery_one')) {
            $one = $db->prepare("SELECT awb_number FROM shipments WHERE id = ? AND awb_number IS NOT NULL AND integration_id IN (SELECT id FROM integrations WHERE provider = 'delhivery_one')");
            $one->execute([$ids[0]]);
            $awb = $one->fetchColumn();

            if ($awb) {
                try {
                    $found = DelhiveryOneSync::refreshAwbs($db, [(string) $awb]);
                    flash($found['notFound'] ? 'warning' : 'success', $found['lines'] ? 'Delhivery One, ' . $found['lines'][0] : 'AWB ' . $awb . ' was not found in your Delhivery One account.');
                } catch (Throwable $exception) {
                    flash('danger', 'Delhivery One: ' . $exception->getMessage());
                }

                redirect(backTo('/shipments') . '#s' . $ids[0]);
            }
        }

        if ($ids === null && Integrations::active('delhivery_one')) {   // "Refresh tracking (all)" also reads the Delhivery One account
            try {
                flash('success', 'Delhivery One: ' . DelhiveryOneSync::run($db, 7)['message']);
            } catch (Throwable $exception) {
                flash('danger', 'Delhivery One: ' . $exception->getMessage());
            }
        }

        foreach ($summary['errors'] as $error) {
            flash('danger', $error);
        }

        flash('success', 'Checked ' . $summary['checked'] . ' shipment(s); ' . $summary['changed'] . ' changed.');
        redirect(backTo('/shipments') . ($ids ? '#s' . $ids[0] : ''));
    }

    public function pickup(): void
    {
        checkCsrf();
        [$ok, $message] = ShipmentService::requestPickup(
            getConnection(),
            (string) ($_POST['date'] ?? ''),
            (string) ($_POST['time'] ?? ''),
            (int) ($_POST['packages'] ?? 0)
        );
        flash($ok ? 'success' : 'danger', $message);
        redirect('/shipments');
    }

    /** Printable shipping labels, one per page. */
    public function label(): void
    {
        if (($_GET['all'] ?? '') === '1') {
            // "Select all pages": every shipment the current filters match, not only the ticked ones
            [$base, $pick, $params] = $this->matching();
            $found = getConnection()->prepare('SELECT x.id FROM (' . $base . ') x' . $pick . ' ORDER BY x.id DESC LIMIT ' . self::LABEL_MAX);
            $found->execute($params);
            $ids = array_map('intval', $found->fetchAll(PDO::FETCH_COLUMN));
        } else {
            $ids = array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? ''))));
            $ids = array_slice($ids, 0, self::LABEL_MAX);
        }

        if (!$ids) {
            redirect('/shipments');
        }

        $db        = getConnection();
        $marks     = implode(',', array_fill(0, count($ids), '?'));
        $statement = $db->prepare(
            "SELECT s.*, o.order_number, o.shipping_name, o.shipping_phone, o.shipping_address, o.shipping_city,
                    o.shipping_state, o.shipping_pincode, o.total,
                    (SELECT method FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_method
             FROM shipments s JOIN orders o ON o.id = s.order_id WHERE s.id IN ($marks) AND s.awb_number IS NOT NULL ORDER BY s.id"
        );
        $statement->execute($ids);
        $labels = $statement->fetchAll();

        $lines = $db->prepare('SELECT product_name, sku, quantity FROM order_items WHERE order_id = ?');
        foreach ($labels as &$label) {
            $lines->execute([$label['order_id']]);
            $label['items'] = $lines->fetchAll();
        }
        unset($label);

        $company   = require ROOT_PATH . '/config/company.php';
        $delhivery = Integrations::active('delhivery');
        $seller    = $delhivery['config']['seller_name'] ?? $company['name'];
        $returnTo  = $delhivery['config']['return_address'] ?? $company['address'];

        require ROOT_PATH . '/app/Views/shipment_labels.php';
        exit;
    }

    /** JSON answer for the pincode check button on the order page. */
    public function pincode(): void
    {
        header('Content-Type: application/json');
        $pin    = (string) ($_GET['pin'] ?? '');
        $client = ShipmentService::client();

        if (!$client) {
            echo json_encode(['ok' => false, 'error' => 'Delhivery is not connected.']);
            return;
        }

        if (!preg_match('/^[1-9][0-9]{5}$/', $pin)) {
            echo json_encode(['ok' => false, 'error' => 'Pincode must be 6 digits.']);
            return;
        }

        echo json_encode($client->checkPincode($pin));
    }
}
