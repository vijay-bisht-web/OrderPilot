<?php
$headings = [
    'dashboard' => ['Product overview', 'Catalogue quality, and where each product is listed.'],
    'marketplace' => ['', 'Listing status for each company, matched by SKU. Checking only reads from the marketplace.'],
    'catalogue' => ['Product catalogue', 'Every product, with its Shopify, Flipkart and Amazon status.'],
    'product' => ['Product details', 'Review the shared product record and its content.'],
    'variants' => ['Product variants', 'Inspect SKUs, size, colour, pricing and Shopify variant identifiers.'],
    'attributes' => ['Attributes', 'Values currently used by product variants.'],
    'assets' => ['Digital assets', 'Storage for product photography, videos and documents.'],
    'channels' => ['Channels', 'Shopify, Flipkart and Amazon connections.'],
    'sync' => ['Product sync', 'Inspect the existing Shopify product-publishing queue without sending requests.'],
    'data-check' => ['Catalogue data check', 'Find missing content, metadata, variant records and channel identifiers.'],
    'logs' => ['Product activity', 'Recent product-related activity from the shared audit log.'],
    'settings' => ['PIM settings', 'Workspace scope, storage and platform configuration.'],
];
[$heading, $subtitle] = $headings[$section];
if ($section === 'marketplace') {
    $heading = Marketplace::CHANNELS[$channel];
}
$thumb = static fn (?string $url): string => $url
    ? '<img class="pim-thumb" src="' . e($url) . '" alt="" loading="lazy" width="42" height="42">'
    : '<span class="pim-thumb pim-thumb-empty">' . icon('package', 18) . '</span>';
$stateText = ['listed' => 'all variants listed', 'partial' => 'some variants listed', 'inactive' => 'listed but inactive', 'none' => 'not listed', 'error' => 'problem', 'unchecked' => 'not checked yet'];
$chips = static function (array $listings, string $channel) use ($stateText): string {
    $html = '<span class="pim-chips">';
    foreach (Marketplace::COMPANIES as $key => $name) {
        $item  = $listings[$channel][$key] ?? ['state' => 'unchecked', 'listed' => 0, 'variants' => 0];
        $short = $key === 'shiv-printing' ? 'SP' : ($key === 'aakirti' ? 'AK' : 'AG');
        $title = $name . ': ' . $stateText[$item['state']] . ($item['state'] === 'partial' ? ' (' . $item['listed'] . ' of ' . $item['variants'] . ')' : '');
        $html .= '<a class="pim-chip ' . $item['state'] . '" href="/pim/' . $channel . '?company=' . $key . '" title="' . e($title) . '" aria-label="' . e($title) . '">' . $short . '</a>';
    }
    return $html . '</span>';
};
$shopifyPill = static fn ($on): string => '<span class="pim-pill ' . ($on ? 'good' : '') . '">' . ($on ? 'Listed' : 'Not linked') . '</span>';
$quality = [
    'missing_description' => ['Missing descriptions', 'missing-description', 'Product description is blank.'],
    'missing_seo' => ['Missing SEO metadata', 'missing-seo', 'SEO title or description is blank.'],
    'missing_variants' => ['No variants', 'missing-variants', 'No variant record is attached to the product.'],
    'unmapped' => ['Missing Shopify product ID', 'unmapped', 'No product-level Shopify ID is stored locally.'],
];
$missing = static fn ($value): bool => trim((string) $value) === '';
?>
<section class="pim-page">
    <div class="page-head">
        <div>
            <h1 class="h3"><?= e($heading) ?></h1>
            <p class="sub mb-0"><?= e($subtitle) ?></p>
        </div>
        <?php if ($section === 'catalogue' || $section === 'dashboard'): ?>
            <div class="d-flex flex-wrap gap-2">
                <?php if ($section === 'catalogue'): ?>
                    <a class="btn btn-outline-primary" href="/pim/export"><?= icon('file', 16) ?> Export CSV</a>
                <?php endif; ?>
                <form method="post" action="/pim/shopify-sync" class="m-0" data-confirm="Copy products from Shopify? New products and pictures are added; text and prices already here are not overwritten.">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="back" value="<?= $section === 'catalogue' ? '/pim/catalogue' : '/pim' ?>">
                    <button class="btn btn-primary"><?= icon('refresh', 16) ?> Sync from Shopify</button>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($section === 'dashboard'): ?>
        <div class="pim-metrics">
            <?php foreach ([
                ['Products', $counts['total'], '/pim/catalogue', 'package'],
                ['Active products', $counts['active'], '/pim/catalogue?filter=active', 'check'],
                ['Variants', $counts['variants'], '/pim/variants', 'bag'],
                ['Content complete', $counts['complete'], '/pim/catalogue?filter=complete', 'check'],
            ] as [$label, $number, $href, $symbol]): ?>
                <a class="card pim-metric tint-<?= e($symbol) ?>" href="<?= e($href) ?>">
                    <span class="pim-metric-icon"><?= icon($symbol, 20) ?></span>
                    <span class="small text-secondary"><?= e($label) ?></span>
                    <strong><?= number_format($number) ?></strong>
                </a>
            <?php endforeach; ?>
        </div>
        <?php $percent = $counts['total'] ? (int) round(100 * $counts['complete'] / $counts['total']) : 0; ?>
        <div class="pim-dashboard-grid mt-3">
            <div class="card card-body pim-quality">
                <div>
                    <h2 class="h5 mb-1">Catalogue completeness</h2>
                    <p class="small text-secondary mb-3">Description, SEO title, SEO description and at least one variant.</p>
                </div>
                <?php if ($counts['total']): ?>
                    <div class="pim-meter">
                        <div class="pim-ring" role="img" aria-label="<?= $percent ?> percent complete" style="--pim-percent: <?= $percent ?>%">
                            <span><?= $percent ?>%</span>
                        </div>
                        <div><strong><?= number_format($counts['complete']) ?> of <?= number_format($counts['total']) ?></strong><p class="text-secondary small mb-0">Products complete</p></div>
                    </div>
                <?php else: ?>
                    <div class="pim-empty">Import or create products in OrderPilot to start measuring completeness.</div>
                <?php endif; ?>
                <a href="/pim/data-check" class="btn btn-outline-primary btn-sm align-self-start mt-3">Review data checks</a>
            </div>
            <div class="card card-body">
                <h2 class="h5 mb-3">Needs attention</h2>
                <?php foreach ($quality as $key => [$label, $filterKey, $why]): ?>
                    <a class="pim-check" href="/pim/catalogue?filter=<?= e($filterKey) ?>">
                        <span><?= e($label) ?></span>
                        <strong class="<?= $counts[$key] ? 'pim-count-warn' : 'pim-count-ok' ?>"><?= number_format($counts[$key]) ?> <?= icon('chevron', 14) ?></strong>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="card pim-table-card mt-3">
            <div class="pim-card-heading"><h2 class="h5 mb-0">Recently added products</h2><a href="/pim/catalogue">View catalogue</a></div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th scope="col">Product</th><th scope="col">Variants</th><th scope="col">Content</th><th scope="col">Shopify</th><th scope="col">Flipkart</th><th scope="col">Amazon</th></tr></thead>
                    <tbody>
                    <?php foreach ($recent as $row): ?>
                        <tr><td><div class="pim-product"><?= $thumb($row['image_url']) ?><a href="/pim/product?id=<?= (int) $row['id'] ?>"><?= e($row['name']) ?></a></div></td><td><?= (int) $row['variants'] ?></td><td><span class="pim-pill <?= $row['complete'] ? 'good' : 'warn' ?>"><?= $row['complete'] ? 'Complete' : 'Needs attention' ?></span></td><td><?= $shopifyPill($row['on_shopify']) ?></td><td><?= $chips($row['listings'], 'flipkart') ?></td><td><?= $chips($row['listings'], 'amazon') ?></td></tr>
                    <?php endforeach; ?>
                    <?php if (!$recent): ?><tr><td colspan="6" class="pim-empty">No products yet. Press "Sync from Shopify" above.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($section === 'catalogue' || $section === 'variants'): ?>
        <form class="pim-filter card card-body mb-3" method="get" action="<?= $section === 'catalogue' ? '/pim/catalogue' : '/pim/variants' ?>">
            <label class="pim-search">
                <span class="visually-hidden">Search products</span>
                <input type="search" class="form-control" name="q" placeholder="Search product name or SKU" value="<?= e($q) ?>" maxlength="100">
            </label>
            <?php if ($section === 'catalogue'): ?>
                <label><span class="visually-hidden">Filter products</span><select class="form-select" name="filter">
                    <?php foreach (PimCatalogue::FILTERS as $key => $label): ?>
                        <option value="<?= e($key) ?>" <?= $key === $filter ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <?php elseif ($productId): ?>
                <input type="hidden" name="product_id" value="<?= (int) $productId ?>">
                <a href="/pim/variants" class="small">All products</a>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary"><?= icon('search', 16) ?> Search</button>
        </form>
        <div class="card pim-table-card">
            <div class="pim-card-heading"><strong><?= number_format($total) ?> <?= $section === 'catalogue' ? 'products' : 'variants' ?></strong><span class="small text-secondary">Page <?= $page ?> of <?= $pages ?></span></div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <?php if ($section === 'catalogue'): ?>
                        <thead><tr><th scope="col">Product</th><th scope="col">Variants</th><th scope="col">Visibility</th><th scope="col">Content</th><th scope="col">Shopify</th><th scope="col">Flipkart</th><th scope="col">Amazon</th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><div class="pim-product"><?= $thumb($row['image_url']) ?><div><a class="fw-semibold" href="/pim/product?id=<?= (int) $row['id'] ?>"><?= e($row['name']) ?></a><div class="small text-secondary"><?= e($row['handle'] ?: '#' . $row['id']) ?></div></div></div></td>
                                <td><a href="/pim/variants?product_id=<?= (int) $row['id'] ?>"><?= (int) $row['variants'] ?></a></td>
                                <td><?= $row['is_active'] ? 'Active' : 'Inactive' ?></td>
                                <td><span class="pim-pill <?= $row['complete'] ? 'good' : 'warn' ?>"><?= $row['complete'] ? 'Complete' : 'Incomplete' ?></span></td>
                                <td><?= $shopifyPill($row['on_shopify']) ?></td>
                                <td><?= $chips($row['listings'], 'flipkart') ?></td>
                                <td><?= $chips($row['listings'], 'amazon') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$rows): ?><tr><td colspan="8" class="pim-empty">No products match your search.</td></tr><?php endif; ?>
                        </tbody>
                    <?php else: ?>
                        <thead><tr><th scope="col">SKU</th><th scope="col">Product</th><th scope="col">Size</th><th scope="col">Colour</th><th scope="col">Price</th><th scope="col">Shopify</th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr><td class="fw-semibold"><?= e($row['sku']) ?></td><td><div class="pim-product"><?= $thumb($row['image_url']) ?><a href="/pim/product?id=<?= (int) $row['product_id'] ?>"><?= e($row['name']) ?></a></div></td><td><?= e($row['size'] ?: '—') ?></td><td><?= e($row['colour'] ?: '—') ?></td><td>₹<?= number_format((float) $row['price'], 2) ?></td><td><?= e((string) ($row['shopify_variant_id'] ?: 'Not mapped')) ?></td></tr>
                        <?php endforeach; ?>
                        <?php if (!$rows): ?><tr><td colspan="6" class="pim-empty">No variants match your search.</td></tr><?php endif; ?>
                        </tbody>
                    <?php endif; ?>
                </table>
            </div>
            <?php if ($pages > 1): ?>
                <?php
                $base = $section === 'catalogue' ? '/pim/catalogue' : '/pim/variants';
                $params = $section === 'catalogue' ? ['q' => $q, 'filter' => $filter] : ['q' => $q, 'product_id' => $productId];
                $pageUrl = static fn ($number) => $base . '?' . http_build_query($params + ['page' => $number]);
                ?>
                <nav class="pim-pagination" aria-label="Catalogue pages">
                    <?php if ($page > 1): ?><a class="btn btn-outline-primary btn-sm" href="<?= e($pageUrl($page - 1)) ?>">Previous</a><?php endif; ?>
                    <span>Page <?= $page ?> / <?= $pages ?></span>
                    <?php if ($page < $pages): ?><a class="btn btn-outline-primary btn-sm" href="<?= e($pageUrl($page + 1)) ?>">Next</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </div>

    <?php elseif ($section === 'product'): ?>
        <div class="card card-body">
            <div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-4">
                <?php if ($product['image_url']): ?><img class="pim-hero" src="<?= e($product['image_url']) ?>" alt="" width="96" height="96"><?php endif; ?>
                <div class="flex-grow-1"><h2 class="h4 mb-1"><?= e($product['name']) ?></h2><span class="text-secondary">Product #<?= (int) $product['id'] ?></span></div>
                <a class="btn btn-outline-primary btn-sm" href="/pim/variants?product_id=<?= (int) $product['id'] ?>">View variants</a>
            </div>
            <dl class="pim-detail">
                <?php foreach (['handle' => 'Handle', 'description' => 'Description', 'meta_title' => 'SEO title', 'meta_description' => 'SEO description', 'shopify_product_id' => 'Shopify product ID'] as $field => $label): ?>
                    <dt><?= e($label) ?></dt><dd><?= $missing($product[$field]) ? '<span class="text-secondary">Not provided</span>' : e((string) $product[$field]) ?></dd>
                <?php endforeach; ?>
                <dt>Visibility</dt><dd><?= $product['is_active'] ? 'Active' : 'Inactive' ?></dd>
            </dl>
            <p class="small text-secondary mb-0">Product editing and stock stay in OrderPilot.</p>
        </div>

    <?php elseif ($section === 'attributes'): ?>
        <div class="pim-dashboard-grid">
            <?php foreach ($groups as $label => $values): ?>
                <div class="card pim-table-card">
                    <div class="pim-card-heading"><h2 class="h5 mb-0"><?= e($label) ?></h2><span class="small text-secondary">Top 100 values</span></div>
                    <div class="table-responsive"><table class="table align-middle mb-0">
                        <thead><tr><th scope="col">Value</th><th scope="col">Variants</th></tr></thead><tbody>
                        <?php foreach ($values as $row): ?><tr><td><?= $row['attribute_value'] === '' ? '<span class="text-secondary">Not provided</span>' : e($row['attribute_value']) ?></td><td><?= number_format((int) $row['variants']) ?></td></tr><?php endforeach; ?>
                        <?php if (!$values): ?><tr><td colspan="2" class="pim-empty">No variant data yet.</td></tr><?php endif; ?>
                        </tbody>
                    </table></div>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="small text-secondary mt-3">Custom attributes, brands and product categories will require a separate data-model migration.</p>

    <?php elseif ($section === 'data-check'): ?>
        <div class="card pim-table-card">
            <div class="table-responsive"><table class="table align-middle mb-0">
                <thead><tr><th scope="col">Check</th><th scope="col">Affected products</th><th scope="col">Review</th></tr></thead><tbody>
                <?php foreach ($quality as $key => [$label, $filterKey, $why]): ?>
                    <tr><td><strong><?= e($label) ?></strong><div class="small text-secondary"><?= e($why) ?></div></td><td><span class="pim-pill <?= $counts[$key] ? 'warn' : 'good' ?>"><?= number_format($counts[$key]) ?></span></td><td><a href="/pim/catalogue?filter=<?= e($filterKey) ?>">View products</a></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
        <p class="text-secondary small mt-3">Checks can overlap. No automatic repairs or Shopify updates are performed.</p>

    <?php elseif ($section === 'channels'): ?>
        <div class="card card-body mb-3">
            <h2 class="h5 mb-2">Shopify (one store for all companies)</h2>
            <p class="mb-3"><strong><?= number_format($counts['total'] - $counts['unmapped']) ?></strong> of <?= number_format($counts['total']) ?> products are linked to Shopify.</p>
            <a class="btn btn-outline-primary btn-sm align-self-start" href="/pim/catalogue?filter=unmapped">Review unlinked products</a>
        </div>
        <?php require __DIR__ . '/connections.php'; ?>

    <?php elseif ($section === 'sync'): ?>
        <div class="card pim-table-card">
            <div class="pim-card-heading"><h2 class="h5 mb-0">Product publishing queue</h2><span class="small text-secondary">Latest 100 records</span></div>
            <div class="table-responsive"><table class="table align-middle mb-0">
                <thead><tr><th scope="col">Product</th><th scope="col">Fields</th><th scope="col">Queued</th><th scope="col">Last sent</th><th scope="col">Attempts</th><th scope="col">Status</th></tr></thead><tbody>
                <?php foreach ($rows as $row): ?>
                    <tr><td><?= e($row['name'] ?? ('Product #' . $row['product_id'])) ?></td><td><?= e($row['fields']) ?></td><td class="text-nowrap"><?= e($row['queued_at']) ?></td><td class="text-nowrap"><?= e($row['pushed_at'] ?? '—') ?></td><td><?= (int) $row['attempts'] ?></td><td><span class="pim-pill <?= $row['pushed_at'] ? 'good' : ($row['has_error'] ? 'warn' : '') ?>"><?= $row['pushed_at'] ? 'Sent' : ($row['has_error'] ? 'Error recorded' : 'Pending') ?></span></td></tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?><tr><td colspan="6" class="pim-empty">No product publishing records found.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
        <p class="small text-secondary mt-3">This page reads the existing queue only. Retries and publishing remain in the order workspace; detailed integration errors remain in the existing order workspace logs.</p>

    <?php elseif ($section === 'logs'): ?>
        <div class="card pim-table-card">
            <div class="pim-card-heading"><h2 class="h5 mb-0">Catalogue activity</h2><span class="small text-secondary">Latest 100 events</span></div>
            <div class="table-responsive"><table class="table align-middle mb-0">
                <thead><tr><th scope="col">Time</th><th scope="col">Action</th><th scope="col">Record</th><th scope="col">Actor</th></tr></thead><tbody>
                <?php foreach ($rows as $row): ?>
                    <tr><td class="text-nowrap"><?= e($row['created_at']) ?></td><td><?= e(str_replace('_', ' ', $row['action'])) ?></td><td><?= e($row['entity'] ?? '') ?> <?= e((string) ($row['entity_id'] ?? '')) ?></td><td><?= e($row['admin_name'] ?? 'System') ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?><tr><td colspan="4" class="pim-empty">No product activity recorded yet.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>

    <?php elseif ($section === 'marketplace'): ?>
        <?php require __DIR__ . '/marketplace.php'; ?>

    <?php elseif ($section === 'assets'): ?>
        <div class="card card-body pim-storage">
            <span class="pim-metric-icon"><?= icon('file', 24) ?></span>
            <h2 class="h5 mt-3">Cloudflare R2 storage</h2>
            <span class="pim-pill <?= $r2 ? 'good' : 'warn' ?> align-self-start"><?= $r2 ? 'Connected' : 'Not connected' ?></span>
            <p class="mt-3 mb-2">Uploading files from the PIM is not built yet. Product pictures shown in the PIM come from Shopify.</p>
            <a class="btn btn-outline-primary align-self-start mt-3" href="/settings">Storage settings</a>
        </div>

    <?php elseif ($section === 'settings'): ?>
        <?php require __DIR__ . '/connections.php'; ?>
    <?php endif; ?>
</section>
