<h1 class="h4 mb-3">RTO (returns from courier)</h1>
<p class="text-muted">When a parcel cannot be delivered, Delhivery sends it back. Stock is added back only when you confirm the parcel is physically with you.</p>

<form method="post" action="/rto/received">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">

    <table class="table table-bordered bg-white align-middle small">
        <tr><th><input type="checkbox" data-toggle-all="input[name='ids[]']" aria-label="Select all"></th><th>AWB</th><th>Order</th><th>Customer</th><th>Items</th><th>Courier status</th><th>RTO state</th></tr>
        <?php foreach ($returning as $s): ?>
            <tr>
                <td><input type="checkbox" name="ids[]" value="<?= $s['id'] ?>"></td>
                <td><?= e($s['awb_number']) ?></td>
                <td><a href="/orders/view?id=<?= $s['order_id'] ?>"><?= e($s['order_number']) ?></a></td>
                <td><?= e($s['shipping_name']) ?></td>
                <td><?= (int) $s['quantity'] ?></td>
                <td><?= e($s['status']) ?> <span class="text-muted"><?= e($s['last_scan_at'] ?? '') ?></span></td>
                <td><?= e($s['rto_status']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$returning): ?><tr><td colspan="7" class="text-muted">No parcels are returning.</td></tr><?php endif; ?>
    </table>

    <div class="row g-2 mb-4" style="max-width: 640px;">
        <div class="col-12"><textarea name="awbs" class="form-control" rows="2" placeholder="Or paste AWB numbers that arrived (separated by space, comma or new line)"></textarea></div>
        <div class="col-12"><button class="btn btn-primary" data-sel-action data-sel-label="Mark received">Mark received and restock</button></div>
    </div>
</form>

<h2 class="h6">Recently received</h2>
<table class="table table-sm bg-white">
    <tr><th>AWB</th><th>Order</th><th>Customer</th><th>Received</th></tr>
    <?php foreach ($received as $s): ?>
        <tr><td><?= e($s['awb_number']) ?></td><td><?= e($s['order_number']) ?></td><td><?= e($s['shipping_name']) ?></td><td><?= e($s['rto_received_at']) ?></td></tr>
    <?php endforeach; ?>
</table>
