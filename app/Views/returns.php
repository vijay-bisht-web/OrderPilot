<h1 class="h4 mb-3">Returns and refunds</h1>

<h2 class="h6">Refunds to send (<?= count($refundsDue) ?>)</h2>
<table class="table table-bordered bg-white table-sm small">
    <tr><th>Order</th><th>Customer</th><th>Order status</th><th>Paid by</th><th>Still due</th><th>Record refund</th></tr>
    <?php foreach ($refundsDue as $r): ?>
        <tr>
            <td><a href="/orders/view?id=<?= $r['order_id'] ?>"><?= e($r['order_number']) ?></a></td>
            <td><?= e($r['shipping_name']) ?></td><td><?= e($r['status']) ?></td>
            <td><?= $r['method'] === 'cod' ? 'COD' : 'Prepaid' ?></td><td><?= e(money($r['due'])) ?></td>
            <td>
                <form method="post" action="/refunds/create" class="d-flex gap-1">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="order_id" value="<?= $r['order_id'] ?>">
                    <input type="number" step="0.01" min="0.01" max="<?= e((string) $r['due']) ?>" name="amount" class="form-control form-control-sm" style="width: 100px;" value="<?= e(number_format((float) $r['due'], 2, '.', '')) ?>">
                    <input name="method" class="form-control form-control-sm" style="width: 90px;" placeholder="UPI/bank">
                    <input name="reference" class="form-control form-control-sm" style="width: 120px;" placeholder="Reference">
                    <button class="btn btn-sm btn-outline-primary">Record</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$refundsDue): ?><tr><td colspan="6" class="text-muted">No refunds are due.</td></tr><?php endif; ?>
</table>

<h2 class="h6 mt-4">Customer returns</h2>
<table class="table table-bordered bg-white table-sm small">
    <tr><th>#</th><th>Order</th><th>Customer</th><th>Reason</th><th>Status</th><th>Created</th><th></th></tr>
    <?php foreach ($returns as $r): ?>
        <tr>
            <td><?= $r['id'] ?></td>
            <td><a href="/orders/view?id=<?= $r['order_id'] ?>"><?= e($r['order_number']) ?></a></td>
            <td><?= e($r['shipping_name']) ?></td><td><?= e($r['reason'] ?? '') ?></td>
            <td><?= e($r['status']) ?><?= $r['restocked'] ? ' (restocked)' : '' ?></td><td><?= e(substr($r['created_at'], 0, 10)) ?></td>
            <td class="text-nowrap">
                <?php if (in_array($r['status'], ['requested', 'approved'], true)): ?>
                    <?php foreach (($r['status'] === 'requested' ? ['approved' => 'Approve', 'rejected' => 'Reject', 'received' => 'Received'] : ['received' => 'Mark received', 'rejected' => 'Reject']) as $to => $label): ?>
                        <form method="post" action="/returns/status" class="d-inline">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                            <input type="hidden" name="id" value="<?= $r['id'] ?>">
                            <input type="hidden" name="status" value="<?= $to ?>">
                            <button class="btn btn-sm btn-outline-<?= $to === 'rejected' ? 'danger' : 'primary' ?>"><?= $label ?></button>
                        </form>
                    <?php endforeach; ?>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$returns): ?><tr><td colspan="7" class="text-muted">No returns yet. Start one from a delivered order's page.</td></tr><?php endif; ?>
</table>

<h2 class="h6 mt-4">Refund history</h2>
<table class="table table-sm bg-white small">
    <tr><th>Date</th><th>Order</th><th>Amount</th><th>Method</th><th>Reference</th></tr>
    <?php foreach ($refunds as $f): ?>
        <tr><td><?= e(substr($f['refunded_at'], 0, 10)) ?></td><td><?= e($f['order_number']) ?></td><td><?= e(money($f['amount'])) ?></td><td><?= e($f['method'] ?? '') ?></td><td><?= e($f['reference'] ?? '') ?></td></tr>
    <?php endforeach; ?>
</table>
