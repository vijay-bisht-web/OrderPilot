<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Two-step login | OrderPilot</title>
    <meta name="robots" content="noindex, nofollow">
    <link href="<?= asset('vendor/bootstrap/bootstrap.min.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/app.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/motion.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/auth.css') ?>" rel="stylesheet">
    <?php require __DIR__ . '/../partials/theme_boot.php'; ?>
</head>
<body class="auth-page">
    <canvas id="pixelglow" class="pixelglow" aria-hidden="true"></canvas>
    <div class="auth">
        <div class="auth-float">
        <div class="auth-card rise">
            <div class="brand-mark"><?= icon('package', 26) ?></div>
            <h1 class="auth-title">Enter your code</h1>
            <p class="auth-sub">Open your authenticator app and type the 6-digit code. Lost your phone? Use a backup code.</p>

            <form method="post" action="/login/2fa" data-auth>
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">

                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <label for="code" class="form-label">Code</label>
                <input id="code" name="code" class="form-control mb-4" autocomplete="one-time-code" autofocus required maxlength="12">

                <button type="submit" class="btn btn-primary w-100">Continue</button>
            </form>
            <p class="text-center mt-3 mb-0"><a href="/login">Back to login</a></p>
        </div>
        </div>
    </div>
    <script src="<?= asset('js/ui.js') ?>"></script>
    <script src="<?= asset('js/motion.js') ?>"></script>
    <script src="<?= asset('js/pixelglow.js') ?>" defer></script>
    <script src="<?= asset('js/auth.js') ?>" defer></script>
</body>
</html>
