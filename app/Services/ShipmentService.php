<?php

/**
 * Shipping rules: create a Delhivery shipment for an order, cancel it, follow its tracking and
 * turn courier events into order status, NDR cases and RTO state.
 *
 * create(), cancel() and ndrAction() call Delhivery and manage their own database transaction,
 * so callers must NOT already be inside one. applyTracking() never starts a transaction.
 */
class ShipmentService
{
    public static function client(?int $integrationId = null): ?DelhiveryClient
    {
        if ($integrationId) {
            $row = Integrations::row($integrationId);

            return ($row && $row['provider'] === 'delhivery') ? new DelhiveryClient($integrationId) : null;
        }

        $active = Integrations::active('delhivery');

        return $active ? new DelhiveryClient($active['id'], $active['config']) : null;
    }

    /** Ids of shipments found in a store during this run, so the sync can check their tracking straight away. */
    public static array $adoptedIds = [];

    /**
     * An order the store already shipped with Delhivery (their Shopify app writes the AWB onto the order):
     * records that AWB here so it shows on Shipments and gets tracked like one we created.
     * Does nothing for other couriers, an AWB we already hold, or an order that has an active shipment.
     *
     * @param array<int, array{company: string, number: string, url: string}> $tracking
     */
    public static function adopt(PDO $db, int $orderId, array $tracking): int
    {
        $added = 0;

        foreach ($tracking as $info) {
            $isDelhivery = stripos($info['company'], 'delhivery') !== false || stripos($info['url'], 'delhivery') !== false;
            $awb         = preg_replace('/\s+/', '', $info['number']);

            if (!$isDelhivery || !preg_match('/^[A-Za-z0-9-]{6,40}$/', $awb)) {
                continue;
            }

            $known = $db->prepare('SELECT COUNT(*) FROM shipments WHERE awb_number = ?');
            $known->execute([$awb]);

            if ((int) $known->fetchColumn() > 0 || OrderService::hasActiveShipment($db, $orderId)) {
                continue;
            }

            $active = Integrations::active('delhivery');
            $db->prepare("INSERT INTO shipments (order_id, integration_id, courier, awb_number, status) VALUES (?, ?, 'delhivery', ?, 'Manifested')")
               ->execute([$orderId, $active['id'] ?? null, $awb]);
            self::$adoptedIds[] = (int) $db->lastInsertId();
            $added++;

            $status = $db->prepare('SELECT status FROM orders WHERE id = ?');
            $status->execute([$orderId]);

            if (in_array($status->fetchColumn(), ['pending', 'confirmed'], true)) {
                OrderService::changeStatus($db, $orderId, 'packed', ['note' => 'Delhivery AWB ' . $awb . ' found in the store (ready to ship)']);
            }

            // The store already has this tracking number, so never send it back
            $db->prepare('UPDATE orders SET fulfilment_synced_at = COALESCE(fulfilment_synced_at, NOW()) WHERE id = ?')->execute([$orderId]);
        }

        return $added;
    }

    /**
     * The parcel's stage, in the words of the Delhivery panel. Order of the checks matters: the newest fact wins.
     * stageCase() below says the same thing in SQL so the lists can filter by stage; the tests keep the two equal.
     */
    public const STAGES = [
        'ready'        => ['Ready to ship',   'secondary'],   // AWB exists (Manifested), no pickup yet
        'pickup'       => ['Ready for pickup', 'info'],   // pickup booked, parcel not collected yet
        'transit'      => ['In transit',      'primary'],     // picked up, on the way
        'out_delivery' => ['Out for delivery', 'primary'],
        'failed'       => ['Failed delivery', 'warning'],     // courier tried and could not hand it over
        'delivered'    => ['Delivered',       'success'],
        'rto'          => ['RTO in transit',  'danger'],
        'rto_done'     => ['RTO delivered',   'dark'],
        'cancelled'    => ['Cancelled',       'secondary'],
    ];

    private const RE_OUT_DELIVERY = 'out for delivery|dispatched';
    private const RE_FAILED       = 'undelivered|attempted';
    private const RE_PICKUP       = 'out for pickup|ready for pickup|pickup (scheduled|requested|assigned|booked)';
    // Delhivery says the return parcel reached the seller (it may not be booked back into stock here yet)
    private const RE_RTO_DONE     = 'rto[^a-z]*(delivered|received)|returned to (origin|seller|shipper)';

    /** @param array<string, mixed> $s a shipments row */
    public static function stage(array $s): string
    {
        $status = (string) ($s['status'] ?? '');
        $rto    = (string) ($s['rto_status'] ?? 'none');

        return match (true) {
            !empty($s['cancelled_at'])                                                  => 'cancelled',
            $rto === 'received'                                                         => 'rto_done',
            $rto !== 'none' && preg_match('/' . self::RE_RTO_DONE . '/i', $status)      => 'rto_done',
            $rto !== 'none'                                                             => 'rto',
            !empty($s['delivered_at'])                                                  => 'delivered',
            (bool) preg_match('/' . self::RE_OUT_DELIVERY . '/i', $status)              => 'out_delivery',
            in_array((string) ($s['status_code'] ?? ''), DelhiveryClient::NDR_CODES, true)
                || (bool) preg_match('/' . self::RE_FAILED . '/i', $status)             => 'failed',
            empty($s['shipped_at']) && preg_match('/' . self::RE_PICKUP . '/i', $status) => 'pickup',
            empty($s['shipped_at'])                                                     => 'ready',
            default                                                                     => 'transit',
        };
    }

    /** The same rule as SQL, for a shipments table called $a. Use it as a column: SELECT ..., (stageCase('s')) AS stage. */
    public static function stageCase(string $a = 's'): string
    {
        $ndr = "'" . implode("','", DelhiveryClient::NDR_CODES) . "'";

        return "CASE
            WHEN $a.cancelled_at IS NOT NULL THEN 'cancelled'
            WHEN $a.rto_status = 'received' THEN 'rto_done'
            WHEN $a.rto_status <> 'none' AND $a.status REGEXP '" . self::RE_RTO_DONE . "' THEN 'rto_done'
            WHEN $a.rto_status <> 'none' THEN 'rto'
            WHEN $a.delivered_at IS NOT NULL THEN 'delivered'
            WHEN $a.status REGEXP '" . self::RE_OUT_DELIVERY . "' THEN 'out_delivery'
            WHEN COALESCE($a.status_code, '') IN ($ndr) OR $a.status REGEXP '" . self::RE_FAILED . "' THEN 'failed'
            WHEN $a.shipped_at IS NULL AND $a.status REGEXP '" . self::RE_PICKUP . "' THEN 'pickup'
            WHEN $a.shipped_at IS NULL THEN 'ready'
            ELSE 'transit' END";
    }

    /** @return array{0: bool, 1: string} ok and a message for the screen */
    public static function create(PDO $db, int $orderId): array
    {
        $client = self::client();

        if (!$client) {
            return [false, 'Delhivery is not connected. Add it under Settings first.'];
        }

        $statement = $db->prepare(
            "SELECT o.*, (SELECT method FROM payments WHERE order_id = o.id ORDER BY id LIMIT 1) AS payment_method
             FROM orders o WHERE o.id = ?"
        );
        $statement->execute([$orderId]);
        $order = $statement->fetch();

        if (!$order) {
            return [false, 'Order not found.'];
        }

        if (!in_array($order['status'], ['pending', 'confirmed', 'packed'], true)) {
            return [false, $order['order_number'] . ' is ' . $order['status'] . ', so a shipment cannot be created.'];
        }

        if (OrderService::hasActiveShipment($db, $orderId)) {
            return [false, $order['order_number'] . ' already has an active shipment.'];
        }

        if (!preg_match('/^[1-9][0-9]{5}$/', $order['shipping_pincode'])) {
            return [false, $order['order_number'] . ': the pincode must be 6 digits.'];
        }

        if (strlen(preg_replace('/\D/', '', $order['shipping_phone'])) < 10) {
            return [false, $order['order_number'] . ': the phone number must have 10 digits.'];
        }

        $items = $db->prepare(
            'SELECT i.*, v.weight_grams FROM order_items i LEFT JOIN product_variants v ON v.id = i.variant_id WHERE i.order_id = ?'
        );
        $items->execute([$orderId]);
        $lines = $items->fetchAll();

        $quantity = (int) array_sum(array_column($lines, 'quantity'));
        $weight   = 0;
        foreach ($lines as $line) {
            $weight += (int) ($line['weight_grams'] ?? 0) * (int) $line['quantity'];
        }
        $weight = $weight > 0 ? $weight : (int) $client->config('default_weight_grams', '500');

        $count = $db->prepare('SELECT COUNT(*) FROM shipments WHERE order_id = ?');
        $count->execute([$orderId]);
        $earlier = (int) $count->fetchColumn();

        // Delhivery refuses an order id it has seen before, so a re-shipment gets a suffix
        $reference = $order['order_number'] . ($earlier > 0 ? '-' . ($earlier + 1) : '');

        $result = $client->createShipment($order, [
            'reference'    => $reference,
            'description'  => implode(', ', array_map(fn ($line) => $line['product_name'] . ' x' . $line['quantity'], $lines)),
            'quantity'     => max(1, $quantity),
            'weight_grams' => $weight,
        ], $order['payment_method'] ?? 'prepaid');

        if (!$result['ok']) {
            return [false, $order['order_number'] . ': ' . $result['error']];
        }

        $db->beginTransaction();

        try {
            $db->prepare(
                "INSERT INTO shipments (order_id, integration_id, courier, awb_number, status, weight_grams) VALUES (?, ?, 'delhivery', ?, 'Manifested', ?)"
            )->execute([$orderId, $client->id(), $result['awb'], $weight]);
            $shipmentId = (int) $db->lastInsertId();

            if (in_array($order['status'], ['pending', 'confirmed'], true)) {
                OrderService::changeStatus($db, $orderId, 'packed', ['note' => 'Shipment created, AWB ' . $result['awb']]);
            }

            $db->commit();
        } catch (Throwable $exception) {
            $db->rollBack();
            writeErrorLog('Shipment saved at Delhivery but not in our database. Order ' . $order['order_number'] . ', AWB ' . $result['awb'] . ': ' . $exception->getMessage());

            return [false, 'Delhivery created AWB ' . $result['awb'] . ' but saving it failed. Note it down and contact support. ' . $exception->getMessage()];
        }

        logActivity('shipment_created', 'shipment', $shipmentId, $order['order_number'] . ' AWB ' . $result['awb']);

        return [true, $order['order_number'] . ': shipment created, AWB ' . $result['awb'] . '.'];
    }

    /** @return array{0: bool, 1: string} */
    public static function cancel(PDO $db, int $shipmentId): array
    {
        $statement = $db->prepare('SELECT s.*, o.order_number, o.status AS order_status FROM shipments s JOIN orders o ON o.id = s.order_id WHERE s.id = ?');
        $statement->execute([$shipmentId]);
        $shipment = $statement->fetch();

        if (!$shipment) {
            return [false, 'Shipment not found.'];
        }

        if ($shipment['cancelled_at'] !== null || $shipment['delivered_at'] !== null || $shipment['rto_status'] !== 'none') {
            return [false, 'This shipment can no longer be cancelled.'];
        }

        $client = self::client((int) $shipment['integration_id']) ?? self::client();

        if (!$client) {
            return [false, 'Delhivery is not connected.'];
        }

        $result = $client->cancel((string) $shipment['awb_number']);

        if (!$result['ok']) {
            return [false, $shipment['order_number'] . ': ' . $result['error'] . ' (A parcel that was already picked up cannot be cancelled.)'];
        }

        $db->beginTransaction();

        try {
            self::markCancelled($db, $shipment, 'Shipment cancelled');
            $db->commit();
        } catch (Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }

        logActivity('shipment_cancelled', 'shipment', $shipmentId, $shipment['order_number']);

        return [true, $shipment['order_number'] . ': shipment cancelled. You can create a new one.'];
    }

    private static function markCancelled(PDO $db, array $shipment, string $note): void
    {
        $db->prepare("UPDATE shipments SET cancelled_at = NOW(), status = 'Cancelled' WHERE id = ?")->execute([$shipment['id']]);
        $db->prepare("UPDATE ndr_cases SET status = 'resolved' WHERE shipment_id = ? AND status IN ('open','action_requested')")->execute([$shipment['id']]);

        $order = $db->prepare('SELECT status FROM orders WHERE id = ?');
        $order->execute([$shipment['order_id']]);

        if ($order->fetchColumn() === 'packed') {
            OrderService::changeStatus($db, (int) $shipment['order_id'], 'confirmed', ['note' => $note]);
        }
    }

    // ---- Tracking ----

    /**
     * Fetches the latest tracking for shipments still on the way and applies it.
     *
     * @param int[]|null $shipmentIds only these shipments, or null for all that are still moving
     * @return array{checked: int, changed: int, errors: string[]}
     */
    public static function refresh(PDO $db, ?array $shipmentIds = null): array
    {
        $sql = "SELECT * FROM shipments
                WHERE awb_number IS NOT NULL AND cancelled_at IS NULL AND delivered_at IS NULL
                  AND rto_status <> 'received' AND created_at > (NOW() - INTERVAL 120 DAY)
                  AND (integration_id IS NULL OR integration_id NOT IN (SELECT id FROM integrations WHERE provider = 'delhivery_one'))";
        $params = [];

        if ($shipmentIds !== null) {
            if (!$shipmentIds) {
                return ['checked' => 0, 'changed' => 0, 'errors' => []];
            }
            $sql   .= ' AND id IN (' . implode(',', array_fill(0, count($shipmentIds), '?')) . ')';
            $params = array_map('intval', $shipmentIds);
        }

        $statement = $db->prepare($sql . ' ORDER BY id');
        $statement->execute($params);

        $groups = [];
        foreach ($statement->fetchAll() as $shipment) {
            $groups[(int) $shipment['integration_id']][] = $shipment;
        }

        $summary = ['checked' => 0, 'changed' => 0, 'errors' => []];

        foreach ($groups as $integrationId => $shipments) {
            $client = self::client($integrationId ?: null);

            if (!$client) {
                $summary['errors'][] = 'Delhivery is not connected, so ' . count($shipments) . ' shipment(s) were not checked.';
                continue;
            }

            try {
                $tracking = $client->track(array_column($shipments, 'awb_number'));
            } catch (Throwable $exception) {
                $summary['errors'][] = $exception->getMessage();
                continue;
            }

            foreach ($shipments as $shipment) {
                $summary['checked']++;
                $data = $tracking[$shipment['awb_number']] ?? null;

                if (!$data) {
                    $db->prepare('UPDATE shipments SET last_tracked_at = NOW() WHERE id = ?')->execute([$shipment['id']]);
                    continue;
                }

                $db->beginTransaction();

                try {
                    if (self::applyTracking($db, $shipment, $data)) {
                        $summary['changed']++;
                    }
                    $db->commit();
                } catch (Throwable $exception) {
                    $db->rollBack();
                    $summary['errors'][] = 'AWB ' . $shipment['awb_number'] . ': ' . $exception->getMessage();
                }
            }
        }

        return $summary;
    }

    private static function isRto(array $t): bool
    {
        return $t['type'] === 'RT' || (bool) preg_match('/\brto\b|return(ed)? to (origin|seller|shipper)/i', $t['status']);
    }

    /**
     * Saves the scans and moves the order, NDR case and RTO state along with Delhivery's latest status.
     * Returns true if anything changed.
     */
    public static function applyTracking(PDO $db, array $shipment, array $t): bool
    {
        $shipmentId = (int) $shipment['id'];
        $orderId    = (int) $shipment['order_id'];
        $changed    = ($shipment['status'] !== $t['status']) || ($shipment['last_scan_at'] !== $t['at']);

        $db->prepare(
            'UPDATE shipments SET status = ?, status_type = ?, status_code = ?, last_location = ?, last_scan_at = ?,
                    last_instructions = ?, last_tracked_at = NOW() WHERE id = ?'
        )->execute([
            mb_substr($t['status'], 0, 100) ?: $shipment['status'], $t['type'] ?: null, $t['code'] ?: null,
            mb_substr($t['location'], 0, 150) ?: null, $t['at'], mb_substr($t['instructions'], 0, 255) ?: null, $shipmentId,
        ]);

        $scan = $db->prepare(
            'INSERT IGNORE INTO shipment_scans (shipment_id, scanned_at, status, status_code, location, instructions) VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($t['scans'] as $line) {
            $scan->execute([$shipmentId, $line['at'], mb_substr($line['status'], 0, 100), $line['code'] ?: null, mb_substr($line['location'], 0, 150), mb_substr($line['instructions'], 0, 255) ?: null]);
        }

        $order = $db->prepare('SELECT status FROM orders WHERE id = ?');
        $order->execute([$orderId]);
        $orderStatus = $order->fetchColumn();
        $at          = $t['at'] ?: date('Y-m-d H:i:s');
        $isRto       = self::isRto($t);

        try {
            if ($t['type'] === 'CN' && $shipment['cancelled_at'] === null) {
                self::markCancelled($db, $shipment, 'Cancelled at Delhivery');
                return true;
            }

            if ($isRto) {
                if (!in_array($orderStatus, ['returned', 'cancelled'], true)) {
                    OrderService::changeStatus($db, $orderId, 'returned', ['courier' => true, 'at' => $at, 'note' => 'RTO: ' . $t['status']]);
                }

                $next = preg_match('/transit|dispatch|reach|out for|deliver/i', $t['status']) ? 'in_transit' : 'initiated';
                $db->prepare("UPDATE shipments SET rto_status = IF(rto_status IN ('none','initiated'), ?, rto_status) WHERE id = ?")->execute([$next, $shipmentId]);
                $db->prepare("UPDATE ndr_cases SET status = 'rto' WHERE shipment_id = ? AND status IN ('open','action_requested')")->execute([$shipmentId]);

                return $changed;
            }

            if ($t['type'] === 'DL' && preg_match('/deliver/i', $t['status'])) {
                if (in_array($orderStatus, ['pending', 'confirmed', 'packed', 'shipped'], true)) {
                    OrderService::changeStatus($db, $orderId, 'delivered', ['courier' => true, 'at' => $at, 'note' => 'Delivered (Delhivery)']);
                }
                $db->prepare('UPDATE shipments SET delivered_at = COALESCE(delivered_at, ?), shipped_at = COALESCE(shipped_at, ?) WHERE id = ?')->execute([$at, $at, $shipmentId]);
                $db->prepare("UPDATE ndr_cases SET status = 'resolved' WHERE shipment_id = ? AND status IN ('open','action_requested')")->execute([$shipmentId]);

                return true;
            }

            $notPicked = (bool) preg_match('/manifest|not picked|pickup (pending|scheduled|requested)|pending pickup/i', $t['status']);
            $moving    = $t['type'] === 'PU' || ($t['type'] === 'UD' && !$notPicked);

            if ($moving) {
                if (in_array($orderStatus, ['pending', 'confirmed', 'packed'], true)) {
                    OrderService::changeStatus($db, $orderId, 'shipped', ['courier' => true, 'at' => $at, 'note' => 'Picked up (Delhivery)']);
                }
                $db->prepare('UPDATE shipments SET shipped_at = COALESCE(shipped_at, ?) WHERE id = ?')->execute([$at, $shipmentId]);
            }
        } catch (InvalidArgumentException $exception) {
            // The order was changed by hand in a way that blocks this update (for example cancelled). Keep the scans, note it.
            logActivity('tracking_skipped', 'shipment', $shipmentId, $exception->getMessage());
        }

        self::updateNdr($db, $shipment, $t);

        return $changed;
    }

    private static function updateNdr(PDO $db, array $shipment, array $t): void
    {
        $shipmentId = (int) $shipment['id'];

        $attempts = $db->prepare('SELECT COUNT(DISTINCT scanned_at) FROM shipment_scans WHERE shipment_id = ? AND status_code IN (' . implode(',', array_fill(0, count(DelhiveryClient::NDR_CODES), '?')) . ')');
        $attempts->execute(array_merge([$shipmentId], DelhiveryClient::NDR_CODES));
        $failed = (int) $attempts->fetchColumn();

        $existing = $db->prepare('SELECT * FROM ndr_cases WHERE shipment_id = ?');
        $existing->execute([$shipmentId]);
        $case = $existing->fetch();

        $reason = mb_substr(trim($t['instructions'] ?: $t['status']), 0, 255);

        if (in_array($t['code'], DelhiveryClient::NDR_CODES, true)) {
            if (!$case) {
                $db->prepare('INSERT INTO ndr_cases (shipment_id, order_id, status_code, reason, attempts) VALUES (?, ?, ?, ?, ?)')
                   ->execute([$shipmentId, $shipment['order_id'], $t['code'], $reason, max(1, $failed)]);
            } elseif ($failed > (int) $case['attempts'] || $case['status'] === 'resolved') {
                $db->prepare("UPDATE ndr_cases SET status = 'open', status_code = ?, reason = ?, attempts = ?, action = NULL, action_note = NULL WHERE id = ?")
                   ->execute([$t['code'], $reason, max(1, $failed), $case['id']]);
            } else {
                $db->prepare('UPDATE ndr_cases SET status_code = ?, reason = ? WHERE id = ?')->execute([$t['code'], $reason, $case['id']]);
            }
        } elseif ($case && in_array($case['status'], ['open', 'action_requested'], true) && preg_match('/out for delivery/i', $t['status'])) {
            $db->prepare("UPDATE ndr_cases SET status = 'resolved' WHERE id = ?")->execute([$case['id']]);
        }
    }

    // ---- NDR actions ----

    /**
     * Sends your decision for a failed delivery to Delhivery.
     *
     * @param string $act RE-ATTEMPT, DEFER_DLV or EDIT_DETAILS
     * @return array{0: bool, 1: string}
     */
    public static function ndrAction(PDO $db, int $caseId, string $act, array $input): array
    {
        $statement = $db->prepare(
            'SELECT n.*, s.awb_number, s.integration_id, o.order_number
             FROM ndr_cases n JOIN shipments s ON s.id = n.shipment_id JOIN orders o ON o.id = n.order_id WHERE n.id = ?'
        );
        $statement->execute([$caseId]);
        $case = $statement->fetch();

        if (!$case || !in_array($case['status'], ['open', 'action_requested'], true)) {
            return [false, 'This case is not open.'];
        }

        $data = [];

        if ($act === 'RE-ATTEMPT') {
            if (!in_array($case['status_code'], DelhiveryClient::REATTEMPT_CODES, true)) {
                return [false, 'Delhivery does not allow a re-attempt for this reason (' . $case['status_code'] . ').'];
            }
            $note = 'Re-attempt requested';
        } elseif ($act === 'DEFER_DLV') {
            if (!in_array($case['status_code'], DelhiveryClient::DEFER_CODES, true)) {
                return [false, 'Delhivery does not allow rescheduling for this reason (' . $case['status_code'] . ').'];
            }

            $date  = dateParam((string) ($input['date'] ?? ''));
            $days  = $date ? (int) floor((strtotime($date) - strtotime(date('Y-m-d'))) / 86400) : -1;

            if ($days < 1 || $days > 6) {
                return [false, 'Choose a delivery date between tomorrow and 6 days from today.'];
            }

            $data = ['deferred_date' => $date];
            $note = 'Delivery rescheduled to ' . $date;
        } elseif ($act === 'EDIT_DETAILS') {
            $name    = trim((string) ($input['name'] ?? ''));
            $phone   = substr(preg_replace('/\D/', '', (string) ($input['phone'] ?? '')), -10);
            $address = trim((string) ($input['address'] ?? ''));

            if ($name === '' || strlen($phone) !== 10 || $address === '') {
                return [false, 'Enter the name, a 10 digit phone and the address.'];
            }

            $data = ['name' => $name, 'phone' => $phone, 'add' => $address];
            $note = 'Customer details corrected';
        } else {
            return [false, 'Unknown action.'];
        }

        $client = self::client((int) $case['integration_id']) ?? self::client();

        if (!$client) {
            return [false, 'Delhivery is not connected.'];
        }

        $result = $client->ndrAction($case['awb_number'], $act, $data);

        if (!$result['ok']) {
            return [false, $case['order_number'] . ': ' . $result['error']];
        }

        $db->beginTransaction();
        $db->prepare("UPDATE ndr_cases SET status = 'action_requested', action = ?, action_note = ? WHERE id = ?")->execute([$act, $note, $caseId]);

        if ($act === 'EDIT_DETAILS') {
            $db->prepare('UPDATE orders SET shipping_name = ?, shipping_phone = ?, shipping_address = ? WHERE id = ?')
               ->execute([$data['name'], $data['phone'], $data['add'], $case['order_id']]);
        }

        $db->commit();
        logActivity('ndr_action', 'ndr', $caseId, $case['order_number'] . ': ' . $note);

        return [true, $case['order_number'] . ': ' . $note . '. Delhivery processes this in the background.'];
    }

    /** Asks Delhivery to collect parcels. @return array{0: bool, 1: string} */
    public static function requestPickup(PDO $db, string $date, string $time, int $packages): array
    {
        $client = self::client();

        if (!$client) {
            return [false, 'Delhivery is not connected.'];
        }

        if (!dateParam($date) || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time) || $packages < 1) {
            return [false, 'Enter a pickup date, a time and the number of parcels.'];
        }

        $result = $client->requestPickup($date, strlen($time) === 5 ? $time . ':00' : $time, $packages);

        if (!$result['ok']) {
            return [false, $result['error']];
        }

        $db->prepare("UPDATE shipments SET pickup_requested_at = NOW() WHERE cancelled_at IS NULL AND shipped_at IS NULL AND delivered_at IS NULL AND pickup_requested_at IS NULL")->execute();
        logActivity('pickup_requested', null, null, "$date $time, $packages parcel(s)");

        return [true, 'Pickup requested for ' . $date . ' at ' . $time . '.'];
    }
}
