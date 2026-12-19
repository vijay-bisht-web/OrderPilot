<?php
/**
 * Stock history: every stock change with product, variant, quantity, time and who made it.
 * Needs: $f (filters) $sum $rows $page $pages $kinds
 */
$qs       = queryWith(['page' => null]);
$hasRange = $f['from'] !== '' || $f['to'] !== '';
?>
<div class="page-head">
    <div>
        <a href="/inventory" class="back-btn" data-back aria-label="Back to the previous page" title="Back"><?= icon('chevron', 18) ?></a>
        <h1 class="h4 d-inline-block align-middle ms-1">Stock history</h1>
        <div class="sub">Every stock change: which product and variant, how many, when, and who did it.</div>
    </div>
    <div class="d-flex gap-2 align-items-center flex-wrap">
        <a href="/inventory/log/export<?= e($qs) ?>" class="btn btn-outline-success btn-sm">Export CSV</a>
    </div>
</div>

<div class="stat-grid inv-tiles">
    <div class="card stat good"><div class="stat-label">Units added</div><div class="stat-value tnum">+<?= number_format((int) $sum['added']) ?></div></div>
    <div class="card stat bad"><div class="stat-label">Units removed</div><div class="stat-value tnum"><?= (int) $sum['removed'] === 0 ? '0' : '-' . number_format(abs((int) $sum['removed'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Net change</div><div class="stat-value tnum"><?= ((int) $sum['added'] + (int) $sum['removed']) > 0 ? '+' : '' ?><?= number_format((int) $sum['added'] + (int) $sum['removed']) ?></div></div>
    <div class="card stat"><div class="stat-label">Variants touched</div><div class="stat-value tnum"><?= number_format((int) $sum['variants']) ?></div><div class="small text-muted"><?= number_format((int) $sum['n']) ?> change<?= (int) $sum['n'] === 1 ? '' : 's' ?></div></div>
</div>

<form method="get" class="filters mt-3" id="logFilters">
    <div class="f" style="min-width: 300px">
        <select name="kind" class="form-select form-select-sm" data-autosubmit aria-label="Which changes">
            <?php foreach ($kinds as $key => $k): ?>
                <option value="<?= e($key) ?>" <?= $f['kind'] === $key ? 'selected' : '' ?>><?= e($k[0]) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="f" style="min-width: 170px">
        <select name="dir" class="form-select form-select-sm" data-autosubmit aria-label="Added or removed">
            <option value="" <?= $f['dir'] === '' ? 'selected' : '' ?>>Added and removed</option>
            <option value="added" <?= $f['dir'] === 'added' ? 'selected' : '' ?>>Only added</option>
            <option value="removed" <?= $f['dir'] === 'removed' ? 'selected' : '' ?>>Only removed</option>
        </select>
    </div>
    <div class="f"><input type="date" name="from" value="<?= e($f['from']) ?>" class="form-control form-control-sm" aria-label="From date"></div>
    <div class="f"><input type="date" name="to" value="<?= e($f['to']) ?>" class="form-control form-control-sm" aria-label="To date"></div>
    <div class="f q search-box"><?= icon('search', 16) ?><input name="q" class="form-control form-control-sm" placeholder="Product, SKU, colour, size or note" value="<?= e($f['q']) ?>"></div>
    <div class="act"><button class="btn btn-primary btn-sm">Show</button>
        <a href="/inventory/log?from=&amp;to=&amp;kind=all" class="btn btn-outline-secondary btn-sm">All time, everything</a></div>
</form>

<div class="card inv-card mt-3">
<table class="table align-middle mb-0 inv-table">
    <thead><tr>
        <th>When</th><th>Product</th><th>Variant</th><th class="text-end">Change</th><th class="text-end">Stock after</th><th>Source</th><th>By</th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
        <?php $t = strtotime($r['created_at']); $d = (int) $r['change_qty']; ?>
        <tr<?= $r['undone'] ? ' class="text-muted"' : '' ?>>
            <td class="text-nowrap"><?= e(date('d M Y', $t)) ?><div class="small text-muted"><?= e(date('h:i A', $t)) ?></div></td>
            <td><a class="fw-semibold" href="/products/variants?id=<?= (int) $r['product_id'] ?>"><?= e($r['product']) ?></a></td>
            <td><code><?= e($r['sku']) ?></code>
                <div class="small text-muted"><?= e(trim(($r['colour'] ?: '') . ($r['colour'] && $r['size'] ? ' · ' : '') . ($r['size'] ?: ''))) ?></div></td>
            <td class="text-end tnum fw-semibold <?= $d > 0 ? 'text-up' : 'text-down' ?>"><?= $d > 0 ? '+' : '' ?><?= number_format($d) ?></td>
            <td class="text-end tnum"><?= number_format((int) $r['stock_after']) ?></td>
            <td><?= e(InventoryService::REASONS[$r['reason']] ?? $r['reason']) ?><?= $r['order_number'] ? ' ' . e($r['order_number']) : '' ?><?= $r['undone'] ? ' <span class="badge text-bg-secondary">undone</span>' : '' ?>
                <?php if ($r['note']): ?><div class="small text-muted"><?= e($r['note']) ?></div><?php endif; ?></td>
            <td><?= e($r['admin'] ?: 'System') ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
        <tr><td colspan="7" class="text-center text-muted py-5">No stock changes match. <?= $hasRange || $f['kind'] !== 'all' ? '<a href="/inventory/log?from=&to=&kind=all">Show all time, everything</a>.' : '' ?></td></tr>
    <?php endif; ?>
    </tbody>
</table>
</div>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
    <div class="text-muted small">Showing <?= count($rows) ?> of <?= number_format((int) $sum['n']) ?></div>
    <?php require __DIR__ . '/partials/numbered_pager.php'; ?>
</div>
