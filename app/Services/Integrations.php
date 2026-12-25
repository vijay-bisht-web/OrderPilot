<?php

/**
 * Saved connections to Delhivery, Shopify and WooCommerce.
 * Each connection's settings are stored as JSON, encrypted with APP_KEY.
 */
class Integrations
{
    /** What each provider needs. secret = hidden on screen and kept when left blank. */
    public const PROVIDERS = [
        'delhivery' => [
            'title'  => 'Delhivery',
            'fields' => [
                'environment'          => ['label' => 'Environment', 'type' => 'select', 'options' => ['staging' => 'Staging (testing)', 'production' => 'Production (live)'], 'default' => 'staging'],
                'api_token'            => ['label' => 'API token', 'secret' => true, 'help' => 'From the Delhivery client panel / developer portal.'],
                'client_name'          => ['label' => 'Client name', 'help' => 'Your registered client name at Delhivery.'],
                'pickup_location'      => ['label' => 'Pickup location name', 'help' => 'Exactly as registered at Delhivery. It is case-sensitive.'],
                'seller_name'          => ['label' => 'Seller name', 'default' => 'BabyZone'],
                'seller_address'       => ['label' => 'Seller address'],
                'return_name'          => ['label' => 'Return name', 'default' => 'BabyZone'],
                'return_address'       => ['label' => 'Return address'],
                'return_pin'           => ['label' => 'Return pincode'],
                'return_city'          => ['label' => 'Return city'],
                'return_state'         => ['label' => 'Return state'],
                'return_phone'         => ['label' => 'Return phone'],
                'default_weight_grams' => ['label' => 'Default parcel weight (grams)', 'default' => '500'],
                'shipping_mode'        => ['label' => 'Shipping mode', 'type' => 'select', 'options' => ['Surface' => 'Surface', 'Express' => 'Express'], 'default' => 'Surface'],
                'create_format'        => ['label' => 'Create-order format', 'type' => 'select', 'options' => ['form' => 'format=json&data=... (documented)', 'json' => 'Plain JSON body'], 'default' => 'form', 'help' => 'Leave as the first option unless Delhivery support tells you otherwise.'],
                'hsn_code'             => ['label' => 'Default HSN code', 'default' => '6111'],
                'tracking_url'         => ['label' => 'Tracking page link', 'default' => 'https://www.delhivery.com/track/package/{awb}', 'help' => '{awb} is replaced by the AWB number.'],
            ],
            'required' => ['api_token', 'pickup_location'],
        ],
        // The newer Delhivery One account API ("API & MCP Setup" in the Delhivery One panel). Separate from the API token above.
        'delhivery_one' => [
            'title'  => 'Delhivery One (account API)',
            'fields' => [
                'auth_url'      => ['label' => 'Auth URL', 'help' => 'D1_AUTH_URL from Delhivery One > Settings > API & MCP Setup.'],
                'realm'         => ['label' => 'Realm', 'help' => 'D1_REALM (leave empty if the Auth URL already ends in /token).'],
                'client_id'     => ['label' => 'Client ID', 'help' => 'D1_CLIENT_ID'],
                'client_secret' => ['label' => 'Client secret', 'secret' => true, 'help' => 'D1_CLIENT_SECRET'],
                'client_cms'    => ['label' => 'Client CMS', 'help' => 'D1_CLIENT_CMS (looks like cms::client::...). Needed to read shipments.'],
                'mcp_url'       => ['label' => 'MCP URL', 'help' => 'D1_MCP_URL'],
            ],
            'required' => ['auth_url', 'client_id', 'client_secret', 'mcp_url'],
        ],
        'shopify' => [
            'title'  => 'Shopify',
            'fields' => [
                'shop_domain'   => ['label' => 'Store domain', 'help' => 'Like yourstore.myshopify.com'],
                'client_id'     => ['label' => 'Client ID'],
                'client_secret' => ['label' => 'Client secret', 'secret' => true, 'help' => 'Also used to check webhook signatures.'],
                'api_version'   => ['label' => 'API version', 'default' => '2026-10'],
                'sync_days_back'=> ['label' => 'First sync: days back', 'default' => '30'],
                'cod_gateways'  => ['label' => 'COD payment names', 'default' => 'cash on delivery,cod', 'help' => 'Orders paid with these gateways are treated as COD. Comma separated.'],
                'push_stock'    => ['label' => 'Send stock changes to Shopify', 'type' => 'select', 'options' => ['on' => 'Yes: stock added or removed here also changes Shopify', 'off' => 'No: keep stock only in OrderPilot'], 'default' => 'on'],
                'push_products' => ['label' => 'Send product title, description and SEO to Shopify', 'type' => 'select', 'options' => ['on' => 'Yes: edits made in OrderPilot also change Shopify', 'off' => 'No: keep product text only in OrderPilot'], 'default' => 'on', 'help' => 'Needs the write_products permission on the Shopify app.'],
                'location_id'   => ['label' => 'Stock location ID (optional)', 'help' => 'Only needed if your store has more than one location. Shopify admin > Settings > Locations > open one > the number in the address bar.'],
            ],
            'required' => ['shop_domain', 'client_id', 'client_secret'],
        ],
        // Private file storage for product images (PIM). Create an R2 API token limited to this one bucket: Object Read & Write.
        'r2' => [
            'title'  => 'Cloudflare R2 (file storage)',
            'fields' => [
                'account_id'        => ['label' => 'Account ID', 'help' => 'Cloudflare dashboard > R2 > Overview: the 32-character Account ID.'],
                'access_key_id'     => ['label' => 'Access Key ID', 'help' => 'Shown once when you create the R2 API token.'],
                'secret_access_key' => ['label' => 'Secret Access Key', 'secret' => true, 'help' => 'Shown once with the key. Paste it here only, never in a chat.'],
                'bucket'            => ['label' => 'Bucket name', 'default' => 'orderpilot-pim-assets', 'help' => 'Keep the bucket private.'],
            ],
            'required' => ['account_id', 'access_key_id', 'secret_access_key', 'bucket'],
        ],
        // One connection per company: Aakirti, Aggarwal and Shiv Printing each have their own seller account.
        'flipkart' => [
            'title'  => 'Flipkart',
            'fields' => [
                'company'    => ['label' => 'Company', 'type' => 'select', 'options' => Marketplace::COMPANIES, 'default' => 'aakirti'],
                'app_id'     => ['label' => 'Application ID', 'help' => 'Flipkart Seller Dashboard > Manage Profile > Developer Access > Create New Access (self access).'],
                'app_secret' => ['label' => 'Application secret', 'secret' => true, 'help' => 'Paste it here only, never in a chat.'],
            ],
            'required' => ['company', 'app_id', 'app_secret'],
        ],
        'amazon' => [
            'title'  => 'Amazon',
            'fields' => [
                'company'       => ['label' => 'Company', 'type' => 'select', 'options' => Marketplace::COMPANIES, 'default' => 'aakirti'],
                'seller_id'     => ['label' => 'Seller ID (Merchant token)', 'help' => 'Seller Central > Settings > Account info > Merchant token.'],
                'client_id'     => ['label' => 'LWA client ID', 'help' => 'Seller Central > Apps and Services > Develop apps (your private app).'],
                'client_secret' => ['label' => 'LWA client secret', 'secret' => true],
                'refresh_token' => ['label' => 'Refresh token', 'secret' => true, 'help' => 'Shown when you authorise the app for your own seller account.'],
            ],
            'required' => ['company', 'seller_id', 'client_id', 'client_secret', 'refresh_token'],
        ],
        'woocommerce' => [
            'title'  => 'WooCommerce',
            'fields' => [
                'site_url'        => ['label' => 'Site URL', 'help' => 'Like https://shop.example.com (https is required)'],
                'consumer_key'    => ['label' => 'Consumer key'],
                'consumer_secret' => ['label' => 'Consumer secret', 'secret' => true],
                'webhook_secret'  => ['label' => 'Webhook secret', 'secret' => true, 'help' => 'Optional. The secret you set on the WooCommerce webhook.'],
                'sync_days_back'  => ['label' => 'First sync: days back', 'default' => '30'],
                'import_statuses' => ['label' => 'Import order statuses', 'default' => 'processing,on-hold', 'help' => 'Comma separated WooCommerce statuses to import.'],
            ],
            'required' => ['site_url', 'consumer_key', 'consumer_secret'],
        ],
    ];

    public static function all(): array
    {
        return getConnection()->query('SELECT id, provider, label, is_active, last_synced_at, last_status FROM integrations ORDER BY provider, id')->fetchAll();
    }

    public static function row(int $id): ?array
    {
        $statement = getConnection()->prepare('SELECT * FROM integrations WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch() ?: null;
    }

    /** Decrypted settings for one connection. */
    public static function config(int $id): array
    {
        $row = self::row($id);

        if (!$row) {
            return [];
        }

        return json_decode(Crypto::decrypt($row['config_encrypted']), true) ?: [];
    }

    /** First active connection of a provider, as [id, row, config], or null. */
    public static function active(string $provider): ?array
    {
        $statement = getConnection()->prepare('SELECT * FROM integrations WHERE provider = ? AND is_active = 1 ORDER BY id LIMIT 1');
        $statement->execute([$provider]);
        $row = $statement->fetch();

        if (!$row) {
            return null;
        }

        return ['id' => (int) $row['id'], 'row' => $row, 'config' => json_decode(Crypto::decrypt($row['config_encrypted']), true) ?: []];
    }

    public static function activeOfProvider(string $provider): array
    {
        $statement = getConnection()->prepare('SELECT id FROM integrations WHERE provider = ? AND is_active = 1 ORDER BY id');
        $statement->execute([$provider]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function saveConfig(int $id, array $config): void
    {
        getConnection()->prepare('UPDATE integrations SET config_encrypted = ? WHERE id = ?')
            ->execute([Crypto::encrypt(json_encode($config)), $id]);
    }

    /**
     * Creates or updates a connection from submitted form values.
     * A secret left blank keeps the saved one. Returns [id, error].
     */
    public static function save(?int $id, string $provider, string $label, array $input, bool $active): array
    {
        $definition = self::PROVIDERS[$provider] ?? null;

        if (!$definition) {
            return [0, 'Unknown provider.'];
        }

        $old    = $id ? self::config($id) : [];
        $config = $old; // keeps hidden values such as a cached Shopify token

        foreach ($definition['fields'] as $name => $field) {
            $value = trim((string) ($input[$name] ?? ''));

            if (!empty($field['secret']) && $value === '') {
                continue; // keep the saved secret
            }

            $config[$name] = $value !== '' ? $value : ($field['default'] ?? '');
        }

        foreach ($definition['required'] as $name) {
            if (($config[$name] ?? '') === '') {
                return [0, $definition['fields'][$name]['label'] . ' is required.'];
            }
        }

        if ($provider === 'shopify') {
            $domain = strtolower(preg_replace('#^https?://#', '', rtrim($config['shop_domain'], '/')));

            if (!preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $domain)) {
                return [0, 'Store domain must look like yourstore.myshopify.com'];
            }

            if ($domain !== ($old['shop_domain'] ?? null)) {
                unset($config['token'], $config['token_expires_at']);

                if ($id) {   // a different store: its orders must be read from the start, not from the old store's last sync
                    getConnection()->prepare('UPDATE integrations SET last_synced_at = NULL WHERE id = ?')->execute([$id]);
                }
            }

            $config['shop_domain'] = $domain;
        }

        if ($provider === 'woocommerce') {
            $config['site_url'] = rtrim($config['site_url'], '/');

            if (!preg_match('#^https://[^/\s]+#i', $config['site_url'])) {
                return [0, 'Site URL must start with https://'];
            }
        }

        if ($provider === 'r2') {
            $config['account_id'] = strtolower($config['account_id']);

            if (!preg_match('/^[a-f0-9]{32}$/', $config['account_id'])) {
                return [0, 'Account ID should be the 32-character ID from the R2 overview page.'];
            }

            if (!preg_match('/^[a-z0-9][a-z0-9.-]{2,62}$/', $config['bucket'])) {
                return [0, 'Bucket name can only use lowercase letters, digits, dots and dashes.'];
            }
        }

        if (isset(Marketplace::CHANNELS[$provider])) {
            if (!isset(Marketplace::COMPANIES[$config['company']])) {
                return [0, 'Choose the company.'];
            }

            Marketplace::ensureSchema(getConnection());

            foreach (self::activeOfProvider($provider) as $other) {
                if ($active && (int) $other !== (int) $id && (self::config((int) $other)['company'] ?? '') === $config['company']) {
                    return [0, $definition['title'] . ' is already connected for ' . Marketplace::COMPANIES[$config['company']] . '. Edit that connection instead.'];
                }
            }

            if ($label === '' || $label === $definition['title']) {
                $label = $definition['title'] . ' - ' . Marketplace::COMPANIES[$config['company']];
            }
        }

        $label = $label !== '' ? mb_substr($label, 0, 100) : $definition['title'];
        $db    = getConnection();

        // Older databases only know the first four providers: widen the list the first time R2 is saved
        if ($provider === 'r2') {
            try {
                $db->exec("ALTER TABLE integrations MODIFY provider ENUM('delhivery','shopify','woocommerce','delhivery_one','r2') NOT NULL");
            } catch (Throwable $exception) {
                // already done, or no permission: the insert below says which
            }
        }

        if ($id) {
            $db->prepare('UPDATE integrations SET label = ?, config_encrypted = ?, is_active = ? WHERE id = ? AND provider = ?')
               ->execute([$label, Crypto::encrypt(json_encode($config)), $active ? 1 : 0, $id, $provider]);
        } else {
            $db->prepare('INSERT INTO integrations (provider, label, config_encrypted, is_active) VALUES (?, ?, ?, ?)')
               ->execute([$provider, $label, Crypto::encrypt(json_encode($config)), $active ? 1 : 0]);
            $id = (int) $db->lastInsertId();
        }

        return [$id, ''];
    }

    public static function setStatus(int $id, string $message): void
    {
        getConnection()->prepare('UPDATE integrations SET last_status = ? WHERE id = ?')->execute([mb_substr($message, 0, 255), $id]);
    }

    public static function delete(int $id): void
    {
        getConnection()->prepare('DELETE FROM integrations WHERE id = ?')->execute([$id]);
    }
}
