<?php
$byKey = [];
foreach ($connections as $c) {
    $company = isset(Marketplace::CHANNELS[$c['provider']]) ? (Integrations::config((int) $c['id'])['company'] ?? '') : '';
    if (!isset($byKey[$c['provider']][$company]) || $c['is_active']) {
        $byKey[$c['provider']][$company] = $c;
    }
}
$slots = [['Shopify', 'shopify', '', 'All companies']];
foreach (Marketplace::CHANNELS as $channel => $title) {
    foreach (Marketplace::COMPANIES as $key => $name) {
        $slots[] = [$title, $channel, $key, $name];
    }
}
$slots[] = ['Cloudflare R2', 'r2', '', 'Image storage'];
?>
<div class="card pim-table-card">
    <div class="pim-card-heading"><h2 class="h5 mb-0">Connections</h2><a href="/settings">All settings</a></div>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th scope="col">Service</th><th scope="col">Company</th><th scope="col">Status</th><th scope="col">Last check</th><th scope="col"><span class="visually-hidden">Action</span></th></tr></thead>
        <tbody>
        <?php foreach ($slots as [$title, $provider, $company, $name]): ?>
            <?php $c = $byKey[$provider][$company] ?? null; ?>
            <tr>
                <td class="fw-semibold"><?= e($title) ?></td>
                <td><?= e($name) ?></td>
                <td><span class="pim-pill <?= $c && $c['is_active'] ? 'good' : 'warn' ?>"><?= !$c ? 'Not connected' : ($c['is_active'] ? 'Connected' : 'Turned off') ?></span></td>
                <td class="small text-secondary"><?= e($c['last_status'] ?? '—') ?></td>
                <td class="text-end"><a class="btn btn-outline-primary btn-sm" href="<?= $c ? '/settings/edit?id=' . (int) $c['id'] : '/settings/edit?provider=' . e($provider) . ($company ? '&company=' . e($company) : '') ?>"><?= $c ? 'Edit' : 'Connect' ?></a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<p class="small text-secondary mt-3">Keys are stored encrypted, and changing them asks for your password. Saved connections can be tested on the Settings page.</p>
