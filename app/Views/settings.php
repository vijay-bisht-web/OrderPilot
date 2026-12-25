<h1 class="h4 mb-3">Settings: connections</h1>

<?php if (!$keyReady): ?>
    <div class="alert alert-warning">
        <strong>One-time step:</strong> secrets are stored encrypted, which needs a key. In the VS Code terminal run
        <code>C:\xampp\php\php.exe database\generate_key.php</code>, then refresh this page.
    </div>
<?php endif; ?>

<div class="d-flex flex-wrap gap-2 mb-3">
    <?php foreach ($providers as $key => $provider): ?>
        <a class="btn btn-outline-primary btn-sm" href="/settings/edit?provider=<?= e($key) ?>">+ Add <?= e($provider['title']) ?></a>
    <?php endforeach; ?>
</div>

<table class="table table-bordered bg-white align-middle">
    <tr><th>Name</th><th>Type</th><th>Active</th><th>Last sync</th><th>Last check</th><th></th></tr>
    <?php foreach ($integrations as $row): ?>
        <tr>
            <td><?= e($row['label']) ?></td>
            <td><?= e($providers[$row['provider']]['title']) ?></td>
            <td><?= $row['is_active'] ? 'Yes' : 'No' ?></td>
            <td><?= e($row['last_synced_at'] ?? '-') ?></td>
            <td class="small" style="max-width: 320px;"><?= e($row['last_status'] ?? '-') ?></td>
            <td class="text-nowrap">
                <form method="post" action="/settings/test" class="d-inline">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="id" value="<?= $row['id'] ?>">
                    <button class="btn btn-sm btn-outline-success">Test connection</button>
                </form>
                <?php if ($row['provider'] === 'delhivery_one'): ?>
                    <form method="post" action="/settings/delhivery-sync" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="id" value="<?= $row['id'] ?>">
                        <button class="btn btn-sm btn-outline-primary">Sync shipments</button>
                    </form>
                    <form method="post" action="/settings/delhivery-sync" class="d-inline" data-confirm="Read the last 30 days of shipments from Delhivery again?">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="id" value="<?= $row['id'] ?>">
                        <input type="hidden" name="days" value="30">
                        <button class="btn btn-sm btn-outline-secondary">Re-check 30 days</button>
                    </form>
                    <form method="post" action="/settings/delhivery-sync" class="d-inline" data-confirm="Read EVERY shipment from Delhivery and bring all statuses up to date? This can take a minute or two.">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="id" value="<?= $row['id'] ?>">
                        <input type="hidden" name="days" value="0">
                        <button class="btn btn-sm btn-outline-secondary">Full resync (all)</button>
                    </form>
                    <a class="btn btn-sm btn-outline-secondary" href="/settings/delhivery-tools?id=<?= $row['id'] ?>">Tools</a>
                <?php endif; ?>
                <?php if (in_array($row['provider'], ['shopify', 'woocommerce'], true)): ?>
                    <form method="post" action="/settings/sync" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="id" value="<?= $row['id'] ?>">
                        <button class="btn btn-sm btn-outline-primary">Sync now</button>
                    </form>
                    <form method="post" action="/settings/sync" class="d-inline" data-confirm="Look at the last 30 days of orders again? Orders already here are not duplicated; this finds shipments and updates that were missed.">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="id" value="<?= $row['id'] ?>">
                        <input type="hidden" name="days" value="30">
                        <button class="btn btn-sm btn-outline-secondary" title="Look at the last 30 days of orders again">Re-check 30 days</button>
                    </form>
                <?php endif; ?>
                <a class="btn btn-sm btn-outline-secondary" href="/settings/edit?id=<?= $row['id'] ?>">Edit</a>
                <form method="post" action="/settings/delete" class="d-inline" data-confirm="Remove this connection?">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="id" value="<?= $row['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger">Remove</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$integrations): ?>
        <tr><td colspan="6" class="text-muted">No connections yet. Add Delhivery, Shopify or WooCommerce above when you have the keys.</td></tr>
    <?php endif; ?>
</table>

<div class="card mt-4">
    <div class="card-body small">
        <h2 class="h6">Webhook addresses (only work once the app is on a public https address)</h2>
        <p class="mb-1">Shopify <code>orders/create</code>: <code><?= e($base) ?>/webhooks/shopify?i=<em>CONNECTION ID</em></code></p>
        <p class="mb-2">WooCommerce <code>order.created</code>: <code><?= e($base) ?>/webhooks/woocommerce?i=<em>CONNECTION ID</em></code></p>
        <p class="mb-0 text-muted">On your own PC use the background worker instead (see README): it fetches new orders and tracking on a schedule.</p>
    </div>
</div>
