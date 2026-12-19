<?php
/**
 * Products: each product is a row that expands to edit its details and its search-engine (SEO) text.
 * Needs: $products $error $q $filter $per $perOptions $total $page $pages $counts $store $domain
 */
$here   = $_SERVER['REQUEST_URI'];
$chip   = fn (string $f) => '/products' . queryWith(['filter' => $f, 'page' => null]);
$limits = Seo::limits();
$levelIcon = ['good' => 'check', 'short' => 'alert', 'long' => 'alert', 'over' => 'flag', 'empty' => 'alert'];
?>
<div class="page-head">
    <div>
        <h1 class="h4">Products</h1>
        <div class="sub">Click a product to edit it and its Google search text. Meta titles and descriptions are counted in <strong>characters</strong>.</div>
    </div>
    <div class="d-flex gap-2 align-items-center flex-wrap">
        <?php $bulkType = 'products'; require __DIR__ . '/partials/bulk_tools.php'; ?>
        <div class="dropdown">
            <button class="btn btn-outline-primary btn-sm dropdown-toggle" data-bs-toggle="dropdown"><?= icon('search', 16) ?> SEO CSV</button>
            <div class="dropdown-menu dropdown-menu-end p-2" style="min-width: 220px;">
                <a class="dropdown-item" href="/products/seo-export">Export meta titles and descriptions</a>
                <a class="dropdown-item" href="/import/template?type=seo">SEO template</a>
                <form method="post" action="/import" enctype="multipart/form-data" class="m-0">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="type" value="seo">
                    <input type="file" name="file" accept=".csv" class="d-none" data-autosubmit>
                    <button type="button" class="dropdown-item" data-pick-file>Import SEO CSV</button>
                </form>
            </div>
        </div>
        <button class="btn btn-primary btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#newProduct" aria-expanded="false"><?= icon('plus', 16) ?> New product</button>
    </div>
</div>
<?php if (ProductPush::enabled()): $pp = ProductPush::status(getConnection()); if ($pp['pending'] > 0): ?>
    <form method="post" action="/products/shopify-push" class="undo-bar mb-3">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="back" value="<?= e($here) ?>">
        <span><?= icon('history', 16) ?> <?= (int) $pp['pending'] ?> product<?= $pp['pending'] === 1 ? '' : 's' ?> not yet updated in Shopify<?= $pp['error'] ? ': ' . e($pp['error']) : '.' ?></span>
        <button class="btn btn-outline-secondary btn-sm">Retry now</button>
    </form>
<?php endif; endif; ?>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<div class="collapse" id="newProduct">
    <form method="post" action="/products" class="card card-body mb-4">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input name="name" class="form-control mb-2" placeholder="Product name" maxlength="200" required>
        <textarea name="description" class="form-control mb-2" placeholder="Description (optional)"></textarea>
        <div class="form-text mb-2">Add the search-engine text afterwards by opening the product.</div>
        <button class="btn btn-primary align-self-start">Add product</button>
    </form>
</div>

<div class="seo-strip">
    <div class="seo-chips">
        <a class="chip-link <?= $filter === '' ? 'on' : '' ?>" href="<?= e($chip('')) ?>">All <b><?= (int) $counts['total'] ?></b></a>
        <a class="chip-link good <?= $filter === 'ready' ? 'on' : '' ?>" href="<?= e($chip('ready')) ?>"><?= icon('check', 14) ?> SEO ready <b><?= (int) $counts['ready_n'] ?></b></a>
        <a class="chip-link warn <?= $filter === 'needs' ? 'on' : '' ?>" href="<?= e($chip('needs')) ?>"><?= icon('flag', 14) ?> Needs SEO <b><?= (int) $counts['total'] - (int) $counts['ready_n'] ?></b></a>
        <?php if ((int) $counts['hidden_n'] > 0): ?>
            <a class="chip-link <?= $filter === 'hidden' ? 'on' : '' ?>" href="<?= e($chip('hidden')) ?>">Hidden <b><?= (int) $counts['hidden_n'] ?></b></a>
        <?php endif; ?>
    </div>
    <?php $gaps = (int) $counts['no_title'] + (int) $counts['no_desc']; ?>
    <div class="seo-summary">
        <?php if ((int) $counts['total'] === 0): ?>
            No products yet.
        <?php elseif ($gaps + (int) $counts['long_title'] + (int) $counts['long_desc'] === 0 && (int) $counts['ready_n'] === (int) $counts['total']): ?>
            <span class="text-up">Every product has search text of a good length.</span>
        <?php else: ?>
            <?= (int) $counts['no_title'] ?> missing titles &middot; <?= (int) $counts['no_desc'] ?> missing descriptions
            &middot; <?= (int) $counts['long_title'] ?> titles over <?= $limits['titleWarn'] ?> &middot; <?= (int) $counts['long_desc'] ?> descriptions over <?= $limits['descWarn'] ?>
        <?php endif; ?>
    </div>
    <?php if ($gaps > 0): ?>
        <form method="post" action="/products/seo-autofill" data-confirm="Draft a meta title and description for every product that is missing one? Text that already exists is never changed.">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <input type="hidden" name="back" value="<?= e($here) ?>">
            <button class="btn btn-outline-primary btn-sm"><?= icon('sparkles', 16) ?> Draft all missing SEO</button>
        </form>
    <?php endif; ?>
</div>

<form method="get" class="filters">
    <input type="hidden" name="filter" value="<?= e($filter) ?>">
    <div class="f q search-box"><?= icon('search', 16) ?><input name="q" class="form-control form-control-sm" placeholder="Search name, SKU or handle" value="<?= e($q) ?>"></div>
    <div class="f">
        <select name="per" class="form-select form-select-sm" data-autosubmit aria-label="Products per page">
            <?php foreach ($perOptions as $n): ?><option value="<?= $n ?>" <?= $per === $n ? 'selected' : '' ?>><?= $n ?> per page</option><?php endforeach; ?>
        </select>
    </div>
    <div class="act">
        <button class="btn btn-primary btn-sm">Search</button>
        <?php if ($q !== '' || $filter !== ''): ?><a href="/products" class="btn btn-outline-secondary btn-sm">Clear</a><?php endif; ?>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="toggleAll">Expand all</button>
    </div>
</form>

<div id="productsRoot" data-seo="<?= e(json_encode($limits)) ?>" data-store="<?= e($store) ?>" data-domain="<?= e($domain) ?>">
<?php foreach ($products as $n => $p): ?>
    <?php
    $ring  = null;
    $title = (string) $p['meta_title'];
    $meta  = (string) $p['meta_description'];
    $tc    = Seo::check($title, 'title');
    $dc    = Seo::check($meta, 'description');
    $score = Seo::score($title, $meta);
    $issues = Seo::issues($title, $meta);
    $variants = (int) $p['variants'];
    $ring = $score >= 75 ? 'r-hi' : ($score >= 50 ? 'r-mid' : 'r-lo');

    if ($variants === 0)                                   { $stockClass = ''; $stockText = 'No variants'; }
    elseif ((int) $p['stock'] <= 0)                        { $stockClass = 'out'; $stockText = 'Out of stock'; }
    elseif ((int) $p['out_n'] + (int) $p['low_n'] > 0)     { $stockClass = 'low'; $stockText = number_format((int) $p['stock']) . ' units · ' . ((int) $p['out_n'] + (int) $p['low_n']) . ' low'; }
    else                                                   { $stockClass = 'in'; $stockText = number_format((int) $p['stock']) . ' in stock'; }
    ?>
    <div class="prod <?= $p['is_active'] ? '' : 'is-hidden' ?>" id="p<?= (int) $p['id'] ?>" data-id="<?= (int) $p['id'] ?>" style="--n: <?= min((int) $n, 10) ?>">
        <button type="button" class="prod-head" aria-expanded="false" aria-controls="pp<?= (int) $p['id'] ?>">
            <span class="chev"><?= icon('chevron', 16) ?></span>
            <span class="prod-name"><span class="js-name"><?= e($p['name']) ?></span> <i class="dirty-dot" title="Unsaved changes" hidden></i></span>
            <span class="prod-meta">
                <span class="badge text-bg-secondary js-hidden" <?= $p['is_active'] ? 'hidden' : '' ?>>Hidden</span>
                <span class="chip"><?= $variants ?> variant<?= $variants === 1 ? '' : 's' ?></span>
                <span class="chip stock-chip <?= $stockClass ?>"><?= e($stockText) ?></span>
                <span class="seo-issues js-issues" <?= $issues ? '' : 'hidden' ?> title="Search text needs attention"><?= icon('flag', 14) ?> <b><?= $issues ?></b></span>
                <span class="seo-ring js-ring <?= $ring ?>" style="--p: <?= $score ?>" title="SEO score"><b><?= $score ?></b></span>
            </span>
        </button>

        <div class="prod-body" id="pp<?= (int) $p['id'] ?>"><div class="prod-inner">
            <form class="prod-form" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                <div class="prod-grid">
                    <div class="prod-fields">
                        <label class="form-label" for="n<?= (int) $p['id'] ?>">Product name</label>
                        <input id="n<?= (int) $p['id'] ?>" name="name" class="form-control mb-1" maxlength="200" required value="<?= e($p['name']) ?>">
                        <div class="field-error" data-error="name"></div>

                        <label class="form-label mt-2" for="d<?= (int) $p['id'] ?>">Description</label>
                        <textarea id="d<?= (int) $p['id'] ?>" name="description" class="form-control" rows="3"><?= e($p['description']) ?></textarea>

                        <label class="form-label mt-2" for="h<?= (int) $p['id'] ?>">Web address (handle)</label>
                        <div class="input-group">
                            <span class="input-group-text">/products/</span>
                            <input id="h<?= (int) $p['id'] ?>" name="handle" class="form-control" maxlength="200" placeholder="cotton-romper" value="<?= e($p['handle']) ?>">
                        </div>

                        <?php foreach (['title' => ['Meta title', 'meta_title', $title, $tc, 'mt'], 'description' => ['Meta description', 'meta_description', $meta, $dc, 'md']] as $kind => [$label, $field, $value, $check, $pre]): ?>
                            <?php $warn = $kind === 'title' ? $limits['titleWarn'] : $limits['descWarn']; $max = $kind === 'title' ? $limits['titleMax'] : $limits['descMax']; ?>
                            <div class="seo-field lv-<?= $check['level'] ?>" data-kind="<?= $kind ?>">
                                <div class="seo-label">
                                    <label for="<?= $pre . (int) $p['id'] ?>"><?= $label ?></label>
                                    <span class="seo-count"><b><?= $check['length'] ?></b> / <?= $warn ?> <small>(max <?= $max ?>)</small></span>
                                </div>
                                <?php if ($kind === 'title'): ?>
                                    <input id="<?= $pre . (int) $p['id'] ?>" name="<?= $field ?>" class="form-control" value="<?= e($value) ?>" placeholder="What shows as the blue link on Google">
                                <?php else: ?>
                                    <textarea id="<?= $pre . (int) $p['id'] ?>" name="<?= $field ?>" class="form-control" rows="3" placeholder="The grey text under the link: what the shopper gets and why to click"><?= e($value) ?></textarea>
                                <?php endif; ?>
                                <div class="seo-bar" style="--tick: <?= round($warn / $max * 100, 1) ?>%"><i style="width: <?= min(100, round($check['length'] / $max * 100, 1)) ?>%"></i></div>
                                <div class="seo-flag"><span class="flag-ico"><?= icon($levelIcon[$check['level']], 14) ?></span><span class="flag-msg"><?= e($check['message']) ?></span></div>
                                <div class="field-error" data-error="<?= $field ?>"></div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <aside class="prod-side">
                        <div class="side-card">
                            <div class="side-card-title">How it looks on Google</div>
                            <div class="serp">
                                <div class="serp-url"><span class="fav"><?= e(mb_strtoupper(mb_substr($store ?: 'S', 0, 1))) ?></span><span class="serp-site"><?= e($domain) ?> › products › <b class="serp-handle"><?= e($p['handle'] ?: Seo::handle($p['name'])) ?></b></span></div>
                                <div class="serp-title"></div>
                                <div class="serp-desc"></div>
                            </div>
                        </div>
                        <div class="side-card">
                            <div class="side-card-title">SEO checklist <span class="side-score"><b class="js-score"><?= $score ?></b>/100</span></div>
                            <ul class="seo-check">
                                <li data-check="titleSet">Has a meta title</li>
                                <li data-check="titleGood">Title is <?= $limits['titleMin'] ?> to <?= $limits['titleWarn'] ?> characters</li>
                                <li data-check="descSet">Has a meta description</li>
                                <li data-check="descGood">Description is <?= $limits['descMin'] ?> to <?= $limits['descWarn'] ?> characters</li>
                            </ul>
                        </div>
                    </aside>
                </div>

                <div class="prod-actions">
                    <button type="submit" class="btn btn-primary btn-sm js-save">Save product</button>
                    <button type="button" class="btn btn-outline-primary btn-sm js-suggest"><?= icon('sparkles', 16) ?> Suggest from product</button>
                    <a class="btn btn-outline-secondary btn-sm" href="/products/variants?id=<?= (int) $p['id'] ?>">Variants and stock</a>
                    <div class="form-check form-switch ms-auto m-0">
                        <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="a<?= (int) $p['id'] ?>" <?= $p['is_active'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="a<?= (int) $p['id'] ?>">Visible</label>
                    </div>
                    <span class="save-status" aria-live="polite"></span>
                </div>
            </form>
        </div></div>
    </div>
<?php endforeach; ?>
<?php if (!$products): ?>
    <div class="card card-body text-center text-muted py-5"><?= $q !== '' || $filter !== '' ? 'No products match. <a href="/products">Clear the filters</a>.' : 'No products yet. Click New product, or import a CSV.' ?></div>
<?php endif; ?>
</div>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
    <div class="text-muted small">Showing <?= count($products) ?> of <?= number_format($total) ?></div>
    <?php require __DIR__ . '/partials/numbered_pager.php'; ?>
</div>

<script src="<?= asset('js/products.js') ?>"></script>
