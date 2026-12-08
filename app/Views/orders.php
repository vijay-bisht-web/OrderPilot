<?php
// Builds the price breakdown, used by both the popup and the invoice
$breakdown = function (array $order) use ($items) {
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
        <tr class="fw-bold"><td colspan="2">Final amount</td><td class="text-end">₹<?= number_format($order['total'], 2) ?></td></tr>
    </table>
    <?php
};
?>

<style>
@media print {
    body * { visibility: hidden; }
    #invoice, #invoice * { visibility: visible; }
    #invoice { position: absolute; top: 0; left: 0; width: 100%; }
}
</style>

<div class="d-flex justify-content-between mb-4">
    <h1 class="h4">Orders</h1>
    <a href="/orders/new" class="btn btn-primary">New order</a>
</div>

<div class="row g-3">
    <div class="col-xl-7">
        <table class="table table-bordered bg-white">
            <tr><th>Order</th><th>Customer</th><th>Total</th><th>Status</th><th>Date</th></tr>
            <?php foreach ($orders as $order): ?>
                <tr>
                    <td><a href="/orders?invoice=<?= $order['id'] ?>"><?= e($order['order_number']) ?></a></td>
                    <td><?= e($order['customer_name']) ?></td>
                    <td>
                        <button class="btn btn-link p-0" data-bs-toggle="modal" data-bs-target="#price<?= $order['id'] ?>">
                            ₹<?= number_format($order['total'], 2) ?>
                        </button>
                    </td>
                    <td><?= e($order['status']) ?></td>
                    <td><?= e($order['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>

    <?php if ($selected): ?>
        <div class="col-xl-5">
            <div class="card card-body" id="invoice">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <?php if (file_exists(__DIR__ . '/../../public/assets/images/logo.png')): ?>
                        <img src="/assets/images/logo.png" alt="Logo" style="max-height: 60px;">
                    <?php endif; ?>
                    <div>
                        <div class="h5 mb-0"><?= e($company['name']) ?></div>
                        <small><?= e($company['address']) ?><br><?= e($company['phone']) ?></small>
                    </div>
                </div>
                <hr class="mt-0">
                <p class="mb-2">
                    <strong>Invoice: <?= e($selected['order_number']) ?></strong><br>
                    Date: <?= date('d M Y', strtotime($selected['created_at'])) ?><br>
                    Payment: <?= $selected['payment_method'] === 'cod' ? 'COD' : 'Prepaid' ?>
                </p>
                <p>
                    <strong>Bill to:</strong><br>
                    <?= e($selected['shipping_name']) ?><br>
                    <?= e($selected['shipping_phone']) ?><br>
                    <?= e($selected['shipping_address']) ?><br>
                    <?= e($selected['shipping_city']) ?>, <?= e($selected['shipping_state']) ?> - <?= e($selected['shipping_pincode']) ?>
                </p>
                <?php $breakdown($selected); ?>
                <button class="btn btn-outline-primary d-print-none" onclick="window.print()">Print / Save PDF</button>
            </div>
        </div>
    <?php endif; ?>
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>