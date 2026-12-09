<a href="/products">&larr; Back to products</a>
<h1 class="h4 my-3"><?= e($product['name']) ?>: variants</h1>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<form method="post" action="/products/variants" class="card card-body mb-4">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input type="hidden" name="product_id" value="<?= $product['id'] ?>">
    <div class="row g-2">
        <div class="col-md-2"><input name="sku" class="form-control" placeholder="SKU" maxlength="100" required></div>
        <div class="col-md-2"><input name="size" class="form-control" placeholder="Size" maxlength="50"></div>
        <div class="col-md-2"><input name="colour" class="form-control" placeholder="Colour" maxlength="50"></div>
        <div class="col-md-2"><input type="number" step="0.01" min="0" name="price" class="form-control" placeholder="Price" required></div>
        <div class="col-md-2"><input type="number" step="0.01" min="0" max="100" name="gst_percent" class="form-control" placeholder="GST %" value="0"></div>
        <div class="col-md-2"><input type="number" min="0" name="stock" class="form-control" placeholder="Stock" required></div>
        <div class="col-12"><button class="btn btn-primary">Add variant</button></div>
    </div>
</form>

<table class="table table-bordered bg-white">
    <tr><th>SKU</th><th>Size</th><th>Colour</th><th>Price</th><th>GST %</th><th>Stock</th></tr>
    <?php foreach ($variants as $variant): ?>
        <tr>
            <td><?= e($variant['sku']) ?></td>
            <td><?= e($variant['size']) ?></td>
            <td><?= e($variant['colour']) ?></td>
            <td>₹<?= number_format($variant['price'], 2) ?></td>
            <td><?= rtrim(rtrim($variant['gst_percent'], '0'), '.') ?>%</td>
            <td><?= $variant['stock'] ?></td>
        </tr>
    <?php endforeach; ?>
</table>