<?php

class RtoController
{
    public function index(): void
    {
        $db = getConnection();

        $returning = $db->query(
            "SELECT s.*, o.order_number, o.shipping_name, o.total,
                    (SELECT SUM(quantity) FROM order_items WHERE order_id = o.id) AS quantity
             FROM shipments s JOIN orders o ON o.id = s.order_id
             WHERE s.rto_status IN ('initiated','in_transit') ORDER BY s.id DESC"
        )->fetchAll();

        $received = $db->query(
            "SELECT s.*, o.order_number, o.shipping_name, o.total
             FROM shipments s JOIN orders o ON o.id = s.order_id
             WHERE s.rto_status = 'received' ORDER BY s.rto_received_at DESC LIMIT 30"
        )->fetchAll();

        view('rto', compact('returning', 'received'));
    }

    /** Confirms returned parcels are back: tick rows, or paste AWB numbers. Stock is restored once per parcel. */
    public function received(): void
    {
        checkCsrf();
        $db  = getConnection();
        $ids = array_map('intval', (array) ($_POST['ids'] ?? []));

        $awbs = preg_split('/[\s,;]+/', trim((string) ($_POST['awbs'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);

        if ($awbs) {
            $find = $db->prepare('SELECT id FROM shipments WHERE awb_number = ?');
            foreach (array_slice($awbs, 0, 200) as $awb) {
                $find->execute([$awb]);
                $id = $find->fetchColumn();
                if ($id) {
                    $ids[] = (int) $id;
                } else {
                    flash('warning', 'AWB ' . $awb . ' was not found.');
                }
            }
        }

        $done = 0;
        foreach (array_unique($ids) as $id) {
            $db->beginTransaction();
            $done += OrderService::markRtoReceived($db, $id) ? 1 : 0;
            $db->commit();
        }

        if ($done) {
            logActivity('rto_received', 'shipment', null, $done . ' parcel(s)');
        }

        flash($done ? 'success' : 'warning', $done . ' parcel(s) marked received and put back in stock.');
        redirect('/rto');
    }
}
