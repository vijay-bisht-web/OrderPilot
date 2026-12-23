<?php

class DashboardController
{
    /** The page. The first set of figures is embedded in it, so it appears complete without waiting for a second request. */
    public function index(): void
    {
        $db   = getConnection();
        $data = DashboardService::build($db, $_GET);

        view('dashboard', [
            'data'  => $data,
            'first' => explode(' ', trim((string) ($_SESSION['admin_name'] ?? '')))[0] ?: 'there',
        ]);
    }

    /** The same figures as JSON, asked for again when the date range, grouping or brand changes. */
    public function data(): void
    {
        jsonResponse(DashboardService::build(getConnection(), $_GET));
    }
}
