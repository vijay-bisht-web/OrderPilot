<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Login | OrderPilot</title>
    <meta name="robots" content="noindex, nofollow">
    <link href="<?= asset('vendor/bootstrap/bootstrap.min.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/app.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/motion.css') ?>" rel="stylesheet">
    <link href="<?= asset('css/auth.css') ?>" rel="stylesheet">
    <?php require __DIR__ . '/../partials/theme_boot.php'; ?>
</head>
<body class="auth-page">
    <canvas id="dotfield" class="pixelglow dotfield" aria-hidden="true"></canvas>
    <div class="auth">
        <div class="auth-float">
        <div class="auth-card rise">
            <div class="brand-mark"><?= icon('package', 26) ?></div>
            <h1 class="auth-title">Order<span class="serif">Pilot</span></h1>
            <p class="auth-sub">Sign in to manage your orders</p>

            <form method="post" action="/login" data-auth>
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">

                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <label for="email" class="form-label">Email</label>
                <input type="email" id="email" name="email" class="form-control mb-3" placeholder="you@company.com" autocomplete="username" autofocus required>

                <label for="password" class="form-label">Password</label>
                <input type="password" id="password" name="password" class="form-control mb-4" placeholder="Your password" autocomplete="current-password" required>

                <?php if (turnstileEnabled()): ?>
                    <div class="cf-turnstile mb-3" data-sitekey="<?= htmlspecialchars((string) env('TURNSTILE_SITE_KEY')) ?>"></div>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary w-100">Log in</button>
            </form>
        </div>
        </div>
    </div>
    <?php if (turnstileEnabled()): ?><script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script><?php endif; ?>
    <script src="<?= asset('js/ui.js') ?>"></script>
    <script src="<?= asset('js/motion.js') ?>"></script>
    <script src="<?= asset('js/dotfield.js') ?>" defer></script>
    <script src="<?= asset('js/auth.js') ?>" defer></script>
</body>
</html>
