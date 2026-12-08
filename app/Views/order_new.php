<h1 class="h4 mb-4">New order</h1>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<form method="post" action="/orders" class="card card-body">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">

    <label class="form-label">Customer</label>
    <select name="customer_id" class="form-select mb-3" required>
        <option value="">Select customer</option>
        <?php foreach ($customers as $customer): ?>
            <option value="<?= $customer['id'] ?>"><?= e($customer['name']) ?> (<?= e($customer['phone']) ?>)</option>
        <?php endforeach; ?>
    </select>

    <label class="form-label">Products</label>
    <?php for ($row = 0; $row < 3; $row++): ?>
        <div class="row g-2 mb-2">
            <div class="col-9">
                <select name="variant_id[]" class="form-select">
                    <option value="">Select product</option>
                    <?php foreach ($variants as $variant): ?>
                        <option value="<?= $variant['id'] ?>">
                            <?= e($variant['product_name'] . ' | ' . $variant['sku'] . ' | ' . $variant['size']) ?>
                            | ₹<?= $variant['price'] ?> (stock <?= $variant['stock'] ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-3"><input type="number" name="quantity[]" class="form-control" min="1" value="1"></div>
        </div>
    <?php endfor; ?>

    <label class="form-label mt-3">Payment</label>
    <select name="method" class="form-select mb-3">
        <option value="cod">COD</option>
        <option value="prepaid">Prepaid</option>
    </select>

    <label class="form-label">Shipping charge</label>
    <input type="number" step="0.01" min="0" name="shipping_charge" value="0" class="form-control mb-3">

    <label class="form-label">Discount</label>
    <input type="number" step="0.01" min="0" name="discount" value="0" class="form-control mb-3">

    <button class="btn btn-primary align-self-start">Create order</button>
</form>
