<?php

/**
 * Keeps OrderPilot up to date without a scheduler.
 *
 * The browser asks "is a sync due?" every few minutes while OrderPilot is open (see sync.js), and the
 * "Sync now" button forces one. Because this lives inside the app, it works on any hosting: no Task Scheduler,
 * no cron, nothing for a customer to set up. If a server cron job is available, bin/worker.php still works too.
 */
class AutoSync
{
    /** Seconds between automatic syncs. */
    public const EVERY = 300;

    private static function stamp(): string
    {
        return ROOT_PATH . '/storage/logs/autosync.stamp';
    }

    /** When the last sync (automatic or manual) started, as a unix time, or null if never. */
    public static function lastRun(): ?int
    {
        clearstatcache(true, self::stamp());
        $time = @filemtime(self::stamp());

        return $time ?: null;
    }

    /** True when at least one store or courier connection is switched on. */
    public static function hasConnections(): bool
    {
        foreach (['shopify', 'woocommerce', 'delhivery_one', 'delhivery'] as $provider) {
            if (Integrations::activeOfProvider($provider)) {
                return true;
            }
        }

        return false;
    }

    public static function due(): bool
    {
        $last = self::lastRun();

        return $last === null || (time() - $last) >= self::EVERY;
    }

    /**
     * Runs everything once. Only one run can happen at a time, across all browser tabs and users.
     *
     * @return array{ran: bool, busy?: bool, new?: int, message: string, problems?: string[], at?: string}
     */
    public static function run(PDO $db): array
    {
        $got = $db->query("SELECT GET_LOCK('orderpilot_autosync', 0)")->fetchColumn();

        if ((int) $got !== 1) {
            return ['ran' => false, 'busy' => true, 'message' => 'A sync is already running.'];
        }

        try {
            @touch(self::stamp());
            $before   = (int) $db->query('SELECT COUNT(*) FROM orders')->fetchColumn();
            $problems = [];
            $steps    = [
                'Stores'         => function () use ($db, &$problems) {
                    foreach (SyncService::syncAll($db) as $result) {
                        if (!empty($result['failed'])) {
                            $problems[] = $result['message'];
                        }
                    }
                },
                'Delhivery One'  => function () use ($db) {
                    if (Integrations::active('delhivery_one')) {
                        DelhiveryOneSync::run($db);
                    }
                },
                'Tracking'       => fn () => ShipmentService::refresh($db),
                'Data repair'    => fn () => DataHealth::repair($db),
                'Stock to Shopify'    => fn () => StockPush::flush($db),
                'Products to Shopify' => fn () => ProductPush::flush($db),
            ];

            foreach ($steps as $name => $step) {
                try {
                    $step();
                } catch (Throwable $exception) {
                    $problems[] = $name . ': ' . $exception->getMessage();
                }
            }

            $new = max(0, (int) $db->query('SELECT COUNT(*) FROM orders')->fetchColumn() - $before);

            return [
                'ran'      => true,
                'new'      => $new,
                'problems' => array_slice($problems, 0, 3),
                'at'       => date('H:i'),
                'message'  => $new > 0 ? "$new new order(s) added." : 'Everything is up to date.',
            ];
        } finally {
            $db->query("DO RELEASE_LOCK('orderpilot_autosync')");
        }
    }
}
