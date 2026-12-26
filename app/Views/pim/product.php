<?php $missingNote = static fn ($v) => trim((string) $v) === '' ? '<span class="pim-pill warn ms-2">Missing</span>' : ''; ?>
<div class="card card-body mb-3">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h2 class="h5 mb-0">Pictures</h2>
        <span class="small text-secondary"><?= $product['shopify_product_id'] ? 'Uploaded pictures stay in the PIM; they are not sent to Shopify.' : '' ?></span>
    </div>
    <div class="pim-gallery">
        <?php if ($product['image_url'] && str_starts_with($product['image_url'], 'https://')): ?>
            <figure><img src="<?= e($product['image_url']) ?>" alt=""><figcaption><span class="pim-pill good">Main · Shopify</span></figcaption></figure>
        <?php endif; ?>
        <?php foreach ($images as $image): ?>
            <?php $src = '/pim/image?id=' . (int) $image['id']; ?>
            <figure>
                <img src="<?= $src ?>" alt="">
                <figcaption>
                    <form method="post" action="/pim/product/image-action" class="d-flex gap-1 justify-content-center">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="image_id" value="<?= (int) $image['id'] ?>">
                        <?php if ($product['image_url'] === $src): ?><span class="pim-pill good">Main</span><?php else: ?><button class="btn btn-sm btn-outline-primary" name="do" value="main">Make main</button><?php endif; ?>
                        <button class="btn btn-sm btn-outline-danger" name="do" value="delete">Remove</button>
                    </form>
                </figcaption>
            </figure>
        <?php endforeach; ?>
    </div>
    <div class="alert alert-danger" role="alert" hidden data-error></div>
    <label class="pim-drop" data-drop data-upload-to="<?= (int) $product['id'] ?>" data-csrf="<?= e($_SESSION['csrf']) ?>">
        <?= icon('plus', 26) ?><strong>Drop pictures here or tap to upload</strong><span class="small">JPG, PNG or WEBP</span>
        <input type="file" accept="image/jpeg,image/png,image/webp" multiple data-files>
    </label>
</div>

<form method="post" action="/pim/product/save" class="card card-body mb-3">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
    <h2 class="h5 mb-3">Details</h2>
    <label class="form-label" for="pName">Name</label>
    <input id="pName" name="name" class="form-control mb-3" maxlength="200" required value="<?= e($product['name']) ?>">
    <label class="form-label" for="pDesc">Description<?= $missingNote($product['description']) ?></label>
    <textarea id="pDesc" name="description" class="form-control mb-3" rows="5"><?= e($product['description']) ?></textarea>
    <label class="form-label" for="pHandle">Handle (web address)</label>
    <input id="pHandle" name="handle" class="form-control mb-3" maxlength="200" value="<?= e($product['handle']) ?>">
    <label class="form-label" for="pTitle">SEO title<?= $missingNote($product['meta_title']) ?></label>
    <input id="pTitle" name="meta_title" class="form-control mb-3" maxlength="<?= Seo::TITLE_MAX ?>" value="<?= e($product['meta_title']) ?>">
    <label class="form-label" for="pMeta">SEO description<?= $missingNote($product['meta_description']) ?></label>
    <textarea id="pMeta" name="meta_description" class="form-control mb-3" rows="2" maxlength="<?= Seo::DESC_MAX ?>"><?= e($product['meta_description']) ?></textarea>
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="is_active" id="pActive" <?= $product['is_active'] ? 'checked' : '' ?>><label class="form-check-label" for="pActive">Active</label></div>
    <button class="btn btn-primary align-self-start">Save changes</button>
</form>

<div class="card card-body">
    <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0">Add a variant</h2><a href="/pim/variants?product_id=<?= (int) $product['id'] ?>">View variants</a></div>
    <form method="post" action="/pim/product/variant">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
        <div class="pim-variant-row">
            <label>SKU<input class="form-control" name="sku" maxlength="100" required></label>
            <label>Size<input class="form-control" name="size" maxlength="50"></label>
            <label>Colour<input class="form-control" name="colour" maxlength="50"></label>
            <label>Price ₹<input class="form-control" name="price" type="number" min="0" step="0.01" required></label>
            <label>GST %<input class="form-control" name="gst_percent" type="number" min="0" max="100" step="0.01"></label>
            <label>Stock<input class="form-control" name="stock" type="number" min="0" step="1"></label>
        </div>
        <button class="btn btn-outline-primary btn-sm">Add variant</button>
    </form>
</div>
