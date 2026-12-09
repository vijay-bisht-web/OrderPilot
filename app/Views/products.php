<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h4 mb-0">Products</h1>
    <div class="d-flex gap-2">
        <a href="/import" class="btn btn-outline-primary btn-sm">Bulk import</a>
        <a href="/products/export" class="btn btn-outline-success btn-sm">Export CSV</a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<form method="post" action="/products" class="card card-body mb-4">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input name="name" class="form-control mb-2" placeholder="Product name" maxlength="200" required>
    <textarea name="description" class="form-control mb-2" placeholder="Description (optional)"></textarea>
    <button class="btn btn-primary align-self-start">Add product</button>
</form>

<table class="table table-bordered bg-white">
    <tr><th>Name</th><th>Description</th><th>Variants</th></tr>
    <?php foreach ($products as $product): ?>
        <tr>
            <td><a href="/products/variants?id=<?= $product['id'] ?>"><?= e($product['name']) ?></a></td>
            <td><?= e($product['description']) ?></td>
            <td><?= $product['variants'] ?></td>
        </tr>
    <?php endforeach; ?>
</table>