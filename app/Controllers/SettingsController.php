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

    public function form(): void
    {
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

        $definition = Integrations::PROVIDERS[$provider];
        $this->render('settings_form', compact('id', 'provider', 'row', 'values', 'definition'));
    }

    public function save(): void
    {
        checkCsrf();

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
                'shopify'     => (new ShopifyClient($id))->testConnection(),
                'woocommerce' => (new WooCommerceClient($id))->testConnection(),
            };
        } catch (Throwable $exception) {
            [$ok, $message] = [false, $exception->getMessage()];
        }

        logActivity('integration_tested', 'integration', $id, $ok ? 'ok' : 'failed');
        Integrations::setStatus($id, ($ok ? 'OK: ' : 'Failed: ') . $message);
        flash($ok ? 'success' : 'danger', $row['label'] . ': ' . $message);
        redirect('/settings');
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
            $result = SyncService::syncIntegration(getConnection(), $id);
            flash($result['failed'] ? 'warning' : 'success', $row['label'] . ': ' . $result['message']);
        } catch (Throwable $exception) {
            flash('danger', $row['label'] . ': ' . $exception->getMessage());
        }

        redirect('/settings');
    }

    public function delete(): void
    {
        checkCsrf();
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
