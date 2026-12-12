<?php

function requireLogin(): void
{
    if (!isset($_SESSION['admin_id'])) {
        header('Location: /login');
        exit;
    }
}

function checkCsrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Form expired. Go back and refresh the page.');
    }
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
function csvRead(array $file, array $requiredColumns, int $maxRows = 1000): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return [[], 'Choose a CSV file to upload.'];
    }

    if (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'csv' || $file['size'] > 2 * 1024 * 1024) {
        return [[], 'Upload a .csv file smaller than 2 MB.'];
    }

    $handle = fopen($file['tmp_name'], 'r');
    $header = fgetcsv($handle, 0, ',', '"', '');

    if (!$header) {
        return [[], 'The file is empty.'];
    }

    $header = array_map(fn ($name) => strtolower(trim(str_replace("\xEF\xBB\xBF", '', (string) $name))), $header);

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
        $rows[$line]  = array_map('trim', array_combine($header, array_slice($cells, 0, count($header))));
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
            $_SERVER['REMOTE_ADDR'] ?? null,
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
