<?php

/**
 * Brings every shipment from the Delhivery One account into OrderPilot, whether or not the order came through Shopify.
 *
 * It asks the "shipment-search" tool for shipments changed since the last run (newest first, 50 at a time). For each one:
 *   - the order is found by its number (the Shopify order name is kept as the order's reference, for example BZ_9413);
 *   - a shipment with that AWB is created if OrderPilot does not have it yet;
 *   - the parcel's status goes through ShipmentService::applyTracking(), the same code the older tracking uses, so the
 *     order moves to shipped, delivered or returned the same way and failed deliveries open a case on the NDR page.
 * Shipments whose order is not in OrderPilot are counted and listed in the message, never invented.
 */
class DelhiveryOneSync
{
    private const PAGE_SIZE = 100;
    private const MAX_PAGES = 60;

    /** @return array{fetched: int, created: int, updated: int, unmatched: list<string>, message: string} */
    public static function run(PDO $db, ?int $days = null): array
    {
        $active = Integrations::active('delhivery_one');

        if (!$active) {
            return ['fetched' => 0, 'created' => 0, 'updated' => 0, 'unmatched' => [], 'message' => 'Delhivery One is not connected.'];
        }

        $id     = $active['id'];
        $cms    = trim((string) ($active['config']['client_cms'] ?? ''));

        if ($cms === '') {
            throw new RuntimeException('Add the Client CMS value (D1_CLIENT_CMS, it looks like cms::client::...) to the Delhivery One connection first.');
        }

        $client = new DelhiveryOneClient($id);
        $since  = $days === 0
            ? 0                                   // 0 = read every shipment Delhivery has, whatever its age
            : ($days !== null
            ? strtotime('-' . max(1, min(120, $days)) . ' days')
            : ($active['row']['last_synced_at'] ? strtotime($active['row']['last_synced_at'] . ' -15 minutes') : strtotime('-30 days')));
        $started = date('Y-m-d H:i:s');

        $out = ['fetched' => 0, 'created' => 0, 'updated' => 0, 'unmatched' => [], 'message' => ''];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $data = $client->call('shipment-search', self::searchArgs('', self::PAGE_SIZE, $page, $since));

            $rows = $data['results'] ?? [];

            foreach ($rows as $row) {
                $out['fetched']++;
                $result = self::apply($db, $id, $row);

                if ($result === 'created') {
                    $out['created']++;
                } elseif ($result === 'updated') {
                    $out['updated']++;
                } elseif ($result === 'unmatched') {
                    $out['unmatched'][] = (string) ($row['order_number'] ?? $row['awb_number'] ?? '?');
                }
            }

            if (count($rows) < self::PAGE_SIZE) {
                break;
            }
        }

        $db->prepare('UPDATE integrations SET last_synced_at = ? WHERE id = ?')->execute([$started, $id]);

        $out['message'] = sprintf('%d shipment(s) read from Delhivery: %d new here, %d updated%s.', $out['fetched'], $out['created'], $out['updated'],
            $out['unmatched'] ? ', ' . count($out['unmatched']) . ' with no matching order in OrderPilot (' . implode(', ', array_slice($out['unmatched'], 0, 8)) . (count($out['unmatched']) > 8 ? ', ...' : '') . ')' : '');
        Integrations::setStatus($id, 'OK: ' . $out['message']);

        return $out;
    }

    /** The shipment-search input (flat names from the tool's own schema). Ranges we do not narrow by start at 1970 so nothing is left out. */
    private static function searchArgs(string $term, int $pageSize, int $page, int $since): array
    {
        $never = '1970-01-01T00:00:00+05:30';

        return [
            'search_on'                           => ['wbn'],
            'search_term'                         => $term,
            'page_size'                           => $pageSize,
            'page'                                => $page,
            'filter_shipment_type'                => ['FORWARD'],
            'field'                               => 'updated_at',
            'direction'                           => 'DESC',
            'op'                                  => 'GTE',
            'value'                               => $never,
            'range_updated_at_op'                 => 'GTE',
            'range_updated_at_value'              => date('Y-m-d\TH:i:s', $since) . '+05:30',
            'range_manifested_at_op'              => 'GTE',
            'range_manifested_at_value'           => $never,
            'range_estimated_delivery_date_op'    => 'GTE',
            'range_estimated_delivery_date_value' => $never,
            'range_shipped_at_op'                 => 'GTE',
            'range_shipped_at_value'              => $never,
            'range_dispatch_count_op'             => 'GTE',
            'range_dispatch_count_value'          => 0,
        ];
    }

    /**
     * Looks up specific AWBs in Delhivery One and brings those shipments up to date (the Track button).
     *
     * @param string[] $awbs
     * @return array{checked: int, changed: int, notFound: string[], lines: string[]}
     */
    public static function refreshAwbs(PDO $db, array $awbs): array
    {
        $active = Integrations::active('delhivery_one');
        $out    = ['checked' => 0, 'changed' => 0, 'notFound' => [], 'lines' => []];

        if (!$active) {
            throw new RuntimeException('Delhivery One is not connected.');
        }

        $client = new DelhiveryOneClient($active['id']);

        foreach (array_slice(array_values(array_unique($awbs)), 0, 40) as $awb) {
            $data = $client->call('shipment-search', self::searchArgs((string) $awb, 5, 1, 0));
            $hit  = null;

            foreach ($data['results'] ?? [] as $row) {
                if ((string) ($row['awb_number'] ?? '') === (string) $awb) {
                    $hit = $row;
                    break;
                }
            }

            if (!$hit) {
                $out['notFound'][] = $awb;
                continue;
            }

            $before = $db->prepare('SELECT status FROM shipments WHERE awb_number = ?');
            $before->execute([$awb]);
            $was = (string) $before->fetchColumn();

            self::apply($db, $active['id'], $hit);
            $out['checked']++;

            $now = self::tracking($hit)['status'];
            if ($now !== $was) {
                $out['changed']++;
            }
            $out['lines'][] = "$awb: $now" . ($now !== $was && $was !== '' ? " (was $was)" : '');
        }

        return $out;
    }

    /** @return string created, updated, unmatched or skipped */
    public static function apply(PDO $db, int $integrationId, array $row): string
    {
        $awb = trim((string) ($row['awb_number'] ?? ''));

        if ($awb === '') {
            return 'skipped';
        }

        $find = $db->prepare('SELECT * FROM shipments WHERE awb_number = ?');
        $find->execute([$awb]);
        $shipment = $find->fetch();
        $result   = 'updated';

        if (!$shipment) {
            $orderId = self::orderId($db, (string) ($row['order_number'] ?? ''));

            if (!$orderId) {
                return 'unmatched';
            }

            if (OrderService::hasActiveShipment($db, $orderId)) {
                return 'skipped';   // the order already has a live parcel with another AWB; never two at once
            }

            $db->prepare("INSERT INTO shipments (order_id, integration_id, courier, awb_number, status) VALUES (?, ?, 'delhivery', ?, 'Manifested')")
               ->execute([$orderId, $integrationId, $awb]);
            $find->execute([$awb]);
            $shipment = $find->fetch();
            $result   = 'created';
        }

        self::fixPayment($db, (int) $shipment['order_id'], $row);
        ShipmentService::applyTracking($db, $shipment, self::tracking($row));

        return $result;
    }

    /** Delhivery knows what it collects: a COD parcel is cash on delivery here too, even if the store did not say so. */
    private static function fixPayment(PDO $db, int $orderId, array $row): void
    {
        $mode = strtolower(trim((string) ($row['payment_mode'] ?? $row['payment_type'] ?? '')));

        if (preg_match('/\bcod\b|cash/', $mode) || ($mode === '' && (float) ($row['cod_amount'] ?? 0) > 0)) {
            $db->prepare("UPDATE payments SET method = 'cod' WHERE order_id = ? AND method = 'prepaid' AND status = 'pending'")->execute([$orderId]);
        }
    }

    /** Matches the order by its number, or by the store reference (the Shopify order name, with or without a leading #). */
    private static function orderId(PDO $db, string $number): ?int
    {
        $number = trim($number);

        if ($number === '') {
            return null;
        }

        $statement = $db->prepare('SELECT id FROM orders WHERE order_number = ? OR external_ref IN (?, ?) ORDER BY id DESC LIMIT 1');
        $statement->execute([$number, $number, '#' . ltrim($number, '#')]);
        $id = $statement->fetchColumn();

        // Delhivery adds -A, -B... when the same order id is sent again (a reship or replacement parcel): try the plain number
        if (!$id && preg_match('/^(.+?)-[A-Za-z]$/', $number, $m)) {
            return self::orderId($db, $m[1]);
        }

        return $id ? (int) $id : null;
    }

    /** One shipment-search result in the shape ShipmentService::applyTracking() expects. */
    public static function tracking(array $row): array
    {
        $shipment = strtoupper((string) ($row['shipment_status'] ?? ''));
        $text     = trim((string) ($row['unmapped_shipment_status'] ?? '')) ?: ucwords(strtolower(str_replace('_', ' ', $shipment)));
        $type     = strtoupper((string) ($row['package_status_type'] ?? ''));

        if ($shipment === 'DELIVERED') {
            $type = 'DL';
        } elseif ($shipment === 'CANCELLED') {
            $type = 'CN';
        } elseif (str_contains($shipment, 'RTO') || str_contains(strtoupper($text), 'RTO')) {
            $type = 'RT';
        }

        $when = static fn ($ms): ?string => is_numeric($ms) && (float) $ms > 0 ? date('Y-m-d H:i:s', (int) round((float) $ms / 1000)) : null;
        $at   = ($type === 'DL' ? $when($row['delivered_date'] ?? 0) : null) ?: $when($row['updated_at'] ?? 0);

        return [
            'awb'          => (string) $row['awb_number'],
            'status'       => $text,
            'type'         => $type,
            'code'         => (string) ($row['nsl_code'] ?? ''),
            'location'     => (string) ($row['destination'] ?? ''),
            'at'           => $at,
            'instructions' => (string) ($row['last_update'] ?? $row['remarks'] ?? ''),
            'scans'        => [],
        ];
    }
}
