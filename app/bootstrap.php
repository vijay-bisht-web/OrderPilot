<?php

/**
 * Shared start-up for the website (public/index.php) and the background worker (bin/worker.php).
 * Sets the timezone, error handling, class loading and, for web requests, a hardened session.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Core/helpers.php';

date_default_timezone_set('Asia/Kolkata');

// Safe by default. A request only counts as "local" when it really comes from this PC (the connection itself,
// which a visitor cannot fake) AND is addressed to a local name AND was not passed on by a proxy.
// The Host header alone is never trusted. Anything else is treated as live: errors hidden, stricter rules.
// Set APP_ENV=production in .env on the live server anyway, so this guess is never needed.
$requestHost = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
$fromThisPc  = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) && empty($_SERVER['HTTP_X_FORWARDED_FOR']);
$hostIsLocal = PHP_SAPI !== 'cli' && $fromThisPc && ($requestHost === 'localhost' || $requestHost === '127.0.0.1' || $requestHost === '[::1]'
    || preg_match('/\.(test|localhost|local)$/', $requestHost) === 1);
define('APP_ENV', env('APP_ENV', $hostIsLocal ? 'local' : 'production'));
define('ROOT_PATH', dirname(__DIR__));

// Loads a class from the first folder that has a file with its name
spl_autoload_register(function (string $class): void {
    foreach (['Core', 'Services', 'Services/Delhivery', 'Services/Shopify', 'Services/WooCommerce', 'Services/Storage', 'Services/Marketplace', 'Controllers'] as $folder) {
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
    // Only trust "this came over https" from a proxy when you say so (TRUST_PROXY=true in .env)
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (env('TRUST_PROXY') === 'true' && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    // On a live server, plain http is sent to https (the health check stays reachable for uptime monitors)
    if (APP_ENV === 'production' && !$isHttps && env('FORCE_HTTPS') !== 'false'
        && parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) !== '/health') {
        $target = 'https://' . preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) . ($_SERVER['REQUEST_URI'] ?? '/');
        header('Location: ' . $target, true, 301);
        exit;
    }

    ini_set('session.use_strict_mode', '1');       // refuse session ids the server did not create
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', '43200');    // matches the 12-hour limit below; the default (24 min) would log you out early
    session_name('orderpilot_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    // The Shield's first checkpoint: blocked addresses never get as far as a session
    Shield::early();

    // Uptime pings and store webhooks never need a session; not creating one stops them filling the disk with empty files
    $noSession = in_array(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), ['/health', '/webhooks/shopify', '/webhooks/woocommerce'], true);

    if ($noSession) {
        $_SESSION = [];
    } else {
        session_start();
    }

    // Log out after 2 hours without activity, or 12 hours after logging in, whichever comes first
    $now = time();
    if (isset($_SESSION['admin_id']) && ($now - ($_SESSION['last_seen'] ?? $now) > 7200 || $now - ($_SESSION['logged_in_at'] ?? $now) > 43200)) {
        session_unset();
        session_destroy();
        session_start();
    }

    if (isset($_SESSION['admin_id'])) {
        $_SESSION['last_seen'] = $now;
    }

    // The Shield's second checkpoint: trap addresses, hacking tools and attack text. A logged-in admin always passes.
    Shield::late();

    // One random value per request lets our own inline scripts run while injected ones are blocked
    define('CSP_NONCE', rtrim(base64_encode(random_bytes(16)), '='));

    $policy = [
        "default-src 'self'",
        "script-src 'self' 'nonce-" . CSP_NONCE . "'" . (turnstileEnabled() ? ' https://challenges.cloudflare.com' : ''),
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' data: blob: https://cdn.shopify.com https://*.r2.cloudflarestorage.com",
        "font-src 'self'",
        "connect-src 'self'",
        'frame-src ' . (turnstileEnabled() ? 'https://challenges.cloudflare.com' : "'none'"),
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self'",
        "frame-ancestors 'none'",
    ];
    if ($isHttps) {
        $policy[] = 'upgrade-insecure-requests';
    }

    header('Content-Security-Policy: ' . implode('; ', $policy));
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    // Private pages must not be kept by the browser: after logout the Back button shows nothing
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
    header_remove('X-Powered-By');

    if ($isHttps) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}
