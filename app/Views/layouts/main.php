<?php
$path  = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$isPim = $path === '/pim' || str_starts_with($path, '/pim/');
$workspaceHome = $isPim ? '/pim' : '/';
$adminName = (string) ($_SESSION['admin_name'] ?? 'Admin');
$initials  = strtoupper(mb_substr($adminName, 0, 1) . (mb_substr(strrchr(' ' . $adminName, ' '), 1, 1) ?: ''));

$stockAlerts = 0;
if (!$isPim) {
    try {
        $stockAlerts = (int) getConnection()->query('SELECT COUNT(*) FROM product_variants WHERE stock <= ' . InventoryService::lowAt())->fetchColumn();
    } catch (Throwable $e) {
        $stockAlerts = 0;
    }
}

$menu = $isPim ? [
    'PIM overview' => [['/pim', 'Dashboard', 'dashboard', true]],
    'Catalogue'    => [['/pim/product/new', 'Add product', 'plus', false], ['/pim/make-catalogue', 'Make catalogue', 'file', false], ['/pim/catalogue', 'Product catalogue', 'package', false], ['/pim/variants', 'Variants', 'bag', false], ['/pim/attributes', 'Attributes', 'sliders', false], ['/pim/assets', 'Digital assets', 'file', false]],
    'Marketplaces' => [['/pim/flipkart', 'Flipkart', 'bag', false], ['/pim/amazon', 'Amazon', 'package', false]],
    'Distribution' => [['/pim/channels', 'Channels', 'warehouse', false], ['/pim/sync', 'Product sync', 'refresh', false]],
    'PIM system'   => [['/pim/data-check', 'Data check', 'check', false], ['/pim/logs', 'Activity logs', 'history', false], ['/pim/settings', 'Settings', 'sliders', false]],
] : [
    'Overview' => [['/', 'Dashboard', 'dashboard', true], ['/reports', 'Reports', 'chart', false]],
    'Sales'    => [['/orders', 'Orders', 'bag', false], ['/products', 'Products', 'package', false], ['/inventory', 'Inventory', 'warehouse', false], ['/customers', 'Customers', 'users', false]],
    'Shipping' => [['/shipments', 'Shipments', 'truck', false], ['/ndr', 'Failed deliveries', 'alert', false], ['/rto', 'RTO', 'return', false]],
    'Money'    => [['/payments', 'Payments', 'rupee', false], ['/returns', 'Returns and refunds', 'undo', false]],
    'System'   => [['/settings', 'Settings', 'sliders', false], ['/security', 'Security', 'shield', false], ['/data-check', 'Data check', 'check', false], ['/logs', 'Logs', 'file', false]],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#D9FAF6">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf" content="<?= e($_SESSION['csrf'] ?? '') ?>">
    <title><?= $isPim ? 'PIM | OrderPilot' : 'OrderPilot' ?></title>
    <link href="<?= asset('vendor/bootstrap/bootstrap.min.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/app.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/motion.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/pages.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/pim.css') ?>" rel="stylesheet">
    <?php require __DIR__ . '/../partials/theme_boot.php'; ?>
</head>
<body class="<?= $isPim ? 'workspace-pim' : 'workspace-order' ?>">
    <div class="bg-mesh"></div>
    <div id="progress"></div>
    <div class="scrim" id="scrim"></div>

    <div class="app">
        <aside class="sidebar" id="sidebar" aria-label="Main menu">
            <a class="brand" href="<?= $workspaceHome ?>" title="<?= $isPim ? 'PIM workspace' : 'OrderPilot' ?>">
                <span class="brand-mark"><?= icon('package', 22) ?></span>
                <span>
                    <span class="brand-name d-block"><?= $isPim ? 'OrderPilot PIM' : 'OrderPilot' ?></span>
                    <span class="brand-sub"><?= $isPim ? 'Product information' : 'Order management' ?></span>
                </span>
            </a>

            <nav class="side-nav">
                <?php foreach ($menu as $group => $links): ?>
                    <?php
                    $groupId = 'grp-' . str_replace(' ', '-', strtolower($group));
                    $hasActive = false;
                    foreach ($links as [$href, , , $exact]) {
                        if ($exact ? $path === $href : (str_starts_with($path, $href) || ($href === '/pim/catalogue' && $path === '/pim/product'))) { $hasActive = true; }
                    }
                    ?>
                    <div class="side-group <?= $hasActive ? 'open' : '' ?>">
                        <button type="button" class="side-title" data-group="<?= e($group) ?>" aria-expanded="<?= $hasActive ? 'true' : 'false' ?>" aria-controls="<?= $groupId ?>">
                            <span><?= e($group) ?></span><?= icon('chevron', 14) ?>
                        </button>
                        <div class="side-items" id="<?= $groupId ?>"><div class="side-items-inner">
                            <?php foreach ($links as [$href, $label, $iconName, $exact]): ?>
                                <?php $on = $exact ? $path === $href : (str_starts_with($path, $href) || ($href === '/pim/catalogue' && $path === '/pim/product')); ?>
                                <a class="side-link <?= $on ? 'active' : '' ?>" href="<?= $href ?>" title="<?= e($label) ?>" <?= $on ? 'aria-current="page"' : '' ?>>
                                    <?= icon($iconName) ?><span><?= e($label) ?></span>
                                    <?php if ($href === '/inventory' && $stockAlerts > 0): ?><span class="side-badge" title="<?= $stockAlerts ?> variants low or out of stock"><?= $stockAlerts > 99 ? '99+' : $stockAlerts ?></span><?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                        </div></div>
                    </div>
                <?php endforeach; ?>
            </nav>

            <div class="side-foot">
                <div class="user-chip">
                    <span class="avatar"><?= e($initials) ?></span>
                    <span class="flex-grow-1 text-truncate">
                        <a href="/account" class="user-name d-block text-truncate text-decoration-none" title="Account and security"><?= e($adminName) ?></a>
                        <span class="user-role">Admin</span>
                    </span>
                    <form method="post" action="/logout" class="m-0">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <button class="icon-btn" title="Log out" aria-label="Log out"><?= icon('logout') ?></button>
                    </form>
                </div>
            </div>
        </aside>

        <div class="main">
            <header class="topbar">
                <button type="button" class="icon-btn" id="menuToggle" aria-label="Open menu" aria-controls="sidebar"><?= icon('menu', 22) ?></button>
                <button type="button" class="icon-btn" id="sideToggle" aria-label="Shrink or expand the menu" title="Shrink or expand the menu"><?= icon('panel', 20) ?></button>
                <span class="mobile-brand"><?= $isPim ? 'PIM' : 'OrderPilot' ?></span>
                <div class="today"><strong><?= date('l') ?></strong>, <?= date('j F Y') ?></div>
                <div class="ms-auto d-flex align-items-center gap-2">
                    <nav class="workspace-switch" aria-label="Workspace">
                        <a href="/" <?= !$isPim ? 'aria-current="page"' : '' ?>>OrderPilot</a>
                        <a href="/pim" <?= $isPim ? 'aria-current="page"' : '' ?>>PIM</a>
                    </nav>
                    <button type="button" class="icon-btn theme-btn" id="themeToggle" aria-label="Switch to dark theme" title="Dark or light theme">
                        <span class="when-light"><?= icon('moon', 20) ?></span><span class="when-dark"><?= icon('sun', 20) ?></span>
                    </button>
                    <?php if (!$isPim && !str_starts_with($path, '/orders')): ?>
                        <a class="btn btn-primary btn-sm" href="/orders/new"><?= icon('plus', 16) ?> New order</a>
                    <?php endif; ?>
                </div>
            </header>

            <main class="content">
                <?php
                // Pages opened from another page get a "<" that goes back to where you came from (the address below is the fallback)
                $backMap  = ['/orders/view' => '/orders', '/orders/new' => '/orders', '/products/variants' => '/products',
                             '/inventory/history' => '/inventory', '/inventory/log' => '/inventory', '/settings/edit' => '/settings',
                             '/settings/unlock' => '/settings', '/settings/delhivery-tools' => '/settings', '/account' => '/', '/security' => '/', '/pim/product' => '/pim/catalogue', '/payments/remittances' => '/payments', '/payments/remittances/view' => '/payments/remittances'];
                $backHref = $backMap[$path] ?? null;
                ?>
                <?php if ($backHref): ?>
                    <div class="back-row"><a href="<?= e($backHref) ?>" class="back-btn" data-back aria-label="Back to the previous page" title="Back"><?= icon('chevron', 18) ?></a></div>
                <?php endif; ?>
                <?php foreach (takeFlash() as $message): ?>
                    <div class="alert alert-<?= e($message['type']) ?>"><?= e($message['message']) ?></div>
                <?php endforeach; ?>
                <?php if (!empty($_SESSION['import_errors'])): ?>
                    <div class="card border-danger mb-4">
                        <div class="card-header text-danger">Import problems (nothing was saved)</div>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($_SESSION['import_errors'] as $problem): ?>
                                <li class="list-group-item"><?= e($problem) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php unset($_SESSION['import_errors']); ?>
                <?php endif; ?>
                <?= $content ?>
            </main>
        </div>
    </div>

    <script src="<?= asset('vendor/bootstrap/bootstrap.bundle.min.js') ?>"></script>
    <script src="<?= asset('js/ui.js') ?>"></script>
    <script src="<?= asset('js/motion.js') ?>"></script>
    <?php if (!$isPim): ?><script src="<?= asset('js/sync.js') ?>"></script><?php else: ?><script src="<?= asset('js/pim.js') ?>"></script><?php endif; ?>
    <script src="<?= asset('js/datepicker.js') ?>"></script>
    <script src="<?= asset('js/filters.js') ?>"></script>
    <script src="<?= asset('js/selection.js') ?>"></script>
</body>
</html>
