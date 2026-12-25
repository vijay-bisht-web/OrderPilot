<?php
$base    = '/pim/' . $channel;
$title   = Marketplace::CHANNELS[$channel];
$name    = Marketplace::COMPANIES[$company];
$url     = static fn (array $extra): string => $base . '?' . http_build_query(array_filter($extra + ['company' => $company, 'status' => $status, 'q' => $q], fn ($v) => $v !== '' && $v !== null));
$idLabel = $channel === 'amazon' ? 'ASIN' : 'FSN';
$pill    = ['listed' => 'good', 'inactive' => 'warn', 'not_listed' => '', 'error' => 'warn', 'unchecked' => ''];
?>
<div class="pim-toolbar mb-3">
    <nav class="pim-companies" aria-label="Company">
        <?php foreach (Marketplace::COMPANIES as $key => $label): ?>
            <a href="<?= e($base . '?company=' . $key) ?>" <?= $key === $company ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="d-flex align-items-center flex-wrap gap-2">
        <span class="pim-pill <?= $connection ? 'good' : 'warn' ?>"><?= $connection ? 'Connected' : 'Not connected' ?></span>
        <?php if ($connection): ?>
            <form method="post" action="/pim/marketplace/check" class="m-0">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="channel" value="<?= e($channel) ?>">
                <input type="hidden" name="company" value="<?= e($company) ?>">
                <button class="btn btn-primary"><?= icon('refresh', 16) ?> Check listings</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if (!$connection): ?>
    <div class="card card-body pim-connect mb-3">
        <div>
            <h2 class="h5 mb-1">Connect <?= e($title) ?> for <?= e($name) ?></h2>
            <p class="text-secondary mb-0">Add this company's own <?= e($title) ?> API keys to check which SKUs are listed.</p>
        </div>
        <a class="btn btn-primary" href="/settings/edit?provider=<?= e($channel) ?>&amp;company=<?= e($company) ?>"><?= icon('plus', 16) ?> Connect</a>
    </div>
<?php endif; ?>

<div class="pim-metrics mb-3">
    <?php foreach (['listed' => 'check', 'inactive' => 'alert', 'not_listed' => 'x', 'unchecked' => 'history'] as $key => $symbol): ?>
        <a class="card pim-metric tint-<?= $symbol ?> <?= $status === $key ? 'is-on' : '' ?>" href="<?= e($url(['status' => $status === $key ? '' : $key])) ?>">
            <span class="pim-metric-icon"><?= icon($symbol, 20) ?></span>
            <span class="small text-secondary"><?= e(Marketplace::STATUSES[$key]) ?></span>
            <strong><?= number_format($counts[$key]) ?></strong>
        </a>
    <?php endforeach; ?>
</div>
<?php if ($counts['error']): ?>
    <p class="small mb-3"><a href="<?= e($url(['status' => 'error'])) ?>"><?= number_format($counts['error']) ?> SKU(s) had a problem</a></p>
<?php endif; ?>

<form class="pim-filter card card-body mb-3" method="get" action="<?= e($base) ?>">
    <input type="hidden" name="company" value="<?= e($company) ?>">
    <label class="pim-search"><span class="visually-hidden">Search</span>
        <input type="search" class="form-control" name="q" placeholder="Search product name or SKU" value="<?= e($q) ?>" maxlength="100"></label>
    <label><span class="visually-hidden">Status</span><select class="form-select" name="status">
        <option value="">All statuses</option>
        <?php foreach (Marketplace::STATUSES as $key => $label): ?><option value="<?= e($key) ?>" <?= $key === $status ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
    </select></label>
    <button type="submit" class="btn btn-primary"><?= icon('search', 16) ?> Search</button>
</form>

<div class="card pim-table-card">
    <div class="pim-card-heading"><strong><?= number_format($total) ?> SKUs · <?= e($name) ?></strong><span class="small text-secondary">Page <?= $page ?> of <?= $pages ?></span></div>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th scope="col">Product</th><th scope="col">SKU</th><th scope="col">Our price</th><th scope="col"><?= e($title) ?> price</th><th scope="col"><?= $idLabel ?></th><th scope="col">Status</th><th scope="col">Checked</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <?php $s = $row['status'] ?? 'unchecked'; ?>
            <tr>
                <td><div class="pim-product"><?= $thumb($row['image_url']) ?><div><a class="fw-semibold" href="/pim/product?id=<?= (int) $row['product_id'] ?>"><?= e($row['name']) ?></a><div class="small text-secondary"><?= e(implode(' · ', array_filter([$row['size'], $row['colour']]))) ?></div></div></div></td>
                <td class="text-nowrap"><?= e($row['sku']) ?></td>
                <td class="text-nowrap">₹<?= number_format((float) $row['price'], 2) ?></td>
                <td class="text-nowrap"><?= $row['channel_price'] === null ? '—' : '₹' . number_format((float) $row['channel_price'], 2) ?></td>
                <td><?= e($row['external_id'] ?? '—') ?></td>
                <td><span class="pim-pill <?= $pill[$s] ?>" title="<?= e($row['note'] ?? '') ?>"><?= e(Marketplace::STATUSES[$s]) ?></span></td>
                <td class="small text-secondary text-nowrap"><?= $row['checked_at'] ? e(date('j M, g:i a', strtotime($row['checked_at']))) : '—' ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="7" class="pim-empty">No SKUs here.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?php if ($pages > 1): ?>
        <nav class="pim-pagination" aria-label="Pages">
            <?php if ($page > 1): ?><a class="btn btn-outline-primary btn-sm" href="<?= e($url(['page' => $page - 1])) ?>">Previous</a><?php endif; ?>
            <span>Page <?= $page ?> / <?= $pages ?></span>
            <?php if ($page < $pages): ?><a class="btn btn-outline-primary btn-sm" href="<?= e($url(['page' => $page + 1])) ?>">Next</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</div>
