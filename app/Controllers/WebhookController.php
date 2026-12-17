<?php

/**
 * Receives "new order" notifications from Shopify and WooCommerce.
 * A webhook only proves WHO sent it (signature) and wakes up a sync; the order data itself is fetched
 * through the normal sync, so a forged or repeated message cannot create anything by itself.
 * Needs a public https address, so it does not work from localhost.
 */
class WebhookController
{
    public function shopify(): void
    {
        $this->receive('shopify', 'client_secret', 'HTTP_X_SHOPIFY_HMAC_SHA256', 'HTTP_X_SHOPIFY_WEBHOOK_ID');
    }

    public function woocommerce(): void
    {
        $this->receive('woocommerce', 'webhook_secret', 'HTTP_X_WC_WEBHOOK_SIGNATURE', 'HTTP_X_WC_WEBHOOK_DELIVERY_ID');
    }

    private function receive(string $provider, string $secretKey, string $signatureHeader, string $idHeader): void
    {
        // Cheap protection first: limit how often one address can knock, and how big a message may be
        if (!RateLimit::hit('webhook:' . clientIp(), 120, 60)) {
            header('Retry-After: 60');
            http_response_code(429);
            exit;
        }

        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 1024 * 1024) {
            http_response_code(413);
            exit;
        }

        $integrationId = (int) ($_GET['i'] ?? 0);
        $row           = Integrations::row($integrationId);

        if (!$row || $row['provider'] !== $provider || !$row['is_active']) {
            Shield::badAttempt('webhook', 'Webhook for a connection that does not exist or is off (' . $provider . ')');
            http_response_code(401);   // same answer as a bad signature, so strangers cannot learn which ids exist
            exit;
        }

        $secret = (string) (Integrations::config($integrationId)[$secretKey] ?? '');
        $body   = (string) file_get_contents('php://input', false, null, 0, 1024 * 1024 + 1);

        if (strlen($body) > 1024 * 1024) {
            http_response_code(413);
            exit;
        }

        if ($secret === '') {
            writeErrorLog('Webhook received but no webhook secret is saved for integration ' . $integrationId);
            http_response_code(401);
            exit;
        }

        $expected = base64_encode(hash_hmac('sha256', $body, $secret, true));

        if (!hash_equals($expected, (string) ($_SERVER[$signatureHeader] ?? ''))) {
            Shield::badAttempt('webhook', 'Forged ' . $provider . ' webhook: wrong signature');
            http_response_code(401);
            exit;
        }

        $eventId = substr((string) ($_SERVER[$idHeader] ?? hash('sha256', $body)), 0, 100);
        $db      = getConnection();

        $insert = $db->prepare('INSERT IGNORE INTO webhook_events (source, event_id) VALUES (?, ?)');
        $insert->execute([$provider, $eventId]);

        // Answer quickly (Shopify waits only a few seconds), then sync in the background of this request
        http_response_code(200);
        header('Connection: close');
        header('Content-Length: 2');
        echo 'ok';

        if ($insert->rowCount() === 0) {
            exit; // already handled
        }

        ignore_user_abort(true);
        set_time_limit(120);

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            @ob_end_flush();
            flush();
        }

        try {
            SyncService::syncIntegration($db, $integrationId);
        } catch (Throwable $exception) {
            writeErrorLog('Webhook sync failed: ' . $exception->getMessage());
            // Forget this event so the store's automatic retry is processed instead of being dropped as a duplicate
            $db->prepare('DELETE FROM webhook_events WHERE source = ? AND event_id = ?')->execute([$provider, $eventId]);
        }

        exit;
    }
}
