<?php

/**
 * The Shield: a barrier in front of the whole application.
 *
 * It looks at every request BEFORE any page runs. A request that behaves like an attack
 *   - asks for a trap address no real visitor would ever use (/wp-login.php, /.env, /phpmyadmin ...)
 *   - comes from a known hacking tool
 *   - tries to climb out of the folder (../) or sends injection text in the address
 *   - or keeps asking for pages that do not exist (a scanner guessing addresses)
 * gets its address "blocked". From then on that address receives only convincing fake errors (see Decoy),
 * whatever it asks for, and never reaches the login page, the settings page or any API key.
 *
 * Never blocked: you while you are logged in, this PC itself (unless SHIELD_LOCAL=on), and anything in SHIELD_ALLOW_IPS.
 * Optional lock: ADMIN_ALLOW_IPS=1.2.3.4 makes the whole app invisible to everyone else (store webhooks still work).
 * If it ever blocks you by mistake: the Security page, or  php bin/shield.php unblock YOUR.IP
 * It fails open: if the database is down the site behaves as before, it never locks you out because of an error.
 */
final class Shield
{
    private const STRIKE_WINDOW = 600;   // seconds in which strikes add up
    private const JAIL_AT       = 5;     // strikes needed to block
    private const MAX_DAYS      = 7;     // longest block, even for repeat offenders

    /** Addresses that real visitors never ask for. One hit blocks. */
    private const TRAP_PATHS = '~^/(wp-(admin|login|content|includes|json|config)|xmlrpc\.php|wordpress|phpmyadmin|pma|myadmin|mysql|sqladmin|adminer|administrator|cgi-bin|vendor|\.env|\.git|\.svn|\.hg|\.aws|\.ssh|\.ds_store|\.htpasswd|\.htaccess|\.vscode|config\.(php|json|ya?ml)|configuration\.php|backups?|dumps?|db|database|sql|phpinfo|info\.php|test\.php|shell|webshell|actuator|server-status|server-info|solr|jenkins|manager/html|console|telescope|_profiler|boaform|owa|ecp|autodiscover|hudson|geoserver|struts|jmx-console|storage|app|config|tests?|bin)(/|\.|$)|\.(sql|bak|old|swp|orig|zip|tar|gz|7z|rar|log|ini|env|pem|key)$|/(c99|r57|cmd|eval|upload|shell|webshell)\.php$~i';

    /** Hacking tools announce themselves in the User-Agent. One hit blocks. */
    private const TOOL_AGENTS = '~(sqlmap|nikto|nmap|masscan|acunetix|nessus|openvas|wpscan|dirbuster|gobuster|feroxbuster|ffuf|wfuzz|hydra|medusa|zgrab|nuclei|havij|netsparker|arachni|w3af|burp|zaproxy|jaeles|metasploit|commix|xsstrike|python-requests/2\.[0-5]\.|libwww-perl|fuzz faster)~i';

    /** Injection text in the address (not in forms: product descriptions may contain anything). Each hit counts as 3 strikes. */
    private const INJECTION = '~(union(\s|/\*.*?\*/|\+)+(all\s+)?select|information_schema|\bsleep\s*\(|benchmark\s*\(|waitfor\s+delay|load_file\s*\(|into\s+outfile|\bor\s+1\s*=\s*1|\'\s*(or|and)\s*\'?\d|"\s*(or|and)\s*"?\d|<\s*script|javascript:|onerror\s*=|onload\s*=|php://|data:text/html|expect://|\$\{jndi:|/etc/passwd|/proc/self|boot\.ini|cmd\.exe|;\s*(cat|ls|wget|curl|nc|bash|sh)\s|\|\s*(cat|ls|id|whoami)\b|base64_decode|eval\s*\(|system\s*\(|passthru|shell_exec)~i';

    private static bool $dbDown = false;

    // ---- The two checkpoints used by bootstrap.php ----

    /** Before the session starts: blocked addresses and the optional address lock are stopped here, without creating a session. */
    public static function early(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        $ip   = clientIp();
        $path = self::path();

        // Optional lock: only these addresses may see the app at all (store webhooks and /health stay open)
        $only = self::list('ADMIN_ALLOW_IPS');
        if ($only && !in_array($ip, $only, true) && !self::isPublicEndpoint($path)) {
            Decoy::respond();
        }

        if (self::exempt($ip)) {
            return;
        }

        // A blocked address with a session cookie might be you, logged in: let late() decide once the session is read
        if (self::isJailed($ip) && !isset($_COOKIE[session_name()])) {
            self::countBlockedRequest($ip);
            Decoy::respond();
        }
    }

    /** After the session is read: logged-in admins pass; everyone else is judged. */
    public static function late(): void
    {
        if (PHP_SAPI === 'cli' || !empty($_SESSION['admin_id'])) {
            return;
        }

        $ip = clientIp();

        if (self::exempt($ip)) {
            return;
        }

        if (self::isJailed($ip)) {
            self::countBlockedRequest($ip);
            Decoy::respond();
        }

        $verdict = self::classify($_SERVER['REQUEST_URI'] ?? '/', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));

        if ($verdict === null) {
            return;
        }

        [$kind, $detail, $strikes] = $verdict;
        self::strike($ip, $kind, $detail, $strikes);

        // The request that gave itself away is already treated as an attack: it gets the fake error, not the real page
        Decoy::respond();
    }

    /** Called when a request matched no page. A visitor who is not logged in and keeps guessing addresses is a scanner. */
    public static function notFound(): void
    {
        if (!empty($_SESSION['admin_id']) || self::exempt(clientIp())) {
            return;
        }

        try {
            if (!RateLimit::hit('shield:404:' . clientIp(), 12, 300)) {
                self::strike(clientIp(), 'scanner', 'Kept asking for pages that do not exist', self::JAIL_AT);
            }
        } catch (Throwable $exception) {
            // never let the barrier break the site
        }
    }

    /** One more wrong signature on a store webhook, or one more wrong password at an unlock prompt. */
    public static function badAttempt(string $kind, string $detail, int $strikes = 1): void
    {
        $ip = clientIp();

        if (!self::exempt($ip)) {
            self::strike($ip, $kind, $detail, $strikes, 30);
        }
    }

    // ---- Judging a request ----

    /** @return array{0: string, 1: string, 2: int}|null kind, what was seen, strikes it is worth */
    public static function classify(string $uri, string $userAgent): ?array
    {
        $rawPath = (string) parse_url($uri, PHP_URL_PATH);
        $query   = (string) parse_url($uri, PHP_URL_QUERY);
        $path    = strtolower(rawurldecode(rawurldecode($rawPath)));   // twice: attackers double-encode
        $text    = strtolower(rawurldecode(rawurldecode($query)));

        if (str_contains($uri, "\0") || str_contains(strtolower($uri), '%00') || preg_match('~(\.\./|\.\.\\\\|%2e%2e|\.\.;/)~i', $uri . ' ' . $path) === 1) {
            return ['traversal', 'Tried to climb out of the folder: ' . self::clip($rawPath), self::JAIL_AT];
        }

        if (preg_match(self::TRAP_PATHS, $path) === 1) {
            return ['probe', 'Asked for a trap address: ' . self::clip($rawPath), self::JAIL_AT];
        }

        if ($userAgent !== '' && preg_match(self::TOOL_AGENTS, $userAgent) === 1) {
            return ['scanner', 'Hacking tool: ' . self::clip($userAgent), self::JAIL_AT];
        }

        if (preg_match(self::INJECTION, $path . ' ' . $text) === 1) {
            return ['injection', 'Attack text in the address: ' . self::clip($rawPath . '?' . $query), 3];
        }

        return null;
    }

    // ---- Blocking ----

    /** Adds strikes. Blocks the address when they reach the limit (or at once for a trap). Returns true if it is blocked now. */
    public static function strike(string $ip, string $kind, string $detail, int $strikes, int $minutes = 0): bool
    {
        try {
            $db     = getConnection();
            $bucket = hash('sha256', 'shield:strikes:' . $ip);

            $db->prepare(
                'INSERT INTO rate_limits (bucket, hits, window_start) VALUES (?, ?, NOW())
                 ON DUPLICATE KEY UPDATE
                    hits = IF(window_start < (NOW() - INTERVAL ? SECOND), ?, hits + ?),
                    window_start = IF(window_start < (NOW() - INTERVAL ? SECOND), NOW(), window_start)'
            )->execute([$bucket, $strikes, self::STRIKE_WINDOW, $strikes, $strikes, self::STRIKE_WINDOW]);

            $total = $db->prepare('SELECT hits FROM rate_limits WHERE bucket = ?');
            $total->execute([$bucket]);
            $block = (int) $total->fetchColumn() >= self::JAIL_AT;

            if ($block) {
                self::jail($ip, $kind, $detail, $minutes);
            } else {
                self::record($ip, $kind, $detail, false);
            }

            return $block;
        } catch (Throwable $exception) {
            self::$dbDown = true;
            return false;
        }
    }

    /** Blocks an address. Minutes 0 = automatic length: 24 hours, doubling for every repeat, at most 7 days. */
    public static function jail(string $ip, string $kind, string $detail, int $minutes = 0): void
    {
        $db   = getConnection();
        $had  = $db->prepare('SELECT times_blocked FROM shield_jail WHERE ip = ?');
        $had->execute([$ip]);
        $times = (int) $had->fetchColumn() + 1;

        if ($minutes <= 0) {
            $minutes = (int) min(self::MAX_DAYS * 1440, 1440 * (2 ** ($times - 1)));
        }

        $db->prepare(
            'INSERT INTO shield_jail (ip, reason, blocked_until, times_blocked) VALUES (?, ?, NOW() + INTERVAL ? MINUTE, 1)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), blocked_until = VALUES(blocked_until), times_blocked = times_blocked + 1'
        )->execute([$ip, mb_substr($kind . ': ' . $detail, 0, 160), $minutes]);

        self::record($ip, $kind, $detail, true);
        $db->prepare('DELETE FROM rate_limits WHERE bucket = ?')->execute([hash('sha256', 'shield:strikes:' . $ip)]);
    }

    public static function isJailed(string $ip): bool
    {
        if (self::$dbDown) {
            return false;
        }

        try {
            $statement = getConnection()->prepare('SELECT 1 FROM shield_jail WHERE ip = ? AND blocked_until > NOW()');
            $statement->execute([$ip]);

            return (bool) $statement->fetchColumn();
        } catch (Throwable $exception) {
            self::$dbDown = true;   // table missing (update not run yet) or database down: fail open
            return false;
        }
    }

    public static function unblock(string $ip): void
    {
        getConnection()->prepare('DELETE FROM shield_jail WHERE ip = ?')->execute([$ip]);
        getConnection()->prepare('DELETE FROM rate_limits WHERE bucket IN (?, ?)')
            ->execute([hash('sha256', 'shield:strikes:' . $ip), hash('sha256', 'shield:404:' . $ip)]);
    }

    // ---- Helpers ----

    /** This PC, and addresses you listed in SHIELD_ALLOW_IPS, are never blocked. */
    public static function exempt(string $ip): bool
    {
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        if (in_array($ip, ['127.0.0.1', '::1'], true) && env('SHIELD_LOCAL') !== 'on') {
            return true;
        }

        return in_array($ip, self::list('SHIELD_ALLOW_IPS'), true);
    }

    private static function isPublicEndpoint(string $path): bool
    {
        return $path === '/health' || $path === '/webhooks/shopify' || $path === '/webhooks/woocommerce';
    }

    private static function path(): string
    {
        return (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    }

    private static function list(string $key): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) env($key, ''))), fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP)));
    }

    private static function clip(string $text): string
    {
        return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '?', $text) ?? '', 0, 120);
    }

    private static function countBlockedRequest(string $ip): void
    {
        try {
            getConnection()->prepare('UPDATE shield_jail SET requests_since = requests_since + 1 WHERE ip = ?')->execute([$ip]);
        } catch (Throwable $exception) {
            // ignore
        }
    }

    /** Writes one line for the Security page. At most 30 lines a minute per address, so a flood cannot fill the disk. */
    private static function record(string $ip, string $kind, string $detail, bool $blocked): void
    {
        if (!RateLimit::hit('shield:log:' . $ip, 30, 60)) {
            return;
        }

        getConnection()->prepare('INSERT INTO shield_events (ip, kind, detail, user_agent, blocked) VALUES (?, ?, ?, ?, ?)')
            ->execute([$ip, $kind, mb_substr($detail, 0, 255), mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200), $blocked ? 1 : 0]);

        if (random_int(1, 200) === 1) {   // housekeeping: keep 30 days
            getConnection()->exec('DELETE FROM shield_events WHERE created_at < (NOW() - INTERVAL 30 DAY)');
            getConnection()->exec('DELETE FROM shield_jail WHERE blocked_until < (NOW() - INTERVAL 30 DAY)');
        }
    }
}
