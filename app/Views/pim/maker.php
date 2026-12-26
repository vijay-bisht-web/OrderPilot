<form method="get" action="/pim/make-catalogue/view" target="_blank" class="pim-form">
    <div class="card card-body mb-3">
        <div class="pim-maker-options">
            <label>Company<select class="form-select" name="company"><?php foreach (Marketplace::COMPANIES as $key => $name): ?><option value="<?= e($key) ?>"><?= e($name) ?></option><?php endforeach; ?></select></label>
            <label>Catalogue title<input class="form-control" name="title" maxlength="80" placeholder="Winter collection"></label>
            <label>Colour theme<select class="form-select" name="theme"><?php foreach (Palettes::ALL as $key => $p): ?><option value="<?= e($key) ?>" <?= $key === 'champagne-gold' ? 'selected' : '' ?>><?= e($p[0]) ?></option><?php endforeach; ?></select></label>
            <label class="form-check"><input class="form-check-input" type="checkbox" name="prices" value="1" checked> Show prices</label>
        </div>
        <button class="btn btn-primary align-self-start mt-3"><?= icon('file', 16) ?> Make catalogue</button>
    </div>
    <label class="form-check mb-2"><input class="form-check-input" type="checkbox" data-check-all> Select all</label>
    <div class="pim-picks">
        <?php foreach ($products as $p): ?>
            <label class="pim-pick">
                <input type="checkbox" name="ids[]" value="<?= (int) $p['id'] ?>">
                <span class="card">
                    <?= $p['image_url'] ? '<img src="' . e($p['image_url']) . '" alt="" loading="lazy">' : '<span class="pim-pick-empty">' . icon('package', 28) . '</span>' ?>
                    <strong><?= e($p['name']) ?></strong>
                    <small><?= $p['price'] === null ? 'No price' : '₹' . number_format((float) $p['price'], 2) ?></small>
                </span>
            </label>
        <?php endforeach; ?>
    </div>
    <?php if (!$products): ?><div class="card card-body pim-empty">Add a product first.</div><?php endif; ?>
</form>
