<?php

class ReportController
{
    /** @return array{0: string, 1: string} from and to dates (default: last 30 days) */
    private function range(): array
    {
        $to   = dateParam((string) ($_GET['to'] ?? '')) ?? date('Y-m-d');
        $from = dateParam((string) ($_GET['from'] ?? '')) ?? date('Y-m-d', strtotime('-29 days'));

        return $from > $to ? [$to, $from] : [$from, $to];
    }

    public function index(): void
    {
        [$from, $to] = $this->range();
        $db  = getConnection();
        $one = function (string $sql, array $params = []) use ($db) {
            $statement = $db->prepare($sql);
            $statement->execute($params);

            return $statement;
        };
        $range = [$from, $to];
        $in    = 'DATE(o.created_at) BETWEEN ? AND ?';

        $summary = $one(
            "SELECT COUNT(*) AS orders,
                    COALESCE(SUM(o.status NOT IN ('cancelled','returned')), 0) AS valid_orders,
                    COALESCE(SUM(CASE WHEN o.status NOT IN ('cancelled','returned') THEN o.total END), 0) AS sales,
                    COALESCE(SUM(CASE WHEN o.status NOT IN ('cancelled','returned') THEN o.gst_amount END), 0) AS gst,
                    COALESCE(SUM(o.status = 'delivered'), 0) AS delivered,
                    COALESCE(SUM(o.status = 'cancelled'), 0) AS cancelled,
                    COALESCE(SUM(o.status = 'returned'), 0) AS returned
             FROM orders o WHERE $in", $range
        )->fetch();

        $dispatched = (int) $one("SELECT COUNT(*) FROM orders o WHERE $in AND o.dispatched_at IS NOT NULL", $range)->fetchColumn();
        $rto        = (int) $one("SELECT COUNT(*) FROM orders o WHERE $in AND o.rto_at IS NOT NULL", $range)->fetchColumn();
        $avgDays    = $one("SELECT AVG(DATEDIFF(o.delivered_at, o.dispatched_at)) FROM orders o WHERE $in AND o.delivered_at IS NOT NULL AND o.dispatched_at IS NOT NULL", $range)->fetchColumn();
        $refunds    = (float) $one("SELECT COALESCE(SUM(f.amount), 0) FROM refunds f JOIN orders o ON o.id = f.order_id WHERE $in", $range)->fetchColumn();

        $byPayment = $one(
            "SELECT p.method, COUNT(*) AS orders, SUM(o.total) AS sales,
                    SUM(o.rto_at IS NOT NULL) AS rto
             FROM orders o JOIN payments p ON p.order_id = o.id AND p.id = (SELECT MIN(id) FROM payments WHERE order_id = o.id)
             WHERE $in AND o.status <> 'cancelled' GROUP BY p.method", $range
        )->fetchAll();

        $byState = $one(
            "SELECT o.shipping_state AS state, COUNT(*) AS orders, SUM(CASE WHEN o.status NOT IN ('cancelled','returned') THEN o.total ELSE 0 END) AS sales,
                    SUM(o.rto_at IS NOT NULL) AS rto, SUM(o.status = 'delivered') AS delivered
             FROM orders o WHERE $in AND o.status <> 'cancelled' GROUP BY o.shipping_state ORDER BY orders DESC LIMIT 15", $range
        )->fetchAll();

        $bySource = $one("SELECT o.source, COUNT(*) AS orders, SUM(o.total) AS sales FROM orders o WHERE $in AND o.status <> 'cancelled' GROUP BY o.source", $range)->fetchAll();

        $topProducts = $one(
            "SELECT i.product_name, i.sku, SUM(i.quantity) AS qty, SUM(i.quantity * i.unit_price) AS sales
             FROM order_items i JOIN orders o ON o.id = i.order_id
             WHERE $in AND o.status NOT IN ('cancelled','returned') GROUP BY i.product_name, i.sku ORDER BY qty DESC LIMIT 15", $range
        )->fetchAll();

        $codOutstanding = (float) $db->query("SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.method = 'cod' AND p.status = 'paid' AND p.remitted_at IS NULL AND o.status = 'delivered'")->fetchColumn();

        view('reports', compact('from', 'to', 'summary', 'dispatched', 'rto', 'avgDays', 'refunds', 'byPayment', 'byState', 'bySource', 'topProducts', 'codOutstanding'));
    }

    /** One row per day: orders, sales, GST, delivered, cancelled, returned. */
    public function export(): void
    {
        logActivity('export', 'report');
        [$from, $to] = $this->range();

        $statement = getConnection()->prepare(
            "SELECT DATE(created_at) AS day, COUNT(*) AS orders,
                    SUM(CASE WHEN status NOT IN ('cancelled','returned') THEN total ELSE 0 END) AS sales,
                    SUM(CASE WHEN status NOT IN ('cancelled','returned') THEN gst_amount ELSE 0 END) AS gst,
                    SUM(status = 'delivered') AS delivered, SUM(status = 'cancelled') AS cancelled, SUM(status = 'returned') AS returned
             FROM orders WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY DATE(created_at) ORDER BY day"
        );
        $statement->execute([$from, $to]);

        csvDownload("daily-report-$from-to-$to.csv", ['Date', 'Orders', 'Sales', 'GST', 'Delivered', 'Cancelled', 'Returned'], array_map('array_values', $statement->fetchAll()));
    }
}
