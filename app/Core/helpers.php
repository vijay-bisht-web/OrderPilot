<?php

function requireLogin(): void
{
    if (!isset($_SESSION['admin_id'])) {
        header('Location: /login');
        exit;
    }

    // A password or two-step change made elsewhere (or by whoever stole a session) ends every older session
    $statement = getConnection()->prepare('SELECT password_changed_at FROM admins WHERE id = ?');
    $statement->execute([(int) $_SESSION['admin_id']]);
    $stamp = $statement->fetchColumn();

    if ($stamp === false || (string) $stamp !== (string) ($_SESSION['pw_stamp'] ?? '')) {
        $_SESSION = [];
        session_destroy();
        header('Location: /login');
        exit;
    }
}

function checkCsrf(): void
{
    $expected = (string) ($_SESSION['csrf'] ?? '');

    if ($expected === '' || !hash_equals($expected, (string) ($_POST['csrf'] ?? ''))) {
        if (wantsJson()) {
            jsonResponse(['ok' => false, 'error' => 'This page expired. Refresh it and try again.'], 403);
        }

        errorPage(403, 'Form expired', 'Go back, refresh the page and try again.');
    }
}

/** True when our own page script (fetch) asked for JSON, as opposed to a normal browser form post. */
function wantsJson(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch'
        && str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
}

/** Sends a JSON answer and stops. */
function jsonResponse(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

/** The visitor's address. Behind a trusted proxy (TRUST_PROXY=true) the proxy's header is used, otherwise it is never trusted. */
function clientIp(): string
{
    if (env('TRUST_PROXY') === 'true' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
        $hops  = max(1, (int) env('PROXY_HOPS', '1'));        // how many proxies of yours sit in front of the app
        $entry = $parts[max(0, count($parts) - $hops)];       // counted from the right: entries further left can be faked by the visitor

        if (filter_var($entry, FILTER_VALIDATE_IP)) {
            return $entry;
        }
    }

    return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
}

/** Shows a friendly error page and stops. Never shows technical details. */
function errorPage(int $status, string $title, string $message): never
{
    http_response_code($status);
    $file = __DIR__ . '/../Views/error.php';

    if (PHP_SAPI === 'cli' || !is_file($file)) {
        exit($title . ': ' . $message);
    }

    require $file;
    exit;
}

function e(?string $text): string
{
    return htmlspecialchars($text ?? '');
}

// ---- Flash messages: shown once on the next page ----

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function takeFlash(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);

    return $messages;
}

// ---- CSV ----

/** Stops spreadsheet programs from running a cell such as =1+1 as a formula. */
function csvSafe(mixed $value): string
{
    $value = (string) $value;

    return ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) ? "'" . $value : $value;
}

/** Sends rows to the browser as a CSV file download. */
function csvDownload(string $filename, array $header, iterable $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // lets Excel read the file as UTF-8

    fputcsv($out, $header, ',', '"', '');

    foreach ($rows as $row) {
        fputcsv($out, array_map('csvSafe', $row), ',', '"', '');
    }

    fclose($out);
    exit;
}

/**
 * Reads an uploaded CSV. Returns [rows, error]. Each row is keyed by its
 * column name and by its line number in the file (so errors can say "line 5").
 */
function csvRead(array $file, array $requiredColumns, int $maxRows = 1000, array $aliases = []): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return [[], 'Choose a CSV file to upload.'];
    }

    if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'csv' || $file['size'] > 2 * 1024 * 1024) {
        return [[], 'Upload a .csv file smaller than 2 MB.'];
    }

    // The file must really be a plain upload and really be text: a renamed program or image is refused
    if (PHP_SAPI !== 'cli' && !is_uploaded_file($file['tmp_name'])) {
        return [[], 'Upload failed. Please try again.'];
    }

    $sample = (string) file_get_contents($file['tmp_name'], false, null, 0, 8192);

    if (str_contains($sample, "\0")) {
        return [[], 'That does not look like a CSV text file.'];
    }

    if (function_exists('finfo_open')) {
        $type = finfo_file(finfo_open(FILEINFO_MIME_TYPE), $file['tmp_name']);

        if (!in_array($type, ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'inode/x-empty'], true)) {
            return [[], 'That does not look like a CSV text file.'];
        }
    }

    $handle = fopen($file['tmp_name'], 'r');
    $header = fgetcsv($handle, 0, ',', '"', '');

    if (!$header) {
        return [[], 'The file is empty.'];
    }

    $header = array_map(fn ($name) => strtolower(trim(str_replace("\xEF\xBB\xBF", '', (string) $name))), $header);

    // Other panels name columns differently (['awb' => ['waybill', 'awb no']]): rename them to ours
    foreach ($aliases as $ours => $others) {
        if (in_array($ours, $header, true)) {
            continue;
        }
        foreach ($header as $i => $name) {
            if (in_array($name, $others, true)) {
                $header[$i] = $ours;
                break;
            }
        }
    }

    $missing = array_diff($requiredColumns, $header);
    if ($missing) {
        return [[], 'Missing column(s): ' . implode(', ', $missing) . '. Download the template and use its first row.'];
    }

    $rows = [];
    $line = 1;

    while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
        $line++;

        if ($cells === [null] || trim(implode('', $cells)) === '') {
            continue; // blank line
        }

        if (count($rows) >= $maxRows) {
            return [[], 'Too many rows. Upload at most ' . $maxRows . ' rows at a time.'];
        }

        $cells        = array_pad($cells, count($header), '');
        $rows[$line]  = array_map(fn ($cell) => mb_substr(trim((string) $cell), 0, 1000), array_combine($header, array_slice($cells, 0, count($header))));
    }

    fclose($handle);

    return [$rows, $rows ? '' : 'The file has a header but no rows.'];
}

// ---- Logging, money and small display helpers ----

/** Writes a line to the activity log (who did what). Never stops the page if logging fails. */
function logActivity(string $action, ?string $entity = null, ?int $entityId = null, ?string $details = null): void
{
    try {
        getConnection()->prepare(
            'INSERT INTO activity_logs (admin_id, action, entity, entity_id, details, ip) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $_SESSION['admin_id'] ?? null, $action, $entity, $entityId,
            $details !== null ? mb_substr($details, 0, 500) : null,
            clientIp() ?: null,
        ]);
    } catch (Throwable $exception) {
        // ignore
    }
}

function money(mixed $amount): string
{
    return '₹' . number_format((float) $amount, 2);
}

/** Bootstrap colour for an order status. */
function statusColour(string $status): string
{
    return match ($status) {
        'delivered'  => 'success',
        'shipped'    => 'primary',
        'cancelled'  => 'secondary',
        'returned'   => 'danger',
        'packed', 'confirmed' => 'info',
        default      => 'warning',
    };
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

/** Reads a date typed as YYYY-MM-DD, or returns null. */
function dateParam(string $value): ?string
{
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
}

/** Shows a view inside the page layout. */
function view(string $name, array $data = []): void
{
    extract($data);

    ob_start();
    require ROOT_PATH . '/app/Views/' . $name . '.php';
    $content = ob_get_clean();

    require ROOT_PATH . '/app/Views/layouts/main.php';
}

/** A safe page to return to after a form: only local paths are accepted. */
function backTo(string $default): string
{
    $back = (string) ($_POST['back'] ?? '');

    return (preg_match('#^/[A-Za-z0-9/_?=&.%\-,\[\]]*$#', $back) && !str_starts_with($back, '//')) ? $back : $default;
}

/** @return array{0: int, 1: int, 2: int} page, offset and number of pages */
function paginate(int $total, int $perPage): array
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page  = min($pages, max(1, (int) ($_GET['page'] ?? 1)));

    return [$page, ($page - 1) * $perPage, $pages];
}

/** Current query string with one value replaced, for pager and filter links. */
function queryWith(array $changes): string
{
    return '?' . http_build_query(array_filter(array_merge($_GET, $changes), fn ($v) => $v !== '' && $v !== null));
}

/**
 * Inline SVG icon (Lucide-style outlines). Inline means no extra download and no CDN needed.
 * The icon takes its colour from the surrounding text colour.
 */
function icon(string $name, int $size = 18): string
{
    static $paths = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        'chart'     => '<path d="M3 3v18h18"/><path d="M7 16v-5"/><path d="M12 16V7"/><path d="M17 16v-3"/>',
        'bag'       => '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
        'package'   => '<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
        'users'     => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'truck'     => '<path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.62l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/>',
        'shield'    => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10"/><path d="m9 12 2 2 4-4"/>',
        'alert'     => '<path d="m21.73 18-8-14a2 2 0 0 0-3.46 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        'undo'      => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>',
        'rupee'     => '<path d="M6 3h12"/><path d="M6 8h12"/><path d="m6 13 8.5 8"/><path d="M6 13h3"/><path d="M9 13c6.67 0 6.67-10 0-10"/>',
        'wallet'    => '<path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/>',
        'sliders'   => '<path d="M4 21v-7"/><path d="M4 10V3"/><path d="M12 21v-9"/><path d="M12 8V3"/><path d="M20 21v-5"/><path d="M20 12V3"/><path d="M1 14h6"/><path d="M9 8h6"/><path d="M17 16h6"/>',
        'file'      => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
        'menu'      => '<path d="M4 6h16"/><path d="M4 12h16"/><path d="M4 18h16"/>',
        'arrow'     => '<path d="M7 7h10v10"/><path d="M7 17 17 7"/>',
        'check'     => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="m22 4-10 10.01-3-3.01"/>',
        'x'         => '<circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/>',
        'return'    => '<path d="M9 10 4 15l5 5"/><path d="M20 4v7a4 4 0 0 1-4 4H4"/>',
        'plus'      => '<path d="M12 5v14"/><path d="M5 12h14"/>',
        'chevron'   => '<path d="m6 9 6 6 6-6"/>',
        'sun'       => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/>',
        'moon'      => '<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>',
        'warehouse' => '<path d="M22 8.35V20a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V8.35A2 2 0 0 1 3.26 6.5l8-3.2a2 2 0 0 1 1.48 0l8 3.2A2 2 0 0 1 22 8.35Z"/><path d="M6 18h12"/><path d="M6 14h12"/><rect width="12" height="12" x="6" y="10"/>',
        'flag'      => '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><path d="M4 22v-7"/>',
        'calendar'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/>',
        'search'    => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'sparkles'  => '<path d="m12 3-1.9 5.8a2 2 0 0 1-1.3 1.3L3 12l5.8 1.9a2 2 0 0 1 1.3 1.3L12 21l1.9-5.8a2 2 0 0 1 1.3-1.3L21 12l-5.8-1.9a2 2 0 0 1-1.3-1.3Z"/>',
        'minus'     => '<path d="M5 12h14"/>',
        'history'   => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
        'refresh'   => '<path d="M3 12a9 9 0 0 1 15-6.7L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15 6.7L3 16"/><path d="M8 16H3v5"/>',
        'panel'     => '<rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/>',
    ];

    return '<svg class="icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
         . 'stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
         . ($paths[$name] ?? '') . '</svg>';
}

/** URL of a file under public/assets with its saved time added, so browsers fetch the new version after an update. */
function asset(string $path): string
{
    $file = __DIR__ . '/../../public/assets/' . $path;

    return '/assets/' . $path . (is_file($file) ? '?v=' . filemtime($file) : '');
}

/** The per-request value that lets our own inline <script> blocks run under the Content Security Policy. */
function nonce(): string
{
    return defined('CSP_NONCE') ? CSP_NONCE : '';
}

/** True when a Cloudflare Turnstile "I am not a robot" check is configured in .env. */
function turnstileEnabled(): bool
{
    return env('TURNSTILE_SITE_KEY') !== null && env('TURNSTILE_SECRET_KEY') !== null;
}


/** The page sizes offered on every list ("Show 25 50 75 100"). */
function pageSizes(): array
{
    return [25, 50, 75, 100];
}

/** How many rows to show: the "per" choice from the address, else 25. */
function perPage(): int
{
    $asked = (int) ($_GET['per'] ?? 25);

    return in_array($asked, pageSizes(), true) ? $asked : 25;
}

/** A hidden "per" field for filter forms, so changing a filter keeps your page size. */
function keepPer(): string
{
    return isset($_GET['per']) ? '<input type="hidden" name="per" value="' . perPage() . '">' : '';
}
