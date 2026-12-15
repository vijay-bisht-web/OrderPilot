<?php

/**
 * Makes a compressed copy of the whole database in storage/backups.
 * Run it by hand or from Windows Task Scheduler every night (see README, "Backups").
 *
 *   C:\xampp\php\php.exe bin\backup.php
 *
 * Keeps the newest 14 copies. The database password is passed through a temporary file,
 * never on the command line, where other programs could see it.
 * A backup does NOT contain your .env file or APP_KEY. Keep a separate copy of those:
 * without APP_KEY the saved Delhivery/Shopify/WooCommerce keys cannot be read.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this from the terminal only.');
}

require __DIR__ . '/../app/bootstrap.php';

$dir = ROOT_PATH . '/storage/backups';
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    exit("Could not create $dir\n");
}

// Find mysqldump: next to XAMPP's PHP, or on the PATH
$candidates = [dirname(PHP_BINARY, 2) . '/mysql/bin/mysqldump.exe', dirname(PHP_BINARY, 2) . '/mysql/bin/mysqldump', 'mysqldump'];
$dump = 'mysqldump';
foreach ($candidates as $candidate) {
    if ($candidate !== 'mysqldump' && is_file($candidate)) {
        $dump = $candidate;
        break;
    }
}

$defaults = tempnam(sys_get_temp_dir(), 'opdump');
file_put_contents($defaults, "[client]\nuser=" . env('DB_USER', 'root') . "\npassword=\"" . addcslashes((string) env('DB_PASS', ''), '"\\') . "\"\nhost=" . env('DB_HOST', '127.0.0.1') . "\nport=" . env('DB_PORT', '3306') . "\n");
chmod($defaults, 0600);

$file = $dir . '/orderpilot-' . date('Y-m-d-His') . '.sql';
$cmd  = escapeshellarg($dump) . ' --defaults-extra-file=' . escapeshellarg($defaults)
      . ' --single-transaction --routines --default-character-set=utf8mb4 ' . escapeshellarg((string) env('DB_NAME', 'orderpilot'))
      . ' > ' . escapeshellarg($file);

exec($cmd . ' 2>&1', $output, $code);
unlink($defaults);

if ($code !== 0 || !is_file($file) || filesize($file) < 100) {
    @unlink($file);
    exit("Backup failed. " . implode(' ', $output) . "\n");
}

file_put_contents($file . '.gz', gzencode((string) file_get_contents($file), 9));
unlink($file);
chmod($file . '.gz', 0600);

$old = glob($dir . '/orderpilot-*.sql.gz') ?: [];
rsort($old);
foreach (array_slice($old, 14) as $stale) {
    unlink($stale);
}

echo "Backup saved: " . basename($file) . ".gz (" . round(filesize($file . '.gz') / 1024) . " KB)\n";
