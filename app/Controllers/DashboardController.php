<?php

class DashboardController
{
    public function index(): void
    {
        $db = getConnection();

        $stats = $db->query(
            "SELECT
                COUNT(*) AS total_orders,
                COALESCE(SUM(CASE WHEN status NOT IN ('cancelled','returned') THEN total END), 0) AS gross_revenue,
                COALESCE(SUM(status IN ('pending','confirmed','packed')), 0) AS pending_dispatch,
                COALESCE(SUM(status = 'delivered'), 0) AS delivered,
                COALESCE(SUM(status = 'cancelled'), 0) AS cancelled,
                COALESCE(SUM(status = 'returned'), 0) AS returned
             FROM orders"
        )->fetch();

        // Money given back on orders that still count as sales
        $refunds = (float) $db->query(
            "SELECT COALESCE(SUM(f.amount), 0) FROM refunds f JOIN orders o ON o.id = f.order_id WHERE o.status NOT IN ('cancelled','returned')"
        )->fetchColumn();
        $stats['revenue'] = $stats['gross_revenue'] - $refunds;

        $stats['codDue']      = (float) $db->query("SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.method = 'cod' AND p.status = 'paid' AND p.remitted_at IS NULL AND o.status = 'delivered'")->fetchColumn();
        $stats['ndrOpen']     = (int) $db->query("SELECT COUNT(*) FROM ndr_cases WHERE status = 'open'")->fetchColumn();
        $stats['rtoMoving']   = (int) $db->query("SELECT COUNT(*) FROM shipments WHERE rto_status IN ('initiated','in_transit')")->fetchColumn();
        $stats['inTransit']   = (int) $db->query("SELECT COUNT(*) FROM shipments WHERE cancelled_at IS NULL AND shipped_at IS NOT NULL AND delivered_at IS NULL AND rto_status = 'none'")->fetchColumn();
        $stats['refundsDue']  = array_sum(array_column(PaymentController::refundsDue($db), 'due'));
        $stats['stock']       = InventoryService::summary($db);

        // Last 30 days, one point per day (days without orders show 0)
        $perDay = [];
        foreach ($db->query(
            "SELECT DATE(created_at) AS day, COUNT(*) AS orders, SUM(CASE WHEN status NOT IN ('cancelled','returned') THEN total ELSE 0 END) AS revenue
             FROM orders WHERE created_at >= (CURDATE() - INTERVAL 29 DAY) GROUP BY DATE(created_at)"
        )->fetchAll() as $row) {
            $perDay[$row['day']] = $row;
        }

        $days = $orders = $revenue = [];
        for ($i = 29; $i >= 0; $i--) {
            $day       = date('Y-m-d', strtotime("-$i days"));
            $days[]    = date('d M', strtotime($day));
            $orders[]  = (int) ($perDay[$day]['orders'] ?? 0);
            $revenue[] = (float) ($perDay[$day]['revenue'] ?? 0);
        }

        $byStatus  = $db->query('SELECT status, COUNT(*) AS n FROM orders GROUP BY status ORDER BY n DESC')->fetchAll();
        $byPayment = $db->query("SELECT p.method, COUNT(*) AS n FROM payments p JOIN orders o ON o.id = p.order_id WHERE o.status NOT IN ('cancelled') GROUP BY p.method")->fetchAll();
        $byState   = $db->query("SELECT shipping_state AS state, COUNT(*) AS n FROM orders WHERE status <> 'cancelled' GROUP BY shipping_state ORDER BY n DESC LIMIT 8")->fetchAll();

        $charts = [
            'days' => $days, 'orders' => $orders, 'revenue' => $revenue,
            'statusLabels' => array_column($byStatus, 'status'), 'statusValues' => array_map('intval', array_column($byStatus, 'n')),
            'paymentLabels' => array_map(fn ($m) => $m === 'cod' ? 'COD' : 'Prepaid', array_column($byPayment, 'method')), 'paymentValues' => array_map('intval', array_column($byPayment, 'n')),
            'stateLabels' => array_column($byState, 'state'), 'stateValues' => array_map('intval', array_column($byState, 'n')),
        ];

        view('dashboard', compact('stats', 'charts'));
    }
}
