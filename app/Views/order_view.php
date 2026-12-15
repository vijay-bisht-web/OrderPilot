<?php
$active = null;
foreach ($shipments as $shipment) {
    if ($shipment['cancelled_at'] === null && $shipment['delivered_at'] === null && $shipment['rto_status'] === 'none') {
        $active = $shipment;
        break;
    }
}
$back = $_SERVER['REQUEST_URI'];
$latest = $shipments[0] ?? null;
?>
<div class="d-flex justify-content-between align-items-start mb-3">
    <div>
        <a href="/orders" class="small">&larr; Orders</a>
        <h1 class="h4 mb-0"><?= e($order['order_number']) ?>
            <span class="badge text-bg-<?= statusColour($order['status']) ?> fs-6"><?= e($order['status']) ?></span>
            <?php if ($order['source'] !== 'manual'): ?><span class="badge text-bg-light fs-6"><?= e($order['source']) ?> <?= e($order['external_ref'] ?? '') ?></span><?php endif; ?>
        </h1>
        <div class="text-muted small">Placed <?= e($order['created_at']) ?></div>
    </div>
    <?php if (!in_array($order['status'], ['cancelled', 'returned'], true)): ?>
        <form method="post" action="/orders/status" class="d-flex gap-2">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <input type="hidden" name="order_id" value="<?= $order['id'] ?>">
            <input type="hidden" name="back" value="<?= e($back) ?>">
            <select name="status" class="form-select form-select-sm">
                <?php foreach ($statuses as $status): ?>
                    <option value="<?= $status ?>" <?= $status === $order['status'] ? 'selected' : '' ?>><?= $status ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-sm btn-outline-primary">Update</button>
        </form>
    <?php endif; ?>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6">Items</h2>
            <table class="table table-sm mb-2">
                <tr><th>Product</th><th class="text-end">Qty x Price</th><th class="text-end">Amount</th></tr>
                <?php foreach ($items as $item): ?>
                    <tr><td><?= e($item['product_name']) ?><br><small class="text-muted"><?= e($item['sku']) ?></small></td>
                        <td class="text-end"><?= $item['quantity'] ?> x <?= e(money($item['unit_price'])) ?></td>
                        <td class="text-end"><?= e(money($item['quantity'] * $item['unit_price'])) ?></td></tr>
                <?php endforeach; ?>
                <tr><td colspan="2">Subtotal</td><td class="text-end"><?= e(money($order['subtotal'])) ?></td></tr>
                <tr><td colspan="2">Shipping</td><td class="text-end">+ <?= e(money($order['shipping_charge'])) ?></td></tr>
                <tr><td colspan="2">Discount</td><td class="text-end">- <?= e(money($order['discount'])) ?></td></tr>
                <?php if ($order['gst_amount'] > 0): ?>
                    <tr><td colspan="2">GST <?= $order['prices_include_gst'] ? '(included)' : '' ?></td><td class="text-end"><?= $order['prices_include_gst'] ? '' : '+ ' ?><?= e(money($order['gst_amount'])) ?></td></tr>
                <?php endif; ?>
                <tr class="fw-bold"><td colspan="2">Final amount</td><td class="text-end"><?= e(money($order['total'])) ?></td></tr>
                <?php if ($refunded > 0): ?><tr class="text-danger"><td colspan="2">Refunded</td><td class="text-end">- <?= e(money($refunded)) ?></td></tr><?php endif; ?>
            </table>
            <?php if ($order['notes']): ?><p class="small text-muted mb-0">Note: <?= e($order['notes']) ?></p><?php endif; ?>
        </div></div>

        <div class="card mb-3"><div class="card-body">
            <h2 class="h6">Shipment</h2>
            <?php if ($latest): ?>
                <p class="mb-1">
                    AWB <a href="<?= e(str_replace('{awb}', rawurlencode((string) $latest['awb_number']), $trackUrl)) ?>" target="_blank" rel="noopener"><strong><?= e($latest['awb_number']) ?></strong></a>
                    · <?= e($latest['status']) ?>
                    <?php if ($latest['cancelled_at']): ?><span class="badge text-bg-secondary">cancelled</span><?php endif; ?>
                    <?php if ($latest['rto_status'] !== 'none'): ?><span class="badge text-bg-danger">RTO <?= e($latest['rto_status']) ?></span><?php endif; ?>
                </p>
                <p class="small text-muted mb-2"><?= e($latest['last_location'] ?? '') ?> <?= e($latest['last_scan_at'] ?? '') ?> <?= e($latest['last_instructions'] ?? '') ?></p>
                <div class="d-flex gap-2 mb-3">
                    <form method="post" action="/shipments/track"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="id" value="<?= $latest['id'] ?>"><input type="hidden" name="back" value="<?= e($back) ?>"><button class="btn btn-sm btn-outline-secondary">Refresh tracking</button></form>
                    <a class="btn btn-sm btn-outline-secondary" target="_blank" href="/shipments/label?ids=<?= $latest['id'] ?>">Print label</a>
                    <?php if ($active): ?>
                        <form method="post" action="/shipments/cancel" data-confirm="Cancel this shipment at Delhivery?"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="id" value="<?= $active['id'] ?>"><input type="hidden" name="back" value="<?= e($back) ?>"><button class="btn btn-sm btn-outline-danger">Cancel shipment</button></form>
                    <?php endif; ?>
                </div>
                <?php if ($scans): ?>
                    <table class="table table-sm small mb-0">
                        <?php foreach ($scans as $scan): ?>
                            <tr><td class="text-nowrap"><?= e($scan['scanned_at']) ?></td><td><?= e($scan['status']) ?></td><td><?= e($scan['location']) ?></td><td class="text-muted"><?= e($scan['instructions'] ?? '') ?></td></tr>
                        <?php endforeach; ?>
                    </table>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (!$active && in_array($order['status'], ['pending', 'confirmed', 'packed'], true)): ?>
                <div class="d-flex gap-2 align-items-center">
                    <form method="post" action="/shipments/create">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="order_id" value="<?= $order['id'] ?>">
                        <input type="hidden" name="back" value="<?= e($back) ?>">
                        <button class="btn btn-primary btn-sm" <?= $delhivery ? '' : 'disabled' ?>>Create Delhivery shipment</button>
                    </form>
                    <button class="btn btn-outline-secondary btn-sm" type="button" id="pinCheck" <?= $delhivery ? '' : 'disabled' ?>>Check pincode <?= e($order['shipping_pincode']) ?></button>
                    <span class="small" id="pinResult"></span>
                </div>
                <?php if (!$delhivery): ?><div class="form-text">Connect Delhivery under Settings to ship from here.</div><?php endif; ?>
            <?php elseif (!$latest): ?>
                <p class="text-muted small mb-0">No shipment for this order.</p>
            <?php endif; ?>
        </div></div>
    </div>

    <div class="col-lg-5">
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6">Customer</h2>
            <?= e($order['shipping_name']) ?><br>
            <?= e($order['shipping_phone']) ?><br>
            <?= e($order['shipping_address']) ?><br>
            <?= e($order['shipping_city']) ?>, <?= e($order['shipping_state']) ?> - <?= e($order['shipping_pincode']) ?>
        </div></div>

        <div class="card mb-3"><div class="card-body">
            <h2 class="h6">Payment</h2>
            <?php foreach ($payments as $payment): ?>
                <?= $payment['method'] === 'cod' ? 'COD' : 'Prepaid' ?> · <?= e(money($payment['amount'])) ?> ·
                <span class="badge text-bg-<?= $payment['status'] === 'paid' ? 'success' : ($payment['status'] === 'refunded' ? 'danger' : 'warning') ?>"><?= e($payment['status']) ?></span>
                <?php if ($payment['transaction_id']): ?><br><small class="text-muted">Txn <?= e($payment['transaction_id']) ?></small><?php endif; ?>
                <?php if ($payment['method'] === 'cod' && $payment['status'] === 'paid'): ?><br><small class="text-muted"><?= $payment['remitted_at'] ? 'Remitted ' . e($payment['remitted_at']) : 'Waiting for Delhivery remittance' ?></small><?php endif; ?>
                <?php if ($payment['method'] === 'prepaid' && $payment['status'] === 'pending'): ?>
                    <form method="post" action="/payments/mark-paid" class="d-flex gap-2 mt-2">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="payment_id" value="<?= $payment['id'] ?>">
                        <input type="hidden" name="back" value="<?= e($back) ?>">
                        <input name="transaction_id" class="form-control form-control-sm" placeholder="Transaction id">
                        <button class="btn btn-sm btn-outline-success text-nowrap">Mark paid</button>
                    </form>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if ($refunds): ?>
                <hr><div class="small">
                    <?php foreach ($refunds as $refund): ?>
                        Refund <?= e(money($refund['amount'])) ?> on <?= e(substr($refund['refunded_at'], 0, 10)) ?> <?= e($refund['method'] ?? '') ?> <?= e($refund['reference'] ?? '') ?><br>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($order['status'] === 'delivered' && !$returns): ?>
                <form method="post" action="/returns/create" class="mt-3 d-flex gap-2">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="order_id" value="<?= $order['id'] ?>">
                    <input name="reason" class="form-control form-control-sm" placeholder="Return reason">
                    <button class="btn btn-sm btn-outline-danger text-nowrap">Start return</button>
                </form>
            <?php endif; ?>
            <?php foreach ($returns as $return): ?>
                <div class="small mt-2">Return #<?= $return['id'] ?>: <strong><?= e($return['status']) ?></strong> <?= e($return['reason'] ?? '') ?> · <a href="/returns">manage</a></div>
            <?php endforeach; ?>
        </div></div>

        <div class="card"><div class="card-body">
            <h2 class="h6">History</h2>
            <table class="table table-sm small mb-0">
                <?php foreach ($history as $h): ?>
                    <tr><td class="text-nowrap"><?= e($h['created_at']) ?></td>
                        <td><?= e($h['old_status'] ?? 'new') ?> &rarr; <?= e($h['new_status']) ?><br><span class="text-muted"><?= e($h['note'] ?? '') ?> <?= $h['admin_name'] ? '· ' . e($h['admin_name']) : '' ?></span></td></tr>
                <?php endforeach; ?>
            </table>
        </div></div>
    </div>
</div>

<script nonce="<?= nonce() ?>">
document.getElementById('pinCheck')?.addEventListener('click', async () => {
    const result = document.getElementById('pinResult');
    result.textContent = 'Checking...';
    try {
        const response = await fetch('/shipments/pincode?pin=<?= e($order['shipping_pincode']) ?>');
        const data = await response.json();
        if (!data.ok) { result.textContent = data.error; return; }
        result.textContent = !data.serviceable ? 'Not serviceable' :
            'Serviceable. COD: ' + (data.cod ? 'yes' : 'no') + ', Prepaid: ' + (data.prepaid ? 'yes' : 'no');
    } catch (error) { result.textContent = 'Could not check.'; }
});
</script>
