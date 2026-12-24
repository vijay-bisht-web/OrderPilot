<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1 class="h4 mb-0">Payments</h1>
    <div class="d-flex gap-2">
        <a href="/payments/remittances" class="btn btn-outline-secondary btn-sm">Remittances</a>
        <form method="post" action="/payments/sync" data-confirm="Read the last 14 days of shipments from Delhivery now? This can take a minute.">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <button class="btn btn-primary btn-sm">Sync Delhivery shipments</button>
        </form>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="card"><div class="card-body">
        <div class="text-muted">COD waiting from Delhivery</div>
        <div class="fs-3 fw-bold"><?= e(money(array_sum(array_column($codDue, 'amount')))) ?></div>
        <div class="small text-muted"><?= count($codDue) ?> delivered order(s)</div>
    </div></div></div>
    <div class="col-md-4"><div class="card"><div class="card-body">
        <div class="text-muted">Refunds to send</div>
        <div class="fs-3 fw-bold"><?= e(money(array_sum(array_column($refundsDue, 'due')))) ?></div>
        <div class="small text-muted"><?= count($refundsDue) ?> order(s) &middot; <a href="/returns">Returns and refunds</a></div>
    </div></div></div>
    <div class="col-md-4"><div class="card"><div class="card-body">
        <div class="text-muted">Prepaid not yet confirmed</div>
        <div class="fs-3 fw-bold"><?= count($prepaidPending) ?></div>
    </div></div></div>
</div>

<div class="card mb-4"><div class="card-body">
    <h2 class="h6">Upload COD remittance</h2>
    <p class="small text-muted mb-2">Download the remittance report from your Delhivery panel and save it as CSV with these columns: <code>awb, amount</code> and optionally <code>utr, date</code> (YYYY-MM-DD). Delhivery's own column names (Waybill, COD Amount, Remittance Date, Transaction ID) work too, and you can pick several files at once. Rows are matched to orders by AWB; remittances still marked Pending are ignored.</p>
    <form method="post" action="/payments/remittance" enctype="multipart/form-data" class="d-flex gap-2 align-items-center">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="file" name="file[]" accept=".csv" multiple class="form-control form-control-sm" style="max-width: 320px;" required>
        <input name="remittance_number" class="form-control form-control-sm" style="max-width: 220px;" placeholder="Remittance no. (optional)">
        <button class="btn btn-primary btn-sm">Upload</button>
        <a href="/payments/remittance-template" class="btn btn-outline-secondary btn-sm">Template</a>
    </form>
    <hr class="my-3">
    <h3 class="h6">Already received the money for older orders?</h3>
    <p class="small text-muted mb-2">Marks every COD order delivered up to this date as received. Use it for history that Delhivery already paid; upload CSVs for recent weeks so the amounts are checked.</p>
    <form method="post" action="/payments/settle" class="d-flex gap-2 align-items-center" data-confirm="Mark all COD orders delivered up to that date as money received? This cannot be undone from this page.">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="date" name="until" class="form-control form-control-sm" style="max-width: 180px;" required>
        <button class="btn btn-outline-primary btn-sm">Mark as received</button>
    </form>
</div></div>

<?php if ($mismatches): ?>
    <h2 class="h6">Needs your check</h2>
    <table class="table table-bordered bg-white table-sm small">
        <tr><th>AWB</th><th>Order</th><th>Received</th><th>Expected</th><th>Result</th><th></th></tr>
        <?php foreach ($mismatches as $r): ?>
            <tr>
                <td><?= e($r['awb_number']) ?></td>
                <td><?= e($r['order_number'] ?? '-') ?></td>
                <td><?= e(money($r['amount'])) ?></td>
                <td><?= $r['expected_amount'] !== null ? e(money($r['expected_amount'])) : '-' ?></td>
                <td><?= $r['match_status'] === 'unknown_awb' ? 'AWB not in OrderPilot' : 'Amount differs' ?></td>
                <td><?php if ($r['match_status'] === 'amount_mismatch'): ?>
                    <form method="post" action="/payments/accept"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-outline-success">Accept amount</button></form>
                <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<h2 class="h6">COD delivered, money not received yet</h2>
<table class="table table-bordered bg-white table-sm small">
    <tr><th>Order</th><th>Customer</th><th>AWB</th><th>Delivered</th><th>Days waiting</th><th class="text-end">Amount</th></tr>
    <?php foreach ($codDue as $r): ?>
        <tr class="<?= (int) $r['days_waiting'] > 10 ? 'table-warning' : '' ?>">
            <td><a href="/orders/view?id=<?= $r['order_id'] ?>"><?= e($r['order_number']) ?></a></td>
            <td><?= e($r['shipping_name']) ?></td><td><?= e($r['awb_number'] ?? '') ?></td>
            <td><?= e(substr((string) $r['delivered_at'], 0, 10)) ?></td><td><?= (int) $r['days_waiting'] ?></td>
            <td class="text-end"><?= e(money($r['amount'])) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$codDue): ?><tr><td colspan="6" class="text-muted">Nothing waiting.</td></tr><?php endif; ?>
</table>

<?php if ($prepaidPending): ?>
    <h2 class="h6 mt-4">Prepaid orders waiting for payment confirmation</h2>
    <table class="table table-bordered bg-white table-sm small">
        <tr><th>Order</th><th>Date</th><th>Amount</th><th></th></tr>
        <?php foreach ($prepaidPending as $r): ?>
            <tr>
                <td><a href="/orders/view?id=<?= $r['order_id'] ?>"><?= e($r['order_number']) ?></a></td>
                <td><?= e(substr($r['created_at'], 0, 10)) ?></td><td><?= e(money($r['amount'])) ?></td>
                <td>
                    <form method="post" action="/payments/mark-paid" class="d-flex gap-2">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="payment_id" value="<?= $r['payment_id'] ?>">
                        <input name="transaction_id" class="form-control form-control-sm" placeholder="Transaction id">
                        <button class="btn btn-sm btn-outline-success text-nowrap">Mark paid</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<?php if ($recent): ?>
    <h2 class="h6 mt-4">Recent remittances</h2>
    <table class="table table-sm bg-white small">
        <tr><th>AWB</th><th>Order</th><th>Amount</th><th>UTR</th><th>Date</th><th>Result</th></tr>
        <?php foreach ($recent as $r): ?>
            <tr><td><?= e($r['awb_number']) ?></td><td><?= e($r['order_number'] ?? '') ?></td><td><?= e(money($r['amount'])) ?></td><td><?= e($r['utr'] ?? '') ?></td><td><?= e($r['remitted_on'] ?? '') ?></td><td><?= e($r['match_status']) ?></td></tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>
