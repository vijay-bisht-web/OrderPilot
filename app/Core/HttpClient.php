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

        if (!preg_grep('/^accept:/i', $headers)) {
            $headers[] = 'Accept: application/json';
        }
        $retries   = (int) ($options['retries'] ?? 2);
        $started   = microtime(true);
        $attempt   = 0;

        do {
            $attempt++;
            $result = self::$fake !== null
                ? (self::$fake)(['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body])
                : self::curl($method, $url, $headers, $body, (int) ($options['timeout'] ?? 30));

            $result += ['status' => 0, 'body' => '', 'error' => null, 'headers' => [], 'blocked' => false];
            $temporary = !$result['blocked'] && ($result['status'] === 0 || $result['status'] === 429 || $result['status'] >= 500);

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

    /**
     * Server-side request forgery guard. Store addresses typed into Settings are fetched by OUR server,
     * so on a live server we refuse anything that is not plain http(s) to a public internet address
     * (no 127.0.0.1, 192.168.x.x, 10.x.x.x, cloud metadata 169.254.x.x, etc.).
     * Returns [error, pinnedIp]. On a developer PC (APP_ENV=local) private addresses are allowed.
     */
    public static function checkDestination(string $url): array
    {
        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = (string) ($parts['host'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return ['Only http and https addresses are allowed.', null];
        }

        if (defined('APP_ENV') && APP_ENV === 'local') {
            return [null, null];
        }

        if ($scheme !== 'https') {
            return ['Live servers may only call https addresses.', null];
        }

        $host = trim($host, '[]');
        $ips  = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_unique(array_merge(
            array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'),
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6')
        ));

        if (!$ips) {
            return ['That address could not be found.', null];
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) || self::inExtraBlockedRange($ip)) {
                return ['That address points inside a private network, so it is blocked.', null];
            }
        }

        return [null, $ips[0]];
    }

    /** Ranges PHP's built-in "private/reserved" flags miss: carrier-grade NAT, IPv6 translation and 6to4 forms. */
    private static function inExtraBlockedRange(string $ip): bool
    {
        $packed = inet_pton($ip);

        if ($packed === false) {
            return true;
        }

        if (strlen($packed) === 4) {
            return (ord($packed[0]) === 100 && (ord($packed[1]) & 0xC0) === 0x40);   // 100.64.0.0/10
        }

        $hex = bin2hex($packed);

        // IPv4 hidden inside IPv6 (::ffff:a.b.c.d and 64:ff9b::/96): judge the embedded IPv4 address
        if (str_starts_with($hex, '00000000000000000000ffff') || str_starts_with($hex, '0064ff9b0000000000000000')) {
            $v4 = inet_ntop(hex2bin(substr($hex, 24)));
            return !filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) || self::inExtraBlockedRange($v4);
        }

        return str_starts_with($hex, '2002');   // 2002::/16 (6to4)
    }

    private static function curl(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        [$blocked, $pinnedIp] = self::checkDestination($url);

        if ($blocked) {
            return ['status' => 0, 'body' => '', 'error' => $blocked, 'headers' => [], 'blocked' => true];
        }

        $responseHeaders = [];
        $handle = curl_init($url);

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_MAXFILESIZE    => 10 * 1024 * 1024,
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

        if ($pinnedIp !== null) {   // connect to the address we just checked, so DNS cannot change its answer meanwhile
            $parts = parse_url($url);
            $port  = $parts['port'] ?? 443;
            curl_setopt($handle, CURLOPT_RESOLVE, [$parts['host'] . ':' . $port . ':' . $pinnedIp]);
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
