<?php
/**
 * Inventory: filter tiles, search, stock grid with +/- editing, bulk bar, history popup.
 * Needs: $rows $summary $total $page $pages $per $status $q $sort $undo $lowAt $perOptions
 */
$here     = $_SERVER['REQUEST_URI'];
$tile     = fn (string $s) => '/inventory' . queryWith(['status' => $s, 'page' => null]);
$statusLabel = ['in' => 'In stock', 'low' => 'Low stock', 'out' => 'Out of stock'];
$exportQs = queryWith(['page' => null]);
?>
<div class="page-head">
    <div>
        <h1 class="h4">Inventory</h1>
        <div class="sub">Low stock means <?= $lowAt ?> or fewer units. Edit any number, then press Save once.</div>
    </div>
    <div class="d-flex gap-2 align-items-center flex-wrap">
        <form method="post" action="/import" enctype="multipart/form-data" class="m-0">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <input type="hidden" name="type" value="inventory">
            <input type="file" name="file" accept=".csv" class="d-none" data-autosubmit>
            <button type="button" class="btn btn-outline-primary btn-sm" data-pick-file>Import CSV</button>
        </form>
        <?php if (Integrations::active('shopify')): ?>
            <form method="post" action="/inventory/shopify-import" class="m-0" data-confirm="Copy products and stock from Shopify? Existing SKUs keep their price; stock is only changed if the box is ticked.">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <label class="form-check form-check-inline m-0 small text-muted" title="Also set the stock of SKUs you already have to Shopify's number">
                    <input type="checkbox" class="form-check-input" name="update_stock" value="1"> Update stock
                </label>
                <button class="btn btn-outline-primary btn-sm">Import from Shopify</button>
            </form>
        <?php endif; ?>
        <a href="/import/template?type=inventory" class="btn btn-outline-secondary btn-sm">Template</a>
        <a href="/inventory/export<?= e($exportQs) ?>" class="btn btn-outline-success btn-sm">Export CSV</a>
        <a href="/products" class="btn btn-primary btn-sm"><?= icon('package', 16) ?> Products</a>
    </div>
</div>

<?php if (StockPush::enabled()): $push = StockPush::status(getConnection()); if ($push['pending'] > 0): ?>
    <form method="post" action="/inventory/shopify-push" class="undo-bar">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <span><?= icon('history', 16) ?> <?= (int) $push['pending'] ?> variant<?= $push['pending'] === 1 ? '' : 's' ?> not yet updated in Shopify<?= $push['error'] ? ': ' . e($push['error']) : '.' ?></span>
        <button class="btn btn-outline-secondary btn-sm">Retry now</button>
    </form>
<?php endif; endif; ?>

<?php if ($undo): ?>
    <form method="post" action="/inventory/undo" class="undo-bar">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="batch" value="<?= e($undo['batch']) ?>">
        <input type="hidden" name="back" value="<?= e($here) ?>">
        <span><?= icon('history', 16) ?> <?= e($undo['label']) ?>.</span>
        <button class="btn btn-outline-secondary btn-sm">Undo this change</button>
    </form>
<?php endif; ?>

<div class="stat-grid inv-tiles">
    <a class="card stat lift <?= $status === '' ? 'on' : '' ?>" href="<?= e($tile('')) ?>">
        <div class="stat-top"><span class="stat-icon"><?= icon('warehouse', 20) ?></span><span class="stat-go"><?= icon('arrow', 18) ?></span></div>
        <div class="stat-label">All variants</div>
        <div class="stat-value" data-count="<?= (int) $summary['variants'] ?>"><?= (int) $summary['variants'] ?></div>
    </a>
    <a class="card stat lift good <?= $status === 'in' ? 'on' : '' ?>" href="<?= e($tile('in')) ?>">
        <div class="stat-top"><span class="stat-icon"><?= icon('check', 20) ?></span><span class="stat-go"><?= icon('arrow', 18) ?></span></div>
        <div class="stat-label">In stock</div>
        <div class="stat-value" data-count="<?= (int) $summary['in_n'] ?>"><?= (int) $summary['in_n'] ?></div>
    </a>
    <a class="card stat lift <?= (int) $summary['low_n'] > 0 ? 'attention' : '' ?> <?= $status === 'low' ? 'on' : '' ?>" href="<?= e($tile('low')) ?>">
        <div class="stat-top"><span class="stat-icon"><?= icon('alert', 20) ?></span><span class="stat-go"><?= icon('arrow', 18) ?></span></div>
        <div class="stat-label">Low stock</div>
        <div class="stat-value" data-count="<?= (int) $summary['low_n'] ?>"><?= (int) $summary['low_n'] ?></div>
    </a>
    <a class="card stat lift bad <?= $status === 'out' ? 'on' : '' ?>" href="<?= e($tile('out')) ?>">
        <div class="stat-top"><span class="stat-icon"><?= icon('x', 20) ?></span><span class="stat-go"><?= icon('arrow', 18) ?></span></div>
        <div class="stat-label">Out of stock</div>
        <div class="stat-value" data-count="<?= (int) $summary['out_n'] ?>"><?= (int) $summary['out_n'] ?></div>
    </a>
</div>
<p class="inv-sum text-muted">
    <strong><?= number_format((float) $summary['units']) ?></strong> units on hand
    &middot; stock value <strong><?= e(money($summary['value'])) ?></strong>
</p>

<form method="get" class="filters" id="invFilters">
    <input type="hidden" name="status" value="<?= e($status) ?>">
    <div class="f q search-box"><?= icon('search', 16) ?><input name="q" class="form-control form-control-sm" placeholder="Search product, SKU, colour or size" value="<?= e($q) ?>"></div>
    <div class="f">
        <select name="sort" class="form-select form-select-sm" data-autosubmit aria-label="Sort">
            <?php foreach (['name' => 'Name A to Z', 'stock_asc' => 'Stock: low to high', 'stock_desc' => 'Stock: high to low', 'value' => 'Stock value', 'recent' => 'Newest first'] as $key => $label): ?>
                <option value="<?= $key ?>" <?= $sort === $key ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="f">
        <select name="per" class="form-select form-select-sm" data-autosubmit aria-label="Rows per page">
            <?php foreach ($perOptions as $n): ?>
                <option value="<?= $n ?>" <?= $per === $n ? 'selected' : '' ?>><?= $n ?> per page</option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="act"><button class="btn btn-primary btn-sm">Search</button>
        <?php if ($q !== '' || $status !== ''): ?><a href="/inventory" class="btn btn-outline-secondary btn-sm">Clear</a><?php endif; ?></div>
</form>

<?php if ($status !== ''): ?>
    <div class="active-filter"><span class="stock-badge <?= e($status) ?>"><?= e($statusLabel[$status]) ?></span> showing <?= number_format($total) ?> variant<?= $total === 1 ? '' : 's' ?></div>
<?php endif; ?>

<div class="select-all-banner" id="selectAllBanner" hidden>
    <span id="selectAllText"></span>
    <button type="button" class="btn btn-link btn-sm p-0" id="selectAllMatching">Select all <?= number_format($total) ?> matching this filter</button>
</div>

<div class="card inv-card">
<table class="table inv-table align-middle mb-0" id="invTable" data-low="<?= $lowAt ?>">
    <thead><tr>
        <th class="sel"><input type="checkbox" class="form-check-input" id="checkAll" aria-label="Select all rows on this page"></th>
        <th>Product</th><th class="col-price">Price</th><th>Status</th><th class="text-center">Stock</th><th></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
        <?php $state = InventoryService::status((int) $row['stock']); ?>
        <tr class="inv-row" data-id="<?= (int) $row['id'] ?>" data-orig="<?= (int) $row['stock'] ?>">
            <td class="sel"><input type="checkbox" class="form-check-input row-check" value="<?= (int) $row['id'] ?>" aria-label="Select <?= e($row['sku']) ?>"></td>
            <td>
                <a class="fw-semibold" href="/products/variants?id=<?= (int) $row['product_id'] ?>"><?= e($row['product_name']) ?></a>
                <?php if (!$row['is_active']): ?><span class="badge text-bg-secondary ms-1">Hidden</span><?php endif; ?>
                <div class="small text-muted"><code><?= e($row['sku']) ?></code><?= $row['size'] ? ' · ' . e($row['size']) : '' ?><?= $row['colour'] ? ' · ' . e($row['colour']) : '' ?></div>
            </td>
            <td class="tnum col-price"><?= e(money($row['price'])) ?></td>
            <td><span class="stock-badge <?= $state ?>"><?= e($statusLabel[$state]) ?></span></td>
            <td>
                <div class="stepper">
                    <button type="button" class="step" data-step="-1" aria-label="One less"><?= icon('minus', 16) ?></button>
                    <input type="number" min="0" max="9999999" class="stock-input" value="<?= max(0, (int) $row['stock']) ?>" aria-label="Stock of <?= e($row['sku']) ?>">
                    <button type="button" class="step" data-step="1" aria-label="One more"><?= icon('plus', 16) ?></button>
                    <span class="delta" aria-live="polite"></span>
                </div>
            </td>
            <td class="text-end"><button type="button" class="icon-btn hist" data-history="<?= (int) $row['id'] ?>" title="Stock history" aria-label="Stock history of <?= e($row['sku']) ?>"><?= icon('history', 18) ?></button></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
        <tr><td colspan="6" class="text-center text-muted py-5">
            <?= $q !== '' || $status !== '' ? 'No variants match. <a href="/inventory">Clear the filters</a>.' : 'No variants yet. Add products and variants first, or import a products CSV.' ?>
        </td></tr>
    <?php endif; ?>
    </tbody>
</table>
</div>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
    <div class="text-muted small">Showing <?= count($rows) ?> of <?= number_format($total) ?></div>
    <?php require __DIR__ . '/partials/numbered_pager.php'; ?>
</div>

<!-- Forms used by the floating bar -->
<form method="post" action="/inventory/save" id="saveForm" class="d-none">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input type="hidden" name="back" value="<?= e($here) ?>">
    <input type="hidden" name="changes" id="changesField">
</form>
<form method="post" action="/inventory/bulk" id="bulkForm" class="d-none">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input type="hidden" name="back" value="<?= e($here) ?>">
    <input type="hidden" name="scope" id="scopeField" value="ids">
    <input type="hidden" name="ids" id="idsField">
    <input type="hidden" name="status" value="<?= e($status) ?>">
    <input type="hidden" name="q" value="<?= e($q) ?>">
</form>

<div class="dock" id="dock" aria-live="polite">
    <div class="dock-panel" id="dockSelect" hidden>
        <span class="dock-count"><b id="selCount">0</b> selected</span>
        <div class="seg" role="radiogroup" aria-label="What to do with the stock">
            <label><input type="radio" name="mode" value="add" form="bulkForm" checked><span>Add</span></label>
            <label><input type="radio" name="mode" value="remove" form="bulkForm"><span>Remove</span></label>
            <label><input type="radio" name="mode" value="set" form="bulkForm"><span>Set to</span></label>
        </div>
        <input type="number" min="0" max="9999999" name="qty" form="bulkForm" id="bulkQty" class="form-control form-control-sm dock-qty" placeholder="Qty" aria-label="Quantity">
        <input type="text" name="note" form="bulkForm" maxlength="200" class="form-control form-control-sm dock-note" placeholder="Note (optional)" aria-label="Note">
        <button class="btn btn-primary btn-sm" form="bulkForm" id="bulkApply">Apply</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="selClear">Clear</button>
    </div>
    <div class="dock-panel" id="dockSave" hidden>
        <span class="dock-count"><b id="chgCount">0</b> unsaved change<span id="chgPlural">s</span></span>
        <span class="dock-warn" id="chgWarn" hidden>Fix the red numbers first</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="discardBtn">Discard</button>
        <button type="button" class="btn btn-primary btn-sm" id="saveBtn">Save changes</button>
    </div>
</div>

<div class="modal fade" id="historyModal" tabindex="-1" aria-labelledby="historyTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <div><h2 class="modal-title h5 mb-0" id="historyTitle">Stock history</h2><div class="small text-muted" id="historySub"></div></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <table class="table mb-0 align-middle"><thead><tr><th>When</th><th>Change</th><th>Stock after</th><th>Why</th></tr></thead><tbody id="historyBody"></tbody></table>
            </div>
        </div>
    </div>
</div>

<script src="<?= asset('js/inventory.js') ?>"></script>
