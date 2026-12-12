<?php
/**
 * Import / template / export buttons shown at the top of the Products, Customers and Orders pages.
 * Set before including:  $bulkType = 'products' | 'customers' | 'orders'
 */
$exportUrl = '/' . $bulkType . '/export';
?>
<div class="d-flex gap-2 align-items-center">
    <!-- Choosing a file uploads it straight away -->
    <form method="post" action="/import" enctype="multipart/form-data" class="m-0">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="type" value="<?= e($bulkType) ?>">
        <input type="file" name="file" accept=".csv" class="d-none" onchange="this.form.submit()">
        <button type="button" class="btn btn-outline-primary btn-sm" onclick="this.form.file.click()">Import CSV</button>
    </form>

    <a href="/import/template?type=<?= e($bulkType) ?>" class="btn btn-outline-secondary btn-sm">Template</a>

    <?php if ($bulkType === 'orders'): ?>
        <div class="dropdown">
            <button class="btn btn-outline-success btn-sm dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside">Export CSV</button>
            <form method="get" action="<?= $exportUrl ?>" class="dropdown-menu dropdown-menu-end p-3" style="min-width: 260px;">
                <?php foreach (['q', 'status', 'payment', 'source'] as $keep): ?>
                    <?php if (!empty($_GET[$keep])): ?><input type="hidden" name="<?= $keep ?>" value="<?= e($_GET[$keep]) ?>"><?php endif; ?>
                <?php endforeach; ?>
                <label class="form-label small mb-0">From date</label>
                <input type="date" name="from" class="form-control form-control-sm mb-2" value="<?= e($_GET['from'] ?? '') ?>">
                <label class="form-label small mb-0">To date</label>
                <input type="date" name="to" class="form-control form-control-sm mb-2" value="<?= e($_GET['to'] ?? '') ?>">
                <div class="form-text mb-2">Uses the filters above. Leave dates empty for all.</div>
                <button class="btn btn-success btn-sm w-100">Download</button>
            </form>
        </div>
    <?php else: ?>
        <a href="<?= $exportUrl ?>" class="btn btn-outline-success btn-sm">Export CSV</a>
    <?php endif; ?>
</div>
