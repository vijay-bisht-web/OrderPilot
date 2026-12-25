<?php

/** Flipkart Marketplace Seller API v3, self-access application. Read only. */
final class FlipkartClient
{
    private const HOST = 'https://api.flipkart.net';

    private array $config;
    private string $token = '';

    public function __construct(private int $integrationId)
    {
        $this->config = Integrations::config($integrationId);
    }

    public function testConnection(): array
    {
        $this->token();

        return [true, 'Flipkart accepted the Application ID and secret.'];
    }

    private function options(array $extra): array
    {
        return $extra + [
            'integration_id' => $this->integrationId,
            'provider'       => 'flipkart',
            'redact'         => array_filter([$this->config['app_secret'] ?? '', $this->token]),
        ];
    }

    private function token(): string
    {
        if ($this->token !== '') {
            return $this->token;
        }

        $basic    = base64_encode(($this->config['app_id'] ?? '') . ':' . ($this->config['app_secret'] ?? ''));
        $response = HttpClient::request('GET', self::HOST . '/oauth-service/oauth/token', $this->options([
            'query'   => ['grant_type' => 'client_credentials', 'scope' => 'Seller_Api'],
            'headers' => ['Authorization: Basic ' . $basic],
        ]));
        $token = (string) ($response['json']['access_token'] ?? '');

        if ($response['status'] !== 200 || $token === '') {
            throw new RuntimeException('Flipkart did not accept the keys (HTTP ' . $response['status'] . ').' . ($response['error'] ? ' ' . $response['error'] : ''));
        }

        return $this->token = $token;
    }

    /** @return array<string, array> answer per SKU */
    public function lookup(array $skus): array
    {
        $answers = [];
        $send    = [];

        foreach ($skus as $sku) {
            if (str_contains($sku, ',') || str_contains($sku, '/')) {
                $answers[$sku] = ['status' => 'error', 'note' => 'A SKU with "," or "/" cannot be looked up on Flipkart'];
            } else {
                $send[] = $sku;
            }
        }

        foreach (array_chunk($send, 10) as $chunk) {
            $response = HttpClient::request('GET', self::HOST . '/sellers/listings/v3/' . implode(',', array_map('rawurlencode', $chunk)), $this->options([
                'headers' => ['Authorization: Bearer ' . $this->token()],
            ]));

            if ($response['status'] !== 200 || $response['json'] === null) {
                throw new RuntimeException('Flipkart listing check failed (HTTP ' . $response['status'] . '). See Logs for the reply.');
            }

            $json = $response['json'];

            foreach ($chunk as $sku) {
                $item = $json['available'][$sku] ?? null;

                if (is_array($item)) {
                    $status = strtoupper((string) ($item['listing_status'] ?? $item['listingStatus'] ?? 'ACTIVE'));
                    $price  = $item['price']['selling_price'] ?? $item['price']['sellingPrice'] ?? null;
                    $answers[$sku] = [
                        'status'      => $status === 'ACTIVE' ? 'listed' : 'inactive',
                        'external_id' => mb_substr((string) ($item['product_id'] ?? $item['productId'] ?? $item['fsn'] ?? ''), 0, 80) ?: null,
                        'price'       => is_numeric($price) ? (float) $price : null,
                    ];
                } elseif (in_array($sku, (array) ($json['invalid'] ?? []), true)) {
                    $answers[$sku] = ['status' => 'error', 'note' => 'Flipkart says this SKU format is not valid'];
                } elseif (in_array($sku, (array) ($json['unavailable'] ?? []), true)) {
                    $answers[$sku] = ['status' => 'not_listed'];
                }
            }
        }

        return $answers;
    }
}
