<?php

class PaymentController
{
    /** The remittance-number column is added the first time it is needed, so nobody has to import a migration. */
    private static function ensureColumn(PDO $db): void
    {
        static $done = false;

        if ($done) {
            return;
        }
        $done = true;

        try {
            if (!$db->query("SHOW COLUMNS FROM cod_remittances LIKE 'remittance_number'")->fetch()) {
                $db->exec('ALTER TABLE cod_remittances ADD COLUMN remittance_number VARCHAR(60) NULL AFTER utr, ADD INDEX idx_remittance_number (remittance_number)');
            }
        } catch (Throwable $exception) {
            // no permission to alter: the pages below still work, just without remittance numbers
        }
    }

    public function index(): void
    {
        $db = getConnection();
        self::ensureColumn($db);

        $codDue = $db->query(
            "SELECT o.id AS order_id, o.order_number, o.delivered_at, o.shipping_name, p.amount,
                    DATEDIFF(NOW(), o.delivered_at) AS days_waiting,
                    (SELECT awb_number FROM shipments WHERE order_id = o.id AND cancelled_at IS NULL ORDER BY id DESC LIMIT 1) AS awb_number
             FROM payments p JOIN orders o ON o.id = p.order_id
             WHERE p.method = 'cod' AND p.status = 'paid' AND p.remitted_at IS NULL AND o.status = 'delivered'
             ORDER BY o.delivered_at"
        )->fetchAll();

        $mismatches = $db->query(
            "SELECT r.*, o.order_number FROM cod_remittances r LEFT JOIN orders o ON o.id = r.order_id
             WHERE r.match_status IN ('amount_mismatch','unknown_awb') ORDER BY r.id DESC LIMIT 100"
        )->fetchAll();

        $recent = $db->query(
            "SELECT r.*, o.order_number FROM cod_remittances r LEFT JOIN orders o ON o.id = r.order_id
             WHERE r.match_status IN ('matched','accepted') ORDER BY r.id DESC LIMIT 30"
        )->fetchAll();

        $prepaidPending = $db->query(
            "SELECT o.id AS order_id, o.order_number, o.created_at, p.id AS payment_id, p.amount
             FROM payments p JOIN orders o ON o.id = p.order_id
             WHERE p.method = 'prepaid' AND p.status = 'pending' AND o.status NOT IN ('cancelled','returned')
             ORDER BY o.id DESC LIMIT 100"
        )->fetchAll();

        $refundsDue = self::refundsDue($db);

        view('payments', compact('codDue', 'mismatches', 'recent', 'prepaidPending', 'refundsDue'));
    }

    /** Cancelled or returned orders the customer already paid for, minus refunds already given. */
    public static function refundsDue(PDO $db): array
    {
        return $db->query(
            "SELECT o.id AS order_id, o.order_number, o.status, o.shipping_name, p.method, p.amount,
                    p.amount - COALESCE((SELECT SUM(amount) FROM refunds WHERE order_id = o.id), 0) AS due
             FROM payments p JOIN orders o ON o.id = p.order_id
             WHERE o.status IN ('cancelled','returned') AND p.status = 'paid'
               AND p.amount - COALESCE((SELECT SUM(amount) FROM refunds WHERE order_id = o.id), 0) > 0.005
             ORDER BY o.id DESC"
        )->fetchAll();
    }

    public function markPaid(): void
    {
        checkCsrf();
        $db = getConnection();

        $statement = $db->prepare(
            "UPDATE payments SET status = 'paid', paid_at = NOW(), transaction_id = ?
             WHERE id = ? AND method = 'prepaid' AND status = 'pending'"
        );
        $statement->execute([mb_substr(trim($_POST['transaction_id'] ?? ''), 0, 150) ?: null, (int) ($_POST['payment_id'] ?? 0)]);

        if ($statement->rowCount()) {
            logActivity('payment_paid', 'payment', (int) $_POST['payment_id']);
            flash('success', 'Payment marked as paid.');
        }

        redirect(backTo('/payments'));
    }

    public function remittanceTemplate(): void
    {
        csvDownload('cod-remittance-template.csv', ['awb', 'amount', 'utr', 'date'], [['1234567890123', '799.00', 'UTR123456', date('Y-m-d')]]);
    }

    /**
     * Matches a COD remittance sheet to orders by AWB.
     * Columns: awb, amount (required), utr, date (optional). Rows already imported are skipped.
     */
    public function uploadRemittance(): void
    {
        checkCsrf();

        // One or many files (select several remittance reports at once)
        $files = [];
        foreach ((array) ($_FILES['file']['name'] ?? []) as $i => $name) {
            $files[] = [
                'name' => $name, 'tmp_name' => $_FILES['file']['tmp_name'][$i], 'size' => $_FILES['file']['size'][$i],
                'error' => $_FILES['file']['error'][$i], 'type' => $_FILES['file']['type'][$i] ?? '',
            ];
        }

        $aliases = [
            'awb'    => ['waybill', 'waybill number', 'waybill no', 'awb number', 'awb no', 'awb no.', 'tracking number', 'tracking id'],
            'amount' => ['cod amount', 'collected amount', 'amount collected', 'remittance amount', 'cod collected', 'total remittance', 'cod'],
            'utr'    => ['transaction id', 'transaction_id', 'utr number', 'utr no'],
            'remittance_number' => ['remittance number', 'remittance no', 'remittance id', 'remittance_no'],
            'date'   => ['remittance date', 'credited on', 'credit date', 'remitted on'],
        ];

        $rows = [];
        foreach ($files as $file) {
            [$part, $error] = csvRead($file, ['awb', 'amount'], 2000, $aliases);

            if ($error !== '') {
                flash('danger', $file['name'] . ': ' . $error);
                redirect('/payments');
            }

            // Delhivery names a download after its remittance number (R634092026122900001...); a typed number covers one file
            $fileNumber = preg_match('/R\d{10,}/i', (string) $file['name'], $m) ? strtoupper($m[0]) : '';
            if ($fileNumber === '' && count($files) === 1) {
                $fileNumber = strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['remittance_number'] ?? '')), 0, 60));
            }

            foreach ($part as $row) {
                $row['remittance_number'] = strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', $row['remittance_number'] ?? ''), 0, 60)) ?: $fileNumber;

                // A remittance Delhivery has not paid yet must not close the order
                $state = strtolower($row['state'] ?? $row['status'] ?? '');
                if ($state !== '' && !in_array($state, ['completed', 'complete', 'paid', 'credited', 'success'], true)) {
                    continue;
                }
                $rows[] = $row;
            }
        }

        if (!$rows) {
            flash('danger', 'Choose one or more CSV files with an AWB and an amount column.');
            redirect('/payments');
        }

        $db = getConnection();
        self::ensureColumn($db);
        $counts = ['matched' => 0, 'amount_mismatch' => 0, 'unknown_awb' => 0, 'skipped' => 0, 'invalid' => 0];

        $db->beginTransaction();

        $exists   = $db->prepare('SELECT 1 FROM cod_remittances WHERE awb_number = ?');
        $shipment = $db->prepare('SELECT s.order_id FROM shipments s WHERE s.awb_number = ?');
        $payment  = $db->prepare("SELECT id, amount, method, status FROM payments WHERE order_id = ? ORDER BY id LIMIT 1");
        $insert   = $db->prepare(
            'INSERT INTO cod_remittances (awb_number, order_id, amount, expected_amount, utr, remitted_on, match_status, remittance_number) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $label    = $db->prepare('UPDATE cod_remittances SET remittance_number = ? WHERE awb_number = ? AND remittance_number IS NULL');

        foreach ($rows as $row) {
            $awb    = $row['awb'];
            $amount = str_replace(',', '', $row['amount']);

            if ($awb === '' || !is_numeric($amount) || (float) $amount < 0) {
                $counts['invalid']++;
                continue;
            }

            $exists->execute([$awb]);
            if ($exists->fetchColumn()) {
                if (($row['remittance_number'] ?? '') !== '') {
                    try { $label->execute([$row['remittance_number'], $awb]); } catch (Throwable $e) { /* column missing */ }
                }
                $counts['skipped']++;
                continue;
            }

            $date = dateParam($row['date'] ?? '') ?? date('Y-m-d');
            $utr  = mb_substr($row['utr'] ?? '', 0, 100) ?: null;

            $shipment->execute([$awb]);
            $orderId = $shipment->fetchColumn();

            if (!$orderId) {
                $insert->execute([$awb, null, $amount, null, $utr, $date, 'unknown_awb', $row['remittance_number'] ?: null]);
                $counts['unknown_awb']++;
                continue;
            }

            $payment->execute([$orderId]);
            $pay      = $payment->fetch();
            $expected = ($pay && $pay['method'] === 'cod') ? (float) $pay['amount'] : 0.0;

            if ($pay && $pay['method'] === 'cod' && abs((float) $amount - $expected) <= 0.5) {
                $insert->execute([$awb, $orderId, $amount, $expected, $utr, $date, 'matched', $row['remittance_number'] ?: null]);
                self::markRemitted($db, (int) $pay['id'], $date);
                $counts['matched']++;
            } else {
                $insert->execute([$awb, $orderId, $amount, $expected, $utr, $date, 'amount_mismatch', $row['remittance_number'] ?: null]);
                $counts['amount_mismatch']++;
            }
        }

        $db->commit();
        logActivity('cod_remittance_import', null, null, json_encode($counts));

        flash('success', sprintf(
            'Remittance imported: %d matched, %d amount mismatch, %d unknown AWB, %d already imported, %d invalid row(s).',
            $counts['matched'], $counts['amount_mismatch'], $counts['unknown_awb'], $counts['skipped'], $counts['invalid']
        ));
        redirect('/payments');
    }

    /** Reads fresh shipment and delivery news from Delhivery, so "delivered, money not received yet" is up to date. */
    public function sync(): void
    {
        checkCsrf();
        set_time_limit(300);
        session_write_close();
        logActivity('payments_sync');

        try {
            $result = DelhiveryOneSync::run(getConnection(), 14);
            DataHealth::repair(getConnection());
            session_start();
            flash($result['unmatched'] ? 'warning' : 'success', 'Delhivery One: ' . $result['message']);
        } catch (Throwable $exception) {
            @session_start();
            flash('danger', 'Delhivery One: ' . $exception->getMessage());
        }

        redirect(backTo('/payments'));
    }

    /** One row per Delhivery remittance number: date, transaction id, how many orders and how much. */
    public function remittances(): void
    {
        $db = getConnection();
        self::ensureColumn($db);

        $groups = $db->query(
            "SELECT COALESCE(remittance_number, '') AS number, MAX(remitted_on) AS on_date, MAX(utr) AS utr,
                    COUNT(*) AS orders, SUM(amount) AS total, SUM(match_status IN ('amount_mismatch','unknown_awb')) AS problems
             FROM cod_remittances GROUP BY COALESCE(remittance_number, '') ORDER BY MAX(remitted_on) DESC, MAX(id) DESC LIMIT 300"
        )->fetchAll();

        view('remittances', compact('groups'));
    }

    /** The orders and AWBs that were paid inside one remittance number. */
    public function remittanceView(): void
    {
        $db     = getConnection();
        $number = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($_GET['no'] ?? '')));

        $statement = $db->prepare(
            "SELECT r.*, o.order_number, o.shipping_name FROM cod_remittances r LEFT JOIN orders o ON o.id = r.order_id
             WHERE COALESCE(r.remittance_number, '') = ? ORDER BY r.id"
        );
        $statement->execute([$number]);
        $rows = $statement->fetchAll();

        if (!$rows) {
            errorPage(404, 'Remittance not found');
        }

        if (isset($_GET['csv'])) {
            csvDownload('remittance-' . ($number ?: 'unlabelled') . '.csv', ['awb', 'order', 'customer', 'amount', 'utr', 'date', 'result'], array_map(
                fn ($r) => [$r['awb_number'], $r['order_number'] ?? '', $r['shipping_name'] ?? '', $r['amount'], $r['utr'] ?? '', $r['remitted_on'] ?? '', $r['match_status']],
                $rows
            ));
        }

        view('remittance_detail', compact('rows', 'number'));
    }

    /**
     * Old delivered COD orders whose money you already received: marks everything delivered up to a date
     * as remitted. Use it for history; use the CSV upload for anything recent so the amounts get checked.
     */
    public function settleUpTo(): void
    {
        checkCsrf();
        $date = dateParam($_POST['until'] ?? '');

        if (!$date || $date >= date('Y-m-d', strtotime('-3 days'))) {
            flash('danger', 'Pick a delivery date that is at least 3 days old.');
            redirect('/payments');
        }

        $db  = getConnection();
        $ids = $db->prepare(
            "SELECT p.id FROM payments p JOIN orders o ON o.id = p.order_id
             WHERE p.method = 'cod' AND p.status = 'paid' AND p.remitted_at IS NULL AND o.status = 'delivered' AND o.delivered_at < ?"
        );
        $ids->execute([$date . ' 23:59:59']);
        $list = $ids->fetchAll(PDO::FETCH_COLUMN);

        $db->beginTransaction();
        foreach ($list as $id) {
            self::markRemitted($db, (int) $id, $date);
        }
        $db->commit();

        logActivity('cod_settled_up_to', null, null, $date . ': ' . count($list) . ' order(s)');
        flash('success', count($list) . ' COD order(s) delivered up to ' . $date . ' marked as money received.');
        redirect('/payments');
    }

    /** You checked a mismatched amount (for example Delhivery's fee was deducted) and accept it. */
    public function acceptRemittance(): void
    {
        checkCsrf();
        $db = getConnection();

        $statement = $db->prepare("SELECT * FROM cod_remittances WHERE id = ? AND match_status = 'amount_mismatch' AND order_id IS NOT NULL");
        $statement->execute([(int) ($_POST['id'] ?? 0)]);
        $remittance = $statement->fetch();

        if ($remittance) {
            $db->beginTransaction();
            $payment = $db->prepare("SELECT id FROM payments WHERE order_id = ? AND method = 'cod' ORDER BY id LIMIT 1");
            $payment->execute([$remittance['order_id']]);

            if ($paymentId = $payment->fetchColumn()) {
                self::markRemitted($db, (int) $paymentId, $remittance['remitted_on'] ?: date('Y-m-d'));
            }

            $db->prepare("UPDATE cod_remittances SET match_status = 'accepted' WHERE id = ?")->execute([$remittance['id']]);
            $db->commit();
            logActivity('cod_remittance_accepted', 'order', (int) $remittance['order_id'], $remittance['awb_number']);
            flash('success', 'Accepted.');
        }

        redirect('/payments');
    }

    private static function markRemitted(PDO $db, int $paymentId, string $date): void
    {
        $db->prepare(
            "UPDATE payments SET remitted_at = ?, status = IF(status = 'pending', 'paid', status), paid_at = COALESCE(paid_at, ?) WHERE id = ?"
        )->execute([$date . ' 00:00:00', $date . ' 00:00:00', $paymentId]);
    }
}
