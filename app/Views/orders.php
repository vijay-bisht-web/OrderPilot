<?php
// Builds the price breakdown, used by both the popup and the PDF invoice
$breakdown = function (array $order) use ($items, $company) {
    ?>
    <table class="table table-sm">
        <tr><th>Product</th><th class="text-end">Qty x Price</th><th class="text-end">Amount</th></tr>
        <?php foreach ($items[$order['id']] as $item): ?>
            <tr>
                <td><?= e($item['product_name']) ?><br><small class="text-muted"><?= e($item['sku']) ?></small></td>
                <td class="text-end"><?= $item['quantity'] ?> x ₹<?= number_format($item['unit_price'], 2) ?></td>
                <td class="text-end">₹<?= number_format($item['quantity'] * $item['unit_price'], 2) ?></td>
            </tr>
        <?php endforeach; ?>
        <tr><td colspan="2">Subtotal</td><td class="text-end">₹<?= number_format($order['subtotal'], 2) ?></td></tr>
        <tr><td colspan="2">Shipping</td><td class="text-end">+ ₹<?= number_format($order['shipping_charge'], 2) ?></td></tr>
        <tr><td colspan="2">Discount</td><td class="text-end">- ₹<?= number_format($order['discount'], 2) ?></td></tr>
        <?php if ($order['gst_amount'] > 0): ?>
            <tr><td colspan="2">GST <?= $order['prices_include_gst'] ? '(included in the amount)' : '' ?></td>
                <td class="text-end"><?= $order['prices_include_gst'] ? '' : '+ ' ?>₹<?= number_format($order['gst_amount'], 2) ?></td></tr>
        <?php endif; ?>
        <tr class="fw-bold"><td colspan="2">Final amount</td><td class="text-end">₹<?= number_format($order['total'], 2) ?></td></tr>
    </table>
    <?php
};
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h4 mb-0">Orders</h1>
    <div class="d-flex gap-2 align-items-center">
        <?php $lastSync = AutoSync::lastRun(); ?>
        <button type="button" class="btn btn-outline-primary btn-sm" id="syncNow" title="<?= $lastSync ? 'Last synced ' . date('H:i', $lastSync) : 'Not synced yet' ?>">
            <span class="sync-icon"><?= icon('refresh', 16) ?></span> <span class="sync-label">Sync now</span>
        </button>
        <?php $bulkType = 'orders'; require __DIR__ . '/partials/bulk_tools.php'; ?>
        <a href="/orders/new" class="btn btn-primary btn-sm"><?= icon('plus', 16) ?> New order</a>
    </div>
</div>

<form method="get" class="filters">
    <?= keepPer() ?>
    <div class="f q"><input name="q" class="form-control form-control-sm" placeholder="Order, customer, phone, AWB" value="<?= e($_GET['q'] ?? '') ?>"></div>
    <div class="f">
        <select name="status" class="form-select form-select-sm">
            <option value="">All statuses</option>
            <option value="dispatch" <?= ($_GET['status'] ?? '') === 'dispatch' ? 'selected' : '' ?>>waiting to ship</option>
            <?php foreach ($statuses as $status): ?>
                <option value="<?= $status ?>" <?= ($_GET['status'] ?? '') === $status ? 'selected' : '' ?>><?= $status ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="f">
        <select name="payment" class="form-select form-select-sm">
            <option value="">Payment</option>
            <option value="cod" <?= ($_GET['payment'] ?? '') === 'cod' ? 'selected' : '' ?>>COD</option>
            <option value="prepaid" <?= ($_GET['payment'] ?? '') === 'prepaid' ? 'selected' : '' ?>>Prepaid</option>
        </select>
    </div>
    <div class="f">
        <select name="source" class="form-select form-select-sm">
            <option value="">All sources</option>
            <?php foreach (['manual', 'shopify', 'woocommerce'] as $source): ?>
                <option value="<?= $source ?>" <?= ($_GET['source'] ?? '') === $source ? 'selected' : '' ?>><?= $source ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="f"><input type="date" name="from" class="form-control form-control-sm" value="<?= e($_GET['from'] ?? '') ?>" title="From date"></div>
    <div class="f"><input type="date" name="to" class="form-control form-control-sm" value="<?= e($_GET['to'] ?? '') ?>" title="To date"></div>
    <div class="act"><button class="btn btn-primary btn-sm">Filter</button><a href="/orders" class="btn btn-outline-secondary btn-sm">Clear</a></div>
</form>

<span id="selMeta" data-sel-total="<?= (int) $total ?>" data-sel-batch="50" hidden></span>
<form method="post" action="/shipments/bulk-create" id="bulkShip">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI']) ?>">
</form>

<div class="d-flex gap-2 mb-2">
    <button form="bulkShip" class="btn btn-outline-primary btn-sm" data-sel-action data-sel-label="Create shipments" <?= $delhiveryReady ? '' : 'disabled title="Connect Delhivery in Settings first"' ?>>Create Delhivery shipments for selected</button>
</div>

<table class="table table-bordered bg-white align-middle small">
    <tr>
        <th><input type="checkbox" data-toggle-all=".pick"></th>
        <th>Order</th><th>Customer</th><th>Total</th><th>Status</th><th>Date</th><th>AWB</th><th>Invoice</th>
    </tr>
    <?php foreach ($orders as $order): ?>
        <tr>
            <td>
                <?php if (in_array($order['status'], ['pending', 'confirmed', 'packed'], true) && !$order['active_shipments']): ?>
                    <input type="checkbox" class="pick" form="bulkShip" name="order_ids[]" value="<?= $order['id'] ?>">
                <?php endif; ?>
            </td>
            <td>
                <a href="/orders/view?id=<?= $order['id'] ?>"><?= e($order['order_number']) ?></a>
                <?php if ($order['source'] !== 'manual'): ?><span class="badge text-bg-light"><?= e($order['source']) ?></span><?php endif; ?>
            </td>
            <td><?= e($order['customer_name']) ?></td>
            <td>
                <button type="button" class="btn btn-link btn-sm p-0" data-bs-toggle="modal" data-bs-target="#price<?= $order['id'] ?>">
                    ₹<?= number_format($order['total'], 2) ?>
                </button>
                <span class="text-muted"><?= $order['payment_method'] === 'cod' ? 'COD' : 'Prepaid' ?></span>
            </td>
            <td>
                <?php if (in_array($order['status'], ['cancelled', 'returned'], true)): ?>
                    <span class="badge text-bg-<?= statusColour($order['status']) ?>"><?= e($order['status']) ?></span>
                <?php else: ?>
                    <form method="post" action="/orders/status" class="m-0">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="order_id" value="<?= $order['id'] ?>">
                        <input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI']) ?>">
                        <select name="status" class="form-select form-select-sm" data-autosubmit>
                            <?php foreach ($statuses as $status): ?>
                                <option value="<?= $status ?>" <?= $status === $order['status'] ? 'selected' : '' ?>><?= $status ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                <?php endif; ?>
            </td>
            <td><?= e($order['created_at']) ?></td>
            <td><?= e($order['awb_number'] ?? '') ?>
                <?php if (!empty($order['courier_stage'])): [$cl, $ct] = ShipmentService::STAGES[$order['courier_stage']]; ?><br><span class="badge text-bg-<?= $ct ?>"><?= e($cl) ?></span><?php endif; ?></td>
            <td><button type="button" class="btn btn-sm btn-outline-primary" data-invoice-id="<?= (int) $order['id'] ?>" data-invoice-number="<?= e($order['order_number']) ?>">PDF</button></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$orders): ?><tr><td colspan="8" class="text-muted">No orders match.</td></tr><?php endif; ?>
</table>

<?php require __DIR__ . '/partials/pager.php'; ?>

<?php foreach ($orders as $order): ?>
    <div class="modal fade" id="price<?= $order['id'] ?>" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h5"><?= e($order['order_number']) ?> price details</h2>
                    <button class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body"><?php $breakdown($order); ?></div>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<!-- Invoices used for PDF download. Kept off-screen, not display:none, because hidden elements make blank PDFs. -->
<div style="position: fixed; left: -10000px; top: 0; width: 760px;" aria-hidden="true">
    <?php foreach ($orders as $order): ?>
        <div id="invoice<?= $order['id'] ?>" class="p-4 bg-white">
            <img src="/assets/images/logo.png" alt="" style="max-height: 60px;">
            <h2 class="h5 mb-0"><?= e($company['name']) ?></h2>
            <p><?= e($company['address']) ?><br><?= e($company['phone']) ?></p>
            <hr>
            <p><strong>Invoice: <?= e($order['order_number']) ?></strong><br>
               Date: <?= date('d M Y', strtotime($order['created_at'])) ?><br>
               Payment: <?= $order['payment_method'] === 'cod' ? 'COD' : 'Prepaid' ?></p>
            <p><strong>Bill to:</strong><br>
               <?= e($order['shipping_name']) ?><br>
               <?= e($order['shipping_phone']) ?><br>
               <?= e($order['shipping_address']) ?><br>
               <?= e($order['shipping_city']) ?>, <?= e($order['shipping_state']) ?> - <?= e($order['shipping_pincode']) ?></p>
            <?php $breakdown($order); ?>
        </div>
    <?php endforeach; ?>
</div>

<script src="<?= asset('vendor/html2pdf/html2pdf.bundle.min.js') ?>"></script>
<script nonce="<?= nonce() ?>">
function downloadInvoice(id, number) {
    html2pdf()
        .set({ margin: 10, filename: number + '.pdf', html2canvas: { scale: 2 } })
        .from(document.getElementById('invoice' + id))
        .save();
}
document.addEventListener('click', function (e) {
    var button = e.target.closest('[data-invoice-id]');
    if (button) { downloadInvoice(button.dataset.invoiceId, button.dataset.invoiceNumber); }
});
</script>
