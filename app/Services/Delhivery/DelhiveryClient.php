<?php

/**
 * Talks to Delhivery's Express API. Nothing here touches our own database tables
 * except the API log (through HttpClient): ShipmentService does the order and shipment updates.
 *
 * Endpoint paths and field names follow Delhivery's published API reference. Delhivery changes
 * details between accounts, so run "Test connection" and one test shipment on STAGING first
 * (see README, "Delhivery setup").
 */
class DelhiveryClient
{
    public const BASE_URLS = [
        'staging'    => 'https://staging-express.delhivery.com',
        'production' => 'https://track.delhivery.com',
    ];

    /** Delhivery "not delivered" reason codes (NDR). */
    public const NDR_CODES = ['EOD-74', 'EOD-15', 'EOD-11', 'EOD-3', 'EOD-16', 'EOD-6', 'EOD-104', 'EOD-43', 'EOD-86', 'EOD-69', 'ST-108'];
    public const DEFER_CODES = ['EOD-74', 'EOD-15', 'EOD-11', 'EOD-3', 'EOD-16', 'EOD-6', 'ST-108'];
    public const REATTEMPT_CODES = ['EOD-74', 'EOD-15', 'EOD-104', 'EOD-43', 'EOD-86', 'EOD-11', 'EOD-16', 'EOD-69', 'EOD-6', 'ST-108'];

    private array $config;

    public function __construct(private int $integrationId, ?array $config = null)
    {
        $this->config = $config ?? Integrations::config($integrationId);
    }

    public function id(): int
    {
        return $this->integrationId;
    }

    public function config(string $key, string $default = ''): string
    {
        $value = $this->config[$key] ?? '';

        return $value !== '' ? (string) $value : $default;
    }

    private function base(): string
    {
        // DELHIVERY_BASE_URL in .env is only for testing against a fake server
        return rtrim(env('DELHIVERY_BASE_URL') ?: (self::BASE_URLS[$this->config('environment', 'staging')] ?? self::BASE_URLS['staging']), '/');
    }

    private function call(string $method, string $path, array $options = []): array
    {
        $token = $this->config('api_token');

        if ($token === '') {
            return ['status' => 0, 'body' => '', 'json' => null, 'error' => 'Delhivery API token is not saved.', 'headers' => []];
        }

        $options['headers']        = array_merge($options['headers'] ?? [], ['Authorization: Token ' . $token]);
        $options['integration_id'] = $this->integrationId;
        $options['provider']       = 'delhivery';
        $options['redact']         = [$token];

        return HttpClient::request($method, $this->base() . $path, $options);
    }

    private static function failure(array $response): string
    {
        if ($response['error']) {
            return 'Could not reach Delhivery: ' . $response['error'];
        }

        if (in_array($response['status'], [401, 403], true)) {
            return 'Delhivery rejected the API token (HTTP ' . $response['status'] . '). Check the token and the environment (staging or production).';
        }

        $json = $response['json'] ?? [];
        $text = $json['rmk'] ?? $json['error'] ?? $json['message'] ?? '';

        return 'Delhivery answered HTTP ' . $response['status'] . ($text ? ': ' . (is_array($text) ? json_encode($text) : $text) : '.');
    }

    /** Checks that the token works by asking about a pincode. Returns [ok, message]. */
    public function testConnection(): array
    {
        $pin      = $this->config('return_pin', '110001');
        $response = $this->call('GET', '/c/api/pin-codes/json/', ['query' => ['filter_codes' => $pin], 'retries' => 0]);

        if ($response['status'] !== 200 || $response['json'] === null) {
            return [false, self::failure($response)];
        }

        return [true, 'Connected to Delhivery (' . $this->config('environment', 'staging') . ').'];
    }

    /** @return array{ok: bool, serviceable: bool, cod: bool, prepaid: bool, error: string} */
    public function checkPincode(string $pin): array
    {
        $response = $this->call('GET', '/c/api/pin-codes/json/', ['query' => ['filter_codes' => $pin]]);

        if ($response['status'] !== 200 || $response['json'] === null) {
            return ['ok' => false, 'serviceable' => false, 'cod' => false, 'prepaid' => false, 'error' => self::failure($response)];
        }

        $entry = $response['json']['delivery_codes'][0]['postal_code'] ?? null;

        if (!$entry) {
            return ['ok' => true, 'serviceable' => false, 'cod' => false, 'prepaid' => false, 'error' => ''];
        }

        return [
            'ok'          => true,
            'serviceable' => true,
            'cod'         => strtoupper((string) ($entry['cod'] ?? '')) === 'Y',
            'prepaid'     => strtoupper((string) ($entry['pre_paid'] ?? '')) === 'Y',
            'error'       => '',
        ];
    }

    /**
     * Creates a shipment (and its AWB number) at Delhivery.
     *
     * @param array $order   order row (shipping_*, total, order_number)
     * @param array $details reference (order id sent to Delhivery), description, quantity, weight_grams
     * @return array{ok: bool, awb: ?string, error: string}
     */
    public function createShipment(array $order, array $details, string $paymentMethod): array
    {
        $cod = $paymentMethod === 'cod';

        $shipment = [
            'name'           => $order['shipping_name'],
            'add'            => $order['shipping_address'],
            'pin'            => $order['shipping_pincode'],
            'city'           => $order['shipping_city'],
            'state'          => $order['shipping_state'],
            'country'        => 'India',
            'phone'          => substr(preg_replace('/\D/', '', $order['shipping_phone']), -10),
            'order'          => $details['reference'],
            'payment_mode'   => $cod ? 'COD' : 'Prepaid',
            'cod_amount'     => $cod ? (float) $order['total'] : 0,
            'total_amount'   => (float) $order['total'],
            'products_desc'  => mb_substr($details['description'], 0, 200),
            'quantity'       => (int) $details['quantity'],
            'weight'         => (int) $details['weight_grams'],
            'shipping_mode'  => $this->config('shipping_mode', 'Surface'),
            'hsn_code'       => $this->config('hsn_code', '6111'),
            'order_date'     => date('Y-m-d H:i:s', strtotime($order['created_at'])),
            'seller_name'    => $this->config('seller_name'),
            'seller_add'     => $this->config('seller_address'),
            'return_name'    => $this->config('return_name'),
            'return_add'     => $this->config('return_address'),
            'return_pin'     => $this->config('return_pin'),
            'return_city'    => $this->config('return_city'),
            'return_state'   => $this->config('return_state'),
            'return_phone'   => $this->config('return_phone'),
        ];

        $payload = [
            'shipments'       => [$shipment],
            'pickup_location' => ['name' => $this->config('pickup_location')],
        ];

        $response = $this->config('create_format', 'form') === 'json'
            ? $this->call('POST', '/api/cmu/create.json', ['json' => $payload, 'retries' => 0])
            : $this->call('POST', '/api/cmu/create.json', ['form' => ['format' => 'json', 'data' => json_encode($payload, JSON_UNESCAPED_UNICODE)], 'retries' => 0]);

        $json    = $response['json'] ?? [];
        $package = $json['packages'][0] ?? [];
        $awb     = trim((string) ($package['waybill'] ?? ''));

        if ($response['status'] === 200 && $awb !== '' && strtolower((string) ($package['status'] ?? 'success')) !== 'fail') {
            return ['ok' => true, 'awb' => $awb, 'error' => ''];
        }

        $remarks = $package['remarks'] ?? [];
        $reason  = is_array($remarks) ? trim(implode(' ', $remarks)) : trim((string) $remarks);

        if ($reason === '') {
            $reason = (string) ($json['rmk'] ?? '');
        }

        return ['ok' => false, 'awb' => null, 'error' => $reason !== '' ? 'Delhivery: ' . $reason : self::failure($response)];
    }

    /** Cancels a shipment that has not been picked up yet. @return array{ok: bool, error: string} */
    public function cancel(string $awb): array
    {
        $response = $this->call('POST', '/api/p/edit', ['json' => ['waybill' => $awb, 'cancellation' => 'true'], 'retries' => 0]);
        $json     = $response['json'] ?? [];

        if ($response['status'] === 200 && ($json['status'] ?? true) !== false && empty($json['error'])) {
            return ['ok' => true, 'error' => ''];
        }

        $reason = $json['error'] ?? $json['remark'] ?? $json['rmk'] ?? '';

        return ['ok' => false, 'error' => $reason ? 'Delhivery: ' . (is_array($reason) ? json_encode($reason) : $reason) : self::failure($response)];
    }

    /**
     * Latest status and scan history for up to 30 AWB numbers at a time.
     *
     * @return array<string, array> keyed by AWB; AWBs Delhivery does not know are missing
     */
    public function track(array $awbs): array
    {
        $result = [];

        foreach (array_chunk(array_values(array_unique($awbs)), 30) as $chunk) {
            $response = $this->call('GET', '/api/v1/packages/json/', [
                'query' => ['waybill' => implode(',', $chunk), 'token' => $this->config('api_token')],
            ]);

            if ($response['status'] !== 200 || $response['json'] === null) {
                throw new RuntimeException(self::failure($response));
            }

            foreach ($response['json']['ShipmentData'] ?? [] as $entry) {
                $shipment = $entry['Shipment'] ?? null;

                if ($shipment && !empty($shipment['AWB'])) {
                    $result[(string) $shipment['AWB']] = self::normaliseTracking($shipment);
                }
            }
        }

        return $result;
    }

    public static function normaliseTracking(array $shipment): array
    {
        $status = $shipment['Status'] ?? [];
        $scans  = [];

        foreach ($shipment['Scans'] ?? [] as $scan) {
            $detail = $scan['ScanDetail'] ?? $scan;
            $when   = self::time($detail['ScanDateTime'] ?? $detail['StatusDateTime'] ?? null);

            if ($when) {
                $scans[] = [
                    'at'           => $when,
                    'status'       => (string) ($detail['Scan'] ?? $detail['Status'] ?? ''),
                    'type'         => (string) ($detail['ScanType'] ?? ''),
                    'code'         => (string) ($detail['StatusCode'] ?? ''),
                    'location'     => (string) ($detail['ScannedLocation'] ?? ''),
                    'instructions' => (string) ($detail['Instructions'] ?? ''),
                ];
            }
        }

        usort($scans, fn ($a, $b) => strcmp($a['at'], $b['at']));

        return [
            'awb'          => (string) $shipment['AWB'],
            'status'       => (string) ($status['Status'] ?? ''),
            'type'         => (string) ($status['StatusType'] ?? ''),
            'code'         => (string) ($status['StatusCode'] ?? ''),
            'location'     => (string) ($status['StatusLocation'] ?? ''),
            'at'           => self::time($status['StatusDateTime'] ?? null),
            'instructions' => (string) ($status['Instructions'] ?? ''),
            'scans'        => $scans,
        ];
    }

    private static function time(?string $value): ?string
    {
        $stamp = $value ? strtotime($value) : false;

        return $stamp ? date('Y-m-d H:i:s', $stamp) : null;
    }

    /** Asks Delhivery to pick up parcels. @return array{ok: bool, error: string} */
    public function requestPickup(string $date, string $time, int $packages): array
    {
        $response = $this->call('POST', '/fm/request/new/', ['json' => [
            'pickup_time'            => $time,
            'pickup_date'            => $date,
            'pickup_location'        => $this->config('pickup_location'),
            'expected_package_count' => $packages,
        ], 'retries' => 0]);

        $json = $response['json'] ?? [];

        if (in_array($response['status'], [200, 201], true) && empty($json['error'])) {
            return ['ok' => true, 'error' => ''];
        }

        $reason = $json['error'] ?? $json['message'] ?? '';

        return ['ok' => false, 'error' => $reason ? 'Delhivery: ' . (is_array($reason) ? json_encode($reason) : $reason) : self::failure($response)];
    }

    /**
     * Sends a delivery decision for a failed attempt.
     *
     * @param string $act RE-ATTEMPT, DEFER_DLV or EDIT_DETAILS
     * @return array{ok: bool, error: string}
     */
    public function ndrAction(string $awb, string $act, array $data = []): array
    {
        $response = $this->call('POST', '/api/p/update', ['json' => [
            'data' => [['waybill' => $awb, 'act' => $act, 'action_data' => (object) $data]],
        ], 'retries' => 0]);

        $json = $response['json'] ?? [];

        if (in_array($response['status'], [200, 201, 202], true) && empty($json['error'])) {
            return ['ok' => true, 'error' => ''];
        }

        $reason = $json['error'] ?? $json['message'] ?? '';

        return ['ok' => false, 'error' => $reason ? 'Delhivery: ' . (is_array($reason) ? json_encode($reason) : $reason) : self::failure($response)];
    }
}
