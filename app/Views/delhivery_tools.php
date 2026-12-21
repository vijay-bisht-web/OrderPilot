<div class="d-flex align-items-center gap-2 mb-3">
    <a href="/settings" class="back-btn" data-back aria-label="Back to the previous page" title="Back"><?= icon('chevron', 18) ?></a>
    <h1 class="h4 mb-0">Delhivery One tools</h1>
</div>
<p class="text-muted small">What Delhivery One lets this account ask for. No keys are shown here. Copy this page when you want to share it.</p>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<?php foreach ($tools as $tool): ?>
    <div class="card mb-2"><div class="card-body py-2">
        <div class="fw-semibold"><?= e($tool['name']) ?></div>
        <div class="small text-muted"><?= e($tool['description']) ?></div>
        <?php foreach (($tool['inputSchema']['properties'] ?? []) as $field => $def): ?>
            <div class="small"><code><?= e($field) ?></code>
                <?= in_array($field, $tool['inputSchema']['required'] ?? [], true) ? '(required)' : '' ?>
                <?= e(is_array($def) ? (($def['type'] ?? '') . (isset($def['enum']) ? ' one of: ' . implode(', ', array_map('strval', $def['enum'])) : '') . (isset($def['description']) ? ' - ' . $def['description'] : '')) : '') ?></div>
        <?php endforeach; ?>
    </div></div>
<?php endforeach; ?>
