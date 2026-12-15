<?php

/** The admin's own account: change password and two-step login (authenticator app). */
class AccountController
{
    public function index(): void
    {
        $admin = $this->admin();

        // Shown exactly once, right after two-step login is switched on
        $recovery = $_SESSION['new_recovery_codes'] ?? null;
        unset($_SESSION['new_recovery_codes']);

        $setupSecret = $_SESSION['totp_setup_secret'] ?? null;

        view('account', [
            'admin'     => $admin,
            'recovery'  => $recovery,
            'otpUri'    => $setupSecret ? TotpAuth::uri($setupSecret, $admin['email']) : null,
            'setupSecret' => $setupSecret,
            'remaining' => count(json_decode((string) $admin['recovery_codes'], true) ?: []),
        ]);
    }

    public function changePassword(): void
    {
        checkCsrf();
        $admin = $this->admin();

        if (!RateLimit::hit('pw-change:' . $admin['id'], 5, 900)) {
            flash('danger', 'Too many attempts. Try again in 15 minutes.');
            $this->back();
        }

        $current = (string) ($_POST['current_password'] ?? '');
        $new     = (string) ($_POST['new_password'] ?? '');

        if (!password_verify($current, $admin['password_hash'])) {
            flash('danger', 'Your current password is not right.');
        } elseif ($new !== (string) ($_POST['confirm_password'] ?? '')) {
            flash('danger', 'The two new passwords do not match.');
        } elseif (mb_strlen($new) < 10) {
            flash('danger', 'Use at least 10 characters. A short sentence works well.');
        } elseif (hash_equals($current, $new)) {
            flash('danger', 'The new password must be different from the current one.');
        } else {
            getConnection()->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $admin['id']]);
            $this->refreshSessions((int) $admin['id']);
            session_regenerate_id(true);
            logActivity('password_changed', 'admin', (int) $admin['id']);
            flash('success', 'Password changed.');
        }

        $this->back();
    }

    /** Step 1 of two-step login: make a secret and show it as a QR code. Nothing is switched on yet. */
    public function startTwoFactor(): void
    {
        checkCsrf();

        if (!$this->admin()['totp_enabled']) {
            $_SESSION['totp_setup_secret'] = TotpAuth::newSecret();
        }

        $this->back();
    }

    /** Step 2: the person types a code from the app, which proves the app is set up correctly. */
    public function enableTwoFactor(): void
    {
        checkCsrf();
        $admin  = $this->admin();
        $secret = (string) ($_SESSION['totp_setup_secret'] ?? '');

        if ($secret === '' || !RateLimit::hit('2fa-setup:' . $admin['id'], 8, 900)) {
            flash('danger', 'Start again, or wait a few minutes.');
            $this->back();
        }

        $step = TotpAuth::verify($secret, (string) ($_POST['code'] ?? ''));

        if ($step === null) {
            flash('danger', 'That code is not right. Check the time on your phone and try again.');
            $this->back();
        }

        $plain  = [];
        $hashes = [];
        $chars  = 'abcdefghjkmnpqrstuvwxyz23456789';

        for ($i = 0; $i < 8; $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= $chars[random_int(0, strlen($chars) - 1)];
            }
            $plain[]  = substr($code, 0, 5) . '-' . substr($code, 5);
            $hashes[] = hash('sha256', $code);
        }

        getConnection()->prepare(
            'UPDATE admins SET totp_secret_enc = ?, totp_enabled = 1, totp_last_step = ?, recovery_codes = ? WHERE id = ?'
        )->execute([Crypto::encrypt($secret), $step, json_encode($hashes), $admin['id']]);

        unset($_SESSION['totp_setup_secret']);
        $_SESSION['new_recovery_codes'] = $plain;
        $this->refreshSessions((int) $admin['id']);
        session_regenerate_id(true);
        logActivity('2fa_enabled', 'admin', (int) $admin['id']);

        $this->back();
    }

    /** Switching it off needs both the password and a current code, so a stolen open session cannot remove it. */
    public function disableTwoFactor(): void
    {
        checkCsrf();
        $admin = $this->admin();

        if (!RateLimit::hit('2fa-off:' . $admin['id'], 5, 900)) {
            flash('danger', 'Too many attempts. Try again in 15 minutes.');
            $this->back();
        }

        $codeOk = $admin['totp_enabled'] && TotpAuth::verify(
            Crypto::decrypt((string) $admin['totp_secret_enc']),
            (string) ($_POST['code'] ?? ''),
            $admin['totp_last_step'] !== null ? (int) $admin['totp_last_step'] : null
        ) !== null;

        if (!password_verify((string) ($_POST['password'] ?? ''), $admin['password_hash']) || !$codeOk) {
            flash('danger', 'Password or code is not right.');
            $this->back();
        }

        getConnection()->prepare(
            'UPDATE admins SET totp_secret_enc = NULL, totp_enabled = 0, totp_last_step = NULL, recovery_codes = NULL WHERE id = ?'
        )->execute([$admin['id']]);

        $this->refreshSessions((int) $admin['id']);
        session_regenerate_id(true);
        logActivity('2fa_disabled', 'admin', (int) $admin['id']);
        flash('success', 'Two-step login is off.');
        $this->back();
    }

    private function admin(): array
    {
        $statement = getConnection()->prepare('SELECT * FROM admins WHERE id = ?');
        $statement->execute([(int) $_SESSION['admin_id']]);
        $admin = $statement->fetch();

        if (!$admin) {
            $_SESSION = [];
            header('Location: /login');
            exit;
        }

        return $admin;
    }

    /** Marks "something about the login changed now": every other open session is logged out, this one stays in. */
    private function refreshSessions(int $adminId): void
    {
        $now = date('Y-m-d H:i:s');
        getConnection()->prepare('UPDATE admins SET password_changed_at = ? WHERE id = ?')->execute([$now, $adminId]);
        $_SESSION['pw_stamp'] = $now;
    }

    private function back(): never
    {
        header('Location: /account');
        exit;
    }
}
