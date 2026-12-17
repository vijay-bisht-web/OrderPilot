<?php

/** The Security page: what the Shield stopped, who is blocked, and a way to unblock (or block) an address. */
class SecurityController
{
    public function index(): void
    {
        $db    = getConnection();
        $ready = true;

        try {
            $jailed = $db->query('SELECT ip, reason, blocked_until, times_blocked, requests_since, first_blocked_at FROM shield_jail WHERE blocked_until > NOW() ORDER BY blocked_until DESC LIMIT 200')->fetchAll();
            $events = $db->query('SELECT ip, kind, detail, user_agent, blocked, created_at FROM shield_events ORDER BY id DESC LIMIT 100')->fetchAll();
            $stats  = $db->query(
                "SELECT (SELECT COUNT(*) FROM shield_jail WHERE blocked_until > NOW()) AS blocked_now,
                        (SELECT COUNT(*) FROM shield_events WHERE created_at >= CURDATE()) AS today,
                        (SELECT COUNT(*) FROM shield_events WHERE created_at >= (NOW() - INTERVAL 7 DAY)) AS week,
                        (SELECT COALESCE(SUM(requests_since), 0) FROM shield_jail WHERE blocked_until > NOW()) AS fooled"
            )->fetch();
        } catch (Throwable $exception) {
            $ready  = false;   // the database update (005) has not been run yet
            $jailed = $events = [];
            $stats  = ['blocked_now' => 0, 'today' => 0, 'week' => 0, 'fooled' => 0];
        }

        $myIp      = clientIp();
        $lockedTo  = array_filter(array_map('trim', explode(',', (string) env('ADMIN_ALLOW_IPS', ''))));
        $isLocal   = in_array($myIp, ['127.0.0.1', '::1'], true);

        $this->render('security', compact('jailed', 'events', 'stats', 'ready', 'myIp', 'lockedTo', 'isLocal'));
    }

    public function unblock(): void
    {
        $ip = (string) ($_POST['ip'] ?? '');

        if ($ip === 'all') {
            getConnection()->exec('DELETE FROM shield_jail');
            logActivity('shield_unblock_all');
            flash('success', 'Every address is unblocked.');
        } elseif (filter_var($ip, FILTER_VALIDATE_IP)) {
            Shield::unblock($ip);
            logActivity('shield_unblock', 'shield', null, $ip);
            flash('success', $ip . ' is unblocked.');
        }

        redirect('/security');
    }

    public function block(): void
    {
        $ip    = trim((string) ($_POST['ip'] ?? ''));
        $hours = max(1, min(720, (int) ($_POST['hours'] ?? 24)));

        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            flash('danger', 'That is not a valid IP address.');
        } elseif ($ip === clientIp() || Shield::exempt($ip)) {
            flash('danger', 'You cannot block your own address, this PC, or an address you allowed in .env.');
        } else {
            Shield::jail($ip, 'manual', 'Blocked by you', $hours * 60);
            logActivity('shield_block', 'shield', null, $ip);
            flash('success', $ip . ' is blocked for ' . $hours . ' hour(s). It now sees only fake errors.');
        }

        redirect('/security');
    }

    private function render(string $view, array $data): void
    {
        extract($data);
        ob_start();
        require __DIR__ . '/../Views/' . $view . '.php';
        $content = ob_get_clean();
        require __DIR__ . '/../Views/layouts/main.php';
    }
}
