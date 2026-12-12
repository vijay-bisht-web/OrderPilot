<?php
$path  = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$adminName = (string) ($_SESSION['admin_name'] ?? 'Admin');
$initials  = strtoupper(mb_substr($adminName, 0, 1) . (mb_substr(strrchr(' ' . $adminName, ' '), 1, 1) ?: ''));

$menu = [
    'Overview' => [['/', 'Dashboard', 'dashboard', true], ['/reports', 'Reports', 'chart', false]],
    'Sales'    => [['/orders', 'Orders', 'bag', false], ['/products', 'Products', 'package', false], ['/customers', 'Customers', 'users', false]],
    'Shipping' => [['/shipments', 'Shipments', 'truck', false], ['/ndr', 'Failed deliveries', 'alert', false], ['/rto', 'RTO', 'return', false]],
    'Money'    => [['/payments', 'Payments', 'rupee', false], ['/returns', 'Returns and refunds', 'undo', false]],
    'System'   => [['/settings', 'Settings', 'sliders', false], ['/logs', 'Logs', 'file', false]],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#e9f1f9">
    <title>OrderPilot</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= asset('css/app.css') ?>" rel="stylesheet">
</head>
<body>
    <div class="bg-mesh"></div>
    <div id="progress"></div>
    <div class="scrim" id="scrim"></div>

    <div class="app">
        <aside class="sidebar" id="sidebar" aria-label="Main menu">
            <a class="brand" href="/">
                <span class="brand-mark"><?= icon('package', 22) ?></span>
                <span>
                    <span class="brand-name d-block">OrderPilot</span>
                    <span class="brand-sub">Order management</span>
                </span>
            </a>

            <nav class="side-nav">
                <?php foreach ($menu as $group => $links): ?>
                    <div class="side-group">
                        <div class="side-title"><?= e($group) ?></div>
                        <?php foreach ($links as [$href, $label, $iconName, $exact]): ?>
                            <?php $on = $exact ? $path === $href : str_starts_with($path, $href); ?>
                            <a class="side-link <?= $on ? 'active' : '' ?>" href="<?= $href ?>" <?= $on ? 'aria-current="page"' : '' ?>>
                                <?= icon($iconName) ?><span><?= e($label) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </nav>

            <div class="side-foot">
                <div class="user-chip">
                    <span class="avatar"><?= e($initials) ?></span>
                    <span class="flex-grow-1 text-truncate">
                        <span class="user-name d-block text-truncate"><?= e($adminName) ?></span>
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
                <span class="mobile-brand">OrderPilot</span>
                <div class="today"><strong><?= date('l') ?></strong>, <?= date('j F Y') ?></div>
                <div class="ms-auto d-flex align-items-center gap-2">
                    <?php if (!str_starts_with($path, '/orders')): ?>
                        <a class="btn btn-primary btn-sm" href="/orders/new"><?= icon('plus', 16) ?> New order</a>
                    <?php endif; ?>
                </div>
            </header>

            <main class="content">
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

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?= asset('js/ui.js') ?>"></script>
</body>
</html>
