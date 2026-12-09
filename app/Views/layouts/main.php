<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>OrderPilot</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
    <nav class="navbar bg-white border-bottom px-3">
        <span class="navbar-brand fw-bold">OrderPilot</span>
        <form method="post" action="/logout" class="d-flex align-items-center gap-3">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
            <span><?= htmlspecialchars($_SESSION['admin_name']) ?></span>
            <button class="btn btn-outline-secondary btn-sm">Log out</button>
        </form>
    </nav>

    <div class="container-fluid">
        <div class="row">
            <aside class="col-md-2 bg-white border-end p-3" style="min-height: calc(100vh - 57px);">
<?php $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH); ?>
<ul class="nav nav-pills flex-column">
    <li class="nav-item"><a class="nav-link <?= $path === '/' ? 'active' : '' ?>" href="/">Dashboard</a></li>
    <li class="nav-item"><a class="nav-link <?= str_starts_with($path, '/orders') ? 'active' : '' ?>" href="/orders">Orders</a></li>
    <li class="nav-item"><a class="nav-link <?= str_starts_with($path, '/products') ? 'active' : ''?>" href="/products">Products</a></li>
    <li class="nav-item"><a class="nav-link <?= str_starts_with($path, '/customers') ? 'active' : '' ?>" href="/customers">Customers</a></li>
</ul>
            </aside>
            <main class="col-md-10 p-4">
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
</body>
</html>