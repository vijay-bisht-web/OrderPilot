<?php

/**
 * Background worker. Run from the terminal or from a scheduler:
 *   php bin/worker.php track   - check Delhivery tracking for moving shipments
 *   php bin/worker.php sync    - fetch new orders from Shopify / WooCommerce (and send tracking back)
 *   php bin/worker.php all     - both (default)
 *
 * A lock file stops two copies running at once.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this from the terminal only.');
}

require __DIR__ . '/../app/bootstrap.php';

$task = $argv[1] ?? 'all';

if (!in_array($task, ['track', 'sync', 'all'], true)) {
    exit("Use: php bin/worker.php track|sync|all\n");
}

$lockFile = ROOT_PATH . '/storage/logs/worker.lock';
@mkdir(dirname($lockFile), 0775, true);
$lock     = fopen($lockFile, 'c');

if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Another worker is still running.\n");
}

$db = getConnection();

if (in_array($task, ['track', 'all'], true)) {
    $summary = ShipmentService::refresh($db);
    echo date('H:i:s') . " tracking: checked {$summary['checked']}, changed {$summary['changed']}\n";

    foreach ($summary['errors'] as $error) {
        echo "  problem: $error\n";
    }

    if (Integrations::active('delhivery_one')) {
        try {
            echo date('H:i:s') . ' Delhivery One: ' . DelhiveryOneSync::run($db)['message'] . "\n";
        } catch (Throwable $exception) {
            echo '  problem: Delhivery One: ' . $exception->getMessage() . "\n";
        }
    }
}

if (in_array($task, ['sync', 'all'], true)) {
    foreach (SyncService::syncAll($db) as $id => $result) {
        echo date('H:i:s') . " connection $id: {$result['message']}\n";
    }
}

if (in_array($task, ['sync', 'all'], true)) {
    $push = StockPush::flush($db);
    if ($push['sent'] || $push['failed']) {
        echo date('H:i:s') . " stock to Shopify: {$push['message']}\n";
    }

    $push = ProductPush::flush($db);
    if ($push['sent'] || $push['failed']) {
        echo date('H:i:s') . " products to Shopify: {$push['message']}\n";
    }
}

// Keep the logs from growing forever
$db->exec("DELETE FROM api_logs WHERE created_at < (NOW() - INTERVAL 30 DAY)");
$db->exec("DELETE FROM webhook_events WHERE received_at < (NOW() - INTERVAL 14 DAY)");
$db->exec("DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 2 DAY)");
$db->exec("DELETE FROM rate_limits WHERE window_start < (NOW() - INTERVAL 1 DAY)");

flock($lock, LOCK_UN);
