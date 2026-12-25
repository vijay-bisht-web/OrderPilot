<?php

/** Amazon Selling Partner API (India), private seller app. Read only. */
final class AmazonClient
{
    private const TOKEN_URL   = 'https://api.amazon.com/auth/o2/token';
    private const ENDPOINT    = 'https://sellingpartnerapi-eu.amazon.com';   // India is served by the Europe endpoint
    private const MARKETPLACE = 'A21TJRUUN4KGV';                             // Amazon.in

    private array $config;
    private string $token = '';

    public function __construct(private int $integrationId)
    {
        $this->config = Integrations::config($integrationId);
    }

    public function testConnection(): array
    {
        $this->token();

        return [true, 'Amazon accepted the app keys. Use "Check listings" in the PIM to confirm the Seller ID.'];
    }

    private function options(array $extra): array
    {
        return $extra + [
            'integration_id' => $this->integrationId,
            'provider'       => 'amazon',
            'redact'         => array_filter([$this->config['client_secret'] ?? '', $this->config['refresh_token'] ?? '', $this->token]),
        ];
    }

    private function token(): string
    {
        if ($this->token !== '') {
            return $this->token;
        }

        $response = HttpClient::request('POST', self::TOKEN_URL, $this->options(['form' => [
            'grant_type'    => 'refresh_token',
            'refresh_token' => $this->config['refresh_token'] ?? '',
            'client_id'     => $this->config['client_id'] ?? '',
            'client_secret' => $this->config['client_secret'] ?? '',
        ]]));
        $token = (string) ($response['json']['access_token'] ?? '');

        if ($response['status'] !== 200 || $token === '') {
            throw new RuntimeException('Amazon did not accept the keys (HTTP ' . $response['status'] . ').' . ($response['error'] ? ' ' . $response['error'] : ''));
        }

        return $this->token = $token;
    }

    /** @return array<string, array> answer per SKU */
    public function lookup(array $skus): array
    {
        $answers = [];

        foreach ($skus as $sku) {
            $url = self::ENDPOINT . '/listings/2021-08-01/items/' . rawurlencode($this->config['seller_id'] ?? '') . '/' . rawurlencode($sku);
            $response = HttpClient::request('GET', $url, $this->options([
                'query'   => ['marketplaceIds' => self::MARKETPLACE, 'includedData' => 'summaries,offers'],
                'headers' => ['x-amz-access-token: ' . $this->token()],
            ]));

            if ($response['status'] === 404) {
                $answers[$sku] = ['status' => 'not_listed'];
            } elseif ($response['status'] === 200 && $response['json'] !== null) {
                $summary = $response['json']['summaries'][0] ?? [];
                $price   = $response['json']['offers'][0]['price']['amount'] ?? null;
                $answers[$sku] = [
                    'status'      => in_array('BUYABLE', (array) ($summary['status'] ?? []), true) ? 'listed' : 'inactive',
                    'external_id' => $summary['asin'] ?? null,
                    'price'       => is_numeric($price) ? (float) $price : null,
                ];
            } else {
                $why = (string) ($response['json']['errors'][0]['message'] ?? '');
                throw new RuntimeException('Amazon listing check failed (HTTP ' . $response['status'] . '). ' . mb_substr($why, 0, 150));
            }

            if (HttpClient::$sleep) {
                usleep(220000);   // Amazon allows about 5 lookups a second
            }
        }

        return $answers;
    }
}
