<?php

/**
 * The junk a blocked visitor sees: convincing, endless fake errors.
 *
 * Every request, to any address, gets a different broken-server answer (fake PHP crashes, database errors,
 * gateway timeouts, Java and Python traces ...). Nothing here is real: the file names, versions and addresses
 * are invented, so an attacker learns nothing about this app, and automatic tools see a server that is
 * falling over and never a login page to attack. Nothing from the request is repeated back (no injection risk).
 */
final class Decoy
{
    private const ROOTS = ['/var/www/legacy-shop', '/srv/www/portal', '/home/deploy/apps/storefront/current', '/opt/webapps/erp-bridge', '/var/www/html/old_site'];
    private const FILES = ['src/Db/Connection.php', 'lib/Session/Handler.php', 'includes/bootstrap.php', 'app/Http/Kernel.php', 'modules/cart/CartRepository.php',
        'vendor/doctrine/dbal/lib/Doctrine/DBAL/Connection.php', 'core/Router/Dispatcher.php', 'plugins/payments/Gateway.php'];
    private const HOSTS = ['db-primary.internal', 'mysql-2.cluster.local', '10.0.4.17', 'redis-cache.internal', 'pg-replica-3.internal'];

    public static function respond(): never
    {
        if (!headers_sent()) {
            $status = [500, 500, 500, 502, 503, 504][random_int(0, 5)];
            http_response_code($status);
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex');
            header_remove('Set-Cookie');
        } else {
            $status = 500;
        }

        // A short pause slows tools down; kept small so a flood cannot tie up the server
        usleep(random_int(60, max(61, min(1500, (int) env('SHIELD_DELAY_MS', '180'))) ) * 1000);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
            exit;
        }

        $accept   = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        $wantJson = str_contains($accept, 'json') && !str_contains($accept, 'html');
        $style    = $wantJson ? 'json' : ['php', 'sql', 'nginx', 'apache', 'segfault', 'java', 'python', 'php'][random_int(0, 7)];

        match ($style) {
            'json'     => self::json($status),
            'php'      => self::php(),
            'sql'      => self::sql(),
            'nginx'    => self::nginx($status),
            'apache'   => self::apache(),
            'segfault' => self::segfault(),
            'java'     => self::java(),
            'python'   => self::python(),
        };

        exit;
    }

    private static function pick(array $list): string
    {
        return $list[random_int(0, count($list) - 1)];
    }

    private static function file(): string
    {
        return self::pick(self::ROOTS) . '/' . self::pick(self::FILES);
    }

    private static function id(int $bytes = 6): string
    {
        return bin2hex(random_bytes($bytes));
    }

    private static function html(string $title, string $body): void
    {
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html><head><title>' . $title . '</title></head><body>' . $body . '</body></html>';
    }

    private static function php(): void
    {
        $f = [self::file(), self::file(), self::file(), self::file()];
        $h = self::pick(self::HOSTS);
        $message = self::pick([
            "SQLSTATE[HY000] [2002] Connection refused (host: $h, port: 3306)",
            "SQLSTATE[HY000] [1040] Too many connections",
            "SQLSTATE[08S01]: Communication link failure: 1153 Got a packet bigger than 'max_allowed_packet' bytes",
            "SQLSTATE[HY000]: General error: 2006 MySQL server has gone away",
        ]);
        self::html('Fatal error', "<br />\n<b>Fatal error</b>:  Uncaught PDOException: $message in {$f[0]}:" . random_int(20, 410)
            . "\nStack trace:\n<pre>#0 {$f[0]}(" . random_int(20, 90) . "): PDO-&gt;__construct('mysql:host=$h...', 'app_rw', Object(SensitiveParameterValue))\n"
            . "#1 {$f[1]}(" . random_int(10, 200) . '): Legacy\\Db\\Connection-&gt;connect()' . "\n"
            . "#2 {$f[2]}(" . random_int(10, 200) . '): Legacy\\Kernel-&gt;boot()' . "\n"
            . "#3 {$f[3]}(" . random_int(1, 60) . '): Legacy\\Kernel-&gt;handle(Object(Request))' . "\n#4 {main}</pre>\n  thrown in <b>{$f[0]}</b> on line <b>" . random_int(20, 410) . '</b><br />');
    }

    private static function sql(): void
    {
        $t = self::pick(['wp_options', 'sessions', 'cart_items', 'users_legacy', 'orders_archive']);
        self::html('Database error', '<h2>Database error</h2><pre>' . self::pick([
            "ERROR 1146 (42S02): Table 'shop_prod.$t' doesn't exist",
            "ERROR 1030 (HY000): Got error 28 from storage engine (no space left on device)",
            "ERROR 1205 (HY000): Lock wait timeout exceeded; try restarting transaction",
            "ERROR 2013 (HY000): Lost connection to MySQL server during query",
            "ERROR 1034 (HY000): Incorrect key file for table '$t'; try to repair it",
        ]) . "\n\nQuery ID: " . self::id() . "\nPlease contact the system administrator.</pre>");
    }

    private static function nginx(int $status): void
    {
        $text = [500 => 'Internal Server Error', 502 => 'Bad Gateway', 503 => 'Service Temporarily Unavailable', 504 => 'Gateway Time-out'][$status] ?? 'Bad Gateway';
        self::html("$status $text", "<center><h1>$status $text</h1></center><hr><center>nginx/1." . random_int(18, 25) . '.' . random_int(0, 5) . '</center>');
    }

    private static function apache(): void
    {
        self::html('500 Internal Server Error', '<h1>Internal Server Error</h1><p>The server encountered an internal error or misconfiguration and was unable to complete your request.</p>'
            . '<p>Please contact the server administrator and inform them of the time the error occurred, and anything you might have done that may have caused the error.</p>'
            . '<p>More information about this error may be available in the server error log.</p><hr><address>Apache/2.4.' . random_int(41, 58) . ' (Unix) PHP/' . random_int(7, 8) . '.' . random_int(0, 3) . ' Server at localhost Port 80</address>');
    }

    private static function segfault(): void
    {
        header('Content-Type: text/plain; charset=UTF-8');
        echo self::pick(["[" . date('D M d H:i:s.u Y') . "] [core:notice] [pid " . random_int(900, 30000) . "] AH00052: child pid " . random_int(900, 30000) . " exit signal Segmentation fault (11)\n",
            "Segmentation fault (core dumped)\n", "*** stack smashing detected ***: terminated\nAborted (core dumped)\n"]);
    }

    private static function java(): void
    {
        header('Content-Type: text/plain; charset=UTF-8');
        echo "HTTP Status 500 - Request processing failed\n\njava.lang.IllegalStateException: Unable to acquire JDBC Connection\n"
            . "\tat com.legacy.shop.dao.OrderDao.find(OrderDao.java:" . random_int(40, 300) . ")\n\tat com.legacy.shop.web.FrontController.dispatch(FrontController.java:" . random_int(40, 300) . ")\n"
            . "\tat org.apache.catalina.core.StandardWrapperValve.invoke(StandardWrapperValve.java:" . random_int(100, 300) . ")\n\tat java.base/java.lang.Thread.run(Thread.java:" . random_int(800, 840) . ")\n"
            . "Caused by: java.sql.SQLTransientConnectionException: HikariPool-1 - Connection is not available, request timed out after 30000ms.\n";
    }

    private static function python(): void
    {
        header('Content-Type: text/plain; charset=UTF-8');
        echo "Traceback (most recent call last):\n  File \"/srv/app/wsgi.py\", line " . random_int(10, 90) . ", in application\n    return handler(environ, start_response)\n"
            . "  File \"/srv/app/core/handler.py\", line " . random_int(10, 200) . ", in __call__\n    conn = self.pool.acquire(timeout=5)\n  File \"/usr/lib/python3/dist-packages/psycopg2/pool.py\", line " . random_int(20, 120) . ", in acquire\n"
            . "psycopg2.OperationalError: could not connect to server: Connection timed out\n\tIs the server running on host \"" . self::pick(self::HOSTS) . "\" and accepting TCP/IP connections on port 5432?\n";
    }

    private static function json(int $status): void
    {
        header('Content-Type: application/json');
        echo json_encode([
            'error'    => self::pick(['internal_error', 'upstream_unavailable', 'backend_timeout', 'db_unreachable']),
            'status'   => $status,
            'message'  => self::pick(['upstream connect error or disconnect/reset before headers', 'connection to backend pool exhausted', 'Unhandled exception while contacting database', 'worker process crashed (signal 11)']),
            'trace_id' => self::id(8),
        ]);
    }
}
