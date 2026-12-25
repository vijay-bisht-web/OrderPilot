<?php

/**
 * Shopify Admin GraphQL API for a store connected through a Dev Dashboard app
 * (client credentials: client ID + secret give a token that lasts 24 hours; we fetch a new one when needed).
 *
 * Order fields used here were checked against Shopify's Admin GraphQL schema.
 * Needed app scopes: read_orders (and read_all_orders for orders older than 60 days),
 * read_products, read_inventory (to copy stock), read_merchant_managed_fulfillment_orders, write_merchant_managed_fulfillment_orders.
 * Customer name, phone and address also need "Protected customer data" access approved in the Dev Dashboard.
 */
class ShopifyClient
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

    private function shop(): string
    {
        return $this->config('shop_domain');
    }

    private function token(bool $forceNew = false): string
    {
        $token = $this->config('token');

        if (!$forceNew && $token !== '' && (int) ($this->config['token_expires_at'] ?? 0) > time() + 300) {
            return $token;
        }

        $secret   = $this->config('client_secret');
        $response = HttpClient::request('POST', 'https://' . $this->shop() . '/admin/oauth/access_token', [
            'form'           => ['grant_type' => 'client_credentials', 'client_id' => $this->config('client_id'), 'client_secret' => $secret],
            'provider'       => 'shopify',
            'integration_id' => $this->integrationId,
            'redact'         => [$secret],
        ]);

        $json = $response['json'] ?? [];

        if ($response['status'] !== 200 || empty($json['access_token'])) {
            $reason = $json['error_description'] ?? $json['error'] ?? ($response['error'] ?? 'HTTP ' . $response['status']);
            $hint   = str_contains((string) $reason, 'shop_not_permitted') ? ' (The app and the store must belong to the same Dev Dashboard organisation.)' : '';

            throw new RuntimeException('Shopify did not give a token: ' . $reason . $hint);
        }

        $this->config['token']            = $json['access_token'];
        $this->config['token_expires_at'] = time() + (int) ($json['expires_in'] ?? 86399);
        Integrations::saveConfig($this->integrationId, $this->config);

        return $this->config['token'];
    }

    /** Runs a GraphQL query or mutation and returns its "data". Retries when Shopify says THROTTLED. */
    public function graphql(string $query, array $variables = []): array
    {
        $refreshed = false;

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $token    = $this->token();
            $response = HttpClient::request(
                'POST',
                'https://' . $this->shop() . '/admin/api/' . $this->config('api_version', '2026-10') . '/graphql.json',
                [
                    'headers'        => ['X-Shopify-Access-Token: ' . $token],
                    'json'           => ['query' => $query, 'variables' => (object) $variables],
                    'provider'       => 'shopify',
                    'integration_id' => $this->integrationId,
                    'redact'         => [$token],
                ]
            );

            if ($response['status'] === 401 && !$refreshed) {
                $refreshed = true;
                $this->token(true);
                continue;
            }

            $json = $response['json'] ?? null;

            if ($json === null) {
                throw new RuntimeException('Shopify answered HTTP ' . $response['status'] . ($response['error'] ? ': ' . $response['error'] : '.'));
            }

            $errors = $json['errors'] ?? [];

            if ($errors) {
                $throttled = false;
                $denied    = false;
                foreach ((array) $errors as $error) {
                    if (($error['extensions']['code'] ?? '') === 'THROTTLED') {
                        $throttled = true;
                    }
                    if (($error['extensions']['code'] ?? '') === 'ACCESS_DENIED' || stripos((string) ($error['message'] ?? ''), 'access denied') !== false) {
                        $denied = true;
                    }
                }

                // A token only carries the permissions the app had when the token was made. After scopes were added
                // and the app updated, the saved token (valid for 24 h) is stale: get a new one and try once more.
                if ($denied && !$refreshed) {
                    $refreshed = true;
                    $this->token(true);
                    continue;
                }

                if ($throttled && $attempt < 3) {
                    if (HttpClient::$sleep) {
                        sleep(2);
                    }
                    continue;
                }

                $first = is_array($errors) ? ($errors[0]['message'] ?? json_encode($errors)) : (string) $errors;
                throw new RuntimeException('Shopify: ' . $first);
            }

            return $json['data'] ?? [];
        }

        throw new RuntimeException('Shopify is busy (throttled). Try again in a minute.');
    }

    /** @return array{0: bool, 1: string} */
    /** Permissions OrderPilot uses: orders, products (read and write), stock (read and write) and the stock location. */
    public const NEEDED_SCOPES = ['read_orders', 'read_products', 'write_products', 'read_inventory', 'write_inventory', 'read_locations'];

    public function testConnection(): array
    {
        $this->token(true);   // a fresh token, so what is checked below is what the app has NOW (not what it had 24 h ago)
        $data = $this->graphql('{ shop { name myshopifyDomain } }');
        $name = $data['shop']['name'] ?? '';

        if ($name === '') {
            return [false, 'Connected, but the shop name could not be read.'];
        }

        // Also try reading one order so a missing scope or missing customer-data approval shows up now
        try {
            $this->graphql('{ orders(first: 1) { edges { node { id name shippingAddress { name phone } } } } }');
        } catch (RuntimeException $exception) {
            return [false, 'Connected to ' . $name . ', but orders could not be read: ' . $exception->getMessage()];
        }

        try {
            $scopes = $this->graphql('{ currentAppInstallation { accessScopes { handle } } }');
            $have   = array_column($scopes['currentAppInstallation']['accessScopes'] ?? [], 'handle');
        } catch (RuntimeException $exception) {
            $have = null;
        }

        if ($have !== null) {
            $missing = array_values(array_diff(self::NEEDED_SCOPES, $have));

            if ($missing) {
                return [false, 'Connected to ' . $name . ' and orders can be read, but the app installed on the store is missing: ' . implode(', ', $missing)
                    . '. Release a new app version with them, then update the app on the store (Shopify admin > Settings > Apps > your app).'];
            }
        }

        return [true, 'Connected to ' . $name . '; orders, products, stock and locations are all permitted.'];
    }

    private const ORDER_QUERY = <<<'GQL'
query ($after: String, $search: String) {
  orders(first: {PAGE}, after: $after, query: $search, sortKey: UPDATED_AT) {
    pageInfo { hasNextPage endCursor }
    edges { node {
      id legacyResourceId name createdAt updatedAt cancelledAt test
      displayFinancialStatus displayFulfillmentStatus
      email phone note taxesIncluded paymentGatewayNames tags
      totalReceivedSet { shopMoney { amount } }
      subtotalPriceSet { shopMoney { amount } }
      totalDiscountsSet { shopMoney { amount } }
      totalShippingPriceSet { shopMoney { amount } }
      totalTaxSet { shopMoney { amount } }
      totalPriceSet { shopMoney { amount } }
      shippingAddress { name phone address1 address2 city province provinceCode zip }
      billingAddress { name phone address1 address2 city province provinceCode zip }
      customer { firstName lastName email phone }
      fulfillments(first: 10) { trackingInfo(first: 5) { company number url } }
      lineItems(first: {LINES}) { edges { node {
        title variantTitle sku quantity variant { legacyResourceId }
        originalUnitPriceSet { shopMoney { amount } }
      } } }
    } }
  }
}
GQL;

    /**
     * Orders changed since a time, oldest change first, already converted to OrderPilot's shape.
     *
     * @return Generator<array>
     */
    public function fetchOrders(string $sinceIso): Generator
    {
        $after = null;
        // Bigger pages mean fewer round trips (the slow part). If Shopify says the question costs too much, fall back to the old safe size.
        $sizes = [[15, 20], [10, 50]];
        $try   = 0;

        while (true) {
            try {
                $query = str_replace(['{PAGE}', '{LINES}'], $sizes[$try], self::ORDER_QUERY);
                $data  = $this->graphql($query, ['after' => $after, 'search' => "updated_at:>='" . $sinceIso . "'"]);
            } catch (RuntimeException $exception) {
                if ($try < count($sizes) - 1 && preg_match('/cost|too (many|large)|limit/i', $exception->getMessage())) {
                    $try++;
                    continue;
                }

                throw $exception;
            }

            $block = $data['orders'] ?? ['edges' => [], 'pageInfo' => ['hasNextPage' => false]];

            foreach ($block['edges'] as $edge) {
                if (empty($edge['node']['test'])) {
                    yield self::normalise($edge['node'], $this->config('cod_gateways', 'cash on delivery,cod'));
                }
            }

            $after = $block['pageInfo']['endCursor'] ?? null;

            if (empty($block['pageInfo']['hasNextPage']) || !$after) {
                return;
            }
        }
    }

    private const PRODUCT_QUERY = <<<'GQL'
query ($after: String) {
  products(first: 10, after: $after, sortKey: TITLE) {
    pageInfo { hasNextPage endCursor }
    edges { node {
      id legacyResourceId title handle description status
      seo { title description }
      featuredImage { url(transform: {maxWidth: 240}) }
      variants(first: 50) {
        pageInfo { hasNextPage endCursor }
        edges { node { legacyResourceId sku title price inventoryQuantity inventoryItem { legacyResourceId } selectedOptions { name value } } }
      }
    } }
  }
}
GQL;

    /**
     * Every product in the store with its variants, already converted to OrderPilot's shape. Read only.
     * Needs the read_products and read_inventory scopes.
     *
     * @return Generator<array>
     */
    public function fetchProducts(): Generator
    {
        $after = null;

        do {
            $data  = $this->graphql(self::PRODUCT_QUERY, ['after' => $after]);
            $block = $data['products'] ?? ['edges' => [], 'pageInfo' => ['hasNextPage' => false]];

            foreach ($block['edges'] as $edge) {
                $node = $edge['node'];

                // a product with more than 50 variants: read the rest 100 at a time
                $more = $node['variants']['pageInfo'] ?? [];
                while (!empty($more['hasNextPage']) && !empty($more['endCursor']) && !empty($node['id'])) {
                    $page = $this->graphql(
                        'query ($id: ID!, $after: String) { product(id: $id) { variants(first: 100, after: $after) {
                           pageInfo { hasNextPage endCursor }
                           edges { node { legacyResourceId sku title price inventoryQuantity inventoryItem { legacyResourceId } selectedOptions { name value } } }
                         } } }',
                        ['id' => $node['id'], 'after' => $more['endCursor']]
                    )['product']['variants'] ?? null;

                    if (!$page) {
                        break;
                    }

                    $node['variants']['edges'] = array_merge($node['variants']['edges'], $page['edges']);
                    $more = $page['pageInfo'];
                }

                $node['variants']['pageInfo'] = ['hasNextPage' => false];
                yield self::normaliseProduct($node);
            }

            $after = $block['pageInfo']['endCursor'] ?? null;
        } while (!empty($block['pageInfo']['hasNextPage']) && $after);
    }

    public static function normaliseProduct(array $node): array
    {
        $variants = [];

        foreach ($node['variants']['edges'] ?? [] as $edge) {
            $v      = $edge['node'];
            $size   = [];
            $colour = '';

            foreach ($v['selectedOptions'] ?? [] as $option) {
                $value = trim((string) ($option['value'] ?? ''));

                if ($value === '' || $value === 'Default Title') {
                    continue;
                }

                if (preg_match('/colou?r/i', (string) $option['name'])) {
                    $colour = $value;
                } else {
                    $size[] = $value;
                }
            }

            $variants[] = [
                'sku'    => trim((string) ($v['sku'] ?? '')),
                'size'   => mb_substr(implode(' / ', $size), 0, 50),
                'colour' => mb_substr($colour, 0, 50),
                'price'  => round((float) ($v['price'] ?? 0), 2),
                'stock'  => max(0, (int) ($v['inventoryQuantity'] ?? 0)),
                'shopify_variant_id' => (int) ($v['legacyResourceId'] ?? 0),
                'shopify_item_id'    => (int) ($v['inventoryItem']['legacyResourceId'] ?? 0),
            ];
        }

        return [
            'shopify_product_id' => (int) ($node['legacyResourceId'] ?? 0),
            'name'             => mb_substr(trim((string) $node['title']), 0, 200),
            'handle'           => mb_substr((string) ($node['handle'] ?? ''), 0, 200),
            'description'      => (string) ($node['description'] ?? ''),
            'meta_title'       => mb_substr(trim((string) ($node['seo']['title'] ?? '')), 0, 255),
            'meta_description' => mb_substr(trim((string) ($node['seo']['description'] ?? '')), 0, 500),
            'image_url'        => self::imageUrl((string) ($node['featuredImage']['url'] ?? '')),
            'active'           => ($node['status'] ?? 'ACTIVE') === 'ACTIVE',
            'archived'         => ($node['status'] ?? '') === 'ARCHIVED',
            'truncated'        => !empty($node['variants']['pageInfo']['hasNextPage']),
            'variants'         => $variants,
        ];
    }

    /** Only pictures on Shopify's own file server are kept (the page's security rules allow no other). */
    private static function imageUrl(string $url): string
    {
        return str_starts_with($url, 'https://cdn.shopify.com/') && strlen($url) <= 600 ? $url : '';
    }

    public static function normalise(array $node, string $codGateways): array
    {
        $amount = fn (?array $bag): float => (float) ($bag['shopMoney']['amount'] ?? 0);

        $shipping = $node['shippingAddress'] ?? $node['billingAddress'] ?? [];
        $customer = $node['customer'] ?? [];
        $person   = trim(($customer['firstName'] ?? '') . ' ' . ($customer['lastName'] ?? ''));
        $phone    = $shipping['phone'] ?? $node['phone'] ?? $customer['phone'] ?? '';

        $items = [];
        $gross = 0.0;
        foreach ($node['lineItems']['edges'] ?? [] as $edge) {
            $line  = $edge['node'];
            $price = $amount($line['originalUnitPriceSet'] ?? null);
            $gross += $price * (int) $line['quantity'];
            $items[] = [
                'title'      => trim($line['title'] . (!empty($line['variantTitle']) && $line['variantTitle'] !== 'Default Title' ? ' - ' . $line['variantTitle'] : '')),
                'sku'        => trim((string) ($line['sku'] ?? '')),
                'variant_id' => (int) ($line['variant']['legacyResourceId'] ?? 0),
                'quantity'   => (int) $line['quantity'],
                'unit_price' => $price,
            ];
        }

        $subtotalAfterDiscount = isset($node['subtotalPriceSet']) ? $amount($node['subtotalPriceSet']) : $gross - $amount($node['totalDiscountsSet'] ?? null);

        $gateways = strtolower(implode(' ', $node['paymentGatewayNames'] ?? []));
        $isCod    = false;
        $tags     = array_map(fn ($tag) => strtolower(trim((string) $tag)), (array) ($node['tags'] ?? []));
        foreach (array_filter(array_map('trim', explode(',', strtolower($codGateways)))) as $needle) {
            // Checkout apps such as GoKwik leave the gateway empty and tag the order "COD" instead
            if ($needle !== '' && (str_contains($gateways, $needle) || in_array($needle, $tags, true))) {
                $isCod = true;
            }
        }

        // Nothing paid and no payment method at all can only be cash on delivery
        $received = (float) ($node['totalReceivedSet']['shopMoney']['amount'] ?? 0);
        if (!$isCod && $gateways === '' && ($node['displayFinancialStatus'] ?? '') === 'PENDING' && $received <= 0 && isset($node['totalReceivedSet'])) {
            $isCod = true;
        }

        // Tracking numbers the store already holds, for example the AWB that Delhivery's own Shopify app writes when it ships an order
        $tracking = [];
        foreach ($node['fulfillments'] ?? [] as $fulfilment) {
            foreach ($fulfilment['trackingInfo'] ?? [] as $info) {
                $number = trim((string) ($info['number'] ?? ''));

                if ($number !== '') {
                    $tracking[] = ['company' => (string) ($info['company'] ?? ''), 'number' => $number, 'url' => (string) ($info['url'] ?? '')];
                }
            }
        }

        $state = trim((string) ($shipping['province'] ?? '')) ?: IndiaStates::name($shipping['provinceCode'] ?? '');

        return [
            'external_id'    => (string) $node['legacyResourceId'],
            'reference'      => (string) $node['name'],
            'created_at'     => date('Y-m-d H:i:s', strtotime($node['createdAt'])),
            'cancelled'      => !empty($node['cancelledAt']),
            'fulfilled'      => ($node['displayFulfillmentStatus'] ?? '') === 'FULFILLED',
            'payment_method' => $isCod ? 'cod' : 'prepaid',
            'paid'           => in_array($node['displayFinancialStatus'] ?? '', ['PAID', 'PARTIALLY_REFUNDED', 'REFUNDED'], true),
            'customer'       => ['name' => $shipping['name'] ?? $person, 'phone' => $phone, 'email' => $node['email'] ?? $customer['email'] ?? ''],
            'shipping'       => [
                'name'    => ($shipping['name'] ?? '') ?: $person,
                'phone'   => $phone,
                'address' => trim(($shipping['address1'] ?? '') . (!empty($shipping['address2']) ? ', ' . $shipping['address2'] : '')),
                'city'    => $shipping['city'] ?? '',
                'state'   => $state,
                'pincode' => preg_replace('/\s+/', '', (string) ($shipping['zip'] ?? '')),
            ],
            'items'          => $items,
            'tracking'       => $tracking,
            'discount'       => max(0.0, round($gross - $subtotalAfterDiscount, 2)),
            'shipping_charge'=> $amount($node['totalShippingPriceSet'] ?? null),
            'tax'            => $amount($node['totalTaxSet'] ?? null),
            'taxes_included' => !empty($node['taxesIncluded']),
            'total'          => $amount($node['totalPriceSet'] ?? null),
            'note'           => (string) ($node['note'] ?? ''),
        ];
    }

    /**
     * Marks the store order fulfilled with tracking.
     *
     * @return array{0: bool, 1: string}
     */
    public function fulfil(string $externalOrderId, string $awb, string $company, string $trackingUrl): array
    {
        $data = $this->graphql(
            'query ($id: ID!) { order(id: $id) { fulfillmentOrders(first: 20) { edges { node { id status } } } } }',
            ['id' => 'gid://shopify/Order/' . $externalOrderId]
        );

        $open = [];
        foreach ($data['order']['fulfillmentOrders']['edges'] ?? [] as $edge) {
            if (in_array($edge['node']['status'], ['OPEN', 'IN_PROGRESS'], true)) {
                $open[] = ['fulfillmentOrderId' => $edge['node']['id']];
            }
        }

        if (!$open) {
            return [true, 'Nothing left to fulfil in Shopify.'];
        }

        $result = $this->graphql(
            'mutation ($fulfillment: FulfillmentInput!) {
               fulfillmentCreate(fulfillment: $fulfillment) { fulfillment { id } userErrors { field message } }
             }',
            ['fulfillment' => [
                'notifyCustomer'              => true,
                'trackingInfo'                => ['company' => $company, 'number' => $awb, 'url' => $trackingUrl],
                'lineItemsByFulfillmentOrder' => $open,
            ]]
        );

        $errors = $result['fulfillmentCreate']['userErrors'] ?? [];

        if ($errors) {
            return [false, 'Shopify: ' . implode('; ', array_column($errors, 'message'))];
        }

        return [true, 'Fulfilled in Shopify.'];
    }

    // ---- Stock push (OrderPilot -> Shopify) -----------------------------------------------------------

    /** The Shopify location that holds the stock: the one saved in Settings, or the shop's only active location. */
    public function locationId(): string
    {
        $saved = trim($this->config('location_id'));

        if ($saved !== '') {
            return str_starts_with($saved, 'gid://') ? $saved : 'gid://shopify/Location/' . preg_replace('/\D/', '', $saved);
        }

        try {
            $data = $this->graphql('query { locations(first: 10) { edges { node { id name isActive } } } }');
        } catch (RuntimeException $exception) {
            if (stripos($exception->getMessage(), 'access denied') !== false) {
                throw new RuntimeException('Shopify blocks reading locations (read_locations). Fix: type the Stock location ID in Settings > Shopify, or release the app with that scope and update it on the store.');
            }

            throw $exception;
        }
        $active = [];

        foreach ($data['locations']['edges'] ?? [] as $edge) {
            if (!empty($edge['node']['isActive'])) {
                $active[] = $edge['node'];
            }
        }

        if (count($active) === 1) {
            return $active[0]['id'];
        }

        if (!$active) {
            throw new RuntimeException('Shopify returned no stock location. Add the read_locations scope, or enter the location ID in Settings.');
        }

        throw new RuntimeException('Your store has several locations (' . implode(', ', array_column($active, 'name')) . '). Enter the one to update in Settings > Shopify > Stock location ID.');
    }

    /**
     * Looks up Shopify's inventory item for each SKU.
     * @param string[] $skus
     * @return array<string, string|false> lower-case SKU => inventory item id, or false when the SKU exists more than once
     */
    public function inventoryItemIdsBySku(array $skus): array
    {
        $found = [];
        $skus  = array_values(array_unique(array_map('strval', $skus)));

        foreach (array_chunk($skus, 40) as $chunk) {
            $terms = array_map(static fn ($sku) => "sku:'" . str_replace(["'", '\\'], '', $sku) . "'", $chunk);
            $wanted = array_map('strtolower', $chunk);
            $data  = $this->graphql(
                'query ($q: String!) { productVariants(first: 100, query: $q) { edges { node { sku inventoryItem { id } } } } }',
                ['q' => implode(' OR ', $terms)]
            );

            foreach ($data['productVariants']['edges'] ?? [] as $edge) {
                $key = strtolower((string) ($edge['node']['sku'] ?? ''));
                $id  = $edge['node']['inventoryItem']['id'] ?? null;

                if ($id === null || !in_array($key, $wanted, true)) {
                    continue;
                }

                $found[$key] = array_key_exists($key, $found) ? false : $id;
            }
        }

        return $found;
    }

    /**
     * Today's "available" quantity of each stock item at a location (null when the item is not stocked there).
     * @param string[] $itemIds
     * @return array<string, int|null>
     */
    public function availableQuantities(array $itemIds, string $locationId): array
    {
        $out = [];

        foreach (array_chunk(array_values(array_unique($itemIds)), 100) as $chunk) {
            $data = $this->graphql(
                'query ($ids: [ID!]!, $loc: ID!) { nodes(ids: $ids) { ... on InventoryItem { id inventoryLevel(locationId: $loc) { quantities(names: ["available"]) { name quantity } } } } }',
                ['ids' => $chunk, 'loc' => $locationId]
            );

            foreach ($data['nodes'] ?? [] as $node) {
                if (!is_array($node) || empty($node['id'])) {
                    continue;
                }

                $out[$node['id']] = null;
                foreach ($node['inventoryLevel']['quantities'] ?? [] as $q) {
                    if (($q['name'] ?? '') === 'available') {
                        $out[$node['id']] = (int) $q['quantity'];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Adds (or removes, when negative) stock. Sent as a change, not a total, so sales made in Shopify meanwhile stay counted.
     * Shopify requires the quantity we last saw (changeFromQuantity): if it changed in between, nothing is written and
     * we read again and retry (up to 3 times). The idempotency key makes a repeated request count only once.
     * @param array<int, array{inventoryItemId: string, locationId: string, delta: int}> $changes
     */
    public function adjustInventory(array $changes, string $idempotencyKey): void
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $current = $this->availableQuantities(array_column($changes, 'inventoryItemId'), $changes[0]['locationId']);

            foreach ($changes as &$change) {
                $seen = $current[$change['inventoryItemId']] ?? null;

                if ($seen === null) {
                    throw new RuntimeException('This item is not stocked at the chosen Shopify location (or inventory tracking is off for it).');
                }

                $change['changeFromQuantity'] = $seen;
            }
            unset($change);

            $key  = md5($idempotencyKey . '|' . json_encode($changes));
            $data = $this->graphql(
                'mutation ($input: InventoryAdjustQuantitiesInput!) {
                   inventoryAdjustQuantities(input: $input) @idempotent(key: "' . $key . '") {
                     inventoryAdjustmentGroup { id }
                     userErrors { field message code }
                   }
                 }',
                ['input' => ['name' => 'available', 'reason' => 'correction', 'changes' => $changes]]
            );

            $errors = $data['inventoryAdjustQuantities']['userErrors'] ?? [];

            if (!$errors) {
                return;
            }

            $stale = array_filter($errors, fn ($e) => ($e['code'] ?? '') === 'CHANGE_FROM_QUANTITY_STALE');

            if (!$stale || $attempt === 3) {
                throw new RuntimeException('Shopify: ' . implode('; ', array_column($errors, 'message')));
            }
        }
    }

    // ---- Product text push (OrderPilot -> Shopify) ----------------------------------------------------

    /** Shopify product id (gid) that a variant belongs to, or null. */
    public function productIdOfVariant(int $variantId): ?string
    {
        $data = $this->graphql('query ($id: ID!) { productVariant(id: $id) { product { id } } }', ['id' => 'gid://shopify/ProductVariant/' . $variantId]);

        return $data['productVariant']['product']['id'] ?? null;
    }

    /** @param array $product id plus any of title, descriptionHtml, seo {title, description} */
    public function updateProduct(array $product): void
    {
        $data = $this->graphql(
            'mutation ($product: ProductUpdateInput!) { productUpdate(product: $product) { product { id } userErrors { field message } } }',
            ['product' => $product]
        );

        $errors = $data['productUpdate']['userErrors'] ?? [];

        if ($errors) {
            throw new RuntimeException('Shopify: ' . implode('; ', array_column($errors, 'message')));
        }
    }
}
