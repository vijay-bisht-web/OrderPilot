<div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="h4 mb-0">Reports</h1>
    <a class="btn btn-outline-success btn-sm" href="/reports/export<?= e(queryWith([])) ?>">Download daily summary CSV</a>
</div>

<form method="get" class="row g-2 mb-4" style="max-width: 520px;">
    <div class="col"><input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>"></div>
    <div class="col"><input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>"></div>
    <div class="col-auto"><button class="btn btn-primary btn-sm">Show</button></div>
</form>

<?php
$pct = fn ($part, $whole) => $whole > 0 ? round($part / $whole * 100, 1) . '%' : '-';
$avg = $summary['valid_orders'] > 0 ? $summary['sales'] / $summary['valid_orders'] : 0;
$cards = [
    ['Orders', $summary['orders']], ['Sales (not cancelled/returned)', money($summary['sales'])], ['GST in sales', money($summary['gst'])],
    ['Average order value', money($avg)], ['Delivered', $summary['delivered'] . ' (' . $pct($summary['delivered'], $summary['orders']) . ')'],
    ['Cancelled', $summary['cancelled'] . ' (' . $pct($summary['cancelled'], $summary['orders']) . ')'],
    ['RTO rate (of dispatched)', $rto . ' of ' . $dispatched . ' (' . $pct($rto, $dispatched) . ')'],
    ['Avg days to deliver', $avgDays !== null && $avgDays !== false ? round((float) $avgDays, 1) : '-'],
    ['Refunds given', money($refunds)], ['COD waiting from Delhivery (now)', money($codOutstanding)],
];
?>
<div class="row g-3 mb-4">
    <?php foreach ($cards as [$label, $value]): ?>
        <div class="col-sm-6 col-lg-3"><div class="card h-100"><div class="card-body"><div class="text-muted small"><?= e($label) ?></div><div class="fs-5 fw-bold"><?= e((string) $value) ?></div></div></div></div>
    <?php endforeach; ?>
</div>

<div class="row g-4">
    <div class="col-lg-6">
        <h2 class="h6">COD vs prepaid</h2>
        <table class="table table-sm bg-white small">
            <tr><th>Type</th><th>Orders</th><th>Sales</th><th>RTO</th><th>RTO %</th></tr>
            <?php foreach ($byPayment as $r): ?>
                <tr><td><?= $r['method'] === 'cod' ? 'COD' : 'Prepaid' ?></td><td><?= $r['orders'] ?></td><td><?= e(money($r['sales'])) ?></td><td><?= $r['rto'] ?></td><td><?= $pct($r['rto'], $r['orders']) ?></td></tr>
            <?php endforeach; ?>
        </table>

        <h2 class="h6 mt-4">By source</h2>
        <table class="table table-sm bg-white small">
            <tr><th>Source</th><th>Orders</th><th>Sales</th></tr>
            <?php foreach ($bySource as $r): ?><tr><td><?= e($r['source']) ?></td><td><?= $r['orders'] ?></td><td><?= e(money($r['sales'])) ?></td></tr><?php endforeach; ?>
        </table>

        <h2 class="h6 mt-4">Top products</h2>
        <table class="table table-sm bg-white small">
            <tr><th>Product</th><th>SKU</th><th>Qty</th><th>Sales</th></tr>
            <?php foreach ($topProducts as $r): ?><tr><td><?= e($r['product_name']) ?></td><td><?= e($r['sku']) ?></td><td><?= $r['qty'] ?></td><td><?= e(money($r['sales'])) ?></td></tr><?php endforeach; ?>
        </table>
    </div>
    <div class="col-lg-6">
        <h2 class="h6">By state (where RTO happens)</h2>
        <table class="table table-sm bg-white small">
            <tr><th>State</th><th>Orders</th><th>Delivered</th><th>RTO</th><th>RTO %</th><th>Sales</th></tr>
            <?php foreach ($byState as $r): ?>
                <tr class="<?= $r['orders'] >= 5 && $r['rto'] / $r['orders'] > 0.3 ? 'table-warning' : '' ?>">
                    <td><?= e($r['state']) ?></td><td><?= $r['orders'] ?></td><td><?= $r['delivered'] ?></td><td><?= $r['rto'] ?></td><td><?= $pct($r['rto'], $r['orders']) ?></td><td><?= e(money($r['sales'])) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
</div>
