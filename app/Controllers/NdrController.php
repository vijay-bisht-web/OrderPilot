<?php

class NdrController
{
    public function index(): void
    {
        $tab  = $_GET['tab'] ?? 'open';
        $db   = getConnection();
        $list = match ($tab) {
            'done'  => "n.status IN ('resolved','rto')",
            'asked' => "n.status = 'action_requested'",
            default => "n.status = 'open'",
        };

        $cases = $db->query(
            "SELECT n.*, s.awb_number, o.order_number, o.shipping_name, o.shipping_phone, o.shipping_address, o.total,
                    (SELECT method FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_method
             FROM ndr_cases n JOIN shipments s ON s.id = n.shipment_id JOIN orders o ON o.id = n.order_id
             WHERE $list ORDER BY n.updated_at DESC LIMIT 100"
        )->fetchAll();

        view('ndr', compact('cases', 'tab'));
    }

    public function action(): void
    {
        checkCsrf();
        [$ok, $message] = ShipmentService::ndrAction(getConnection(), (int) ($_POST['case_id'] ?? 0), (string) ($_POST['act'] ?? ''), $_POST);
        flash($ok ? 'success' : 'danger', $message);
        redirect('/ndr');
    }

    /** You solved it outside the app (for example by phone), so close the case. */
    public function resolve(): void
    {
        checkCsrf();
        getConnection()->prepare("UPDATE ndr_cases SET status = 'resolved' WHERE id = ? AND status IN ('open','action_requested')")
            ->execute([(int) ($_POST['case_id'] ?? 0)]);
        flash('success', 'Case closed.');
        redirect('/ndr');
    }
}
