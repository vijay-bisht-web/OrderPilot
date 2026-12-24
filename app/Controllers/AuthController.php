<?php

class AuthController
{
    /** A real bcrypt hash of a random string. Checked when the email is unknown so both cases take equally long. */
    private const DUMMY_HASH = '$2y$10$d140XMbLl0mfUX9BWdxlhOz8vlY/h1DCHjS9M1KA9sRCSMtDg4vaa';

    public function showLogin(string $error = ''): void
    {
        // Already signed in (your browser kept the session): the login form would only confuse, go to the app
        if ($error === '' && isset($_SESSION['admin_id'])) {
            redirect('/');
        }

        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));

        // The login page script asks for JSON so it can show a popup without reloading the page
        if ($error !== '' && wantsJson()) {
            $status = http_response_code();
            jsonResponse(['ok' => false, 'error' => $error], $status >= 400 ? $status : 401);
        }

        require __DIR__ . '/../Views/auth/login.php';
    }

    public function login(): void
    {
        $this->checkCsrf();

        $db    = getConnection();
        $email = mb_strtolower(mb_substr(trim((string) ($_POST['email'] ?? '')), 0, 150));
        $ip    = clientIp();

        if (turnstileEnabled() && !$this->robotCheckPassed($ip)) {
            http_response_code(400);
            $this->showLogin('Please complete the "I am not a robot" check and try again.');
            return;
        }

        // Slow down password guessing without letting a stranger lock YOU out:
        // 5 misses from one address on one email, 20 from one address, or 30 on one email from anywhere
        $count = function (string $sql, array $params) use ($db): int {
            $statement = $db->prepare($sql . ' AND attempted_at > (NOW() - INTERVAL 15 MINUTE)');
            $statement->execute($params);
            return (int) $statement->fetchColumn();
        };

        if ($count('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND ip = ?', [$email, $ip]) >= 5
            || $count('SELECT COUNT(*) FROM login_attempts WHERE ip = ?', [$ip]) >= 20
            || $count('SELECT COUNT(*) FROM login_attempts WHERE email = ?', [$email]) >= 30) {
            header('Retry-After: 900');
            http_response_code(429);
            $this->showLogin('Too many wrong attempts. Try again in 15 minutes.');
            return;
        }

        $statement = $db->prepare('SELECT * FROM admins WHERE email = ?');
        $statement->execute([$email]);
        $admin = $statement->fetch();

        // Unknown email: still do a full password check, against a real hash of the same cost, so timing gives nothing away
        $password = (string) ($_POST['password'] ?? '');
        $against  = $admin['password_hash'] ?? ($db->query('SELECT password_hash FROM admins LIMIT 1')->fetchColumn() ?: self::DUMMY_HASH);
        $valid    = password_verify($password, $against) && $admin;

        if (!$valid) {
            $db->prepare('INSERT INTO login_attempts (ip, email, attempted_at) VALUES (?, ?, NOW())')->execute([$ip, $email]);
            logActivity('login_failed', null, null, filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : 'not an email address');
            $this->showLogin('Wrong email or password.');
            return;
        }

        $db->prepare('DELETE FROM login_attempts WHERE email = ? AND ip = ?')->execute([$email, $ip]);

        // Store the password again with today's recommended settings if the old hash is out of date
        if (password_needs_rehash($admin['password_hash'], PASSWORD_DEFAULT)) {
            $db->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $admin['id']]);
        }

        session_regenerate_id(true);

        if (!empty($admin['totp_enabled'])) {
            // Password is right; now ask for the code from the authenticator app
            $_SESSION['pending_2fa']    = (int) $admin['id'];
            $_SESSION['pending_2fa_at'] = time();
            $_SESSION['csrf']           = bin2hex(random_bytes(32));
            $this->go('/login/2fa');
        }

        $this->completeLogin($admin);
    }

    public function showTwoFactor(string $error = ''): void
    {
        $this->pendingAdmin();

        if ($error !== '' && wantsJson()) {
            $status = http_response_code();
            jsonResponse(['ok' => false, 'error' => $error], $status >= 400 ? $status : 401);
        }

        require __DIR__ . '/../Views/auth/two_factor.php';
    }

    public function verifyTwoFactor(): void
    {
        $this->checkCsrf();
        $admin = $this->pendingAdmin();
        $ip    = clientIp();

        if (!RateLimit::hit('2fa:' . $admin['id'], 6, 900) || !RateLimit::hit('2fa-ip:' . $ip, 20, 900)) {
            header('Retry-After: 900');
            http_response_code(429);
            $this->showTwoFactor('Too many wrong codes. Try again in 15 minutes.');
            return;
        }

        $code   = (string) ($_POST['code'] ?? '');
        $secret = Crypto::decrypt((string) $admin['totp_secret_enc']);
        $step   = TotpAuth::verify($secret, $code, $admin['totp_last_step'] !== null ? (int) $admin['totp_last_step'] : null);
        $db     = getConnection();

        if ($step !== null) {
            // Only one request can claim a given 30-second step, even if two arrive at the same instant
            $claim = $db->prepare('UPDATE admins SET totp_last_step = ? WHERE id = ? AND (totp_last_step IS NULL OR totp_last_step < ?)');
            $claim->execute([$step, $admin['id'], $step]);

            if ($claim->rowCount() !== 1) {
                $this->showTwoFactor('That code was already used. Wait for the next one.');
                return;
            }
        } elseif (!$this->useRecoveryCode($admin, $code)) {
            logActivity('login_2fa_failed', 'admin', (int) $admin['id']);
            $this->showTwoFactor('That code is not right. Check the time on your phone and try again.');
            return;
        }

        RateLimit::clear('2fa:' . $admin['id']);
        $this->completeLogin($admin);
    }

    public function logout(): void
    {
        $this->checkCsrf();
        logActivity('logout');

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
        }

        session_destroy();

        header('Location: /login');
        exit;
    }

    /** Shared last step of a successful login. */
    private function completeLogin(array $admin): never
    {
        session_regenerate_id(true);

        $_SESSION = [
            'admin_id'     => (int) $admin['id'],
            'admin_name'   => $admin['name'],
            'csrf'         => bin2hex(random_bytes(32)),
            'logged_in_at' => time(),
            'pw_stamp'     => (string) ($admin['password_changed_at'] ?? ''),
        ];

        logActivity('login');

        $this->go('/');
    }

    /** Sends the browser on to the next page: a redirect for a normal form post, JSON for the login page script. */
    private function go(string $path): never
    {
        if (wantsJson()) {
            jsonResponse(['ok' => true, 'redirect' => $path]);
        }

        header('Location: ' . $path);
        exit;
    }

    /** The admin who has entered the right password but not yet the code. Sends everyone else back to login. */
    private function pendingAdmin(): array
    {
        $id = (int) ($_SESSION['pending_2fa'] ?? 0);

        if ($id === 0 || time() - (int) ($_SESSION['pending_2fa_at'] ?? 0) > 300) {
            unset($_SESSION['pending_2fa'], $_SESSION['pending_2fa_at']);
            $this->go('/login');
        }

        $statement = getConnection()->prepare('SELECT * FROM admins WHERE id = ? AND totp_enabled = 1');
        $statement->execute([$id]);
        $admin = $statement->fetch();

        if (!$admin) {
            $this->go('/login');
        }

        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));

        return $admin;
    }

    /** One-time backup codes, for when the phone is lost. Each works once. */
    private function useRecoveryCode(array $admin, string $code): bool
    {
        $code   = strtolower(preg_replace('/[^a-z0-9]/i', '', $code));
        $stored = json_decode((string) $admin['recovery_codes'], true) ?: [];

        if (strlen($code) !== 10) {
            return false;
        }

        $hash = hash('sha256', $code);

        foreach ($stored as $i => $known) {
            if (hash_equals($known, $hash)) {
                unset($stored[$i]);
                // Swap only if the list is still exactly what we read, so one code cannot be spent twice in parallel
                $swap = getConnection()->prepare('UPDATE admins SET recovery_codes = ? WHERE id = ? AND recovery_codes = ?');
                $swap->execute([json_encode(array_values($stored)), $admin['id'], $admin['recovery_codes']]);

                if ($swap->rowCount() !== 1) {
                    return false;
                }

                logActivity('recovery_code_used', 'admin', (int) $admin['id']);
                return true;
            }
        }

        return false;
    }

    /** Asks Cloudflare whether the "I am not a robot" box was passed. If Cloudflare cannot be reached, the answer is no. */
    private function robotCheckPassed(string $ip): bool
    {
        $token = (string) ($_POST['cf-turnstile-response'] ?? '');

        if ($token === '') {
            return false;
        }

        $secret   = (string) env('TURNSTILE_SECRET_KEY');
        $response = HttpClient::request('POST', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', [
            'form'      => ['secret' => $secret, 'response' => $token, 'remoteip' => $ip],
            'provider'  => 'turnstile',
            'redact'    => [$secret],
            'retries'   => 1,
            'timeout'   => 8,
        ]);

        return ($response['json']['success'] ?? false) === true;
    }

    private function checkCsrf(): void
    {
        checkCsrf();
    }
}
