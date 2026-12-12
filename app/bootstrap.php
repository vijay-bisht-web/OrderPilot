<?php

/**
 * Shared start-up for the website (public/index.php) and the background worker (bin/worker.php).
 * Sets the timezone, error handling, class loading and, for web requests, a hardened session.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Core/helpers.php';

date_default_timezone_set('Asia/Kolkata');

define('APP_ENV', env('APP_ENV', 'local'));
define('ROOT_PATH', dirname(__DIR__));

// Loads a class from the first folder that has a file with its name
spl_autoload_register(function (string $class): void {
    foreach (['Core', 'Services', 'Services/Delhivery', 'Services/Shopify', 'Services/WooCommerce', 'Controllers'] as $folder) {
        $file = __DIR__ . '/' . $folder . '/' . $class . '.php';

        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
});

// ---- Errors: show them while developing, hide them on a live server ----

ini_set('display_errors', APP_ENV === 'production' ? '0' : '1');
error_reporting(E_ALL);

function writeErrorLog(string $message): void
{
    $folder = ROOT_PATH . '/storage/logs';

    if (!is_dir($folder)) {
        @mkdir($folder, 0775, true);
    }

    @file_put_contents($folder . '/app.log', '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n", FILE_APPEND);
}

set_exception_handler(function (Throwable $error): void {
    writeErrorLog(get_class($error) . ': ' . $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine());

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Error: ' . $error->getMessage() . "\n");
        exit(1);
    }

    http_response_code(500);

    if (APP_ENV === 'production') {
        echo 'Something went wrong. The error has been logged.';
    } else {
        echo '<pre>' . htmlspecialchars((string) $error) . '</pre>';
    }
});

// ---- Web sessions and security headers ----

if (PHP_SAPI !== 'cli') {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    // Log out after 2 hours without activity
    if (isset($_SESSION['admin_id']) && time() - ($_SESSION['last_seen'] ?? time()) > 7200) {
        session_unset();
        session_destroy();
        session_start();
    }
    $_SESSION['last_seen'] = time();

    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');

    if ($isHttps) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}
