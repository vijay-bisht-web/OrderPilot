<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Login | OrderPilot</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= asset('css/app.css') ?>" rel="stylesheet">
</head>
<body>
    <div class="bg-mesh"></div>
    <div class="auth">
        <div class="auth-card rise">
            <div class="brand-mark"><?= icon('package', 26) ?></div>
            <h1 class="auth-title">OrderPilot</h1>
            <p class="auth-sub">Sign in to manage your orders</p>

            <form method="post" action="/login">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">

                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <label for="email" class="form-label">Email</label>
                <input type="email" id="email" name="email" class="form-control mb-3" autocomplete="username" autofocus required>

                <label for="password" class="form-label">Password</label>
                <input type="password" id="password" name="password" class="form-control mb-4" autocomplete="current-password" required>

                <button type="submit" class="btn btn-primary w-100">Log in</button>
            </form>
        </div>
    </div>
    <script src="<?= asset('js/ui.js') ?>"></script>
</body>
</html>
