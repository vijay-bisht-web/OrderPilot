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

        $statement = getConnection()->prepare('SELECT * FROM admins WHERE email = ?');
        $statement->execute([trim($_POST['email'] ?? '')]);
        $admin = $statement->fetch();

        if (!$admin || !password_verify($_POST['password'] ?? '', $admin['password_hash'])) {
            $this->showLogin('Wrong email or password.');
            return;
        }

        session_regenerate_id(true);
        $_SESSION['admin_id']   = $admin['id'];
        $_SESSION['admin_name'] = $admin['name'];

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