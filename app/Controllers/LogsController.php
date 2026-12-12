<?php

class LogsController
{
    public function index(): void
    {
        $tab = $_GET['tab'] ?? 'activity';
        $db  = getConnection();

        $rows = match ($tab) {
            'api'    => $db->query('SELECT l.*, i.label FROM api_logs l LEFT JOIN integrations i ON i.id = l.integration_id ORDER BY l.id DESC LIMIT 100')->fetchAll(),
            'sync'   => $db->query('SELECT r.*, i.label FROM sync_runs r LEFT JOIN integrations i ON i.id = r.integration_id ORDER BY r.id DESC LIMIT 100')->fetchAll(),
            'errors' => [],
            default  => $db->query('SELECT l.*, a.name AS admin_name FROM activity_logs l LEFT JOIN admins a ON a.id = l.admin_id ORDER BY l.id DESC LIMIT 200')->fetchAll(),
        };

        $errorLog = '';
        if ($tab === 'errors') {
            $file = ROOT_PATH . '/storage/logs/app.log';
            $errorLog = is_file($file) ? implode('', array_slice(file($file), -100)) : 'No errors logged.';
        }

        view('logs', compact('tab', 'rows', 'errorLog'));
    }
}
