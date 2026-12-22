<?php

/**
 * Pulls new and changed orders from Shopify and WooCommerce, and pushes shipping updates back.
 * Run by the background worker (bin/worker.php) or by the "Sync now" button.
 */
class SyncService
{
    /** @return array{fetched: int, created: int, skipped: int, failed: int, message: string} */
    public static function syncIntegration(PDO $db, int $integrationId, ?int $daysBack = null): array
    {
        $row = Integrations::row($integrationId);

        if (!$row || !in_array($row['provider'], ['shopify', 'woocommerce'], true)) {
            throw new RuntimeException('Not a store connection.');
        }

        $config  = Integrations::config($integrationId);
        $started = date('Y-m-d H:i:s');
        // $daysBack looks at the last N days again whatever happened before (safe: orders already here are only updated)
        $since   = $daysBack !== null
            ? date('c', strtotime('-' . max(1, min(120, $daysBack)) . ' days'))
            : ($row['last_synced_at']
            ? date('c', strtotime($row['last_synced_at'] . ' -10 minutes'))
            : date('c', strtotime('-' . max(1, (int) ($config['sync_days_back'] ?? 30)) . ' days')));

        $db->prepare('INSERT INTO sync_runs (integration_id, started_at) VALUES (?, ?)')->execute([$integrationId, $started]);
        $runId = (int) $db->lastInsertId();

        $counts = ['fetched' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0, 'adopted' => 0, 'message' => ''];
        $errors = [];

        try {
            $client = $row['provider'] === 'shopify'
                ? new ShopifyClient($integrationId, $config)
                : new WooCommerceClient($integrationId, $config);

            $statuses = array_filter(array_map('trim', explode(',', (string) ($config['import_statuses'] ?? 'processing,on-hold'))));

            foreach ($client->fetchOrders($since) as $order) {
                $counts['fetched']++;
                $order['import_statuses'] = $statuses;

                $result = OrderImporter::import($db, $integrationId, $row['provider'], $order);

                if (str_starts_with($result, 'failed:')) {
                    $counts['failed']++;
                    $errors[] = substr($result, 7);
                } elseif ($result === 'created') {
                    $counts['created']++;
                } else {
                    $counts['skipped']++;
                }
            }

            // Orders the store shipped with Delhivery: check where each parcel is right away
            $adopted = ShipmentService::$adoptedIds;
            ShipmentService::$adoptedIds = [];

            if ($adopted && ShipmentService::client()) {
                try {
                    ShipmentService::refresh($db, $adopted);
                } catch (Throwable $exception) {
                    $errors[] = 'Tracking check: ' . $exception->getMessage();
                }
            }
            $counts['adopted'] = count($adopted);

            $pushed = self::pushFulfilments($db, $integrationId, $row['provider'], $client);
            $errors = array_merge($errors, $pushed['errors']);

            OrderImporter::alignNumbers($db);

            if ($counts['failed'] === 0) {
                $db->prepare('UPDATE integrations SET last_synced_at = ? WHERE id = ?')->execute([$started, $integrationId]);
            }

            $counts['message'] = sprintf('%d fetched, %d new, %d failed, %d tracking update(s) sent, %d Delhivery shipment(s) found.', $counts['fetched'], $counts['created'], $counts['failed'], $pushed['sent'], $counts['adopted']);
        } catch (Throwable $exception) {
            $counts['failed']++;
            $errors[]          = $exception->getMessage();
            $counts['message'] = 'Sync stopped: ' . $exception->getMessage();
        }

        if ($errors) {
            $counts['message'] .= ' Problems: ' . implode(' | ', array_slice($errors, 0, 3));
        }

        $db->prepare('UPDATE sync_runs SET finished_at = NOW(), fetched = ?, created = ?, skipped = ?, failed = ?, message = ? WHERE id = ?')
           ->execute([$counts['fetched'], $counts['created'], $counts['skipped'], $counts['failed'], mb_substr($counts['message'], 0, 500), $runId]);
        Integrations::setStatus($integrationId, ($counts['failed'] ? 'Problem: ' : 'Synced: ') . $counts['message']);

        return $counts;
    }

    /** Syncs every active store connection. Used by the worker. */
    public static function syncAll(PDO $db): array
    {
        $results = [];

        foreach (['shopify', 'woocommerce'] as $provider) {
            foreach (Integrations::activeOfProvider($provider) as $id) {
                $results[$id] = self::syncIntegration($db, (int) $id);
            }
        }

        return $results;
    }

    /**
     * Tells each store which orders have shipped (AWB and tracking link) and, for WooCommerce, which are delivered.
     *
     * @return array{sent: int, errors: string[]}
     */
    private static function pushFulfilments(PDO $db, int $integrationId, string $provider, $client): array
    {
        $delhivery = Integrations::active('delhivery');
        $trackUrl  = $delhivery['config']['tracking_url'] ?? 'https://www.delhivery.com/track/package/{awb}';

        $statement = $db->prepare(
            "SELECT o.id, o.order_number, o.external_order_id, o.status, o.fulfilment_synced_at, o.delivered_at,
                    (SELECT awb_number FROM shipments WHERE order_id = o.id AND cancelled_at IS NULL AND awb_number IS NOT NULL ORDER BY id DESC LIMIT 1) AS awb
             FROM orders o
             WHERE o.integration_id = ? AND o.source = ? AND o.status IN ('shipped','delivered')
               AND (o.fulfilment_synced_at IS NULL OR (? = 'woocommerce' AND o.status = 'delivered' AND o.fulfilment_synced_at < o.delivered_at))
             LIMIT 50"
        );
        $statement->execute([$integrationId, $provider, $provider]);

        $sent   = 0;
        $errors = [];
        $mark   = $db->prepare('UPDATE orders SET fulfilment_synced_at = NOW() WHERE id = ?');

        foreach ($statement->fetchAll() as $order) {
            if (!$order['awb']) {
                continue; // shipped by other means, nothing to tell the store
            }

            $storeId = explode(':', $order['external_order_id'], 2)[1] ?? '';

            try {
                $link = str_replace('{awb}', rawurlencode($order['awb']), $trackUrl);

                if ($provider === 'shopify') {
                    [$ok, $message] = $client->fulfil($storeId, $order['awb'], 'Delhivery', $link);
                } else {
                    [$ok, $message] = [true, ''];

                    if ($order['fulfilment_synced_at'] === null) {
                        [$ok, $message] = $client->sendTracking($storeId, $order['awb'], 'Delhivery', $trackUrl);
                    }

                    if ($ok && $order['status'] === 'delivered') {
                        [$ok, $message] = $client->complete($storeId);
                    }
                }

                if ($ok) {
                    $mark->execute([$order['id']]);
                    $sent++;
                } else {
                    $errors[] = $order['order_number'] . ': ' . $message;
                }
            } catch (Throwable $exception) {
                $errors[] = $order['order_number'] . ': ' . $exception->getMessage();
            }
        }

        return ['sent' => $sent, 'errors' => $errors];
    }
}
