<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h4 mb-0">Import and export</h1>
</div>

<?php if ($errors): ?>
    <div class="card border-danger mb-4">
        <div class="card-header text-danger">Problems found (nothing was saved)</div>
        <ul class="list-group list-group-flush">
            <?php foreach ($errors as $problem): ?>
                <li class="list-group-item"><?= e($problem) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php
$cards = [
    'products'  => ['Products', 'One row per variant. Rows with the same product_name become one product with several variants. SKUs must be new.', '/products/export'],
    'customers' => ['Customers', 'Customers whose phone number already exists are skipped.', '/customers/export'],
    'orders'    => ['Orders', 'One row per product in an order; rows with the same order_ref become one order. Customers and SKUs must already exist. Prices come from the product list and stock is reduced.', null],
];
?>

<div class="row g-3 mb-4">
    <?php foreach ($cards as $type => [$title, $help, $exportUrl]): ?>
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-body d-flex flex-column">
                    <h2 class="h5"><?= $title ?></h2>
                    <p class="text-muted small"><?= e($help) ?></p>
                    <p class="small mb-3">Columns: <code><?= e(implode(', ', $templates[$type]['header'])) ?></code></p>

                    <form method="post" action="/import" enctype="multipart/form-data" class="mt-auto">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="type" value="<?= $type ?>">
                        <input type="file" name="file" accept=".csv" class="form-control mb-2" required>
                        <button class="btn btn-primary btn-sm">Upload <?= strtolower($title) ?></button>
                        <a href="/import/template?type=<?= $type ?>" class="btn btn-outline-secondary btn-sm">Download template</a>
                        <?php if ($exportUrl): ?>
                            <a href="<?= $exportUrl ?>" class="btn btn-outline-success btn-sm">Export all</a>
                        <?php endif; ?>
                    </form>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="card card-body">
    <h2 class="h5">Download orders report</h2>
    <p class="text-muted small mb-3">
        Order number, order, dispatch, delivered and RTO dates, products, quantity, prices, discount, GST,
        final amount, payment, address, city, state and pincode. Leave the dates empty for all orders.
    </p>
    <form method="get" action="/orders/export" class="row g-2 align-items-end">
        <div class="col-auto">
            <label class="form-label small mb-0">From</label>
            <input type="date" name="from" class="form-control">
        </div>
        <div class="col-auto">
            <label class="form-label small mb-0">To</label>
            <input type="date" name="to" class="form-control">
        </div>
        <div class="col-auto"><button class="btn btn-success">Download CSV</button></div>
    </form>
</div>
