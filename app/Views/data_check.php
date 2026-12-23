<?php
$problems = array_sum(array_column($checks, 'count'));
$fixable  = array_sum(array_map(fn ($c) => $c['safe'] ? $c['count'] : 0, $checks));
?>
<div class="page-head">
    <div>
        <h1 class="h4">Data check</h1>
        <div class="sub">Finds records that disagree with each other, so every report and total can be trusted.</div>
    </div>
    <?php if ($fixable > 0): ?>
        <form method="post" action="/data-check/fix" data-confirm="Fix <?= (int) $fixable ?> records now? Each fix follows what the courier or store already says.">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <button class="btn btn-primary">Fix all safe issues (<?= (int) $fixable ?>)</button>
        </form>
    <?php endif; ?>
</div>

<?php if ($problems === 0): ?>
    <div class="alert alert-success">Everything is consistent. Nothing to fix.</div>
<?php endif; ?>

<div class="card"><div class="table-responsive">
<table class="table align-middle mb-0">
    <thead><tr><th>Check</th><th class="text-end">Found</th><th>Examples</th><th></th></tr></thead>
    <?php foreach ($checks as $key => $c): ?>
        <tr>
            <td style="min-width: 280px;"><strong><?= e($c['title']) ?></strong><div class="small text-secondary"><?= e($c['why']) ?></div></td>
            <td class="text-end"><span class="badge text-bg-<?= $c['count'] === 0 ? 'success' : ($c['safe'] ? 'warning' : 'danger') ?>"><?= (int) $c['count'] ?></span></td>
            <td class="small"><?= e(implode(', ', $c['samples'])) ?></td>
            <td class="text-end text-nowrap">
                <?php if ($c['count'] > 0 && $c['safe']): ?>
                    <form method="post" action="/data-check/fix" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="check" value="<?= e($key) ?>">
                        <button class="btn btn-sm btn-outline-primary">Fix</button>
                    </form>
                <?php elseif ($c['count'] > 0): ?>
                    <span class="small text-secondary">Needs you</span>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
</table>
</div></div>
