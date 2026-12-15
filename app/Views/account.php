<h1 class="h4 mb-4">Account</h1>

<?php if ($recovery): ?>
    <div class="alert alert-warning" role="alert">
        <strong>Save these backup codes now.</strong> They are shown only once. Each works one time if you lose your phone.
        <div class="row row-cols-2 row-cols-md-4 g-2 mt-2 font-monospace">
            <?php foreach ($recovery as $code): ?><div class="col"><?= e($code) ?></div><?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card"><div class="card-body">
            <h2 class="h6 mb-3">Change password</h2>
            <form method="post" action="/account/password">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <label class="form-label">Current password</label>
                <input type="password" name="current_password" class="form-control mb-3" autocomplete="current-password" required>
                <label class="form-label">New password <span class="text-muted">(at least 10 characters)</span></label>
                <input type="password" name="new_password" class="form-control mb-3" autocomplete="new-password" minlength="10" required>
                <label class="form-label">Repeat new password</label>
                <input type="password" name="confirm_password" class="form-control mb-3" autocomplete="new-password" minlength="10" required>
                <button class="btn btn-primary">Change password</button>
            </form>
        </div></div>
    </div>

    <div class="col-lg-6">
        <div class="card"><div class="card-body">
            <h2 class="h6 mb-1">Two-step login</h2>

            <?php if ($admin['totp_enabled']): ?>
                <p class="text-muted">On. Each login also asks for a code from your authenticator app. Backup codes left: <strong><?= (int) $remaining ?></strong>.</p>
                <form method="post" action="/account/2fa/disable">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <label class="form-label">Password</label>
                    <input type="password" name="password" class="form-control mb-2" autocomplete="current-password" required>
                    <label class="form-label">Current code from the app</label>
                    <input name="code" class="form-control mb-3" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required>
                    <button class="btn btn-outline-danger" data-confirm="Turn off two-step login?">Turn off</button>
                </form>

            <?php elseif ($setupSecret): ?>
                <p class="text-muted">Scan this with Google Authenticator, Microsoft Authenticator or Authy, then type the 6-digit code it shows.</p>
                <img id="qr" alt="QR code for your authenticator app" width="200" height="200" class="mb-2 border rounded bg-white p-2"
                     data-uri="<?= e($otpUri) ?>">
                <p class="small text-muted mb-3">Cannot scan? Enter this key by hand: <code class="user-select-all"><?= e($setupSecret) ?></code></p>
                <form method="post" action="/account/2fa/enable">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input name="code" class="form-control mb-3" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="6-digit code" required>
                    <button class="btn btn-primary">Turn on</button>
                </form>
                <script src="<?= asset('vendor/qrcode/qrcode.js') ?>"></script>
                <script nonce="<?= nonce() ?>">
                    (function () {
                        var img = document.getElementById('qr');
                        var qr = qrcode(0, 'M');
                        qr.addData(img.getAttribute('data-uri'));
                        qr.make();
                        img.src = qr.createDataURL(5, 2);
                    })();
                </script>

            <?php else: ?>
                <p class="text-muted">Adds a code from your phone to every login, so a stolen password alone is not enough. Recommended.</p>
                <form method="post" action="/account/2fa/start">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <button class="btn btn-primary">Set up</button>
                </form>
            <?php endif; ?>
        </div></div>
    </div>
</div>
