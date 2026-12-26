<form id="pimNewProduct" class="pim-form" method="post" action="/pim/product/new" novalidate>
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <div class="alert alert-danger" role="alert" hidden data-error></div>
    <div class="card card-body mb-3">
        <h2 class="h5 mb-3">1. Details</h2>
        <label class="form-label" for="npName">Product name</label>
        <input id="npName" name="name" class="form-control mb-3" maxlength="200" required>
        <label class="form-label" for="npDesc">Description</label>
        <textarea id="npDesc" name="description" class="form-control" rows="4"></textarea>
    </div>
    <div class="card card-body mb-3">
        <h2 class="h5 mb-1">2. Pictures</h2>
        <p class="small text-secondary">The first one becomes the main picture.</p>
        <label class="pim-drop" data-drop>
            <?= icon('plus', 26) ?><strong>Drop pictures here or tap to choose</strong><span class="small">JPG, PNG or WEBP</span>
            <input type="file" accept="image/jpeg,image/png,image/webp" multiple data-files>
        </label>
        <div class="pim-previews" data-previews></div>
    </div>
    <div class="card card-body mb-3">
        <h2 class="h5 mb-1">3. Variants</h2>
        <p class="small text-secondary">One row for each size or colour. SKU and price are required.</p>
        <div data-variants>
            <div class="pim-variant-row">
                <label>SKU<input class="form-control" name="variants[0][sku]" maxlength="100"></label>
                <label>Size<input class="form-control" name="variants[0][size]" maxlength="50"></label>
                <label>Colour<input class="form-control" name="variants[0][colour]" maxlength="50"></label>
                <label>Price ₹<input class="form-control" name="variants[0][price]" type="number" min="0" step="0.01"></label>
                <label>GST %<input class="form-control" name="variants[0][gst_percent]" type="number" min="0" max="100" step="0.01"></label>
                <label>Stock<input class="form-control" name="variants[0][stock]" type="number" min="0" step="1"></label>
            </div>
        </div>
        <button type="button" class="btn btn-outline-primary btn-sm align-self-start mt-2" data-add-variant><?= icon('plus', 14) ?> Add another variant</button>
    </div>
    <button class="btn btn-primary" data-save><?= icon('check', 16) ?> Save product</button>
</form>
