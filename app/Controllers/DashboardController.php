<?php

class DashboardController
{
    public function index(): void
    {
        $stats = getConnection()->query(
            "SELECT
                COUNT(*) AS total_orders,
                COALESCE(SUM(CASE WHEN status NOT IN ('cancelled','returned') THEN total END), 0) AS revenue,
                COALESCE(SUM(status IN ('pending','confirmed','packed')), 0) AS pending_dispatch,
                COALESCE(SUM(status = 'delivered'), 0) AS delivered,
                COALESCE(SUM(status = 'cancelled'), 0) AS cancelled
             FROM orders"
        )->fetch();

        ob_start();
        require __DIR__ . '/../Views/dashboard.php';
        $content = ob_get_clean();

        require __DIR__ . '/../Views/layouts/main.php';
    }
}