<?php

class SettingsController
{
    public function index(): void
    {
        $integrations = Integrations::all();
        $providers    = Integrations::PROVIDERS;
        $keyReady     = (bool) env('APP_KEY');
        $base         = (($_SERVER['HTTPS'] ?? '') && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');

        $this->render('settings', compact('integrations', 'providers', 'keyReady', 'base'));
    }

    /** How long a password confirmation keeps the keys unlocked */
    private const UNLOCK_SECONDS = 600;

    private function unlocked(): bool
    {
        return (int) ($_SESSION['keys_unlocked_until'] ?? 0) > time();
    }

    /** Keys are the keys to the shop: even a logged-in session must prove the password again before changing or removing them. */
    private function requireUnlock(string $next): void
    {
        if (!$this->unlocked()) {
            redirect('/settings/unlock?next=' . urlencode($next));
        }
    }

    public function unlockForm(): void
    {
        $next = $this->safeNext((string) ($_GET['next'] ?? '/settings'));
        $this->render('settings_unlock', compact('next'));
    }

    public function unlock(): void
    {
        $next  = $this->safeNext((string) ($_POST['next'] ?? '/settings'));
        $adminId = (int) ($_SESSION['admin_id'] ?? 0);

        $statement = getConnection()->prepare('SELECT password_hash FROM admins WHERE id = ?');
        $statement->execute([$adminId]);
        $hash = (string) $statement->fetchColumn();

        if ($hash !== '' && password_verify((string) ($_POST['password'] ?? ''), $hash)) {
            session_regenerate_id(true);
            $_SESSION['keys_unlocked_until'] = time() + self::UNLOCK_SECONDS;
            RateLimit::clear('unlock:' . $adminId);
            logActivity('keys_unlocked', 'admin', $adminId);
            redirect($next);
        }

        logActivity('keys_unlock_failed', 'admin', $adminId);

        // Someone using a logged-in session who does not know the password: five tries, then the session is ended
        if (!RateLimit::hit('unlock:' . $adminId, 4, 600)) {
            logActivity('keys_unlock_locked_out', 'admin', $adminId);
            $_SESSION = [];
            session_destroy();
            header('Location: /login');
            exit;
        }

        flash('danger', 'That password is not right.');
        redirect('/settings/unlock?next=' . urlencode($next));
    }

    /** Only local addresses inside the settings area are accepted as the page to return to. */
    private function safeNext(string $next): string
    {
        return preg_match('#^/settings[A-Za-z0-9/_?=&.%\-]*$#', $next) === 1 ? $next : '/settings';
    }

    public function form(): void
    {
        $this->requireUnlock($_SERVER['REQUEST_URI'] ?? '/settings');
        $id       = (int) ($_GET['id'] ?? 0);
        $provider = $_GET['provider'] ?? '';
        $row      = null;
        $values   = [];

        if ($id) {
            $row = Integrations::row($id);

            if (!$row) {
                redirect('/settings');
            }

            $provider = $row['provider'];
            $values   = Integrations::config($id);
        }

        if (!isset(Integrations::PROVIDERS[$provider])) {
            redirect('/settings');
        }

        // "Connect" buttons in the PIM open this form with the company already chosen
        if (!$id && is_string($_GET['company'] ?? null) && isset(Marketplace::COMPANIES[$_GET['company']])) {
            $values['company'] = $_GET['company'];
        }

        $definition = Integrations::PROVIDERS[$provider];
        $this->render('settings_form', compact('id', 'provider', 'row', 'values', 'definition'));
    }

    public function save(): void
    {
        checkCsrf();
        $this->requireUnlock('/settings');

        $id       = (int) ($_POST['id'] ?? 0) ?: null;
        $provider = $_POST['provider'] ?? '';

        if (!env('APP_KEY')) {
            flash('danger', 'Create the APP_KEY first: run  php database/generate_key.php  in the terminal.');
            redirect('/settings');
        }

        [$savedId, $error] = Integrations::save($id, $provider, trim($_POST['label'] ?? ''), $_POST, isset($_POST['is_active']));

        if ($error !== '') {
            flash('danger', $error);
            redirect($id ? '/settings/edit?id=' . $id : '/settings/edit?provider=' . urlencode($provider));
        }

        logActivity($id ? 'integration_updated' : 'integration_created', 'integration', $savedId, $provider);
        flash('success', 'Saved. Click "Test connection" to check it.');
        redirect('/settings');
    }

    public function test(): void
    {
        checkCsrf();
        $id  = (int) ($_POST['id'] ?? 0);
        $row = Integrations::row($id);

        if (!$row) {
            redirect('/settings');
        }

        try {
            [$ok, $message] = match ($row['provider']) {
                'delhivery'   => (new DelhiveryClient($id))->testConnection(),
                'delhivery_one' => (new DelhiveryOneClient($id))->testConnection(),
                'shopify'     => (new ShopifyClient($id))->testConnection(),
                'woocommerce' => (new WooCommerceClient($id))->testConnection(),
                'flipkart'    => (new FlipkartClient($id))->testConnection(),
                'amazon'      => (new AmazonClient($id))->testConnection(),
                'r2'          => (new R2Storage(Integrations::config($id)))->testConnection(),
            };
        } catch (Throwable $exception) {
            [$ok, $message] = [false, $exception->getMessage()];
        }

        logActivity('integration_tested', 'integration', $id, $ok ? 'ok' : 'failed');
        Integrations::setStatus($id, ($ok ? 'OK: ' : 'Failed: ') . $message);
        flash($ok ? 'success' : 'danger', $row['label'] . ': ' . $message);
        redirect('/settings');
    }

    /** Reads shipments from the Delhivery One account now (30 days back, or since the last run). */
    public function delhiverySync(): void
    {
        checkCsrf();
        set_time_limit(300);
        logActivity('integration_sync', 'integration', (int) ($_POST['id'] ?? 0));

        try {
            $result = DelhiveryOneSync::run(getConnection(), isset($_POST['days']) ? (int) $_POST['days'] : null);
            flash($result['unmatched'] ? 'warning' : 'success', 'Delhivery One: ' . $result['message']);
        } catch (Throwable $exception) {
            flash('danger', 'Delhivery One: ' . $exception->getMessage());
        }

        redirect('/settings');
    }

    /** Shows the tools Delhivery One offers this account and the fields each accepts (no secrets), so the sync can be built on facts. */
    public function delhiveryTools(): void
    {
        $id  = (int) ($_GET['id'] ?? 0);
        $row = Integrations::row($id);

        if (!$row || $row['provider'] !== 'delhivery_one') {
            redirect('/settings');
        }

        try {
            $tools = (new DelhiveryOneClient($id))->listTools();
            $error = '';
        } catch (Throwable $exception) {
            $tools = [];
            $error = $exception->getMessage();
        }

        view('delhivery_tools', compact('row', 'tools', 'error'));
    }

    /** Runs one store sync right now (the worker does the same on a schedule). */
    public function sync(): void
    {
        checkCsrf();
        $id  = (int) ($_POST['id'] ?? 0);
        $row = Integrations::row($id);

        if (!$row || !in_array($row['provider'], ['shopify', 'woocommerce'], true)) {
            redirect('/settings');
        }

        set_time_limit(300);
        logActivity('integration_sync', 'integration', $id);

        try {
            $days   = isset($_POST['days']) ? max(1, min(120, (int) $_POST['days'])) : null;   // "Re-check last N days" button
            $result = SyncService::syncIntegration(getConnection(), $id, $days);
            flash($result['failed'] ? 'warning' : 'success', $row['label'] . ': ' . $result['message']);
        } catch (Throwable $exception) {
            flash('danger', $row['label'] . ': ' . $exception->getMessage());
        }

        redirect('/settings');
    }

    public function delete(): void
    {
        checkCsrf();
        $this->requireUnlock('/settings');
        $id = (int) ($_POST['id'] ?? 0);

        if (Integrations::row($id)) {
            Integrations::delete($id);
            logActivity('integration_deleted', 'integration', $id);
            flash('success', 'Connection removed. Existing orders and shipments are kept.');
        }

        redirect('/settings');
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
