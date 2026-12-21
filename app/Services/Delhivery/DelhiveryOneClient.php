<?php

/**
 * Talks to the Delhivery One account API (the one behind "API & MCP Setup" in the Delhivery One panel).
 *
 * It signs in with the Client ID and secret (OAuth 2.0 "client credentials", the same way Delhivery's own tool does),
 * then sends JSON-RPC messages to the MCP address ("streamable HTTP": a POST whose answer is JSON or a one-event stream).
 * What it can ask for are named tools: shipment-search, list-exceptions, list-pickup-requests, and so on.
 *
 * This first version only connects and lists the tools (with the fields each one accepts), so we build the sync on what
 * your account really offers instead of guessing.
 */
class DelhiveryOneClient
{
    private ?string $session = null;
    private bool $opened = false;
    private int $rpcId = 0;

    public function __construct(private int $integrationId, private ?array $config = null)
    {
        $this->config ??= Integrations::config($integrationId);
    }

    private function cfg(string $key): string
    {
        return trim((string) ($this->config[$key] ?? ''));
    }

    /** Where to ask for a token: the Auth URL as given, or built from the realm when it is only the base address. */
    public function tokenUrl(): string
    {
        $url = rtrim($this->cfg('auth_url'), '/');
        $realm = $this->cfg('realm');

        if ($realm !== '' && !str_contains($url, '/token')) {
            $url .= '/realms/' . rawurlencode($realm) . '/protocol/openid-connect/token';
        }

        return $url;
    }

    private function token(): string
    {
        $cached = $this->config['token'] ?? '';

        if ($cached !== '' && (int) ($this->config['token_expires_at'] ?? 0) > time() + 60) {
            return $cached;
        }

        $response = HttpClient::request('POST', $this->tokenUrl(), [
            'form' => ['grant_type' => 'client_credentials', 'client_id' => $this->cfg('client_id'), 'client_secret' => $this->cfg('client_secret')],
            'integration_id' => $this->integrationId, 'provider' => 'delhivery_one',
            'redact' => [$this->cfg('client_secret')], 'retries' => 0,
        ]);

        $token = (string) ($response['json']['access_token'] ?? '');

        if ($response['status'] !== 200 || $token === '') {
            throw new RuntimeException('Delhivery One sign-in failed (HTTP ' . $response['status'] . '): '
                . mb_substr(trim((string) ($response['json']['error_description'] ?? $response['json']['error'] ?? $response['error'] ?? $response['body'])), 0, 200));
        }

        $this->config['token']            = $token;
        $this->config['token_expires_at'] = time() + max(60, (int) ($response['json']['expires_in'] ?? 300));
        $this->saveToken();

        return $token;
    }

    private function saveToken(): void
    {
        $this->config['token_saved'] = true;
        getConnection()->prepare('UPDATE integrations SET config_encrypted = ? WHERE id = ?')
            ->execute([Crypto::encrypt(json_encode($this->config)), $this->integrationId]);
    }

    /** One JSON-RPC call. Returns the "result" part, or throws with the server's own words. */
    private function rpc(string $method, array $params = [], bool $notification = false): array
    {
        $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params];

        if (!$notification) {
            $message['id'] = ++$this->rpcId;
        }

        $headers = ['Authorization: Bearer ' . $this->token(), 'Accept: application/json, text/event-stream'];

        if ($this->cfg('client_cms') !== '') {   // the tools list x-hq-client-id as a request header, not as an argument
            $headers[] = 'x-hq-client-id: ' . $this->cfg('client_cms');
        }

        if ($this->session) {
            $headers[] = 'Mcp-Session-Id: ' . $this->session;
        }

        $response = HttpClient::request('POST', $this->cfg('mcp_url'), [
            'json' => $message, 'headers' => $headers, 'integration_id' => $this->integrationId, 'provider' => 'delhivery_one',
            'redact' => [$this->token()], 'retries' => 1, 'timeout' => 45,
        ]);

        if (isset($response['headers']['mcp-session-id'])) {
            $this->session = $response['headers']['mcp-session-id'];
        }

        if ($notification && $response['status'] >= 200 && $response['status'] < 300) {
            return [];
        }

        $decoded = self::decode($response);

        if ($response['status'] < 200 || $response['status'] >= 300 || $decoded === null) {
            throw new RuntimeException('Delhivery One said HTTP ' . $response['status'] . ': ' . mb_substr(trim((string) ($response['error'] ?: $response['body'])), 0, 250));
        }

        if (isset($decoded['error'])) {
            throw new RuntimeException('Delhivery One: ' . mb_substr((string) ($decoded['error']['message'] ?? json_encode($decoded['error'])), 0, 250));
        }

        return is_array($decoded['result'] ?? null) ? $decoded['result'] : [];
    }

    /** The answer is either plain JSON or a stream with a "data: {...}" line. */
    public static function decode(array $response): ?array
    {
        if (is_array($response['json'] ?? null)) {
            return $response['json'];
        }

        $found = null;

        foreach (preg_split('/\r?\n/', (string) ($response['body'] ?? '')) as $line) {
            if (str_starts_with($line, 'data:')) {
                $json = json_decode(trim(substr($line, 5)), true);
                $found = is_array($json) ? $json : $found;
            }
        }

        return $found;
    }

    private function open(): void
    {
        if ($this->opened) {   // one handshake per run, not one per page
            return;
        }

        $this->opened = true;
        $this->rpc('initialize', ['protocolVersion' => '2025-03-26', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'OrderPilot', 'version' => '1.0']]);
        $this->rpc('notifications/initialized', [], true);
    }

    /** @return list<array{name: string, description: string, inputSchema: array}> */
    public function listTools(): array
    {
        $this->open();
        $tools = [];
        $cursor = null;

        do {
            $result = $this->rpc('tools/list', $cursor ? ['cursor' => $cursor] : []);

            foreach ($result['tools'] ?? [] as $tool) {
                $tools[] = ['name' => (string) ($tool['name'] ?? ''), 'description' => (string) ($tool['description'] ?? ''), 'inputSchema' => (array) ($tool['inputSchema'] ?? [])];
            }

            $cursor = $result['nextCursor'] ?? null;
        } while ($cursor);

        return $tools;
    }

    /** Calls one tool by name and returns what it answered (text parts are decoded when they hold JSON). */
    public function call(string $tool, array $arguments = []): array
    {
        $this->open();
        $result = $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);

        if (!empty($result['isError'])) {
            throw new RuntimeException('Delhivery One tool ' . $tool . ' failed: ' . mb_substr((string) ($result['content'][0]['text'] ?? json_encode($result)), 0, 250));
        }

        if (isset($result['structuredContent'])) {
            return (array) $result['structuredContent'];
        }

        $text = (string) ($result['content'][0]['text'] ?? '');
        $json = json_decode($text, true);

        return is_array($json) ? $json : ['text' => $text];
    }

    /** @return array{0: bool, 1: string} */
    public function testConnection(): array
    {
        $tools = $this->listTools();

        if (!$tools) {
            return [false, 'Signed in, but Delhivery One lists no tools for this account.'];
        }

        return [true, 'Connected. ' . count($tools) . ' tool(s): ' . implode(', ', array_column($tools, 'name')) . '. Open /settings/delhivery-tools?id=' . $this->integrationId . ' to see what each accepts.'];
    }
}
