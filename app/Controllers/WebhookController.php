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
        $integrationId = (int) ($_GET['i'] ?? 0);
        $row           = Integrations::row($integrationId);

        if (!$row || $row['provider'] !== $provider || !$row['is_active']) {
            http_response_code(404);
            exit;
        }

        $secret = (string) (Integrations::config($integrationId)[$secretKey] ?? '');
        $body   = (string) file_get_contents('php://input');

        if ($secret === '') {
            http_response_code(403);
            exit('Webhook secret is not set in Settings.');
        }

        $expected = base64_encode(hash_hmac('sha256', $body, $secret, true));

        if (!hash_equals($expected, (string) ($_SERVER[$signatureHeader] ?? ''))) {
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
        }

        exit;
    }
}
