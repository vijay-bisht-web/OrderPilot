<h1 class="h4 mb-3">Logs</h1>
<ul class="nav nav-tabs mb-3">
    <?php foreach (['activity' => 'Activity', 'sync' => 'Store syncs', 'api' => 'API calls', 'errors' => 'Errors'] as $key => $label): ?>
        <li class="nav-item"><a class="nav-link <?= $tab === $key ? 'active' : '' ?>" href="/logs?tab=<?= $key ?>"><?= $label ?></a></li>
    <?php endforeach; ?>
</ul>

<?php if ($tab === 'errors'): ?>
    <pre class="bg-white border p-3 small"><?= e($errorLog) ?></pre>
<?php elseif ($tab === 'api'): ?>
    <table class="table table-sm table-bordered bg-white small">
        <tr><th>Time</th><th>Connection</th><th>Call</th><th>Status</th><th>ms</th><th>Response</th></tr>
        <?php foreach ($rows as $r): ?>
            <tr class="<?= ($r['http_status'] ?? 0) >= 400 || $r['error'] ? 'table-danger' : '' ?>">
                <td class="text-nowrap"><?= e($r['created_at']) ?></td><td><?= e($r['label'] ?? $r['provider']) ?></td>
                <td><?= e($r['method']) ?> <?= e($r['url']) ?></td><td><?= e((string) ($r['http_status'] ?? $r['error'])) ?></td><td><?= (int) $r['duration_ms'] ?></td>
                <td><code class="small"><?= e(mb_substr((string) $r['response_excerpt'], 0, 200)) ?></code></td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php elseif ($tab === 'sync'): ?>
    <table class="table table-sm table-bordered bg-white small">
        <tr><th>Started</th><th>Connection</th><th>Fetched</th><th>New</th><th>Skipped</th><th>Failed</th><th>Message</th></tr>
        <?php foreach ($rows as $r): ?>
            <tr><td><?= e($r['started_at']) ?></td><td><?= e($r['label'] ?? '') ?></td><td><?= $r['fetched'] ?></td><td><?= $r['created'] ?></td><td><?= $r['skipped'] ?></td><td><?= $r['failed'] ?></td><td><?= e($r['message'] ?? '') ?></td></tr>
        <?php endforeach; ?>
    </table>
<?php else: ?>
    <table class="table table-sm table-bordered bg-white small">
        <tr><th>Time</th><th>Who</th><th>Action</th><th>Details</th></tr>
        <?php foreach ($rows as $r): ?>
            <tr><td class="text-nowrap"><?= e($r['created_at']) ?></td><td><?= e($r['admin_name'] ?? 'system') ?></td><td><?= e($r['action']) ?></td><td><?= e(trim(($r['entity'] ?? '') . ' ' . ($r['entity_id'] ?? '') . ' ' . ($r['details'] ?? ''))) ?></td></tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>
