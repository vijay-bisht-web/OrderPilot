<?php

class DataCheckController
{
    public function index(): void
    {
        view('data_check', ['checks' => DataHealth::scan(getConnection())]);
    }

    /** Repairs the safe checks (all of them, or the one whose button was pressed). */
    public function fix(): void
    {
        checkCsrf();
        $key  = (string) ($_POST['check'] ?? '');
        $only = isset(DataHealth::CHECKS[$key]) ? [$key] : null;

        $done = DataHealth::repair(getConnection(), $only);
        logActivity('data_check', 'system', null, json_encode($done));

        $total = array_sum($done);
        flash($total > 0 ? 'success' : 'info', $total > 0 ? "Fixed $total records. The figures are correct again." : 'Nothing needed fixing.');
        redirect('/data-check');
    }
}
