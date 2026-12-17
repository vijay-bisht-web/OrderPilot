<?php

/**
 * Emergency control for the Shield, for the terminal. Works even if you cannot open the website.
 *   php bin/shield.php list                 shows who is blocked
 *   php bin/shield.php unblock 203.0.113.7  unblocks one address (that is also how you free yourself)
 *   php bin/shield.php unblock all          unblocks everyone
 */

require __DIR__ . '/../app/bootstrap.php';

$command = $argv[1] ?? 'list';
$target  = $argv[2] ?? '';

try {
    if ($command === 'list') {
        $rows = getConnection()->query('SELECT ip, reason, blocked_until, requests_since FROM shield_jail WHERE blocked_until > NOW() ORDER BY blocked_until DESC')->fetchAll();
        echo $rows ? '' : "Nobody is blocked.\n";
        foreach ($rows as $row) {
            echo str_pad($row['ip'], 40) . ' until ' . $row['blocked_until'] . '  ' . $row['reason'] . "\n";
        }
    } elseif ($command === 'unblock' && $target === 'all') {
        getConnection()->exec('DELETE FROM shield_jail');
        echo "Everyone is unblocked.\n";
    } elseif ($command === 'unblock' && filter_var($target, FILTER_VALIDATE_IP)) {
        Shield::unblock($target);
        echo $target . " is unblocked.\n";
    } else {
        echo "Use:  php bin/shield.php list | unblock <ip> | unblock all\n";
        exit(1);
    }
} catch (Throwable $exception) {
    echo 'Could not do that: ' . $exception->getMessage() . "\n(Has database\\migrations\\005_shield.sql been imported?)\n";
    exit(1);
}
