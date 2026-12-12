<?php

/**
 * The one place that talks to outside services (Delhivery, Shopify, WooCommerce).
 * It logs every call to api_logs with secrets removed, and retries on temporary failures.
 *
 * Options: headers (list of "Name: value"), json (array), form (array), body (string),
 * query (array), timeout (seconds), integration_id, provider, redact (strings to hide in logs),
 * retries (extra attempts on network errors, 429 and 5xx).
 *
 * Returns: status, body, json (decoded or null), error, headers (lower-case names).
 */
class HttpClient
{
    /** Tests set this to a function that answers instead of the internet: fn(array $request): array. */
    public static $fake = null;
    public static bool $sleep = true;

    public static function request(string $method, string $url, array $options = []): array
    {
        $method = strtoupper($method);

        if (!empty($options['query'])) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($options['query']);
        }

        $headers = $options['headers'] ?? [];
        $body    = $options['body'] ?? null;

        if (isset($options['json'])) {
            $body      = json_encode($options['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        } elseif (isset($options['form'])) {
            $body      = http_build_query($options['form']);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }

        $headers[] = 'Accept: application/json';
        $retries   = (int) ($options['retries'] ?? 2);
        $started   = microtime(true);
        $attempt   = 0;

        do {
            $attempt++;
            $result = self::$fake !== null
                ? (self::$fake)(['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body])
                : self::curl($method, $url, $headers, $body, (int) ($options['timeout'] ?? 30));

            $result += ['status' => 0, 'body' => '', 'error' => null, 'headers' => []];
            $temporary = $result['status'] === 0 || $result['status'] === 429 || $result['status'] >= 500;

            if ($temporary && $attempt <= $retries && empty($options['no_retry'])) {
                if (self::$sleep) {
                    $wait = (int) ($result['headers']['retry-after'] ?? 0);
                    sleep(max(1, min($wait ?: $attempt, 10)));
                }
                continue;
            }

            break;
        } while (true);

        $result['json'] = json_decode((string) $result['body'], true);
        $result['json'] = is_array($result['json']) ? $result['json'] : null;

        self::log($method, $url, $body, $result, (int) ((microtime(true) - $started) * 1000), $options);

        return $result;
    }

    private static function curl(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $responseHeaders = [];
        $handle = curl_init($url);

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$responseHeaders) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);

        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $responseBody = curl_exec($handle);
        $error        = $responseBody === false ? curl_error($handle) : null;
        $status       = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return ['status' => $status, 'body' => $responseBody === false ? '' : $responseBody, 'error' => $error, 'headers' => $responseHeaders];
    }

    /** Removes secrets from text that is going into the log. */
    public static function redact(string $text, array $secrets = []): string
    {
        foreach ($secrets as $secret) {
            if (is_string($secret) && strlen($secret) >= 4) {
                $text = str_replace($secret, '***', $text);
            }
        }

        $text = preg_replace('/(client_secret|token|access_token|consumer_secret|consumer_key|password)=([^&\s"]+)/i', '$1=***', $text);
        $text = preg_replace('/("(?:client_secret|access_token|token|password|consumer_secret)"\s*:\s*")[^"]*"/i', '$1***"', $text);

        return $text;
    }

    private static function log(string $method, string $url, ?string $body, array $result, int $ms, array $options): void
    {
        try {
            $secrets = $options['redact'] ?? [];
            $short   = fn (string $text) => mb_substr(self::redact($text, $secrets), 0, 1500);

            getConnection()->prepare(
                'INSERT INTO api_logs (integration_id, provider, method, url, http_status, duration_ms, request_excerpt, response_excerpt, error)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $options['integration_id'] ?? null,
                $options['provider'] ?? 'other',
                $method,
                mb_substr(self::redact($url, $secrets), 0, 500),
                $result['status'] ?: null,
                $ms,
                $body !== null ? $short($body) : null,
                $short((string) $result['body']),
                $result['error'] ? mb_substr($result['error'], 0, 255) : null,
            ]);
        } catch (Throwable $exception) {
            // A logging problem must never stop the real work
        }
    }
}
