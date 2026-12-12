<?php

class AuthController
{
    public function showLogin(string $error = ''): void
    {
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
        require __DIR__ . '/../Views/auth/login.php';
    }

    public function login(): void
    {
        $this->checkCsrf();

        $db    = getConnection();
        $email = mb_substr(trim($_POST['email'] ?? ''), 0, 150);
        $ip    = $_SERVER['REMOTE_ADDR'] ?? '';

        // Slow down password guessing: 5 misses per email or 10 per address in 15 minutes
        $recent = $db->prepare(
            'SELECT SUM(email = ?) AS by_email, COUNT(*) AS by_ip FROM login_attempts WHERE ip = ? AND attempted_at > (NOW() - INTERVAL 15 MINUTE)'
        );
        $recent->execute([$email, $ip]);
        $counts = $recent->fetch();

        $byEmail = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > (NOW() - INTERVAL 15 MINUTE)');
        $byEmail->execute([$email]);

        if ((int) $byEmail->fetchColumn() >= 5 || (int) $counts['by_ip'] >= 10) {
            http_response_code(429);
            $this->showLogin('Too many wrong attempts. Try again in 15 minutes.');
            return;
        }

        $statement = $db->prepare('SELECT * FROM admins WHERE email = ?');
        $statement->execute([$email]);
        $admin = $statement->fetch();

        if (!$admin || !password_verify($_POST['password'] ?? '', $admin['password_hash'])) {
            $db->prepare('INSERT INTO login_attempts (ip, email, attempted_at) VALUES (?, ?, NOW())')->execute([$ip, $email]);
            $this->showLogin('Wrong email or password.');
            return;
        }

        $db->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([$email]);

        session_regenerate_id(true);
        $_SESSION['admin_id']   = $admin['id'];
        $_SESSION['admin_name'] = $admin['name'];
        $_SESSION['csrf']       = bin2hex(random_bytes(32));
        logActivity('login');

        header('Location: /');
        exit;
    }

    public function logout(): void
    {
        $this->checkCsrf();
        $_SESSION = [];
        session_destroy();

        header('Location: /login');
        exit;
    }

    private function checkCsrf(): void
    {
        if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
            http_response_code(403);
            exit('Form expired. Go back and refresh the page.');
        }
    }
}