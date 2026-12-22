<?php $back = $_SERVER['REQUEST_URI']; ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="h4 mb-0">Shipments</h1>
    <form method="post" action="/shipments/track" class="m-0">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="back" value="<?= e($back) ?>">
        <button class="btn btn-outline-primary btn-sm">Refresh tracking (all moving shipments)</button>
    </form>
</div>

<?php if (!$delhivery): ?>
    <div class="alert alert-warning">Delhivery is not connected yet. Add it under <a href="/settings">Settings</a>.</div>
<?php endif; ?>

<form method="get" class="row g-2 mb-3">
    <div class="col-md-4"><input name="q" class="form-control" placeholder="AWB, order, name or phone" value="<?= e($q) ?>"></div>
    <div class="col-md-3">
        <select name="filter" class="form-select">
            <option value="">All shipments (<?= array_sum($stageCounts) ?>)</option>
            <?php foreach (ShipmentService::STAGES as $value => [$label]): ?>
                <option value="<?= $value ?>" <?= $filter === $value ? 'selected' : '' ?>><?= e($label) ?> (<?= (int) ($stageCounts[$value] ?? 0) ?>)</option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-auto"><input type="date" name="from" class="form-control" value="<?= e($_GET['from'] ?? '') ?>" title="Last update from"></div>
    <div class="col-auto"><input type="date" name="to" class="form-control" value="<?= e($_GET['to'] ?? '') ?>" title="Last update to"></div>
    <div class="col-auto"><button class="btn btn-primary">Filter</button> <a class="btn btn-outline-secondary" href="/shipments">Clear</a></div>
</form>

<form method="get" action="/shipments/label" target="_blank" id="labelForm">
    <input type="hidden" name="ids" id="labelIds">
</form>

<div class="sel-bar" id="selBar" data-total="<?= (int) $total ?>" data-labelmax="200">
    <span class="sel-count"><strong id="selCount">0</strong> selected</span>
    <button type="button" class="btn btn-outline-secondary btn-sm" id="selAll">Select all <?= number_format($total) ?></button>
    <button type="button" class="btn btn-outline-secondary btn-sm" id="selClear" hidden>Clear selection</button>
    <button type="button" class="btn btn-outline-primary btn-sm ms-auto" data-print-labels>Print selected labels</button>
</div>

<table class="table table-bordered bg-white align-middle small">
    <tr>
        <th><input type="checkbox" data-toggle-all=".pick" id="pickAll" aria-label="Select this page"></th>
        <th>AWB</th><th>Order</th><th>Customer</th><th>Payment</th><th>Status</th><th>Last update</th><th></th>
    </tr>
    <?php foreach ($shipments as $s): ?>
        <?php $active = $s['cancelled_at'] === null && $s['delivered_at'] === null && $s['rto_status'] === 'none'; ?>
        <tr>
            <td><input type="checkbox" class="pick" value="<?= $s['id'] ?>"></td>
            <td><a href="<?= e(str_replace('{awb}', rawurlencode((string) $s['awb_number']), $trackUrl)) ?>" target="_blank" rel="noopener"><?= e($s['awb_number']) ?></a></td>
            <td><a href="/orders/view?id=<?= $s['order_id'] ?>"><?= e($s['order_number']) ?></a></td>
            <td><?= e($s['shipping_name']) ?><br><span class="text-muted"><?= e($s['shipping_city']) ?>, <?= e($s['shipping_state']) ?></span></td>
            <td><?= $s['payment_method'] === 'cod' ? 'COD ' . e(money($s['total'])) : 'Prepaid' ?></td>
            <td>
                <?php [$stageLabel, $stageTone] = ShipmentService::STAGES[$s['stage']]; ?>
                <span class="badge text-bg-<?= $stageTone ?>"><?= e($stageLabel) ?></span>
                <?php if ($s['status'] !== ''): ?><br><span class="text-muted">Delhivery: <?= e($s['status']) ?></span><?php endif; ?>
            </td>
            <td><?= e($s['last_location'] ?? '') ?><br><span class="text-muted"><?= e($s['last_scan_at'] ?? 'not tracked yet') ?></span></td>
            <td class="text-nowrap">
                <form method="post" action="/shipments/track" class="d-inline">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="id" value="<?= $s['id'] ?>">
                    <input type="hidden" name="back" value="<?= e($back) ?>">
                    <button class="btn btn-sm btn-outline-secondary">Track</button>
                </form>
                <?php if ($active): ?>
                    <form method="post" action="/shipments/cancel" class="d-inline" data-confirm="Cancel this shipment at Delhivery?">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="id" value="<?= $s['id'] ?>">
                        <input type="hidden" name="back" value="<?= e($back) ?>">
                        <button class="btn btn-sm btn-outline-danger">Cancel</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$shipments): ?><tr><td colspan="8" class="text-muted">No shipments found.</td></tr><?php endif; ?>
</table>

<?php require __DIR__ . '/partials/pager.php'; ?>

<details class="mb-4">
    <summary class="small text-muted">Why do my numbers differ from Delhivery's screen? See every status and where it was counted</summary>
    <table class="table table-sm small mt-2" style="max-width: 560px;">
        <tr><th>Status Delhivery sent</th><th>Counted as</th><th class="text-end">Shipments</th></tr>
        <?php foreach ($breakdown as $b): ?>
            <tr><td><?= e($b['status'] ?: '(empty)') ?></td><td><?= e(ShipmentService::STAGES[$b['stage']][0]) ?></td><td class="text-end"><?= (int) $b['n'] ?></td></tr>
        <?php endforeach; ?>
    </table>
    <p class="small text-muted">Delhivery splits "Ready to ship" and "Ready for pickup"; here both are "Ready to ship". Old shipments only update when Settings > Delhivery One > <strong>Full resync (all)</strong> runs. "Pending AWB" in Delhivery are orders without a shipment yet, so they are not shipments here.</p>
</details>

<div class="card" style="max-width: 560px;">
    <div class="card-body">
        <h2 class="h6">Request a pickup</h2>
        <form method="post" action="/shipments/pickup" class="row g-2">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <div class="col-4"><input type="date" name="date" class="form-control" value="<?= date('Y-m-d') ?>" min="<?= date('Y-m-d') ?>" required></div>
            <div class="col-3"><input type="time" name="time" class="form-control" value="15:00" required></div>
            <div class="col-2"><input type="number" name="packages" class="form-control" min="1" value="1" required></div>
            <div class="col-3"><button class="btn btn-primary w-100 text-nowrap">Request</button></div>
        </form>
        <div class="form-text">Date, time and number of parcels for Delhivery to collect from your pickup location.</div>
    </div>
</div>

<script src="<?= asset('js/shipments.js') ?>"></script>
