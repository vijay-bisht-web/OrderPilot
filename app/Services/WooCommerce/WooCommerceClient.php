<?php

/**
 * WooCommerce REST API v3 (consumer key and secret over HTTPS).
 * Tracking numbers are sent through the free "WooCommerce Shipment Tracking" plugin when it is installed;
 * otherwise a customer-visible order note carries the tracking number.
 */
class WooCommerceClient
{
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

    private function call(string $method, string $path, array $options = []): array
    {
        $key    = $this->config('consumer_key');
        $secret = $this->config('consumer_secret');

        $options['headers']        = ['Authorization: Basic ' . base64_encode($key . ':' . $secret)];
        $options['provider']       = 'woocommerce';
        $options['integration_id'] = $this->integrationId;
        $options['redact']         = [$key, $secret, base64_encode($key . ':' . $secret)];

        return HttpClient::request($method, $this->config('site_url') . $path, $options);
    }

    private static function failure(array $response): string
    {
        if ($response['error']) {
            return 'Could not reach the site: ' . $response['error'];
        }

        return match ($response['status']) {
            401, 403 => 'The site rejected the consumer key or secret (HTTP ' . $response['status'] . '). The keys need Read/Write permission.',
            404      => 'WooCommerce REST API was not found (HTTP 404). Check the site URL and that permalinks are not "Plain".',
            default  => 'WooCommerce answered HTTP ' . $response['status'] . ($response['json']['message'] ?? false ? ': ' . $response['json']['message'] : '.'),
        };
    }

    /** @return array{0: bool, 1: string} */
    public function testConnection(): array
    {
        $response = $this->call('GET', '/wp-json/wc/v3/orders', ['query' => ['per_page' => 1], 'retries' => 0]);

        if ($response['status'] !== 200 || $response['json'] === null) {
            return [false, self::failure($response)];
        }

        return [true, 'Connected to ' . $this->config('site_url') . ' and orders can be read.'];
    }

    /**
     * Orders changed since a time, already converted to OrderPilot's shape.
     *
     * @return Generator<array>
     */
    public function fetchOrders(string $sinceIso): Generator
    {
        $page  = 1;
        $total = 1;

        do {
            $response = $this->call('GET', '/wp-json/wc/v3/orders', ['query' => [
                'modified_after' => gmdate('Y-m-d\TH:i:s', strtotime($sinceIso)),
                'dates_are_gmt'  => 'true',
                'status'         => 'any',
                'orderby'        => 'id',
                'order'          => 'asc',
                'per_page'       => 50,
                'page'           => $page,
            ]]);

            if ($response['status'] !== 200 || !is_array($response['json'])) {
                throw new RuntimeException(self::failure($response));
            }

            $total = (int) ($response['headers']['x-wp-totalpages'] ?? 1);

            foreach ($response['json'] as $order) {
                yield self::normalise($order);
            }

            $page++;
        } while ($page <= $total);
    }

    public static function normalise(array $order): array
    {
        $includes = !empty($order['prices_include_tax']);
        $tax      = fn ($v): float => (float) $v;

        $address = !empty($order['shipping']['address_1']) ? $order['shipping'] : ($order['billing'] ?? []);
        $name    = trim(($address['first_name'] ?? '') . ' ' . ($address['last_name'] ?? ''));
        $phone   = ($order['shipping']['phone'] ?? '') ?: ($order['billing']['phone'] ?? '');

        $items    = [];
        $discount = 0.0;

        foreach ($order['line_items'] ?? [] as $line) {
            $quantity = max(1, (int) $line['quantity']);
            $before   = $tax($line['subtotal']) + ($includes ? $tax($line['subtotal_tax'] ?? 0) : 0);
            $after    = $tax($line['total']) + ($includes ? $tax($line['total_tax'] ?? 0) : 0);

            $discount += max(0, $before - $after);
            $items[] = [
                'title'      => (string) $line['name'],
                'sku'        => trim((string) ($line['sku'] ?? '')),
                'quantity'   => $quantity,
                'unit_price' => round($before / $quantity, 2),
            ];
        }

        $shipping = $tax($order['shipping_total'] ?? 0) + ($includes ? $tax($order['shipping_tax'] ?? 0) : 0);
        $status   = (string) $order['status'];
        $method   = (string) ($order['payment_method'] ?? '');
        $created  = ($order['date_created_gmt'] ?? '') ? strtotime($order['date_created_gmt'] . ' UTC') : strtotime((string) $order['date_created']);

        return [
            'external_id'     => (string) $order['id'],
            'reference'       => '#' . ($order['number'] ?? $order['id']),
            'created_at'      => date('Y-m-d H:i:s', $created ?: time()),
            'status'          => $status,
            'cancelled'       => in_array($status, ['cancelled', 'refunded', 'failed', 'trash'], true),
            'fulfilled'       => $status === 'completed',
            'payment_method'  => $method === 'cod' ? 'cod' : 'prepaid',
            'paid'            => !empty($order['date_paid_gmt']) || !empty($order['date_paid']),
            'customer'        => ['name' => $name, 'phone' => $phone, 'email' => $order['billing']['email'] ?? ''],
            'shipping'        => [
                'name'    => $name,
                'phone'   => $phone,
                'address' => trim(($address['address_1'] ?? '') . (!empty($address['address_2']) ? ', ' . $address['address_2'] : '')),
                'city'    => $address['city'] ?? '',
                'state'   => IndiaStates::name($address['state'] ?? ''),
                'pincode' => preg_replace('/\s+/', '', (string) ($address['postcode'] ?? '')),
            ],
            'items'           => $items,
            'discount'        => round($discount, 2),
            'shipping_charge' => round($shipping, 2),
            'tax'             => $tax($order['total_tax'] ?? 0),
            'taxes_included'  => $includes,
            'total'           => $tax($order['total'] ?? 0),
            'note'            => (string) ($order['customer_note'] ?? ''),
        ];
    }

    /**
     * Sends the tracking number to the store. Returns [ok, message].
     */
    public function sendTracking(string $orderId, string $awb, string $company, string $trackingUrl): array
    {
        $plugin = $this->call('POST', '/wp-json/wc-shipment-tracking/v3/orders/' . rawurlencode($orderId) . '/shipment-trackings', ['json' => [
            'custom_tracking_provider' => $company,
            'custom_tracking_link'     => str_replace('{awb}', '%1$s', $trackingUrl),
            'tracking_number'          => $awb,
            'date_shipped'             => date('Y-m-d'),
        ], 'retries' => 0]);

        if (in_array($plugin['status'], [200, 201], true)) {
            return [true, 'Tracking added to WooCommerce.'];
        }

        $note = $this->call('POST', '/wp-json/wc/v3/orders/' . rawurlencode($orderId) . '/notes', ['json' => [
            'note'          => 'Your order has shipped with ' . $company . '. Tracking number: ' . $awb . ' ' . str_replace('{awb}', $awb, $trackingUrl),
            'customer_note' => true,
        ]]);

        return in_array($note['status'], [200, 201], true)
            ? [true, 'Tracking sent as an order note.']
            : [false, self::failure($note)];
    }

    /** @return array{0: bool, 1: string} */
    public function complete(string $orderId): array
    {
        $response = $this->call('PUT', '/wp-json/wc/v3/orders/' . rawurlencode($orderId), ['json' => ['status' => 'completed']]);

        return $response['status'] === 200 ? [true, 'Marked completed in WooCommerce.'] : [false, self::failure($response)];
    }
}
