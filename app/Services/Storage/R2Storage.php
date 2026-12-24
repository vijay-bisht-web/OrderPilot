<?php

/**
 * Private file storage on Cloudflare R2 (S3 compatible), used for product images and other PIM assets.
 * Written by hand with the standard AWS Signature V4 so nothing has to be installed with Composer.
 * Files stay private: the browser only ever sees short-lived signed links made by presignGet().
 */
class R2Storage
{
    private const REGION  = 'auto';
    private const SERVICE = 's3';

    private string $account;
    private string $accessKey;
    private string $secret;
    private string $bucket;

    public function __construct(array $config)
    {
        $this->account   = strtolower(trim((string) ($config['account_id'] ?? '')));
        $this->accessKey = trim((string) ($config['access_key_id'] ?? ''));
        $this->secret    = trim((string) ($config['secret_access_key'] ?? ''));
        $this->bucket    = trim((string) ($config['bucket'] ?? ''));

        if (!preg_match('/^[a-f0-9]{32}$/', $this->account)) {
            throw new RuntimeException('The Cloudflare account ID should be 32 letters and digits (from the R2 overview page).');
        }

        if ($this->accessKey === '' || $this->secret === '') {
            throw new RuntimeException('The R2 access key and secret are both needed.');
        }

        if (!preg_match('/^[a-z0-9][a-z0-9.-]{2,62}$/', $this->bucket)) {
            throw new RuntimeException('The bucket name looks wrong (lowercase letters, digits and dashes).');
        }
    }

    /** The saved R2 connection, or null when none is active. */
    public static function active(): ?self
    {
        $connection = Integrations::active('r2');

        return $connection ? new self($connection['config']) : null;
    }

    /**
     * AWS Signature V4. Pure function (no network), so it can be checked against Amazon's published examples.
     * $headers must already contain host, x-amz-date and x-amz-content-sha256 (lower-case names).
     *
     * @return array{signature:string, authorization:string, signedHeaders:string}
     */
    public static function sign(string $method, string $path, array $query, array $headers, string $payloadHash, string $accessKey, string $secret, string $region, string $service, string $amzDate): array
    {
        $date  = substr($amzDate, 0, 8);
        $scope = "$date/$region/$service/aws4_request";

        $canonicalPath = '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));

        $pairs = [];
        foreach ($query as $k => $v) {
            $pairs[rawurlencode((string) $k)] = rawurlencode((string) $v);
        }
        ksort($pairs);
        $canonicalQuery = implode('&', array_map(fn ($k, $v) => "$k=$v", array_keys($pairs), $pairs));

        $headers = array_change_key_case($headers, CASE_LOWER);
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim(preg_replace('/\s+/', ' ', (string) $value)) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));

        $canonical = implode("\n", [$method, $canonicalPath, $canonicalQuery, $canonicalHeaders, $signedHeaders, $payloadHash]);
        $toSign    = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]);

        $key = hash_hmac('sha256', 'aws4_request',
            hash_hmac('sha256', $service,
                hash_hmac('sha256', $region,
                    hash_hmac('sha256', $date, 'AWS4' . $secret, true), true), true), true);

        $signature = hash_hmac('sha256', $toSign, $key);

        return [
            'signature'     => $signature,
            'signedHeaders' => $signedHeaders,
            'authorization' => "AWS4-HMAC-SHA256 Credential=$accessKey/$scope, SignedHeaders=$signedHeaders, Signature=$signature",
        ];
    }

    /** Keys are folders and file names we choose; anything else is refused so a key can never escape the bucket. */
    private function safeKey(string $key): string
    {
        if ($key === '' || strlen($key) > 300 || !preg_match('#^[A-Za-z0-9][A-Za-z0-9/_.-]*$#', $key) || str_contains($key, '..') || str_contains($key, '//')) {
            throw new InvalidArgumentException('Invalid storage key.');
        }

        return $key;
    }

    private function host(): string
    {
        return $this->account . '.r2.cloudflarestorage.com';
    }

    private function path(string $key): string
    {
        return '/' . $this->bucket . '/' . $this->safeKey($key);
    }

    /** Sends one signed request. Returns [status, body]. */
    private function request(string $method, string $key, string $body = '', array $extra = []): array
    {
        $path    = $this->path($key);
        $amzDate = gmdate('Ymd\THis\Z');
        $hash    = hash('sha256', $body);

        $headers = ['host' => $this->host(), 'x-amz-content-sha256' => $hash, 'x-amz-date' => $amzDate] + array_change_key_case($extra, CASE_LOWER);
        $signed  = self::sign($method, $path, [], $headers, $hash, $this->accessKey, $this->secret, self::REGION, self::SERVICE, $amzDate);

        $send = ['Authorization: ' . $signed['authorization']];
        foreach ($headers as $name => $value) {
            if ($name !== 'host') {
                $send[] = "$name: $value";
            }
        }

        $curl = curl_init('https://' . $this->host() . implode('/', array_map('rawurlencode', explode('/', $path))));
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $send,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        ]);

        if ($body !== '') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }

        $answer = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($curl);
        curl_close($curl);

        if ($answer === false) {
            throw new RuntimeException('Could not reach Cloudflare R2: ' . $error);
        }

        return [$status, (string) $answer];
    }

    private function fail(int $status, string $body, string $doing): never
    {
        $code = preg_match('#<Code>([^<]+)</Code>#', $body, $m) ? $m[1] : '';
        $hint = match ($code) {
            'SignatureDoesNotMatch' => ' The secret access key is probably wrong.',
            'InvalidAccessKeyId'    => ' The access key ID is not recognised.',
            'AccessDenied'          => ' The token needs "Object Read & Write" on this bucket.',
            'NoSuchBucket'          => ' No bucket with that name in this account.',
            default                 => '',
        };

        throw new RuntimeException("R2 refused to $doing (HTTP $status" . ($code ? ", $code" : '') . ").$hint");
    }

    public function put(string $key, string $body, string $contentType = 'application/octet-stream'): void
    {
        [$status, $answer] = $this->request('PUT', $key, $body, ['content-type' => $contentType]);

        if ($status < 200 || $status >= 300) {
            $this->fail($status, $answer, 'save the file');
        }
    }

    public function get(string $key): string
    {
        [$status, $answer] = $this->request('GET', $key);

        if ($status !== 200) {
            $this->fail($status, $answer, 'read the file');
        }

        return $answer;
    }

    public function delete(string $key): void
    {
        [$status, $answer] = $this->request('DELETE', $key);

        if ($status !== 204 && $status !== 200 && $status !== 404) {
            $this->fail($status, $answer, 'delete the file');
        }
    }

    /** A link that lets the browser read one private file for a few minutes. No secret is in it. */
    public function presignGet(string $key, int $seconds = 300): string
    {
        $path    = $this->path($key);
        $amzDate = gmdate('Ymd\THis\Z');
        $scope   = substr($amzDate, 0, 8) . '/' . self::REGION . '/' . self::SERVICE . '/aws4_request';

        $query = [
            'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential'    => $this->accessKey . '/' . $scope,
            'X-Amz-Date'          => $amzDate,
            'X-Amz-Expires'       => (string) max(1, min($seconds, 604800)),
            'X-Amz-SignedHeaders' => 'host',
        ];

        $signed = self::sign('GET', $path, $query, ['host' => $this->host()], 'UNSIGNED-PAYLOAD', $this->accessKey, $this->secret, self::REGION, self::SERVICE, $amzDate);

        $pairs = [];
        foreach ($query + ['X-Amz-Signature' => $signed['signature']] as $k => $v) {
            $pairs[] = rawurlencode($k) . '=' . rawurlencode($v);
        }

        return 'https://' . $this->host() . implode('/', array_map('rawurlencode', explode('/', $path))) . '?' . implode('&', $pairs);
    }

    /** Writes, reads back and deletes a tiny file, so a wrong key, secret or bucket shows up here and not at the first image upload. */
    public function testConnection(): array
    {
        try {
            $key  = '_orderpilot/connection-test.txt';
            $text = 'OrderPilot connection test ' . date('c');

            $this->put($key, $text, 'text/plain');
            $back = $this->get($key);
            $this->delete($key);

            if ($back !== $text) {
                return [false, 'The test file came back different from what was saved.'];
            }

            return [true, 'Connected: bucket "' . $this->bucket . '" can save, read and delete files.'];
        } catch (Throwable $exception) {
            return [false, $exception->getMessage()];
        }
    }
}
