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
            <tr><td colspan="2">GST <?= $company['prices_include_gst'] ? '(included in the amount)' : '' ?></td>
                <td class="text-end"><?= $company['prices_include_gst'] ? '' : '+ ' ?>₹<?= number_format($order['gst_amount'], 2) ?></td></tr>
        <?php endif; ?>
        <tr class="fw-bold"><td colspan="2">Final amount</td><td class="text-end">₹<?= number_format($order['total'], 2) ?></td></tr>
    </table>
    <?php
};
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h4 mb-0">Orders</h1>
    <div class="d-flex gap-2">
        <a href="/import" class="btn btn-outline-primary">Bulk import</a>
        <a href="/orders/export" class="btn btn-outline-success">Export CSV</a>
        <a href="/orders/new" class="btn btn-primary">New order</a>
    </div>
</div>

<div class="row g-3">
    <div class="col-12">
        <table class="table table-bordered bg-white">
            <tr><th>Order</th><th>Customer</th><th>Total</th><th>Status</th><th>Date</th><th>Invoice</th></tr>
            <?php foreach ($orders as $order): ?>
                <tr>
                    <td><?= e($order['order_number']) ?></td>
                    <td><?= e($order['customer_name']) ?></td>
                    <td>
                        <button class="btn btn-link p-0" data-bs-toggle="modal" data-bs-target="#price<?= $order['id'] ?>">
                            ₹<?= number_format($order['total'], 2) ?>
                        </button>
                    </td>
                    <td>
                        <?php if (in_array($order['status'], ['cancelled', 'returned'], true)): ?>
                            <span class="badge text-bg-secondary"><?= e($order['status']) ?></span>
                        <?php else: ?>
                            <form method="post" action="/orders/status" class="m-0">
                                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                                <input type="hidden" name="order_id" value="<?= $order['id'] ?>">
                                <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                                    <?php foreach ($statuses as $status): ?>
                                        <option value="<?= $status ?>" <?= $status === $order['status'] ? 'selected' : '' ?>><?= $status ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                        <?php endif; ?>
                    </td>
                    <td><?= e($order['created_at']) ?></td>
                    <td><button class="btn btn-sm btn-outline-primary" onclick="downloadInvoice(<?= $order['id'] ?>, '<?= e($order['order_number']) ?>')">PDF</button></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
</div>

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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/html2pdf.js@0.14.0/dist/html2pdf.bundle.min.js"></script>
<script>
function downloadInvoice(id, number) {
    html2pdf()
        .set({ margin: 10, filename: number + '.pdf', html2canvas: { scale: 2 } })
        .from(document.getElementById('invoice' + id))
        .save();
}
</script>
