<?php
$hour     = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$first    = explode(' ', trim((string) ($_SESSION['admin_name'] ?? 'Admin')))[0];
$percent  = $counts['total'] ? (int) round(100 * $counts['complete'] / $counts['total']) : 0;
$linked   = $counts['total'] - $counts['unmapped'];
$share    = static fn (int $part, int $whole): int => $whole > 0 ? (int) min(100, round(100 * $part / $whole)) : 0;
?>
<div class="pimx-hero">
    <div class="pimx-hero-text">
        <h1><?= e($greeting) ?>, <?= e($first) ?></h1>
        <p><?= $counts['total'] ? number_format($counts['total']) . ' products · ' . number_format($counts['variants']) . ' variants in your catalogue' : 'Start by copying your products from Shopify.' ?></p>
    </div>
    <form class="pimx-search" method="get" action="/pim/catalogue" role="search">
        <?= icon('search', 18) ?>
        <input type="search" name="q" maxlength="100" placeholder="Find a product by name or SKU" aria-label="Find a product by name or SKU">
        <button type="submit">Search</button>
    </form>
    <div class="pimx-actions">
        <form method="post" action="/pim/shopify-sync" class="m-0" data-confirm="Copy products from Shopify? New products and pictures are added; text and prices already here are not overwritten.">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <input type="hidden" name="back" value="/pim">
            <button class="pimx-action primary"><?= icon('refresh', 16) ?> Sync from Shopify</button>
        </form>
        <a class="pimx-action" href="/pim/product/new"><?= icon('plus', 16) ?> Add product</a>
        <a class="pimx-action" href="/pim/make-catalogue"><?= icon('file', 16) ?> Make catalogue</a>
        <a class="pimx-action" href="/pim/flipkart"><?= icon('bag', 16) ?> Flipkart</a>
        <a class="pimx-action" href="/pim/amazon"><?= icon('package', 16) ?> Amazon</a>
        <a class="pimx-action" href="/pim/export"><?= icon('file', 16) ?> Export CSV</a>
    </div>
</div>

<div class="pimx-stats">
    <?php foreach ([
        ['sapphire', 'Products', $counts['total'], '/pim/catalogue', 'package'],
        ['emerald', 'Active products', $counts['active'], '/pim/catalogue?filter=active', 'check'],
        ['copper', 'Variants', $counts['variants'], '/pim/variants', 'bag'],
        ['cherry', 'Content complete', $counts['complete'], '/pim/catalogue?filter=complete', 'sparkles'],
    ] as [$tone, $label, $number, $href, $symbol]): ?>
        <a class="pimx-stat <?= $tone ?>" href="<?= e($href) ?>">
            <span class="pimx-stat-icon"><?= icon($symbol, 22) ?></span>
            <strong><?= number_format($number) ?></strong>
            <span><?= e($label) ?></span>
        </a>
    <?php endforeach; ?>
</div>

<h2 class="pimx-title">Where you sell</h2>
<div class="pimx-channels">
    <section class="card pimx-channel shopify">
        <header><h3>Shopify</h3><a href="/pim/channels">Manage</a></header>
        <p class="pimx-note">One store for all companies</p>
        <a class="pimx-row" href="/pim/catalogue">
            <span class="pimx-row-top"><span>Products linked</span><strong><?= number_format($linked) ?> / <?= number_format($counts['total']) ?></strong></span>
            <span class="pimx-bar"><span style="width: <?= $share($linked, $counts['total']) ?>%"></span></span>
        </a>
        <?php if ($counts['unmapped']): ?><a class="pimx-link" href="/pim/catalogue?filter=unmapped"><?= number_format($counts['unmapped']) ?> not linked yet</a><?php endif; ?>
    </section>
    <?php foreach (Marketplace::CHANNELS as $channel => $title): ?>
        <section class="card pimx-channel <?= e($channel) ?>">
            <header><h3><?= e($title) ?></h3><a href="/pim/<?= e($channel) ?>">Open</a></header>
            <p class="pimx-note">Variants listed, by company</p>
            <?php foreach (Marketplace::COMPANIES as $key => $name): ?>
                <?php $m = $markets[$channel][$key]; ?>
                <a class="pimx-row" href="<?= $m['connected'] ? '/pim/' . e($channel) . '?company=' . e($key) : '/settings/edit?provider=' . e($channel) . '&amp;company=' . e($key) ?>">
                    <span class="pimx-row-top">
                        <span><?= e($name) ?></span>
                        <?php if ($m['connected']): ?>
                            <strong><?= number_format($m['listed']) ?> / <?= number_format($counts['variants']) ?></strong>
                        <?php else: ?>
                            <em>Connect</em>
                        <?php endif; ?>
                    </span>
                    <span class="pimx-bar"><span style="width: <?= $m['connected'] ? $share($m['listed'], $counts['variants']) : 0 ?>%"></span></span>
                </a>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
</div>

<h2 class="pimx-title">To fix</h2>
<div class="pimx-fix-grid">
    <div class="card card-body pimx-score">
        <?php if ($counts['total']): ?>
            <div class="pimx-ring" role="img" aria-label="<?= $percent ?> percent of products complete" style="--pim-percent: <?= $percent ?>%"><span><?= $percent ?>%</span></div>
            <div><strong><?= number_format($counts['complete']) ?> of <?= number_format($counts['total']) ?></strong><div class="small text-secondary">products have a description, SEO text and a variant</div></div>
        <?php else: ?>
            <div class="pim-empty">Your score appears after the first products arrive.</div>
        <?php endif; ?>
    </div>
    <?php $tones = ['missing_description' => 'coral', 'missing_seo' => 'arctic', 'missing_variants' => 'rose', 'unmapped' => 'gold']; ?>
    <?php foreach ($quality as $key => [$label, $filterKey, $why]): ?>
        <a class="card pimx-fix <?= $tones[$key] ?>" href="/pim/catalogue?filter=<?= e($filterKey) ?>">
            <strong><?= number_format($counts[$key]) ?></strong>
            <span><?= e($label) ?></span>
            <small><?= $counts[$key] ? 'Show these products' : 'All good' ?></small>
        </a>
    <?php endforeach; ?>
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
