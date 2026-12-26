<?php

/**
 * Automated checks for the parts that handle money, stock and outside services.
 * Uses fake answers instead of the real Delhivery/Shopify/WooCommerce, and a separate TEST database.
 *
 * One-time:  create an empty database named orderpilot_test in phpMyAdmin.
 * Run:       set DB_NAME=orderpilot_test   then   C:\xampp\php\php.exe tests\run.php
 *            (PowerShell:  $env:DB_NAME="orderpilot_test"; C:\xampp\php\php.exe tests\run.php)
 *
 * It refuses to run on any database whose name does not end in _test, because it empties the tables.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this from the terminal only.');
}

require __DIR__ . '/../app/bootstrap.php';

if (!str_ends_with((string) env('DB_NAME'), '_test')) {
    exit("Refusing to run: DB_NAME must end with _test (it is '" . env('DB_NAME') . "'). The tests empty all tables.\n");
}

putenv('APP_KEY=base64:' . base64_encode(random_bytes(32)));
putenv('DELHIVERY_BASE_URL=http://fake.test');   // proves the testing override works; real addresses are checked below
HttpClient::$sleep = false;

$db = getConnection();
$db->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $db->exec("DROP TABLE `$table`");
}
$db->exec('SET FOREIGN_KEY_CHECKS = 1');
$db->exec(file_get_contents(__DIR__ . '/../database/schema.sql'));
$db->exec("INSERT INTO admins (name, email, password_hash) VALUES ('T', 't@t.com', 'x')");

$passed = $failed = 0;

function check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        return;
    }

    $failed++;
    echo "FAIL: $name $detail\n";
}

function throws(callable $fn, string $contains): bool
{
    try {
        $fn();
    } catch (Throwable $exception) {
        return str_contains($exception->getMessage(), $contains);
    }

    return false;
}

function scalar(string $sql, array $params = []): mixed
{
    $statement = getConnection()->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

function addProduct(string $sku, float $price, int $stock, float $gst = 0): int
{
    $db = getConnection();
    $db->prepare('INSERT INTO products (name) VALUES (?)')->execute(['Item ' . $sku]);
    $db->prepare('INSERT INTO product_variants (product_id, sku, price, gst_percent, stock) VALUES (?, ?, ?, ?, ?)')
       ->execute([$db->lastInsertId(), $sku, $price, $gst, $stock]);

    return (int) $db->lastInsertId();
}

function addCustomer(string $phone = '9000000001'): array
{
    $db = getConnection();
    $db->prepare("INSERT INTO customers (name, phone, address, city, state, pincode) VALUES ('Test', ?, 'Street 1', 'Ludhiana', 'Punjab', '141007')")->execute([$phone]);

    return $db->query('SELECT * FROM customers WHERE id = ' . (int) $db->lastInsertId())->fetch();
}

function stockOf(int $variantId): int
{
    return (int) scalar('SELECT stock FROM product_variants WHERE id = ?', [$variantId]);
}

// ---------------------------------------------------------------- Crypto

$secret = Crypto::encrypt('token-123');
check('crypto round trip', Crypto::decrypt($secret) === 'token-123');
check('crypto output hides text', !str_contains($secret, 'token-123'));
check('crypto detects tampering', throws(fn () => Crypto::decrypt(substr($secret, 0, -4) . 'AAAA'), 'decrypt'));
putenv('APP_KEY=base64:' . base64_encode(random_bytes(32)));
check('crypto fails with another key', throws(fn () => Crypto::decrypt($secret), 'decrypt'));

// ---------------------------------------------------------------- HttpClient logging

check('redact hides token in query', !str_contains(HttpClient::redact('https://x/?token=abc123&a=1'), 'abc123'));
check('redact hides json secret', !str_contains(HttpClient::redact('{"client_secret":"zzz999"}'), 'zzz999'));
check('redact hides listed secrets', !str_contains(HttpClient::redact('hello s3cr3tvalue', ['s3cr3tvalue']), 's3cr3tvalue'));

// ---------------------------------------------------------------- OrderService: stock, GST, status

$v1 = addProduct('A-1', 1000, 10, 5);
$v2 = addProduct('B-1', 500, 10, 0);
$customer = addCustomer();

$db->beginTransaction();
$orderId = OrderService::create($db, $customer, [['variant_id' => $v1, 'quantity' => 2], ['variant_id' => $v2, 'quantity' => 1]], 'cod', 70, 250);
$db->commit();
$order = $db->query("SELECT * FROM orders WHERE id = $orderId")->fetch();
// subtotal 2500, discount 250, shipping 70 => 2320. GST inside prices: 2000*5/105 = 95.238 scaled by 2250/2500 = 85.71
check('order total', (float) $order['total'] === 2320.0, $order['total']);
check('order GST scaled by discount', (float) $order['gst_amount'] === 85.71, $order['gst_amount']);
check('stock taken', stockOf($v1) === 8 && stockOf($v2) === 9);

$db->beginTransaction();
check('not enough stock refused', throws(fn () => OrderService::create($db, $customer, [['variant_id' => $v2, 'quantity' => 50]], 'cod', 0, 0), 'Not enough stock'));
$db->rollBack();

$db->beginTransaction();
OrderService::changeStatus($db, $orderId, 'cancelled');
$db->commit();
check('cancel restocks', stockOf($v1) === 10 && stockOf($v2) === 10);
check('cancelled order is locked', throws(function () use ($db, $orderId) { $db->beginTransaction(); OrderService::changeStatus($db, $orderId, 'pending'); }, 'cannot be changed'));
$db->rollBack();

// returned without a shipment restocks at once; delivered -> returned restocks too
foreach (['pending', 'delivered'] as $from) {
    $db->beginTransaction();
    $id = OrderService::create($db, $customer, [['variant_id' => $v2, 'quantity' => 2]], 'prepaid', 0, 0);
    if ($from === 'delivered') {
        OrderService::changeStatus($db, $id, 'delivered');
    }
    $before = stockOf($v2);
    OrderService::changeStatus($db, $id, 'returned');
    $db->commit();
    check("return from $from restocks", stockOf($v2) === $before + 2);
}

// shipment present: cancel guard and RTO flow
$db->beginTransaction();
$id = OrderService::create($db, $customer, [['variant_id' => $v2, 'quantity' => 3]], 'cod', 0, 0);
$db->prepare("INSERT INTO shipments (order_id, awb_number) VALUES (?, 'AWB-T1')")->execute([$id]);
$shipmentId = (int) $db->lastInsertId();
$db->commit();
$before = stockOf($v2);

check('cancel blocked by active shipment', throws(function () use ($db, $id) { $db->beginTransaction(); OrderService::changeStatus($db, $id, 'cancelled'); }, 'Cancel the shipment first'));
$db->rollBack();

$db->beginTransaction();
OrderService::changeStatus($db, $id, 'returned');
$db->commit();
check('RTO flow: no restock until received', stockOf($v2) === $before && scalar('SELECT rto_status FROM shipments WHERE id = ?', [$shipmentId]) === 'initiated');
$db->beginTransaction();
check('markRtoReceived restocks', OrderService::markRtoReceived($db, $shipmentId) === true && stockOf($v2) === $before + 3);
check('markRtoReceived only once', OrderService::markRtoReceived($db, $shipmentId) === false && stockOf($v2) === $before + 3);
$db->commit();

// ---------------------------------------------------------------- Delhivery tracking normaliser

$track = DelhiveryClient::normaliseTracking([
    'AWB' => '123', 'Status' => ['Status' => 'In Transit', 'StatusType' => 'UD', 'StatusCode' => 'X-1', 'StatusLocation' => 'Delhi', 'StatusDateTime' => '2026-12-01T10:00:00', 'Instructions' => 'ok'],
    'Scans' => [
        ['ScanDetail' => ['ScanDateTime' => '2026-12-02T10:00:00', 'Scan' => 'Later', 'ScanType' => 'UD', 'ScannedLocation' => 'B']],
        ['ScanDetail' => ['ScanDateTime' => '2026-12-01T09:00:00', 'Scan' => 'First', 'ScanType' => 'UD', 'ScannedLocation' => 'A']],
    ],
]);
check('tracking fields', $track['status'] === 'In Transit' && $track['type'] === 'UD' && $track['at'] === '2026-12-01 10:00:00');
check('scans sorted oldest first', $track['scans'][0]['status'] === 'First');

// Delhivery client with fake transport
$requests = [];
HttpClient::$fake = function (array $request) use (&$requests) {
    $requests[] = $request;

    if (str_contains($request['url'], '/api/cmu/create.json')) {
        return ['status' => 200, 'body' => json_encode(['success' => true, 'packages' => [['status' => 'Success', 'waybill' => 'AWB-FAKE', 'remarks' => ['']]]])];
    }

    return ['status' => 401, 'body' => '{}'];
};
$delhivery = new DelhiveryClient(0, ['api_token' => 'tok-secret', 'pickup_location' => 'Main', 'environment' => 'production']);
$result    = $delhivery->createShipment(
    ['shipping_name' => 'A', 'shipping_address' => 'B', 'shipping_pincode' => '141007', 'shipping_city' => 'L', 'shipping_state' => 'P', 'shipping_phone' => '+91 98765-43210', 'total' => 899, 'created_at' => '2026-12-01 10:00:00'],
    ['reference' => 'OP-1', 'description' => 'x', 'quantity' => 1, 'weight_grams' => 400],
    'cod'
);
check('delhivery create ok', $result['ok'] && $result['awb'] === 'AWB-FAKE');
check('delhivery sends token header to the configured address', str_starts_with($requests[0]['url'], 'http://fake.test/') && in_array('Authorization: Token tok-secret', $requests[0]['headers'], true));
check('delhivery real addresses', DelhiveryClient::BASE_URLS['production'] === 'https://track.delhivery.com' && DelhiveryClient::BASE_URLS['staging'] === 'https://staging-express.delhivery.com');
parse_str($requests[0]['body'], $form);
$payload = json_decode($form['data'], true);
check('delhivery payload', $payload['shipments'][0]['phone'] === '9876543210' && $payload['shipments'][0]['cod_amount'] == 899 && $payload['shipments'][0]['payment_mode'] === 'COD');
check('token never stored in api log', (int) scalar("SELECT COUNT(*) FROM api_logs WHERE request_excerpt LIKE '%tok-secret%' OR url LIKE '%tok-secret%'") === 0);
check('401 gives clear message', str_contains($delhivery->checkPincode('141007')['error'], 'rejected the API token'));
HttpClient::$fake = null;

// ---------------------------------------------------------------- Shopify normaliser

$shopifyNode = [
    'legacyResourceId' => '555', 'name' => '#1001', 'createdAt' => '2026-12-01T10:00:00+05:30', 'cancelledAt' => null, 'test' => false,
    'displayFinancialStatus' => 'PENDING', 'displayFulfillmentStatus' => 'UNFULFILLED', 'email' => 'a@b.com', 'phone' => null, 'note' => 'Leave at gate',
    'taxesIncluded' => true, 'paymentGatewayNames' => ['Cash on Delivery (COD)'],
    'subtotalPriceSet' => ['shopMoney' => ['amount' => '1800.00']], 'totalDiscountsSet' => ['shopMoney' => ['amount' => '200.00']],
    'totalShippingPriceSet' => ['shopMoney' => ['amount' => '70.00']], 'totalTaxSet' => ['shopMoney' => ['amount' => '85.71']], 'totalPriceSet' => ['shopMoney' => ['amount' => '1870.00']],
    'shippingAddress' => ['name' => 'Asha K', 'phone' => '+919876500001', 'address1' => 'H 1', 'address2' => 'Gali 2', 'city' => 'Ludhiana', 'province' => 'Punjab', 'provinceCode' => 'PB', 'zip' => '141007'],
    'customer' => ['firstName' => 'Asha', 'lastName' => 'K', 'email' => 'a@b.com', 'phone' => null],
    'lineItems' => ['edges' => [['node' => ['title' => 'Romper', 'variantTitle' => 'Blue / 6M', 'sku' => 'ROMP-6M', 'quantity' => 2, 'originalUnitPriceSet' => ['shopMoney' => ['amount' => '1000.00']]]]]],
];
$shop = ShopifyClient::normalise($shopifyNode, 'cash on delivery,cod');
check('shopify COD detected', $shop['payment_method'] === 'cod' && $shop['paid'] === false);
check('shopify discount derived', $shop['discount'] === 200.0 && $shop['total'] === 1870.0 && $shop['shipping_charge'] === 70.0);
check('shopify address/state/phone', $shop['shipping']['state'] === 'Punjab' && $shop['shipping']['address'] === 'H 1, Gali 2' && $shop['shipping']['phone'] === '+919876500001');
check('shopify item title', $shop['items'][0]['title'] === 'Romper - Blue / 6M' && $shop['items'][0]['unit_price'] === 1000.0);
check('shopify time converted', $shop['created_at'] === '2026-12-01 10:00:00');
$shopPrepaid = ShopifyClient::normalise(array_merge($shopifyNode, ['paymentGatewayNames' => ['razorpay'], 'displayFinancialStatus' => 'PAID']), 'cash on delivery,cod');
check('shopify prepaid + paid', $shopPrepaid['payment_method'] === 'prepaid' && $shopPrepaid['paid'] === true);
$gokwik = ShopifyClient::normalise(array_merge($shopifyNode, ['paymentGatewayNames' => [], 'tags' => ['automatic-discount', 'COD', 'GoKwik'], 'displayFinancialStatus' => 'PENDING', 'totalReceivedSet' => ['shopMoney' => ['amount' => '0.0']]]), 'cash on delivery,cod');
check('GoKwik order tagged COD is cash on delivery', $gokwik['payment_method'] === 'cod' && $gokwik['paid'] === false);
$untagged = ShopifyClient::normalise(array_merge($shopifyNode, ['paymentGatewayNames' => [], 'tags' => [], 'displayFinancialStatus' => 'PENDING', 'totalReceivedSet' => ['shopMoney' => ['amount' => '0.0']]]), 'cash on delivery,cod');
check('unpaid order with no gateway and no tag is still cash on delivery', $untagged['payment_method'] === 'cod');
$paidGokwik = ShopifyClient::normalise(array_merge($shopifyNode, ['paymentGatewayNames' => [], 'tags' => ['GoKwik'], 'displayFinancialStatus' => 'PAID', 'totalReceivedSet' => ['shopMoney' => ['amount' => '1870.0']]]), 'cash on delivery,cod');
check('paid order with no gateway stays prepaid', $paidGokwik['payment_method'] === 'prepaid' && $paidGokwik['paid'] === true);

// ---------------------------------------------------------------- WooCommerce normaliser (prices include tax)

$wooOrder = [
    'id' => 77, 'number' => '77', 'status' => 'processing', 'date_created_gmt' => '2026-12-01T04:30:00', 'prices_include_tax' => true, 'payment_method' => 'cod',
    'total' => '1870.00', 'total_tax' => '85.71', 'shipping_total' => '66.67', 'shipping_tax' => '3.33', 'customer_note' => '',
    'billing' => ['first_name' => 'Asha', 'last_name' => 'K', 'phone' => '9876500001', 'email' => 'a@b.com', 'state' => 'PB'],
    'shipping' => ['first_name' => 'Asha', 'last_name' => 'K', 'address_1' => 'H 1', 'address_2' => '', 'city' => 'Ludhiana', 'state' => 'PB', 'postcode' => '141007'],
    'line_items' => [['name' => 'Romper', 'sku' => 'ROMP-6M', 'quantity' => 2, 'subtotal' => '1904.76', 'subtotal_tax' => '95.24', 'total' => '1714.29', 'total_tax' => '85.71']],
];
$woo = WooCommerceClient::normalise($wooOrder);
check('woo unit price includes tax', $woo['items'][0]['unit_price'] === 1000.0, (string) $woo['items'][0]['unit_price']);
check('woo discount from line difference', $woo['discount'] === 200.0, (string) $woo['discount']);
check('woo shipping includes tax', $woo['shipping_charge'] === 70.0);
check('woo state code mapped', $woo['shipping']['state'] === 'Punjab' && $woo['payment_method'] === 'cod');
check('woo total consistent', abs(2000 + 70 - 200 - $woo['total']) < 0.01);
check('woo date gmt converted to IST', $woo['created_at'] === '2026-12-01 10:00:00');
check('woo cancelled flag', WooCommerceClient::normalise(array_merge($wooOrder, ['status' => 'cancelled']))['cancelled'] === true);
$wooExcl = WooCommerceClient::normalise(array_merge($wooOrder, ['prices_include_tax' => false, 'line_items' => [['name' => 'X', 'sku' => '', 'quantity' => 1, 'subtotal' => '1000', 'subtotal_tax' => '50', 'total' => '900', 'total_tax' => '45']]]));
check('woo tax-exclusive prices stay ex-tax', $wooExcl['items'][0]['unit_price'] === 1000.0 && $wooExcl['discount'] === 100.0 && $wooExcl['taxes_included'] === false);

// ---------------------------------------------------------------- OrderImporter

$db->exec("INSERT INTO integrations (provider, label, config_encrypted) VALUES ('shopify', 'S', 'x')");
$integration = (int) $db->lastInsertId();
$v3 = addProduct('ROMP-6M', 1000, 10, 5);
addCustomer('9876500001');

$first = OrderImporter::import($db, $integration, 'shopify', $shop);
check('import creates', $first === 'created', $first);
$imported = $db->query("SELECT * FROM orders WHERE source = 'shopify'")->fetch();
check('import totals from store', (float) $imported['total'] === 1870.0 && (float) $imported['gst_amount'] === 85.71 && (int) $imported['prices_include_gst'] === 1);
check('import uses store date and ref', $imported['created_at'] === '2026-12-01 10:00:00' && $imported['external_ref'] === '#1001' && $imported['external_order_id'] === $integration . ':555');
check('import matched SKU and took stock', stockOf($v3) === 8);
check('import reused customer by phone', (int) scalar('SELECT COUNT(*) FROM customers WHERE RIGHT(phone, 10) = ?', ['9876500001']) === 1);
check('import COD payment pending', scalar("SELECT status FROM payments WHERE order_id = ?", [$imported['id']]) === 'pending');
check('import notes customer note', str_contains((string) $imported['notes'], 'Leave at gate'));
check('duplicate not imported twice', OrderImporter::import($db, $integration, 'shopify', $shop) === 'exists' && (int) scalar("SELECT COUNT(*) FROM orders WHERE source = 'shopify'") === 1 && stockOf($v3) === 8);
// An order saved earlier as prepaid (old rule) is corrected to COD on the next sync while nothing is paid
$oldId = (int) scalar("SELECT id FROM orders WHERE source = 'shopify' ORDER BY id DESC LIMIT 1");
$db->exec("UPDATE payments SET method = 'prepaid', status = 'pending' WHERE order_id = $oldId");
OrderImporter::import($db, $integration, 'shopify', $shop);
check('old prepaid-but-unpaid order is corrected to COD', scalar("SELECT method FROM payments WHERE order_id = $oldId") === 'cod');
$storeNo = scalar("SELECT order_number FROM orders WHERE id = $oldId");
check('a store order carries the store number, not an OP- number', $storeNo === $shop['reference'], (string) $storeNo);
$db->exec("UPDATE orders SET order_number = 'OP-9999' WHERE id = $oldId");
OrderImporter::alignNumbers($db);
check('older OP- store orders are renumbered to the store number', scalar("SELECT order_number FROM orders WHERE id = $oldId") === $shop['reference']);

$cancelled = array_merge($shop, ['cancelled' => true]);
check('store cancellation cancels + restocks', OrderImporter::import($db, $integration, 'shopify', $cancelled) === 'cancelled' && stockOf($v3) === 10 && scalar('SELECT status FROM orders WHERE id = ?', [$imported['id']]) === 'cancelled');
check('cancelled new orders skipped', OrderImporter::import($db, $integration, 'shopify', array_merge($shop, ['external_id' => '556', 'cancelled' => true])) === 'skipped');

$unknown = array_merge($shop, ['external_id' => '557', 'items' => [['title' => 'Mystery item', 'sku' => 'NEW-SKU', 'quantity' => 1, 'unit_price' => 300.0]], 'total' => 370.0, 'tax' => 0.0, 'discount' => 0.0]);
check('unknown SKU imports', OrderImporter::import($db, $integration, 'shopify', $unknown) === 'created');
check('unknown SKU auto-creates product, stock stays 0', (int) scalar("SELECT stock FROM product_variants WHERE sku = 'NEW-SKU'") === 0);
check('no mismatch note when totals agree', !str_contains((string) scalar("SELECT notes FROM orders WHERE external_order_id = ?", [$integration . ':557']), 'differs'));
$off = array_merge($unknown, ['external_id' => '558', 'total' => 999.0]);
OrderImporter::import($db, $integration, 'shopify', $off);
check('total mismatch noted', str_contains((string) scalar('SELECT notes FROM orders WHERE external_order_id = ?', [$integration . ':558']), 'differs'));
$noItems = array_merge($shop, ['external_id' => '559', 'items' => []]);
check('order without items fails safely', str_starts_with(OrderImporter::import($db, $integration, 'shopify', $noItems), 'failed:') && (int) scalar("SELECT COUNT(*) FROM orders WHERE external_order_id = ?", [$integration . ':559']) === 0);
$wooNew = array_merge($woo, ['status' => 'pending', 'external_id' => '900', 'import_statuses' => ['processing']]);
check('woo status not wanted is skipped', OrderImporter::import($db, $integration, 'woocommerce', $wooNew) === 'skipped');
// same external id in two different stores must not collide
$db->exec("INSERT INTO integrations (provider, label, config_encrypted) VALUES ('shopify', 'S2', 'x')");
$other = (int) $db->lastInsertId();
check('same store id in another connection imports', OrderImporter::import($db, $other, 'shopify', $shop) === 'created');

// ---------------------------------------------------------------- Delhivery AWB already on the Shopify order

$delhiveryNode = array_merge($shopifyNode, ['legacyResourceId' => '700', 'name' => '#1700', 'fulfillments' => [['trackingInfo' => [['company' => 'Delhivery', 'number' => '1234567890123', 'url' => 'https://www.delhivery.com/track/package/1234567890123']]]]]);
$withAwb = ShopifyClient::normalise($delhiveryNode, 'cod');
check('shopify tracking numbers read', count($withAwb['tracking']) === 1 && $withAwb['tracking'][0]['number'] === '1234567890123' && $shop['tracking'] === []);

ShipmentService::$adoptedIds = [];
check('order shipped by Delhivery app imports', OrderImporter::import($db, $integration, 'shopify', $withAwb) === 'created');
$adoptedOrder = (int) scalar("SELECT id FROM orders WHERE external_order_id = ?", [$integration . ':700']);
check('its AWB becomes a shipment', (int) scalar('SELECT COUNT(*) FROM shipments WHERE order_id = ? AND awb_number = ?', [$adoptedOrder, '1234567890123']) === 1 && count(ShipmentService::$adoptedIds) === 1);
check('order is ready to ship (packed)', scalar('SELECT status FROM orders WHERE id = ?', [$adoptedOrder]) === 'packed');
check('AWB is not sent back to the store', scalar('SELECT fulfilment_synced_at FROM orders WHERE id = ?', [$adoptedOrder]) !== null);
OrderImporter::import($db, $integration, 'shopify', $withAwb);
check('re-sync does not duplicate the shipment', (int) scalar('SELECT COUNT(*) FROM shipments WHERE order_id = ?', [$adoptedOrder]) === 1);

$laterNode = array_merge($shopifyNode, ['legacyResourceId' => '701', 'name' => '#1701']);
OrderImporter::import($db, $integration, 'shopify', ShopifyClient::normalise($laterNode, 'cod'));
$laterOrder = (int) scalar("SELECT id FROM orders WHERE external_order_id = ?", [$integration . ':701']);
check('new order has no shipment yet (Delhivery "New")', (int) scalar('SELECT COUNT(*) FROM shipments WHERE order_id = ?', [$laterOrder]) === 0 && scalar('SELECT status FROM orders WHERE id = ?', [$laterOrder]) === 'pending');
$laterNode['fulfillments'] = [['trackingInfo' => [['company' => 'Delhivery', 'number' => '9876543210987', 'url' => '']]]];
OrderImporter::import($db, $integration, 'shopify', ShopifyClient::normalise($laterNode, 'cod'));
check('AWB added later is picked up on the next sync', (int) scalar('SELECT COUNT(*) FROM shipments WHERE order_id = ?', [$laterOrder]) === 1 && scalar('SELECT status FROM orders WHERE id = ?', [$laterOrder]) === 'packed');

$otherNode = array_merge($shopifyNode, ['legacyResourceId' => '702', 'name' => '#1702', 'fulfillments' => [['trackingInfo' => [['company' => 'Blue Dart', 'number' => '5550001112', 'url' => '']]]]]);
OrderImporter::import($db, $integration, 'shopify', ShopifyClient::normalise($otherNode, 'cod'));
check('other couriers are ignored', (int) scalar("SELECT COUNT(*) FROM shipments s JOIN orders o ON o.id = s.order_id WHERE o.external_order_id = ?", [$integration . ':702']) === 0);

$clash = array_merge($shopifyNode, ['legacyResourceId' => '703', 'name' => '#1703', 'fulfillments' => [['trackingInfo' => [['company' => 'Delhivery', 'number' => '1234567890123', 'url' => '']]]]]);
check('an AWB already held is never attached twice', OrderImporter::import($db, $integration, 'shopify', ShopifyClient::normalise($clash, 'cod')) === 'created' && (int) scalar("SELECT COUNT(*) FROM shipments WHERE awb_number = '1234567890123'") === 1);
ShipmentService::$adoptedIds = [];

// ---------------------------------------------------------------- Product import from Shopify

$pNode = ['title' => 'Cotton Romper', 'handle' => 'cotton-romper', 'description' => 'Soft romper', 'status' => 'ACTIVE',
    'seo' => ['title' => 'Cotton Romper for babies', 'description' => 'Soft cotton romper.'],
    'variants' => ['pageInfo' => ['hasNextPage' => false], 'edges' => [
        ['node' => ['sku' => 'CR-0-3', 'title' => '0-3m / Blue', 'price' => '799.00', 'inventoryQuantity' => 12, 'selectedOptions' => [['name' => 'Size', 'value' => '0-3m'], ['name' => 'Colour', 'value' => 'Blue']]]],
        ['node' => ['sku' => 'CR-3-6', 'title' => '3-6m / Blue', 'price' => '849.00', 'inventoryQuantity' => -2, 'selectedOptions' => [['name' => 'Size', 'value' => '3-6m'], ['name' => 'Color', 'value' => 'Blue']]]],
        ['node' => ['sku' => '', 'title' => 'No sku', 'price' => '1', 'inventoryQuantity' => 1, 'selectedOptions' => []]],
    ]]];
$np = ShopifyClient::normaliseProduct($pNode);
check('product normalised: size, colour, stock floor', $np['variants'][0]['size'] === '0-3m' && $np['variants'][0]['colour'] === 'Blue' && $np['variants'][1]['colour'] === 'Blue' && $np['variants'][1]['stock'] === 0 && $np['meta_title'] === 'Cotton Romper for babies');
$run = ProductImporter::fromStore($db, [$np, array_merge($np, ['name' => 'Old thing', 'archived' => true, 'variants' => [['sku' => 'OLD-1', 'size' => '', 'colour' => '', 'price' => 1.0, 'stock' => 1]]])], false);
check('import creates variants and one product', $run['created'] === 2 && $run['products'] === 1 && $run['skipped'] === 1, json_encode($run));
check('imported price, stock, SEO saved', (float) scalar("SELECT price FROM product_variants WHERE sku = 'CR-0-3'") === 799.0 && (int) scalar("SELECT stock FROM product_variants WHERE sku = 'CR-0-3'") === 12 && scalar("SELECT meta_title FROM products WHERE handle = 'cotton-romper'") === 'Cotton Romper for babies');
check('archived products are not imported', (int) scalar("SELECT COUNT(*) FROM product_variants WHERE sku = 'OLD-1'") === 0);
check('stock history written', (int) scalar("SELECT COUNT(*) FROM stock_movements m JOIN product_variants v ON v.id = m.variant_id WHERE v.sku = 'CR-0-3' AND m.reason = 'shopify'") === 1);

$db->exec("UPDATE product_variants SET price = 700, stock = 3 WHERE sku = 'CR-0-3'");
$db->exec("UPDATE products SET meta_description = 'Mine' WHERE handle = 'cotton-romper'");
$again = ProductImporter::fromStore($db, [$np], false);
check('second import adds nothing and keeps price, stock and own text', $again['created'] === 0 && (float) scalar("SELECT price FROM product_variants WHERE sku = 'CR-0-3'") === 700.0 && (int) scalar("SELECT stock FROM product_variants WHERE sku = 'CR-0-3'") === 3 && scalar("SELECT meta_description FROM products WHERE handle = 'cotton-romper'") === 'Mine' && (int) scalar("SELECT COUNT(*) FROM product_variants WHERE sku IN ('CR-0-3','CR-3-6')") === 2);
$upd = ProductImporter::fromStore($db, [$np], true);
check('update-stock option sets stock to the store number, price untouched', $upd['updated'] === 1 && (int) scalar("SELECT stock FROM product_variants WHERE sku = 'CR-0-3'") === 12 && (float) scalar("SELECT price FROM product_variants WHERE sku = 'CR-0-3'") === 700.0);

// ---------------------------------------------------------------- SyncService with fake WooCommerce + Shopify

$config = ['site_url' => 'https://shop.test', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'sync_days_back' => '30', 'import_statuses' => 'processing'];
$db->prepare("INSERT INTO integrations (provider, label, config_encrypted) VALUES ('woocommerce', 'W', ?)")->execute([Crypto::encrypt(json_encode($config))]);
$wooId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO integrations (provider, label, config_encrypted) VALUES ('delhivery', 'D', ?)")->execute([Crypto::encrypt(json_encode(['api_token' => 't', 'pickup_location' => 'P', 'tracking_url' => 'https://track/{awb}']))]);

$calls = [];
HttpClient::$fake = function (array $request) use (&$calls, $wooOrder) {
    $calls[] = $request['method'] . ' ' . $request['url'];

    if ($request['method'] === 'GET' && str_contains($request['url'], '/wc/v3/orders?')) {
        return ['status' => 200, 'body' => json_encode([$wooOrder]), 'headers' => ['x-wp-totalpages' => '1']];
    }

    if (str_contains($request['url'], 'shipment-trackings')) {
        return ['status' => 404, 'body' => '{"code":"rest_no_route"}'];
    }

    return ['status' => 201, 'body' => '{"id":1}'];
};

$result = SyncService::syncIntegration($db, $wooId);
check('woo sync imported one order', $result['created'] === 1 && $result['failed'] === 0, json_encode($result));
check('woo sync stored last_synced_at', scalar('SELECT last_synced_at FROM integrations WHERE id = ?', [$wooId]) !== null);
$wooOrderRow = $db->query("SELECT * FROM orders WHERE source = 'woocommerce'")->fetch();
check('woo order linked to connection', $wooOrderRow && $wooOrderRow['external_order_id'] === $wooId . ':77');
$again = SyncService::syncIntegration($db, $wooId);
check('second sync creates nothing', $again['created'] === 0 && (int) scalar("SELECT COUNT(*) FROM orders WHERE source = 'woocommerce'") === 1);

// shipped order with AWB gets tracking pushed (plugin missing -> falls back to a note), delivered gets completed
$db->prepare("UPDATE orders SET status = 'shipped' WHERE id = ?")->execute([$wooOrderRow['id']]);
$db->prepare("INSERT INTO shipments (order_id, awb_number) VALUES (?, 'AWB-W1')")->execute([$wooOrderRow['id']]);
$calls = [];
SyncService::syncIntegration($db, $wooId);
check('woo tracking pushed via note', in_array('POST https://shop.test/wp-json/wc/v3/orders/77/notes', $calls, true), implode(' / ', $calls));
check('fulfilment marked synced', scalar('SELECT fulfilment_synced_at FROM orders WHERE id = ?', [$wooOrderRow['id']]) !== null);
$calls = [];
SyncService::syncIntegration($db, $wooId);
check('not pushed twice', !array_filter($calls, fn ($c) => str_contains($c, '/notes')));
$db->prepare("UPDATE orders SET status = 'delivered', delivered_at = DATE_ADD(NOW(), INTERVAL 1 MINUTE) WHERE id = ?")->execute([$wooOrderRow['id']]);
$calls = [];
SyncService::syncIntegration($db, $wooId);
check('delivered order marked completed in woo', in_array('PUT https://shop.test/wp-json/wc/v3/orders/77', $calls, true), implode(' / ', $calls));

// Shopify: token caching, GraphQL, throttling, fulfilment
$shopConfig = ['shop_domain' => 'demo.myshopify.com', 'client_id' => 'id', 'client_secret' => 'sec', 'api_version' => '2026-10', 'sync_days_back' => '30', 'cod_gateways' => 'cod'];
$db->prepare("INSERT INTO integrations (provider, label, config_encrypted) VALUES ('shopify', 'Live', ?)")->execute([Crypto::encrypt(json_encode($shopConfig))]);
$shopId  = (int) $db->lastInsertId();
$tokenCalls = 0; $throttled = true; $fulfilled = 0; $log = [];
HttpClient::$fake = function (array $request) use (&$tokenCalls, &$throttled, &$fulfilled, &$log, $shopifyNode) {
    if (str_contains($request['url'], 'oauth/access_token')) {
        $tokenCalls++;
        return ['status' => 200, 'body' => json_encode(['access_token' => 'shpat_abc', 'expires_in' => 86399])];
    }

    $query = json_decode($request['body'], true)['query'];
    $log[] = in_array('X-Shopify-Access-Token: shpat_abc', $request['headers'], true);

    if (str_contains($query, 'orders(first: ')) {
        if ($throttled) {
            $throttled = false;
            return ['status' => 200, 'body' => json_encode(['errors' => [['message' => 'Throttled', 'extensions' => ['code' => 'THROTTLED']]]])];
        }
        $GLOBALS['lastSearch'] = json_decode($request['body'], true)['variables']['search'] ?? null;
        $node = array_merge($shopifyNode, ['legacyResourceId' => '9001', 'name' => '#9001']);
        return ['status' => 200, 'body' => json_encode(['data' => ['orders' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'edges' => [['node' => $node]]]]])];
    }

    if (str_contains($query, 'fulfillmentOrders(first: 20)')) {
        return ['status' => 200, 'body' => json_encode(['data' => ['order' => ['fulfillmentOrders' => ['edges' => [['node' => ['id' => 'gid://shopify/FulfillmentOrder/1', 'status' => 'OPEN']], ['node' => ['id' => 'gid://shopify/FulfillmentOrder/2', 'status' => 'CLOSED']]]]]]])];
    }

    if (str_contains($query, 'fulfillmentCreate')) {
        $fulfilled++;
        $vars = json_decode($request['body'], true)['variables']['fulfillment'];
        $GLOBALS['fulfilVars'] = $vars;
        return ['status' => 200, 'body' => json_encode(['data' => ['fulfillmentCreate' => ['fulfillment' => ['id' => 'f1'], 'userErrors' => []]]])];
    }

    if (str_contains($query, 'currentAppInstallation')) {
        $granted = $GLOBALS['scopesGranted'] ?? ShopifyClient::NEEDED_SCOPES;
        return ['status' => 200, 'body' => json_encode(['data' => ['currentAppInstallation' => ['accessScopes' => array_map(fn ($h) => ['handle' => $h], $granted)]]])];
    }

    return ['status' => 200, 'body' => json_encode(['data' => ['shop' => ['name' => 'Demo']]])];
};

$result = SyncService::syncIntegration($db, $shopId);
check('shopify sync survives throttling and imports', $result['created'] === 1 && $result['failed'] === 0, json_encode($result));
check('shopify token requested once and cached', $tokenCalls === 1 && !in_array(false, $log, true));
$result = SyncService::syncIntegration($db, $shopId);
check('shopify token reused on next sync', $tokenCalls === 1);

// "Re-check 30 days" looks back whatever the last sync was; a different store starts from scratch
SyncService::syncIntegration($db, $shopId, 30);
check('re-check reads from 30 days ago, not from the last sync', preg_match("/updated_at:>='(\\d{4}-\\d{2}-\\d{2})/", (string) $GLOBALS['lastSearch'], $mm) && abs(strtotime($mm[1]) - strtotime('-30 days')) < 2 * 86400, (string) $GLOBALS['lastSearch']);
check('last sync time is kept for the next normal sync', scalar('SELECT last_synced_at FROM integrations WHERE id = ?', [$shopId]) !== null);
$shopCfg = Integrations::config($shopId);
Integrations::save($shopId, 'shopify', 'Test shop', array_merge($shopCfg, ['shop_domain' => 'another-store.myshopify.com']), true);
check('switching to a different store clears the old last-sync time', scalar('SELECT last_synced_at FROM integrations WHERE id = ?', [$shopId]) === null);
Integrations::save($shopId, 'shopify', 'Test shop', array_merge($shopCfg, ['shop_domain' => $shopCfg['shop_domain']]), true);
check('shopify connection test', (new ShopifyClient($shopId))->testConnection()[0] === true);
$GLOBALS['scopesGranted'] = ['read_orders', 'read_products'];
[$scopeOk, $scopeMsg] = (new ShopifyClient($shopId))->testConnection();
check('connection test names the missing app permissions', $scopeOk === false && str_contains($scopeMsg, 'read_inventory') && str_contains($scopeMsg, 'write_inventory') && str_contains($scopeMsg, 'read_locations') && !str_contains($scopeMsg, 'read_orders,'), $scopeMsg);
unset($GLOBALS['scopesGranted']);
$shopOrder = $db->query("SELECT * FROM orders WHERE external_order_id = '{$shopId}:9001'")->fetch();
$db->prepare("UPDATE orders SET status = 'shipped' WHERE id = ?")->execute([$shopOrder['id']]);
$db->prepare("INSERT INTO shipments (order_id, awb_number) VALUES (?, 'AWB-S1')")->execute([$shopOrder['id']]);
SyncService::syncIntegration($db, $shopId);
check('shopify order fulfilled with tracking once', $fulfilled === 1
    && $GLOBALS['fulfilVars']['trackingInfo']['number'] === 'AWB-S1'
    && count($GLOBALS['fulfilVars']['lineItemsByFulfillmentOrder']) === 1
    && $GLOBALS['fulfilVars']['trackingInfo']['url'] === 'https://track/AWB-S1');
SyncService::syncIntegration($db, $shopId);
check('shopify fulfilment not repeated', $fulfilled === 1);
check('shopify secret never in api log', (int) scalar("SELECT COUNT(*) FROM api_logs WHERE request_excerpt LIKE '%shpat_abc%' OR response_excerpt LIKE '%shpat_abc%' OR request_excerpt LIKE '%sec%client_secret%'") === 0);

HttpClient::$fake = null;

// ---------------------------------------------------------------- Security: rate limiter
check('rate limit allows up to the max', RateLimit::hit('t1', 3, 60) && RateLimit::hit('t1', 3, 60) && RateLimit::hit('t1', 3, 60));
check('rate limit blocks the next one', RateLimit::hit('t1', 3, 60) === false);
check('rate limit keys are separate', RateLimit::hit('t2', 3, 60) === true);
RateLimit::clear('t1');
check('rate limit clear resets', RateLimit::hit('t1', 3, 60) === true);
$db->exec("UPDATE rate_limits SET window_start = (NOW() - INTERVAL 2 HOUR)");
check('rate limit window expires', RateLimit::hit('t2', 1, 60) === true);

// ---------------------------------------------------------------- Security: authenticator codes (RFC 6238 test vector)
$rfc = TotpAuth::base32Encode('12345678901234567890');
check('totp matches RFC 6238 vector', TotpAuth::codeAt($rfc, intdiv(59, 30)) === '287082');
check('totp base32 round trip', TotpAuth::base32Decode(TotpAuth::base32Encode("hello\x00\xff")) === "hello\x00\xff");
$secret = TotpAuth::newSecret();
$now    = 1_800_000_000;
$code   = TotpAuth::codeAt($secret, intdiv($now, 30));
check('totp accepts the current code', TotpAuth::verify($secret, $code, null, $now) === intdiv($now, 30));
check('totp accepts one step of clock drift', TotpAuth::verify($secret, TotpAuth::codeAt($secret, intdiv($now, 30) - 1), null, $now) !== null);
check('totp rejects two steps old', TotpAuth::verify($secret, TotpAuth::codeAt($secret, intdiv($now, 30) - 3), null, $now) === null);
check('totp rejects a replayed code', TotpAuth::verify($secret, $code, intdiv($now, 30), $now) === null);
check('totp rejects junk', TotpAuth::verify($secret, 'abcdef', null, $now) === null && TotpAuth::verify($secret, '12345', null, $now) === null);

// ---------------------------------------------------------------- Security: outbound address guard (live servers)
// APP_ENV is "local" in tests, so check the live rules by running them in a child process
$probe = function (string $url): string {
    $script = 'define("APP_ENV","production"); require ' . var_export(ROOT_PATH . '/app/Core/HttpClient.php', true)
            . '; echo json_encode(HttpClient::checkDestination(' . var_export($url, true) . '));';
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script));
};
foreach (['https://127.0.0.1/x', 'https://10.0.0.5/', 'https://192.168.1.1/', 'https://169.254.169.254/latest/meta-data', 'https://[::1]/', 'http://example.com/', 'ftp://example.com/', 'file:///etc/passwd', 'gopher://127.0.0.1:25/', 'https://100.100.100.200/', 'https://[::ffff:127.0.0.1]/', 'https://[64:ff9b::7f00:1]/', 'https://[2002:7f00:1::1]/'] as $bad) {
    check('blocked destination ' . $bad, json_decode($probe($bad), true)[0] !== null, $probe($bad));
}
check('public https address passes the shape check', json_decode($probe('https://8.8.8.8/'), true)[0] === null);

// ---------------------------------------------------------------- Security: CSV upload checks
$tmp = tempnam(sys_get_temp_dir(), 'csv');
file_put_contents($tmp, "name,phone\nA,123\n");
[$rows, $problem] = csvRead(['error' => 0, 'name' => 'ok.csv', 'size' => filesize($tmp), 'tmp_name' => $tmp], ['name', 'phone']);
check('plain csv accepted', $problem === '' && count($rows) === 1);
file_put_contents($tmp, "name,phone\nA,\0\0\0\n");
[, $problem] = csvRead(['error' => 0, 'name' => 'x.csv', 'size' => filesize($tmp), 'tmp_name' => $tmp], ['name', 'phone']);
check('csv with binary bytes refused', $problem !== '');
file_put_contents($tmp, "\x89PNG\r\n\x1a\n" . str_repeat("\0", 20));
[, $problem] = csvRead(['error' => 0, 'name' => 'photo.csv', 'size' => filesize($tmp), 'tmp_name' => $tmp], ['name']);
check('image renamed to .csv refused', $problem !== '');
file_put_contents($tmp, "name,phone\nA,123\n");
[, $problem] = csvRead(['error' => 0, 'name' => 'shell.php', 'size' => filesize($tmp), 'tmp_name' => $tmp], ['name']);
check('wrong extension refused', $problem !== '');
file_put_contents($tmp, "name,phone\n" . str_repeat('x', 5000) . ",1\n");
[$rows] = csvRead(['error' => 0, 'name' => 'long.csv', 'size' => filesize($tmp), 'tmp_name' => $tmp], ['name', 'phone']);
check('very long cell is cut', mb_strlen(array_values($rows)[0]['name']) === 1000);
unlink($tmp);

// ---------------------------------------------------------------- Security: misc
check('csv formula cells neutralised', csvSafe('=HYPERLINK("x")') === "'=HYPERLINK(\"x\")" && csvSafe('+1') === "'+1" && csvSafe('@a') === "'@a");
check('log redaction hides secrets in query and json', !str_contains(HttpClient::redact('a?token=abc12345&x=1 {"password":"hunter22"}'), 'abc12345') && !str_contains(HttpClient::redact('{"password":"hunter22"}'), 'hunter22'));
check('client ip ignores forged proxy header by default', (function () {
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
    return clientIp() === '203.0.113.9';
})());
putenv('TRUST_PROXY=true');
check('client ip uses the proxy entry only when trusted', clientIp() === '1.2.3.4');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 1.2.3.4';
check('client ip takes the last (proxy-added) entry', clientIp() === '1.2.3.4');
putenv('TRUST_PROXY');
unset($_SERVER['HTTP_X_FORWARDED_FOR']);

// ---------------------------------------------------------------- SEO rules (limits are in characters)
$lv = fn (int $n, string $k) => Seo::check(str_repeat('a', $n), $k)['level'];
check('seo title: empty', Seo::check('', 'title')['level'] === 'empty');
check('seo title: 29 short, 30 good, 60 good', $lv(29, 'title') === 'short' && $lv(30, 'title') === 'good' && $lv(60, 'title') === 'good');
check('seo title: 61 warns, 70 still saves, 71 is an error', $lv(61, 'title') === 'long' && $lv(70, 'title') === 'long' && $lv(71, 'title') === 'over');
check('seo description: 69 short, 70 and 160 good', $lv(69, 'description') === 'short' && $lv(70, 'description') === 'good' && $lv(160, 'description') === 'good');
check('seo description: 161 warns, 320 saves, 321 is an error', $lv(161, 'description') === 'long' && $lv(320, 'description') === 'long' && $lv(321, 'description') === 'over');
check('seo counts characters not bytes', Seo::check(str_repeat('é', 60), 'title')['level'] === 'good' && Seo::check(str_repeat('é', 71), 'title')['level'] === 'over');
check('seo error message says how many characters over', str_contains(Seo::check(str_repeat('a', 75), 'title')['message'], '5 characters'));
check('seo score', Seo::score(str_repeat('a', 40), str_repeat('b', 100)) === 100 && Seo::score('', '') === 0 && Seo::score('a', 'b') === 50 && Seo::score(str_repeat('a', 80), str_repeat('b', 100)) === 75);
check('seo issues count', Seo::issues('', '') === 2 && Seo::issues(str_repeat('a', 40), str_repeat('b', 100)) === 0);
check('seo handle', Seo::handle('Cotton Romper (Blue) 0-3m!') === 'cotton-romper-blue-0-3m' && Seo::handle('  --  ') === '');
check('seo cut keeps whole words and fits', (function () { $c = Seo::cut(str_repeat('lovely word ', 40), 60); return mb_strlen($c) <= 60 && str_ends_with($c, '…') && !str_contains($c, 'lovelyw'); })());
check('seo cut leaves short text alone', Seo::cut('Short text', 60) === 'Short text');
check('seo suggested title fits', mb_strlen(Seo::suggestTitle(str_repeat('Long name ', 12), 'BabyZone')) <= Seo::TITLE_WARN && Seo::suggestTitle('Romper', 'BabyZone') === 'Romper | BabyZone');
check('seo suggested description fits', mb_strlen(Seo::suggestDescription(str_repeat('Soft cotton. ', 40), 'Romper', 'BabyZone')) <= Seo::DESC_WARN && str_contains(Seo::suggestDescription('', 'Romper', 'BabyZone'), 'Romper'));

// ---------------------------------------------------------------- Inventory ledger
$moves = fn (int $v) => $db->query("SELECT change_qty, stock_after, reason FROM stock_movements WHERE variant_id = $v ORDER BY id")->fetchAll();
$m1 = $moves($v1);
check('order and cancel are in the ledger', count($m1) === 2 && (int) $m1[0]['change_qty'] === -2 && $m1[0]['reason'] === 'order' && (int) $m1[1]['change_qty'] === 2 && $m1[1]['reason'] === 'restock' && (int) $m1[1]['stock_after'] === 10);

$iv = addProduct('INV-1', 100, 10);
$db->beginTransaction();
$r = InventoryService::adjust($db, $iv, -4, 'manual', ['batch' => 'batch00000000001']);
$db->commit();
check('adjust changes stock and reports before/after', stockOf($iv) === 6 && $r['before'] === 10 && $r['after'] === 6);
$db->beginTransaction();
$r = InventoryService::adjust($db, $iv, -100, 'bulk');
$db->commit();
check('stock never goes below zero and the ledger shows the real change', stockOf($iv) === 0 && (int) array_values(array_slice($moves($iv), -1))[0]['change_qty'] === -6);
$db->beginTransaction();
InventoryService::set($db, $iv, 25, 'manual');
$db->commit();
check('set writes an exact number', stockOf($iv) === 25 && (int) array_values(array_slice($moves($iv), -1))[0]['stock_after'] === 25);
$db->beginTransaction();
InventoryService::adjust($db, $iv, 0, 'manual');
$db->commit();
check('no-change is not logged', count($moves($iv)) === 3);
check('stock status thresholds', InventoryService::status(0) === 'out' && InventoryService::status(1) === 'low' && InventoryService::status(4) === 'low' && InventoryService::status(5) === 'in');
check('missing variant is refused', throws(function () use ($db) { $db->beginTransaction(); InventoryService::adjust($db, 999999, 1, 'manual'); }, 'no longer exists'));
$db->rollBack();
$sum = InventoryService::summary($db);
check('summary counts add up', (int) $sum['variants'] === (int) $sum['in_n'] + (int) $sum['low_n'] + (int) $sum['out_n']);

// ---- The Shield (attack barrier) ----
$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126 Safari/537.36';
foreach (['/wp-login.php', '/.env', '/phpmyadmin/', '/.git/config', '/backup.sql', '/xmlrpc.php', '/vendor/phpunit/phpunit/src/x.php', '/storage/logs/app.log', '/shell.php', '/WP-ADMIN/', '/actuator/env', '/config.php', '/dump.zip'] as $trap) {
    check("shield: trap address $trap", (Shield::classify($trap, $ua)[0] ?? '') === 'probe');
}
foreach (['/login/../../etc/passwd', '/%2e%2e/%2e%2e/windows/win.ini', '/login?x=%00', '/%252e%252e/%252e%252e/etc/passwd', '/a/..;/b'] as $trav) {
    check("shield: folder escape $trav", (Shield::classify($trav, $ua)[0] ?? '') === 'traversal');
}
foreach (['sqlmap/1.7', 'Nikto/2.5.0', 'Mozilla/5.0 (compatible; Nmap Scripting Engine)', 'masscan/1.3', 'WPScan v3', 'gobuster/3.6'] as $tool) {
    check("shield: hacking tool $tool", (Shield::classify('/login', $tool)[0] ?? '') === 'scanner');
}
foreach (['/login?id=1%20UNION%20SELECT%201', "/login?a=%27%20OR%201=1--", '/login?q=%3Cscript%3E', '/login?x=sleep(9)', '/login?f=php://input', '/login?c=${jndi:ldap://x}'] as $inj) {
    $v = Shield::classify($inj, $ua);
    check("shield: attack text $inj", ($v[0] ?? '') === 'injection' && $v[2] === 3);
}
foreach (['/', '/login', '/orders?status=delivered&q=baby+romper&from=2026-01-01', '/products?filter=needs&per=60#p5', '/inventory?status=low&sort=stock_desc', '/webhooks/shopify?i=3', '/health',
          '/assets/vendor/bootstrap/bootstrap.bundle.min.js', '/assets/css/app.css?v=17', '/customers/pincode?pin=141001', '/settings/edit?provider=shopify', '/reports?from=2026-01-01'] as $good) {
    check("shield: normal address allowed $good", Shield::classify($good, $ua) === null);
}
foreach (['Shopify/Webhook', 'Delhivery', 'WooCommerce/9.0 (WordPress/6.6)', 'Googlebot/2.1', 'curl/8.5.0', ''] as $friendly) {
    check("shield: friendly caller allowed '$friendly'", Shield::classify('/health', $friendly) === null);
}
check('shield: this PC is exempt', Shield::exempt('127.0.0.1') && Shield::exempt('::1'));
check('shield: strangers are not exempt', !Shield::exempt('203.0.113.5') && !Shield::exempt('') && !Shield::exempt('not-an-ip'));
Shield::unblock('198.51.100.1');
check('shield: unknown address is not blocked', !Shield::isJailed('198.51.100.1'));
Shield::jail('198.51.100.1', 'probe', 'unit test', 60);
check('shield: jail blocks an address', Shield::isJailed('198.51.100.1'));
Shield::unblock('198.51.100.1');
check('shield: unblock frees it', !Shield::isJailed('198.51.100.1'));
Shield::unblock('198.51.100.2');
$jailedAfter = [];
for ($i = 1; $i <= 6; $i++) { $jailedAfter[$i] = Shield::strike('198.51.100.2', 'webhook', 'unit test', 1); }
check('shield: five strikes block, four do not', !$jailedAfter[1] && !$jailedAfter[4] && $jailedAfter[5]);
Shield::unblock('198.51.100.2');
getConnection()->exec("DELETE FROM shield_events WHERE ip LIKE '198.51.100.%'");

// Decoy: always an error, always varied, never repeats the request back
$seen = [];
for ($i = 0; $i < 40; $i++) {
    ob_start();
    $code = (function () { try { return (new ReflectionMethod('Decoy', 'php'))->invoke(null); } catch (Throwable $e) { return null; } })();
    $seen[md5((string) ob_get_clean())] = 1;
}
check('decoy: output varies between calls', count($seen) > 5);


// ---------------------------------------------------------------- Stock push (OrderPilot -> Shopify)

$levelsReply = function (string $query, array $vars): ?array {
    if (!str_contains($query, 'nodes(ids')) { return null; }
    $nodes = [];
    foreach ($vars['ids'] as $id) { $nodes[] = ['id' => $id, 'inventoryLevel' => ['quantities' => [['name' => 'available', 'quantity' => 10]]]]; }
    return ['status' => 200, 'body' => json_encode(['data' => ['nodes' => $nodes]])];
};

$db->exec('DELETE FROM integrations WHERE provider = \'shopify\'');
$db->exec('DELETE FROM stock_push');
StockPush::reset();
check('push is off without Shopify', StockPush::enabled() === false);

$pv = $db->query('SELECT id, sku FROM product_variants ORDER BY id LIMIT 1')->fetch();
$pv2 = $db->query('SELECT id, sku FROM product_variants ORDER BY id LIMIT 1 OFFSET 1')->fetch();
check('push test has two variants', $pv && $pv2);
$db->beginTransaction();
InventoryService::adjust($db, (int) $pv['id'], 3, 'manual');
$db->commit();
check('nothing queued while Shopify is not connected', (int) scalar('SELECT COUNT(*) FROM stock_push') === 0);

$pushCfg = $shopConfig + ['location_id' => '', 'push_stock' => 'on'];
$db->prepare("INSERT INTO integrations (provider, label, config_encrypted) VALUES ('shopify', 'Push', ?)")->execute([Crypto::encrypt(json_encode($pushCfg + ['token' => 'shpat_abc', 'token_expires_at' => time() + 5000]))]);
$pushId = (int) $db->lastInsertId();
StockPush::reset();
check('push is on with Shopify connected', StockPush::enabled() === true);

$reasonsQueued = static function () use ($db) { return (int) scalar('SELECT COUNT(*) FROM stock_push'); };

$db->beginTransaction();
InventoryService::adjust($db, (int) $pv['id'], 20, 'manual');
InventoryService::adjust($db, (int) $pv['id'], 5, 'sync');
InventoryService::adjust($db, (int) $pv['id'], 7, 'shopify');
InventoryService::adjust($db, (int) $pv['id'], 9, 'initial');
$db->commit();
check('only the manual +20 is queued', $reasonsQueued() === 1 && (int) scalar('SELECT delta FROM stock_push') === 20);

$db->beginTransaction();
InventoryService::adjust($db, (int) $pv['id'], 4, 'manual');
InventoryService::adjust($db, (int) $pv['id'], -4, 'manual');
$db->rollBack();
check('a rolled back change is not queued', $reasonsQueued() === 1);

// bulk-style raw SQL path
$batch = InventoryService::newBatch();
$db->prepare("INSERT INTO stock_movements (variant_id, change_qty, stock_after, reason, batch) VALUES (?, 10, 10, 'bulk', ?)")->execute([$pv2['id'], $batch]);
StockPush::enqueueBatch($db, $batch);
check('enqueueBatch queues the batch lines', $reasonsQueued() === 2);

$sent = []; $itemsFor = [$pv['sku'] => 'gid://shopify/InventoryItem/11', $pv2['sku'] => 'gid://shopify/InventoryItem/22'];
HttpClient::$fake = function (array $request) use (&$sent, &$itemsFor, $levelsReply) {
    $body  = json_decode($request['body'], true);
    $query = $body['query'] ?? '';

    if ($reply = $levelsReply($query, $body['variables'] ?? [])) {
        return $reply;
    }

    if (str_contains($query, 'locations(')) {
        return ['status' => 200, 'body' => json_encode(['data' => ['locations' => ['edges' => [['node' => ['id' => 'gid://shopify/Location/5', 'name' => 'Shop', 'isActive' => true]]]]]])];
    }
    if (str_contains($query, 'productVariants(')) {
        $edges = [];
        foreach ($itemsFor as $sku => $id) {
            $edges[] = ['node' => ['sku' => $sku, 'inventoryItem' => ['id' => $id]]];
        }
        return ['status' => 200, 'body' => json_encode(['data' => ['productVariants' => ['edges' => $edges]]])];
    }
    if (str_contains($query, 'inventoryAdjustQuantities')) {
        $sent[] = ['query' => $query, 'input' => $body['variables']['input']];
        return ['status' => 200, 'body' => json_encode(['data' => ['inventoryAdjustQuantities' => ['inventoryAdjustmentGroup' => ['id' => 'g'], 'userErrors' => []]]])];
    }
    return ['status' => 200, 'body' => json_encode(['data' => []])];
};

$result = StockPush::flush($db);
$changes = $sent[0]['input']['changes'] ?? [];
$byItem = array_column($changes, 'delta', 'inventoryItemId');
check('flush sends one adjustment with both variants', count($sent) === 1 && count($changes) === 2, json_encode($result));
check('flush sends the DELTAS (+20 and +10), not totals', ($byItem['gid://shopify/InventoryItem/11'] ?? null) === 20 && ($byItem['gid://shopify/InventoryItem/22'] ?? null) === 10);
check('flush uses the only location, "available" quantity and an idempotency key', $changes[0]['locationId'] === 'gid://shopify/Location/5' && $sent[0]['input']['name'] === 'available' && preg_match('/@idempotent\(key: "[a-f0-9]{32}"\)/', $sent[0]['query']) === 1);
check('every change carries changeFromQuantity (the quantity Shopify had)', ($changes[0]['changeFromQuantity'] ?? null) === 10 && ($changes[1]['changeFromQuantity'] ?? null) === 10);
check('queue is marked as sent', (int) scalar('SELECT COUNT(*) FROM stock_push WHERE pushed_at IS NULL') === 0 && $result['sent'] === 2);
$again = StockPush::flush($db);
check('second flush sends nothing', count($sent) === 1 && $again['sent'] === 0);

// several changes to one variant are netted into one
$sent = [];
$db->beginTransaction();
InventoryService::adjust($db, (int) $pv['id'], 6, 'manual');
InventoryService::adjust($db, (int) $pv['id'], -2, 'manual');
$db->commit();
StockPush::flush($db);
check('two edits to one variant become one net change (+4)', ($sent[0]['input']['changes'][0]['delta'] ?? null) === 4 && count($sent[0]['input']['changes']) === 1);

// +5 then -5 sends nothing
$sent = [];
$db->beginTransaction();
InventoryService::adjust($db, (int) $pv['id'], 5, 'manual');
InventoryService::adjust($db, (int) $pv['id'], -5, 'manual');
$db->commit();
StockPush::flush($db);
check('changes that cancel out send nothing', $sent === [] && (int) scalar('SELECT COUNT(*) FROM stock_push WHERE pushed_at IS NULL') === 0);

// SKU missing in Shopify -> stays queued with a readable error
$itemsFor = [];
$db->beginTransaction();
InventoryService::adjust($db, (int) $pv['id'], 3, 'manual');
$db->commit();
$fail = StockPush::flush($db);
$err  = (string) scalar('SELECT last_error FROM stock_push WHERE pushed_at IS NULL ORDER BY id DESC LIMIT 1');
check('missing SKU gives a clear error and stays queued', $fail['failed'] === 1 && str_contains($err, 'was not found in Shopify') && StockPush::status($db)['pending'] === 1);

// fixed in Shopify -> Retry works
$itemsFor = [$pv['sku'] => 'gid://shopify/InventoryItem/11'];
$sent = [];
$retry = StockPush::flush($db, true);
check('retry sends the waiting change', $retry['sent'] === 1 && $sent[0]['input']['changes'][0]['delta'] === 3 && StockPush::status($db)['pending'] === 0);

// Shopify refuses -> error kept
HttpClient::$fake = function (array $request) use ($itemsFor, $levelsReply) {
    $body  = json_decode($request['body'], true);
    $query = $body['query'] ?? '';
    if ($reply = $levelsReply($query, $body['variables'] ?? [])) { return $reply; }
    if (str_contains($query, 'locations(')) {
        return ['status' => 200, 'body' => json_encode(['data' => ['locations' => ['edges' => [['node' => ['id' => 'gid://shopify/Location/5', 'name' => 'Shop', 'isActive' => true]]]]]])];
    }
    if (str_contains($query, 'productVariants(')) {
        return ['status' => 200, 'body' => json_encode(['data' => ['productVariants' => ['edges' => [['node' => ['sku' => array_key_first($itemsFor), 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/11']]]]]]])];
    }
    return ['status' => 200, 'body' => json_encode(['data' => ['inventoryAdjustQuantities' => ['userErrors' => [['field' => ['x'], 'message' => 'Quantity could not be set']]]]])];
};
$db->beginTransaction();
InventoryService::adjust($db, (int) $pv['id'], 2, 'manual');
$db->commit();
$refused = StockPush::flush($db);
check('a refusal from Shopify is kept as the error', $refused['failed'] === 1 && str_contains((string) scalar('SELECT last_error FROM stock_push WHERE pushed_at IS NULL LIMIT 1'), 'Quantity could not be set'));
$db->exec('DELETE FROM stock_push');

// orders: manual-source orders push, Shopify-source orders do not
$db->exec("INSERT INTO customers (name, phone) VALUES ('Push T', '9000000001')");
$cid = (int) $db->lastInsertId();
foreach (['manual', 'shopify'] as $src) {
    $db->prepare("INSERT INTO orders (order_number, customer_id, source, status, shipping_name, shipping_phone, shipping_address, shipping_city, shipping_state, shipping_pincode) VALUES (?, ?, ?, 'pending', 'T', '9000000001', 'A', 'C', 'S', '141001')")->execute(['PUSH-' . $src, $cid, $src]);
    $oid = (int) $db->lastInsertId();
    $db->beginTransaction();
    InventoryService::log($db, (int) $pv['id'], -1, 'order', ['order_id' => $oid]);
    $db->commit();
    check("$src order: " . ($src === 'manual' ? 'stock change is queued' : 'stock change is NOT queued'), (int) scalar('SELECT COUNT(*) FROM stock_push') === 1);
}

// switching it off
$cfg = $pushCfg + ['token' => 'shpat_abc', 'token_expires_at' => time() + 5000];
$cfg['push_stock'] = 'off';
Integrations::saveConfig($pushId, $cfg);
StockPush::reset();
$db->exec('DELETE FROM stock_push');
$db->beginTransaction();
InventoryService::adjust($db, (int) $pv['id'], 1, 'manual');
$db->commit();
check('"No" in Settings stops pushing', StockPush::enabled() === false && (int) scalar('SELECT COUNT(*) FROM stock_push') === 0);

// several locations -> asks the admin to choose
$cfg['push_stock'] = 'on';
Integrations::saveConfig($pushId, $cfg);
HttpClient::$fake = fn ($r) => ['status' => 200, 'body' => json_encode(['data' => ['locations' => ['edges' => [['node' => ['id' => 'gid://shopify/Location/1', 'name' => 'A', 'isActive' => true]], ['node' => ['id' => 'gid://shopify/Location/2', 'name' => 'B', 'isActive' => true]]]]]])];
try {
    (new ShopifyClient($pushId, $cfg))->locationId();
    check('several locations need a choice', false);
} catch (RuntimeException $e) {
    check('several locations need a choice', str_contains($e->getMessage(), 'several locations'));
}
check('a typed location number becomes a Shopify id', (new ShopifyClient($pushId, array_merge($cfg, ['location_id' => '77'])))->locationId() === 'gid://shopify/Location/77');
HttpClient::$fake = null;
$db->exec('DELETE FROM integrations WHERE provider = \'shopify\'');
$db->exec('DELETE FROM stock_push');
StockPush::reset();


// ---------------------------------------------------------------- Variants matched by Shopify ID (no SKU needed)

$db->exec("DELETE FROM stock_push");
$idNode = ['title' => 'Cozy Romper', 'handle' => 'cozy-romper', 'description' => '', 'status' => 'ACTIVE', 'seo' => [],
    'variants' => ['pageInfo' => ['hasNextPage' => false], 'edges' => [
        ['node' => ['legacyResourceId' => '9001', 'sku' => '', 'price' => '499.00', 'inventoryQuantity' => 0, 'inventoryItem' => ['legacyResourceId' => '7001'], 'selectedOptions' => [['name' => 'Color', 'value' => 'Maroon'], ['name' => 'Size', 'value' => '0-3M']]]],
        ['node' => ['legacyResourceId' => '9002', 'sku' => '', 'price' => '499.00', 'inventoryQuantity' => 6, 'inventoryItem' => ['legacyResourceId' => '7002'], 'selectedOptions' => [['name' => 'Color', 'value' => 'Maroon'], ['name' => 'Size', 'value' => '3-6M']]]],
        ['node' => ['legacyResourceId' => '9003', 'sku' => 'DUP-1', 'price' => '499.00', 'inventoryQuantity' => 2, 'inventoryItem' => ['legacyResourceId' => '7003'], 'selectedOptions' => [['name' => 'Size', 'value' => 'A']]]],
        ['node' => ['legacyResourceId' => '9004', 'sku' => 'DUP-1', 'price' => '499.00', 'inventoryQuantity' => 3, 'inventoryItem' => ['legacyResourceId' => '7004'], 'selectedOptions' => [['name' => 'Size', 'value' => 'B']]]],
    ]]];
$idp = ShopifyClient::normaliseProduct($idNode);
check('normaliser keeps Shopify variant and stock item IDs', $idp['variants'][0]['shopify_variant_id'] === 9001 && $idp['variants'][0]['shopify_item_id'] === 7001);
$ir = ProductImporter::fromStore($db, [$idp], false);
check('no-SKU variants are imported (no longer skipped)', $ir['created'] === 4 && $ir['skipped'] === 0 && $ir['placeholder'] === 2 && $ir['shared'] === 1, json_encode($ir));
check('no-SKU variant got SHOP-<id> and its IDs', scalar("SELECT shopify_item_id FROM product_variants WHERE sku = 'SHOP-9001'") == 7001 && (int) scalar("SELECT stock FROM product_variants WHERE sku = 'SHOP-9002'") === 6);
check('shared SKU: first keeps it, second gets -<id>', scalar("SELECT shopify_variant_id FROM product_variants WHERE sku = 'DUP-1'") == 9003 && scalar("SELECT shopify_variant_id FROM product_variants WHERE sku = 'DUP-1-9004'") == 9004);
check('all four variants sit under one product', (int) scalar("SELECT COUNT(DISTINCT product_id) FROM product_variants WHERE shopify_variant_id IN (9001,9002,9003,9004)") === 1);
$ir2 = ProductImporter::fromStore($db, [$idp], false);
check('importing again creates nothing new', $ir2['created'] === 0 && $ir2['unchanged'] === 4 && (int) scalar("SELECT COUNT(*) FROM product_variants WHERE shopify_variant_id IN (9001,9002,9003,9004)") === 4, json_encode($ir2));

// the SKU gets added in Shopify later: same variant, placeholder replaced
$idNode['variants']['edges'][0]['node']['sku'] = 'MAROON-0-3M';
ProductImporter::fromStore($db, [ShopifyClient::normaliseProduct($idNode)], false);
check('a SKU added later replaces the SHOP- code, no duplicate', (int) scalar("SELECT COUNT(*) FROM product_variants WHERE shopify_variant_id = 9001") === 1 && scalar("SELECT sku FROM product_variants WHERE shopify_variant_id = 9001") === 'MAROON-0-3M');

// an existing variant (found by SKU) is linked, not duplicated
$db->exec("INSERT INTO products (name) VALUES ('Old')");
$oldP = (int) $db->lastInsertId();
$db->prepare("INSERT INTO product_variants (product_id, sku, price, stock) VALUES (?, 'LEGACY-1', 100, 4)")->execute([$oldP]);
$linkNode = ['title' => 'Old', 'handle' => '', 'status' => 'ACTIVE', 'variants' => ['pageInfo' => ['hasNextPage' => false], 'edges' => [['node' => ['legacyResourceId' => '9100', 'sku' => 'LEGACY-1', 'price' => '100', 'inventoryQuantity' => 4, 'inventoryItem' => ['legacyResourceId' => '7100'], 'selectedOptions' => []]]]]];
ProductImporter::fromStore($db, [ShopifyClient::normaliseProduct($linkNode)], false);
check('an existing SKU gets linked to its Shopify ID', (int) scalar("SELECT COUNT(*) FROM product_variants WHERE sku = 'LEGACY-1'") === 1 && scalar("SELECT shopify_item_id FROM product_variants WHERE sku = 'LEGACY-1'") == 7100);

// orders: a line without a SKU lands on the right variant by ID
$lineVariant = new ReflectionMethod('OrderImporter', 'variant');
$m1 = $lineVariant->invoke(null, $db, ['title' => 'Cozy Romper - Maroon / 3-6M', 'sku' => '', 'variant_id' => 9002, 'unit_price' => 499.0, 'quantity' => 1], 1);
check('order line with no SKU matches the variant by Shopify ID', $m1['sku'] === 'SHOP-9002' && $m1['created'] === false);
$m2 = $lineVariant->invoke(null, $db, ['title' => 'Brand new thing', 'sku' => '', 'variant_id' => 9555, 'unit_price' => 50.0, 'quantity' => 1], 1);
$m3 = $lineVariant->invoke(null, $db, ['title' => 'Brand new thing', 'sku' => '', 'variant_id' => 9555, 'unit_price' => 50.0, 'quantity' => 1], 1);
check('unknown no-SKU line creates one SHOP- variant, reused next time', $m2['sku'] === 'SHOP-9555' && $m3['id'] === $m2['id']);
$m4 = $lineVariant->invoke(null, $db, ['title' => 'x', 'sku' => 'LEGACY-1', 'variant_id' => 9100, 'unit_price' => 1.0, 'quantity' => 1], 1);
check('order line with SKU and ID matches the linked variant', $m4['sku'] === 'LEGACY-1');

// stock push uses the stored stock item ID: no SKU lookup needed, works for SHOP- variants
$db->exec('DELETE FROM integrations WHERE provider = \'shopify\'');
$cfg2 = $shopConfig + ['location_id' => '5', 'push_stock' => 'on', 'token' => 'shpat_abc', 'token_expires_at' => time() + 5000];
$db->prepare("INSERT INTO integrations (provider, label, config_encrypted) VALUES ('shopify', 'Push2', ?)")->execute([Crypto::encrypt(json_encode($cfg2))]);
StockPush::reset();
$vid2 = (int) scalar("SELECT id FROM product_variants WHERE sku = 'SHOP-9002'");
$db->beginTransaction();
InventoryService::adjust($db, $vid2, 20, 'manual');
$db->commit();
$lookups = 0; $adj = null;
HttpClient::$fake = function (array $request) use (&$lookups, &$adj, $levelsReply) {
    $body = json_decode($request['body'], true); $query = $body['query'] ?? '';
    if ($reply = $levelsReply($query, $body['variables'] ?? [])) { return $reply; }
    if (str_contains($query, 'productVariants(')) { $lookups++; }
    if (str_contains($query, 'inventoryAdjustQuantities')) { $adj = $body['variables']['input']['changes']; return ['status' => 200, 'body' => json_encode(['data' => ['inventoryAdjustQuantities' => ['userErrors' => []]]])]; }
    return ['status' => 200, 'body' => json_encode(['data' => []])];
};
$pr = StockPush::flush($db);
check('stock of a no-SKU variant is sent by its stock item ID, without a SKU search', $lookups === 0 && ($adj[0]['inventoryItemId'] ?? '') === 'gid://shopify/InventoryItem/7002' && $adj[0]['delta'] === 20 && $pr['sent'] === 1, json_encode($pr));
HttpClient::$fake = null;
$db->exec('DELETE FROM integrations WHERE provider = \'shopify\'');
$db->exec('DELETE FROM stock_push');
StockPush::reset();


// ---------------------------------------------------------------- Products with more than 50 variants, location error hint

$pgCfg = $shopConfig + ['token' => 'shpat_abc', 'token_expires_at' => time() + 5000];
$vnode = fn (int $id) => ['node' => ['legacyResourceId' => (string) $id, 'sku' => '', 'price' => '10', 'inventoryQuantity' => 1, 'inventoryItem' => ['legacyResourceId' => (string) ($id + 1000)], 'selectedOptions' => [['name' => 'Size', 'value' => 'S' . $id]]]];
$pagedCalls = 0;
HttpClient::$fake = function (array $request) use ($vnode, &$pagedCalls) {
    if (str_contains($request['url'], 'oauth/access_token')) {
        return ['status' => 200, 'body' => json_encode(['access_token' => 'shpat_abc', 'expires_in' => 86399])];
    }
    $query = json_decode($request['body'], true)['query'] ?? '';
    if (str_contains($query, 'product(id')) {
        $pagedCalls++;
        return ['status' => 200, 'body' => json_encode(['data' => ['product' => ['variants' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'edges' => [$vnode(3), $vnode(4)]]]]])];
    }
    if (str_contains($query, 'products(first')) {
        return ['status' => 200, 'body' => json_encode(['data' => ['products' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'edges' => [['node' => [
            'id' => 'gid://shopify/Product/1', 'title' => 'Big product', 'handle' => 'big', 'description' => '', 'status' => 'ACTIVE', 'seo' => [],
            'variants' => ['pageInfo' => ['hasNextPage' => true, 'endCursor' => 'abc'], 'edges' => [$vnode(1), $vnode(2)]]]]]]]])];
    }
    if (str_contains($query, 'locations(')) {
        return ['status' => 200, 'body' => json_encode(['errors' => [['message' => 'Access denied for locations field. Required access: `read_locations` access scope.']]])];
    }
    return ['status' => 200, 'body' => json_encode(['data' => []])];
};
$bigClient = new ShopifyClient(0, $pgCfg);
$all = iterator_to_array($bigClient->fetchProducts(), false);
check('variants beyond the first page are fetched too', count($all) === 1 && count($all[0]['variants']) === 4 && $pagedCalls === 1 && $all[0]['truncated'] === false);
try {
    $bigClient->locationId();
    check('missing read_locations explains the fix', false);
} catch (RuntimeException $e) {
    check('missing read_locations explains the fix', str_contains($e->getMessage(), 'Stock location ID') && str_contains($e->getMessage(), 'read_locations'));
}
HttpClient::$fake = null;


// a stale token (made before scopes were added) is replaced once when Shopify says "access denied"
$staleCalls = 0; $tokenMints = 0;
HttpClient::$fake = function (array $request) use (&$staleCalls, &$tokenMints) {
    if (str_contains($request['url'], 'oauth/access_token')) {
        $tokenMints++;
        return ['status' => 200, 'body' => json_encode(['access_token' => 'shpat_new', 'expires_in' => 86399])];
    }
    $staleCalls++;
    if (in_array('X-Shopify-Access-Token: shpat_old', $request['headers'], true)) {
        return ['status' => 200, 'body' => json_encode(['errors' => [['message' => 'Access denied for locations field.']]])];
    }
    return ['status' => 200, 'body' => json_encode(['data' => ['locations' => ['edges' => [['node' => ['id' => 'gid://shopify/Location/5', 'name' => 'Shop', 'isActive' => true]]]]]])];
};
$staleClient = new ShopifyClient(0, $shopConfig + ['token' => 'shpat_old', 'token_expires_at' => time() + 5000]);
check('a stale token is renewed after "access denied" and the call then works', $staleClient->locationId() === 'gid://shopify/Location/5' && $tokenMints === 1 && $staleCalls === 2);
HttpClient::$fake = null;


// stock changed in Shopify between our read and write: read again and retry
$reads = 0; $writes = 0;
HttpClient::$fake = function (array $request) use (&$reads, &$writes) {
    $body = json_decode($request['body'], true); $query = $body['query'] ?? '';
    if (str_contains($query, 'nodes(ids')) {
        $reads++;
        return ['status' => 200, 'body' => json_encode(['data' => ['nodes' => [['id' => 'gid://shopify/InventoryItem/1', 'inventoryLevel' => ['quantities' => [['name' => 'available', 'quantity' => 10 + $reads]]]]]]])];
    }
    $writes++;
    $from = $body['variables']['input']['changes'][0]['changeFromQuantity'];
    $err  = $writes === 1 ? [['field' => ['x'], 'message' => 'Stale', 'code' => 'CHANGE_FROM_QUANTITY_STALE']] : [];
    return ['status' => 200, 'body' => json_encode(['data' => ['inventoryAdjustQuantities' => ['userErrors' => $err]]])];
};
$staleOk = true;
try {
    (new ShopifyClient(0, $shopConfig + ['token' => 'shpat_abc', 'token_expires_at' => time() + 5000]))->adjustInventory([['inventoryItemId' => 'gid://shopify/InventoryItem/1', 'locationId' => 'gid://shopify/Location/5', 'delta' => 4]], 'abc');
} catch (Throwable $e) { $staleOk = false; }
check('a stale quantity is re-read and the write is retried', $staleOk && $reads === 2 && $writes === 2);
HttpClient::$fake = null;


// ---------------------------------------------------------------- Product text push (OrderPilot -> Shopify)

$db->exec('DELETE FROM integrations WHERE provider = \'shopify\'');
$db->exec('DELETE FROM product_push');
ProductPush::reset();
$db->exec("INSERT INTO products (name, description, meta_title, meta_description) VALUES ('Push Romper', 'Soft romper.', 'Old title', 'Old description')");
$ppId = (int) $db->lastInsertId();
$ppBefore = ProductPush::snapshot($db, $ppId);
$db->prepare("UPDATE products SET meta_title = 'Changed while Shopify is not connected' WHERE id = ?")->execute([$ppId]);
ProductPush::queueIfChanged($db, $ppId, $ppBefore);
check('nothing is queued while Shopify is not connected', (int) scalar('SELECT COUNT(*) FROM product_push') === 0 && ProductPush::enabled() === false);

$db->prepare("INSERT INTO integrations (provider, label, config_encrypted) VALUES ('shopify', 'PP', ?)")->execute([Crypto::encrypt(json_encode($shopConfig + ['push_products' => 'on', 'token' => 'shpat_abc', 'token_expires_at' => time() + 5000]))]);
$ppInt = (int) $db->lastInsertId();
ProductPush::reset();
check('product push is on with Shopify connected', ProductPush::enabled() === true);

$ppBefore = ProductPush::snapshot($db, $ppId);
$db->prepare("UPDATE products SET meta_title = 'New meta title', meta_description = 'New meta description' WHERE id = ?")->execute([$ppId]);
ProductPush::queueIfChanged($db, $ppId, $ppBefore);
check('only the changed fields are queued', scalar('SELECT fields FROM product_push WHERE product_id = ?', [$ppId]) === 'seo_title,seo_description');
$unchanged = ProductPush::snapshot($db, $ppId);
ProductPush::queueIfChanged($db, $ppId, $unchanged);
check('an edit that changes nothing queues nothing more', scalar('SELECT fields FROM product_push WHERE product_id = ?', [$ppId]) === 'seo_title,seo_description');
$ppBefore = ProductPush::snapshot($db, $ppId);
$db->prepare("UPDATE products SET name = 'Push Romper Deluxe' WHERE id = ?")->execute([$ppId]);
ProductPush::queueIfChanged($db, $ppId, $ppBefore);
check('a second edit before sending is merged', scalar('SELECT fields FROM product_push WHERE product_id = ?', [$ppId]) === 'seo_title,seo_description,title');

// no Shopify link yet -> clear message
HttpClient::$fake = fn ($r) => ['status' => 200, 'body' => json_encode(['data' => []])];
$unlinked = ProductPush::flush($db);
check('an unlinked product explains what to do', $unlinked['failed'] === 1 && str_contains($unlinked['message'], 'Import from Shopify'), $unlinked['message']);

// linked through one of its variants -> product id found, stored, text sent
$db->prepare("INSERT INTO product_variants (product_id, sku, shopify_variant_id, price, stock) VALUES (?, 'PP-1', 4444, 10, 0)")->execute([$ppId]);
$sentProduct = null; $lookups = 0;
HttpClient::$fake = function (array $request) use (&$sentProduct, &$lookups) {
    $body = json_decode($request['body'], true); $query = $body['query'] ?? '';
    if (str_contains($query, 'productVariant(id')) { $lookups++; return ['status' => 200, 'body' => json_encode(['data' => ['productVariant' => ['product' => ['id' => 'gid://shopify/Product/777']]]])]; }
    if (str_contains($query, 'productUpdate')) { $sentProduct = $body['variables']['product']; return ['status' => 200, 'body' => json_encode(['data' => ['productUpdate' => ['product' => ['id' => 'x'], 'userErrors' => []]]])]; }
    return ['status' => 200, 'body' => json_encode(['data' => []])];
};
$okPush = ProductPush::flush($db, true);
check('the product is found through its variant and its id is stored', $okPush['sent'] === 1 && $lookups === 1 && (int) scalar('SELECT shopify_product_id FROM products WHERE id = ?', [$ppId]) === 777);
check('title and SEO are sent, description is not (it did not change)', $sentProduct['id'] === 'gid://shopify/Product/777' && $sentProduct['title'] === 'Push Romper Deluxe' && $sentProduct['seo']['title'] === 'New meta title' && $sentProduct['seo']['description'] === 'New meta description' && !isset($sentProduct['descriptionHtml']));
check('queue entry is marked sent', ProductPush::status($db)['pending'] === 0);

// description edit becomes safe HTML paragraphs; an emptied SEO box never wipes Shopify
$ppBefore = ProductPush::snapshot($db, $ppId);
$db->prepare("UPDATE products SET description = ?, meta_title = '' WHERE id = ?")->execute(["Line one <b>&</b>\nline two\n\nSecond paragraph", $ppId]);
ProductPush::queueIfChanged($db, $ppId, $ppBefore);
$sentProduct = null; $lookups = 0;
ProductPush::flush($db);
check('description is sent as escaped HTML paragraphs', $sentProduct['descriptionHtml'] === '<p>Line one &lt;b&gt;&amp;&lt;/b&gt;<br>line two</p><p>Second paragraph</p>', (string) ($sentProduct['descriptionHtml'] ?? ''));
check('a cleared meta title is not sent (never wipes Shopify) and the stored id is reused', !isset($sentProduct['seo']) && $lookups === 0);

// Shopify refuses -> error kept, retry works
$ppBefore = ProductPush::snapshot($db, $ppId);
$db->prepare("UPDATE products SET meta_description = 'Another description' WHERE id = ?")->execute([$ppId]);
ProductPush::queueIfChanged($db, $ppId, $ppBefore);
HttpClient::$fake = fn ($r) => ['status' => 200, 'body' => json_encode(['data' => ['productUpdate' => ['product' => null, 'userErrors' => [['field' => ['x'], 'message' => 'Title is too long']]]]])];
$bad = ProductPush::flush($db);
check('a refusal is kept with its reason', $bad['failed'] === 1 && str_contains((string) scalar('SELECT last_error FROM product_push WHERE product_id = ?', [$ppId]), 'Title is too long') && ProductPush::status($db)['pending'] === 1);
HttpClient::$fake = fn ($r) => ['status' => 200, 'body' => json_encode(['data' => ['productUpdate' => ['product' => ['id' => 'x'], 'userErrors' => []]]])];
check('Retry sends it', ProductPush::flush($db, true)['sent'] === 1 && ProductPush::status($db)['pending'] === 0);

// the importer remembers the Shopify product id and queues nothing
$db->exec('DELETE FROM product_push');
$impNode = ['id' => 'gid://shopify/Product/888', 'legacyResourceId' => '888', 'title' => 'Imported Thing', 'handle' => 'imported-thing', 'description' => '', 'status' => 'ACTIVE', 'seo' => ['title' => 'T', 'description' => 'D'],
    'variants' => ['pageInfo' => ['hasNextPage' => false], 'edges' => [['node' => ['legacyResourceId' => '8801', 'sku' => 'IMP-1', 'price' => '5', 'inventoryQuantity' => 1, 'inventoryItem' => ['legacyResourceId' => '8802'], 'selectedOptions' => []]]]]];
ProductImporter::fromStore($db, [ShopifyClient::normaliseProduct($impNode)], false);
check('import stores the Shopify product id and queues no push', (int) scalar("SELECT shopify_product_id FROM products WHERE name = 'Imported Thing'") === 888 && (int) scalar('SELECT COUNT(*) FROM product_push') === 0);

// the connection test now also wants write_products
check('write_products is one of the permissions that are checked', in_array('write_products', ShopifyClient::NEEDED_SCOPES, true));

// ---- Delhivery stages: the PHP rule and the SQL rule must agree, and match the Delhivery panel's words ----
$stageOrder = (int) scalar('SELECT id FROM orders ORDER BY id LIMIT 1');
$cases = [
    // [expected stage, status, status_code, shipped_at, delivered_at, rto_status, cancelled_at]
    ['ready',        'Manifested',          'X-UCI',  null, null, 'none', null],
    ['ready',        'Not Picked',          null,     null, null, 'none', null],
    ['pickup',       'Out for Pickup',      null,     null, null, 'none', null],
    ['pickup',       'Pickup Scheduled',    null,     null, null, 'none', null],
    ['transit',      'In Transit',          'UD',     '2026-12-01 10:00:00', null, 'none', null],
    ['transit',      'Reached at Destination Hub', null, '2026-12-01 10:00:00', null, 'none', null],
    ['out_delivery', 'Dispatched',          null,     '2026-12-01 10:00:00', null, 'none', null],
    ['out_delivery', 'Out for Delivery',    null,     '2026-12-01 10:00:00', null, 'none', null],
    ['failed',       'Pending',             'EOD-74', '2026-12-01 10:00:00', null, 'none', null],
    ['failed',       'Undelivered',         null,     '2026-12-01 10:00:00', null, 'none', null],
    ['delivered',    'Delivered',           'EOD-38', '2026-12-01 10:00:00', '2026-12-03 12:00:00', 'none', null],
    ['rto',          'RTO In Transit',      null,     '2026-12-01 10:00:00', null, 'in_transit', null],
    ['rto',          'Dispatched',          null,     '2026-12-01 10:00:00', null, 'initiated', null],
    ['rto_done',     'RTO Delivered',       null,     '2026-12-01 10:00:00', null, 'received', null],
    ['rto_done',     'RTO Delivered',       null,     '2026-12-01 10:00:00', null, 'in_transit', null],
    ['rto_done',     'RTO - Delivered',     null,     '2026-12-01 10:00:00', null, 'initiated', null],
    ['rto_done',     'Returned to Origin',  null,     '2026-12-01 10:00:00', null, 'in_transit', null],
    ['rto',          'RTO Out for Delivery', null,    '2026-12-01 10:00:00', null, 'in_transit', null],
    ['cancelled',    'Manifested',          null,     null, null, 'none', '2026-12-02 09:00:00'],
];
$stageOk = true; $stageDetail = '';
foreach ($cases as [$want, $status, $code, $shipped, $delivered, $rto, $cancelled]) {
    $db->prepare('INSERT INTO shipments (order_id, awb_number, status, status_code, shipped_at, delivered_at, rto_status, cancelled_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([$stageOrder, 'STG' . random_int(100000, 999999), $status, $code, $shipped, $delivered, $rto, $cancelled]);
    $sid  = (int) $db->lastInsertId();
    $row  = $db->query('SELECT * FROM shipments WHERE id = ' . $sid)->fetch();
    $php  = ShipmentService::stage($row);
    $sql  = (string) scalar('SELECT ' . ShipmentService::stageCase('s') . ' FROM shipments s WHERE s.id = ?', [$sid]);
    if ($php !== $want || $sql !== $want) { $stageOk = false; $stageDetail .= " [$status: want $want, php $php, sql $sql]"; }
}
check('every Delhivery status lands in the right stage, in PHP and in SQL' . $stageDetail, $stageOk);
$db->exec("DELETE FROM shipments WHERE awb_number LIKE 'STG%'");

// ---- Delhivery One account API: sign in, open the MCP session, list tools, call one ----
Integrations::save(null, 'delhivery_one', 'Delhivery One', ['auth_url' => 'https://auth.example.com', 'realm' => 'acme', 'client_id' => 'cid', 'client_secret' => 'sec', 'mcp_url' => 'https://mcp.example.com/mcp'], true);
$d1Id = (int) scalar("SELECT id FROM integrations WHERE provider = 'delhivery_one' ORDER BY id DESC LIMIT 1");
$d1Seen = [];
HttpClient::$fake = function (array $r) use (&$d1Seen) {
    $body = json_decode((string) $r['body'], true) ?: [];
    if (str_contains($r['url'], 'openid-connect/token')) {
        $d1Seen['tokenUrl'] = $r['url']; parse_str((string) $r['body'], $form); $d1Seen['grant'] = $form['grant_type'] ?? '';
        return ['status' => 200, 'body' => json_encode(['access_token' => 'tok123', 'expires_in' => 300])];
    }
    $d1Seen['auth'][] = implode('|', preg_grep('/^authorization:/i', $r['headers'])); $d1Seen['accepts'][] = count(preg_grep('/^accept:/i', $r['headers']));
    return match ($body['method'] ?? '') {
        'initialize'                => ['status' => 200, 'headers' => ['mcp-session-id' => 'sess9'], 'body' => json_encode(['jsonrpc' => '2.0', 'id' => $body['id'], 'result' => ['protocolVersion' => '2025-03-26']])],
        'notifications/initialized' => ['status' => 202, 'body' => ''],
        'tools/list'                => ['status' => 200, 'body' => "event: message\ndata: " . json_encode(['jsonrpc' => '2.0', 'id' => $body['id'], 'result' => ['tools' => [
                                          ['name' => 'shipment-search', 'description' => 'Search shipments', 'inputSchema' => ['type' => 'object', 'properties' => ['status' => ['type' => 'string']], 'required' => []]],
                                          ['name' => 'list-exceptions', 'description' => 'NDR list', 'inputSchema' => ['type' => 'object']]]]]) . "\n\n"],
        'tools/call'                => ['status' => 200, 'body' => json_encode(['jsonrpc' => '2.0', 'id' => $body['id'], 'result' => ['content' => [['type' => 'text', 'text' => '{"shipments":[{"awb":"123"}]}']]]])],
        default                     => ['status' => 400, 'body' => 'bad'],
    };
};
[$d1Ok, $d1Msg] = (new DelhiveryOneClient($d1Id))->testConnection();
check('Delhivery One signs in with client credentials at the realm address', ($d1Seen['tokenUrl'] ?? '') === 'https://auth.example.com/realms/acme/protocol/openid-connect/token' && $d1Seen['grant'] === 'client_credentials');
check('Delhivery One lists its tools (also from a one-event stream) and says their names', $d1Ok && str_contains($d1Msg, 'shipment-search') && str_contains($d1Msg, 'list-exceptions'), $d1Msg);
check('the token is sent as a Bearer and only one Accept header goes out', in_array('Authorization: Bearer tok123', $d1Seen['auth'] ?? [], true) && max($d1Seen['accepts']) === 1);
$d1Call = (new DelhiveryOneClient($d1Id))->call('shipment-search', ['status' => 'RTO']);
check('a tool call returns its JSON answer', ($d1Call['shipments'][0]['awb'] ?? '') === '123');

// ---- Delhivery One shipment sync: status mapping, matching by order number, no invented orders ----
$map = fn (array $r) => DelhiveryOneSync::tracking($r + ['awb_number' => 'A1']);
check('READY_TO_SHIP / Manifested stays "ready"', $map(['shipment_status' => 'READY_TO_SHIP', 'unmapped_shipment_status' => 'Manifested', 'package_status_type' => 'UD'])['status'] === 'Manifested');
check('DELIVERED becomes a DL scan at the delivered time', ($t = $map(['shipment_status' => 'DELIVERED', 'unmapped_shipment_status' => 'Delivered', 'delivered_date' => 1782000000000, 'updated_at' => 1782100000000]))['type'] === 'DL' && $t['at'] === date('Y-m-d H:i:s', 1782000000));
check('an RTO status becomes an RT scan', $map(['shipment_status' => 'SHIPPED', 'unmapped_shipment_status' => 'RTO In Transit', 'package_status_type' => 'UD'])['type'] === 'RT');
check('CANCELLED becomes a CN scan', $map(['shipment_status' => 'CANCELLED'])['type'] === 'CN');

$d1Order = (int) scalar('SELECT id FROM orders ORDER BY id LIMIT 1');
$db->prepare('DELETE FROM shipments WHERE order_id = ?')->execute([$d1Order]);
$db->prepare("UPDATE orders SET external_ref = 'BZ_T9', status = 'pending' WHERE id = ?")->execute([$d1Order]);
$rowOk = ['awb_number' => 'D1AWB1', 'order_number' => 'BZ_T9', 'shipment_status' => 'SHIPPED', 'unmapped_shipment_status' => 'In Transit', 'package_status_type' => 'UD', 'nsl_code' => 'X-PPOM', 'destination' => 'Ludhiana', 'updated_at' => 1782000000000, 'last_update' => 'Arrived at hub'];
check('a new Delhivery shipment is created for the matching order', DelhiveryOneSync::apply($db, 1, $rowOk) === 'created' && scalar('SELECT COUNT(*) FROM shipments WHERE awb_number = ?', ['D1AWB1']) == 1);
$d1Ship = $db->query("SELECT * FROM shipments WHERE awb_number = 'D1AWB1'")->fetch();
check('it lands in the In transit stage and the order is shipped', ShipmentService::stage($d1Ship) === 'transit' && scalar('SELECT status FROM orders WHERE id = ?', [$d1Order]) === 'shipped');
$db->prepare('DELETE FROM shipments WHERE awb_number = ?')->execute(['D1AWB1']);
check('an order id with a -A reship suffix finds the plain order', DelhiveryOneSync::apply($db, 1, ['awb_number' => 'D1AWBA', 'order_number' => 'BZ_T9-A'] + $rowOk) === 'created' && (int) scalar('SELECT order_id FROM shipments WHERE awb_number = ?', ['D1AWBA']) === $d1Order);
check('an unknown order id is still unmatched', DelhiveryOneSync::apply($db, 1, ['awb_number' => 'D1AWBZ', 'order_number' => 'BZ_NOPE-A'] + $rowOk) === 'unmatched');
$db->prepare('DELETE FROM shipments WHERE awb_number = ?')->execute(['D1AWBA']);
$db->prepare("INSERT INTO shipments (order_id, integration_id, courier, awb_number, status) VALUES (?, 1, 'delhivery', 'D1AWB1', 'Manifested')")->execute([$d1Order]);
check('the same AWB again only updates', DelhiveryOneSync::apply($db, 1, $rowOk + []) === 'updated' && scalar('SELECT COUNT(*) FROM shipments WHERE awb_number = ?', ['D1AWB1']) == 1);
$delivered = array_merge($rowOk, ['shipment_status' => 'DELIVERED', 'unmapped_shipment_status' => 'Delivered', 'delivered_date' => 1782200000000]);
DelhiveryOneSync::apply($db, 1, $delivered);
check('delivered moves the order to delivered and the stage to Delivered', scalar('SELECT status FROM orders WHERE id = ?', [$d1Order]) === 'delivered' && ShipmentService::stage($db->query("SELECT * FROM shipments WHERE awb_number = 'D1AWB1'")->fetch()) === 'delivered');
$db->prepare('DELETE FROM payments WHERE order_id = ?')->execute([$d1Order]);
$db->prepare("INSERT INTO payments (order_id, method, status, amount) VALUES (?, 'prepaid', 'pending', 100)")->execute([$d1Order]);
DelhiveryOneSync::apply($db, 1, array_merge($rowOk, ['payment_mode' => 'COD']));
check('Delhivery saying COD fixes an unpaid prepaid payment', scalar('SELECT method FROM payments WHERE order_id = ?', [$d1Order]) === 'cod');
check('a shipment whose order is not here is reported, not invented', DelhiveryOneSync::apply($db, 1, ['awb_number' => 'D1AWB2', 'order_number' => 'NOPE-1', 'shipment_status' => 'SHIPPED']) === 'unmatched' && scalar('SELECT COUNT(*) FROM shipments WHERE awb_number = ?', ['D1AWB2']) == 0);
$db->prepare('DELETE FROM shipments WHERE order_id = ?')->execute([$d1Order]);
$db->prepare('UPDATE orders SET external_ref = NULL WHERE id = ?')->execute([$d1Order]);

// the whole run: pages through shipment-search and sends the client id and the date filter
$db->exec("DELETE FROM integrations WHERE provider = 'delhivery_one'");
Integrations::save(null, 'delhivery_one', 'Delhivery One', ['auth_url' => 'https://auth.example.com', 'realm' => 'acme', 'client_id' => 'cid', 'client_secret' => 'sec', 'client_cms' => 'cms::client::abc', 'mcp_url' => 'https://mcp.example.com/mcp'], true);
$db->prepare("UPDATE orders SET external_ref = 'BZ_T9', status = 'pending' WHERE id = ?")->execute([$d1Order]);
$d1Args = null;
HttpClient::$fake = function (array $r) use (&$d1Args, &$d1Headers, $rowOk) {
    $body = json_decode((string) $r['body'], true) ?: [];
    if (str_contains($r['url'], 'openid-connect/token')) { return ['status' => 200, 'body' => json_encode(['access_token' => 't', 'expires_in' => 300])]; }
    return match ($body['method'] ?? '') {
        'initialize'                => ['status' => 200, 'body' => json_encode(['jsonrpc' => '2.0', 'id' => $body['id'], 'result' => []])],
        'notifications/initialized' => ['status' => 202, 'body' => ''],
        'tools/call'                => (function () use ($body, &$d1Args, &$d1Headers, $rowOk, $r) { $d1Args = $body['params']['arguments']; $d1Headers = $r['headers']; return ['status' => 200, 'body' => json_encode(['jsonrpc' => '2.0', 'id' => $body['id'], 'result' => ['structuredContent' => ['results' => [$rowOk, ['awb_number' => 'D1AWB3', 'order_number' => 'GHOST', 'shipment_status' => 'SHIPPED']]]]])]; })(),
        default                     => ['status' => 400, 'body' => 'bad'],
    };
};
$runOut = DelhiveryOneSync::run($db, 30);
check('the run reads, creates and lists what has no order', $runOut['fetched'] === 2 && $runOut['created'] === 1 && $runOut['unmatched'] === ['GHOST'], json_encode($runOut));
check('it sends FORWARD only, flat date filters and the client id only as a header', !isset($d1Args['x-hq-client-id']) && !isset($d1Args['sorting']) && !isset($d1Args['range_updated_at']) && $d1Args['filter_shipment_type'] === ['FORWARD'] && $d1Args['range_updated_at_op'] === 'GTE' && $d1Args['range_dispatch_count_value'] === 0 && $d1Args['field'] === 'updated_at' && $d1Args['page'] === 1 && in_array('x-hq-client-id: cms::client::abc', $d1Headers ?? [], true));
$trk = DelhiveryOneSync::refreshAwbs($db, ['D1AWB1', 'NOTHERE']);
check('Track looks single AWBs up in Delhivery One and reports unknown ones', $trk['checked'] === 1 && $trk['notFound'] === ['NOTHERE'] && ($d1Args['search_term'] ?? '') === 'NOTHERE' && count($trk['lines']) === 1, json_encode($trk));
check('the old tracking refresh leaves Delhivery One shipments alone', !str_contains(json_encode(ShipmentService::refresh($db)), 'D1AWB1'));
$db->prepare('DELETE FROM shipments WHERE order_id = ?')->execute([$d1Order]);
$db->prepare('UPDATE orders SET external_ref = NULL WHERE id = ?')->execute([$d1Order]);
$db->exec("DELETE FROM integrations WHERE provider = 'delhivery_one'");

// ---- Automatic sync ----
$stampFile = ROOT_PATH . '/storage/logs/autosync.stamp';
@unlink($stampFile);
check('auto sync is due when it never ran', AutoSync::due());
$db->exec("DELETE FROM integrations");
check('auto sync knows when nothing is connected', !AutoSync::hasConnections());
$autoRun = AutoSync::run($db);
check('auto sync runs and reports', $autoRun['ran'] === true && $autoRun['new'] === 0, json_encode($autoRun));
check('auto sync is not due right after a run', !AutoSync::due());
touch($stampFile, time() - AutoSync::EVERY - 5);
check('auto sync is due again after the wait', AutoSync::due());
// A second connection holds the lock, as another browser tab's sync would: this run must step aside
$other = new PDO(sprintf('mysql:host=%s;dbname=%s', env('DB_HOST', '127.0.0.1'), env('DB_NAME', 'orderpilot')), env('DB_USER', 'root'), env('DB_PASS', ''));
$other->query("SELECT GET_LOCK('orderpilot_autosync', 0)");
$busy = AutoSync::run($db);
check('auto sync steps aside while another sync is running', $busy['ran'] === false && !empty($busy['busy']), json_encode($busy));
$other->query("DO RELEASE_LOCK('orderpilot_autosync')");
check('auto sync runs again once the lock is free', AutoSync::run($db)['ran'] === true);
@unlink($stampFile);

HttpClient::$fake = null;
$db->exec('DELETE FROM integrations WHERE provider = \'shopify\'');
$db->exec('DELETE FROM product_push');
ProductPush::reset();

// ---- Page sizes and "select all pages" ----
$_GET = ['per' => '75']; check('page size 75 is accepted', perPage() === 75);
$_GET = ['per' => '30']; check('an unknown page size falls back to 25', perPage() === 25);
$_GET = []; check('no page size means 25', perPage() === 25 && keepPer() === '');
$_GET = ['per' => '50']; check('filter forms keep the chosen page size', str_contains(keepPer(), 'value="50"'));
$_GET = [];
$eligibleOrders = (int) scalar("SELECT COUNT(*) FROM orders o WHERE o.status IN ('pending','confirmed','packed') AND NOT EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.cancelled_at IS NULL AND s.delivered_at IS NULL AND s.rto_status = 'none')");
check('select-all-pages finds exactly the orders that can still be shipped', count((new OrderController())->shippableIds(100000)) === $eligibleOrders);
$_GET = ['status' => 'cancelled'];
check('select-all-pages respects the filter and never offers cancelled orders', (new OrderController())->shippableIds(100) === []);
$_GET = [];

// ---- Dashboard figures ----
$db->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['payments', 'refunds', 'order_items', 'shipments', 'ndr_cases', 'cod_remittances', 'stock_movements', 'orders', 'integrations'] as $t) { $db->exec("DELETE FROM $t"); }
$db->exec('SET FOREIGN_KEY_CHECKS = 1');
$cust = (int) scalar('SELECT id FROM customers LIMIT 1');
$db->exec("INSERT INTO integrations (id, provider, label, config_encrypted) VALUES (901, 'shopify', 'Brand A', 'x'), (902, 'shopify', 'Brand B', 'x')");
$mk = function (string $no, ?int $brand, string $status, float $total, string $when, string $method) use ($db, $cust): int {
    $db->prepare("INSERT INTO orders (order_number, customer_id, integration_id, source, status, shipping_name, shipping_phone, shipping_address, shipping_city, shipping_state, shipping_pincode, total, created_at)
                  VALUES (?, ?, ?, 'manual', ?, 'N', '9999999999', 'A', 'C', 'S', '141001', ?, ?)")->execute([$no, $cust, $brand, $status, $total, $when]);
    $id = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO payments (order_id, method, status, amount, paid_at) VALUES (?, ?, 'paid', ?, NOW())")->execute([$id, $method, $total]);

    return $id;
};
$d = fn (int $daysAgo) => date('Y-m-d 12:00:00', strtotime("-$daysAgo days"));
$a1 = $mk('D-1', 901, 'delivered', 1000, $d(1), 'prepaid');
$a2 = $mk('D-2', 901, 'pending', 500, $d(2), 'cod');
$mk('D-3', 902, 'cancelled', 300, $d(3), 'prepaid');
$mk('D-4', 902, 'delivered', 200, $d(40), 'cod');         // outside a 30 day window
$mk('D-5', null, 'packed', 100, $d(0), 'cod');            // manual order
$db->prepare("INSERT INTO refunds (order_id, amount, refunded_at) VALUES (?, 250, NOW())")->execute([$a1]);

$_SESSION = [];
$all = DashboardService::build($db, ['range' => '30d']);
check('dashboard: orders in the last 30 days exclude the old one', $all['kpi']['orders']['value'] === 4, (string) $all['kpi']['orders']['value']);
check('dashboard: net revenue = sales (not cancelled) minus refunds', abs($all['kpi']['revenue']['value'] - (1000 + 500 + 100 - 250)) < 0.01, (string) $all['kpi']['revenue']['value']);
check('dashboard: pending dispatch counts pending, confirmed and packed', $all['kpi']['pending']['value'] === 2);
check('dashboard: the chart series add up to the KPI figures',
    array_sum($all['series']['orders']) === $all['kpi']['orders']['value'] && abs(array_sum($all['series']['revenue']) - $all['kpi']['revenue']['value']) < 0.01);
check('dashboard: 30 daily buckets, none skipped', count($all['series']['labels']) === 30 && $all['range']['group'] === 'day');
check('dashboard: previous period is the 30 days before, with its own order', $all['kpi']['orders']['prev'] === 1 && $all['range']['prevTo'] === date('Y-m-d', strtotime('-30 days')));
check('dashboard: COD and prepaid split ignores cancelled orders', array_sum($all['series']['cod']) === 2 && array_sum($all['series']['prepaid']) === 1);

$brandA = DashboardService::build($db, ['range' => '30d', 'brand' => 901]);
check('dashboard: brand filter keeps only that brand', $brandA['kpi']['orders']['value'] === 2 && abs($brandA['kpi']['revenue']['value'] - 1250) < 0.01);
$manual = DashboardService::build($db, ['range' => '30d', 'brand' => -1]);
check('dashboard: manual orders are their own brand', $manual['kpi']['orders']['value'] === 1);
check('dashboard: brand list offers each store and manual orders', array_column($all['brands'], 'label') === ['All brands', 'Brand A', 'Brand B', 'Manual orders']);

$everything = DashboardService::build($db, ['range' => 'all']);
check('dashboard: all time counts every order and has nothing to compare with', $everything['kpi']['orders']['value'] === 5 && $everything['kpi']['orders']['prev'] === null);
$today = DashboardService::build($db, ['range' => 'today']);
check('dashboard: today shows only today\'s order', $today['kpi']['orders']['value'] === 1);
$custom = DashboardService::build($db, ['range' => 'custom', 'from' => date('Y-m-d', strtotime('-2 days')), 'to' => date('Y-m-d', strtotime('-3 days'))]);
check('dashboard: a custom range typed backwards is swapped, not rejected', $custom['range']['days'] === 2 && $custom['kpi']['orders']['value'] === 2);
check('dashboard: nonsense input falls back to 30 days', DashboardService::build($db, ['range' => 'zzz', 'group' => 'zzz', 'brand' => 'x'])['range']['preset'] === '30d');
$weekly = DashboardService::build($db, ['range' => '30d', 'group' => 'week']);
check('dashboard: weekly grouping keeps the same totals', array_sum($weekly['series']['orders']) === 4 && count($weekly['series']['labels']) <= 6);

$db->prepare("INSERT INTO shipments (order_id, awb_number, status, status_type, shipped_at, delivered_at, last_scan_at) VALUES (?, 'DASH1', 'Delivered', 'DL', NOW(), NOW(), NOW())")->execute([$a1]);
$db->prepare("INSERT INTO shipments (order_id, awb_number, status, status_type, shipped_at, last_scan_at) VALUES (?, 'DASH2', 'In Transit', 'UD', NOW(), NOW())")->execute([$a2]);
$ship = DashboardService::build($db, ['range' => '7d']);
$byKey = array_column($ship['shipments']['parts'], 'value', 'key');
check('dashboard: shipment slices use the same stages as the Shipments page', ($byKey['delivered'] ?? 0) === 1 && ($byKey['transit'] ?? 0) === 1 && ($byKey['pending'] ?? 0) === 2);
check('dashboard: a slice links to the matching Shipments filter', str_starts_with(array_column($ship['shipments']['parts'], 'link', 'key')['delivered'], '/shipments?filter=delivered&from='));

$db->prepare("INSERT INTO cod_remittances (awb_number, order_id, amount, remitted_on, match_status) VALUES ('DASH2', ?, 500, CURDATE(), 'matched'), ('NOPE', NULL, 40, CURDATE(), 'unknown_awb')")->execute([$a2]);
$fin = DashboardService::build($db, ['range' => '30d'])['finance'];
check('dashboard: COD remitted counts only matched money', abs($fin['codRemitted'] - 500) < 0.01 && $fin['reconciliation']['matched'] === 1 && $fin['reconciliation']['unknown'] === 1);
$db->prepare("UPDATE orders SET shipping_state = 'punjab' WHERE id = ?")->execute([$a1]);
$db->prepare("UPDATE orders SET shipping_state = ' PUNJAB ', status = 'returned', rto_at = NOW() WHERE id = ?")->execute([$a2]);
$geo = DashboardService::build($db, ['range' => '30d'])['states'];
check('dashboard: states are merged whatever the spelling, and RTO is counted per state', ($geo['top'][0]['state'] ?? '') === 'Punjab' && $geo['top'][0]['orders'] === 2 && ($geo['rto'][0]['rto'] ?? 0) === 1 && ($geo['rto'][0]['rate'] ?? 0) == 50.0);
$fb = DashboardService::build($db, ['range' => '30d', 'brand' => 902])['finance'];
check('dashboard: finance respects the brand filter', $fb['codRemitted'] == 0 && $fb['reconciliation']['unknown'] === 0);
check('dashboard: activity feed is newest first and links somewhere', ($feed = $ship['activity']) && $feed === array_values($feed) && $feed[0]['link'] !== '' && array_column($feed, 'ts') === (function ($t) { rsort($t); return $t; })(array_column($feed, 'ts')));
check('dashboard: the page data is valid JSON for the browser', json_decode(json_encode($ship, JSON_UNESCAPED_SLASHES), true) !== null);

// ---- Remittance CSV: Delhivery's own column names ----
$tmp = tempnam(sys_get_temp_dir(), 'rem');
file_put_contents($tmp, "Waybill,COD Amount,Remittance Date,Transaction ID\n59756010030796,539.10,2026-12-22,AXIS1\n");
[$remRows, $remErr] = csvRead(['name' => 'r.csv', 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => UPLOAD_ERR_OK], ['awb', 'amount'], 2000, [
    'awb' => ['waybill'], 'amount' => ['cod amount'], 'utr' => ['transaction id'], 'date' => ['remittance date'],
]);
$remRow = $remRows ? reset($remRows) : [];
check('remittance csv: Delhivery column names are understood', $remErr === '' && ($remRow['awb'] ?? '') === '59756010030796' && ($remRow['amount'] ?? '') === '539.10' && ($remRow['utr'] ?? '') === 'AXIS1' && ($remRow['date'] ?? '') === '2026-12-22');
unlink($tmp);

// ---- R2 storage: Signature V4 checked against Amazon's own published examples ----
$empty = hash('sha256', '');
$v1 = R2Storage::sign('GET', '/test.txt', [], [
    'host' => 'examplebucket.s3.amazonaws.com', 'range' => 'bytes=0-9', 'x-amz-content-sha256' => $empty, 'x-amz-date' => '20130524T000000Z',
], $empty, 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1', 's3', '20130524T000000Z');
check('R2 signing matches the AWS header-signed example', $v1['signature'] === 'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41');
$v2 = R2Storage::sign('GET', '/test.txt', [
    'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256', 'X-Amz-Credential' => 'AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request',
    'X-Amz-Date' => '20130524T000000Z', 'X-Amz-Expires' => '86400', 'X-Amz-SignedHeaders' => 'host',
], ['host' => 'examplebucket.s3.amazonaws.com'], 'UNSIGNED-PAYLOAD', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1', 's3', '20130524T000000Z');
check('R2 signing matches the AWS signed-link example', $v2['signature'] === 'aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404');
$r2 = new R2Storage(['account_id' => str_repeat('a', 32), 'access_key_id' => 'K', 'secret_access_key' => 'S', 'bucket' => 'orderpilot-pim-assets']);
$link = $r2->presignGet('products/1/a_b.jpg', 60);
check('R2 signed link is for the right host and bucket and holds no secret', str_starts_with($link, 'https://' . str_repeat('a', 32) . '.r2.cloudflarestorage.com/orderpilot-pim-assets/products/1/a_b.jpg?') && !str_contains($link, 'S&') && str_contains($link, 'X-Amz-Signature='));
$badKeys = 0;
foreach (['../x', 'a//b', '/abs', 'a/../b', ''] as $bad) { try { $r2->presignGet($bad); } catch (InvalidArgumentException $e) { $badKeys++; } }
check('R2 refuses storage keys that could leave the bucket', $badKeys === 5);
$badAccount = false; try { new R2Storage(['account_id' => 'nope', 'access_key_id' => 'K', 'secret_access_key' => 'S', 'bucket' => 'b-ucket']); } catch (RuntimeException $e) { $badAccount = true; }
check('R2 refuses a malformed account id', $badAccount);

// ---- Data check and repair ----
$db->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['payments', 'refunds', 'order_items', 'shipments', 'ndr_cases', 'cod_remittances', 'stock_movements', 'orders'] as $t) { $db->exec("DELETE FROM $t"); }
$db->exec('SET FOREIGN_KEY_CHECKS = 1');
$mk2 = function (string $no, string $source, string $status, string $method, string $pay, ?string $ref = null, float $total = 800) use ($db, $cust): int {
    $db->prepare("INSERT INTO orders (order_number, customer_id, integration_id, source, external_ref, status, shipping_name, shipping_phone, shipping_address, shipping_city, shipping_state, shipping_pincode, total)
                  VALUES (?, ?, 901, ?, ?, ?, 'N', '9999999999', 'A', 'C', 'S', '141001', ?)")->execute([$no, $cust, $source, $ref, $status, $total]);
    $id = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO payments (order_id, method, status, amount) VALUES (?, ?, ?, ?)')->execute([$id, $method, $pay, $total]);

    return $id;
};
$shp = fn (int $order, string $awb, array $cols) => $db->prepare('INSERT INTO shipments (order_id, awb_number, status, ' . implode(',', array_keys($cols)) . ') VALUES (?, ?, ?, ' . implode(',', array_fill(0, count($cols), '?')) . ')')
    ->execute(array_merge([$order, $awb, 'x'], array_values($cols)));

$wrong   = $mk2('OP-2001', 'shopify', 'shipped', 'prepaid', 'pending', 'BZ_1');       // really COD, number not aligned
$realPre = $mk2('BZ_2', 'shopify', 'pending', 'prepaid', 'paid', 'BZ_2');              // genuine prepaid: must stay prepaid
$manual  = $mk2('M-3', 'manual', 'pending', 'prepaid', 'pending');                    // manual prepaid pending is legitimate
$deliv   = $mk2('BZ_4', 'shopify', 'delivered', 'cod', 'pending', 'BZ_4');            // delivered, cash not marked collected
$late    = $mk2('BZ_5', 'shopify', 'shipped', 'cod', 'pending', 'BZ_5');              // courier says delivered, order says shipped
$rtoo    = $mk2('BZ_6', 'shopify', 'shipped', 'cod', 'pending', 'BZ_6');              // courier says returning
$shp($late, 'FIX1', ['shipped_at' => '2026-12-01 10:00:00', 'delivered_at' => '2026-12-04 15:00:00']);
$shp($rtoo, 'FIX2', ['shipped_at' => '2026-12-01 10:00:00', 'rto_status' => 'in_transit', 'last_scan_at' => '2026-12-05 09:00:00']);
$shp($deliv, 'FIX3', ['shipped_at' => '2026-12-01 10:00:00', 'delivered_at' => '2026-12-03 11:00:00']);

$scan = DataHealth::scan($db);
check('data check: finds the COD order saved as prepaid, not genuine or manual prepaid', $scan['cod_as_prepaid']['count'] === 1 && $scan['cod_as_prepaid']['samples'] === ['OP-2001']);
check('data check: finds delivered COD not collected, courier delivered, courier returning',
    $scan['cod_delivered_unpaid']['count'] === 1 && $scan['delivered_not_synced']['count'] === 1 && $scan['rto_not_synced']['count'] === 1);
check('data check: finds missing dates and un-aligned numbers', $scan['dates_missing']['count'] === 1 && $scan['numbers_not_aligned']['count'] === 1);

$done = DataHealth::repair($db);
$pay = fn (int $id) => $db->query("SELECT CONCAT(method, '/', status) FROM payments WHERE order_id = $id")->fetchColumn();
$ord = fn (int $id) => $db->query("SELECT status FROM orders WHERE id = $id")->fetchColumn();
check('repair: the COD order is now COD', $pay($wrong) === 'cod/pending', $pay($wrong));
check('repair: genuine and manual prepaid are untouched', $pay($realPre) === 'prepaid/paid' && $pay($manual) === 'prepaid/pending');
check('repair: delivered COD is marked collected, with a date', $pay($deliv) === 'cod/paid' && $db->query("SELECT paid_at IS NOT NULL FROM payments WHERE order_id = $deliv")->fetchColumn() == 1);
check('repair: the courier-delivered order is delivered, COD collected, dates set',
    $ord($late) === 'delivered' && $pay($late) === 'cod/paid' && $db->query("SELECT delivered_at FROM orders WHERE id = $late")->fetchColumn() === '2026-12-04 15:00:00');
check('repair: the returning parcel makes the order returned, with its RTO date', $ord($rtoo) === 'returned' && $db->query("SELECT rto_at FROM orders WHERE id = $rtoo")->fetchColumn() === '2026-12-05 09:00:00');
check('repair: store number replaces the OP- number', $db->query("SELECT order_number FROM orders WHERE id = $wrong")->fetchColumn() === 'BZ_1');
check('repair: the missing delivered date comes from the shipment', $db->query("SELECT delivered_at FROM orders WHERE id = $deliv")->fetchColumn() === '2026-12-03 11:00:00');
$again = DataHealth::scan($db);
check('data check: after the repair every safe check is clean, and running it twice changes nothing',
    array_sum(array_map(fn ($c) => $c['safe'] ? $c['count'] : 0, $again)) === 0 && DataHealth::repair($db) === []);
$mk2('BZ_7', 'shopify', 'pending', 'cod', 'pending', 'BZ_7', 500);
$db->exec('UPDATE payments SET amount = 100 WHERE order_id = ' . (int) $db->lastInsertId());
$_GET = ['status' => 'dispatch'];
check('orders: the "waiting to ship" filter matches the dashboard pending-dispatch count',
    count((new OrderController())->shippableIds(1000)) === (int) $db->query("SELECT COUNT(*) FROM orders o WHERE o.status IN ('pending','confirmed','packed') AND NOT EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.cancelled_at IS NULL AND s.delivered_at IS NULL AND s.rto_status = 'none')")->fetchColumn());
$_GET = [];
check('data check: reports (but does not change) a COD amount that differs from the total', DataHealth::scan($db)['cod_amount_mismatch']['count'] === 1);

// ---------------------------------------------------------------- PIM: read-only shared catalogue

$pim = new PimCatalogue($db);
$beforePim = $pim->summary();
$db->beginTransaction();
try {
    $db->exec("INSERT INTO products (name, description, meta_title, meta_description, shopify_product_id)
               VALUES ('PIM test complete', 'Description', 'SEO title', 'SEO description', 123456789)");
    $pimComplete = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO product_variants (product_id, sku, size, colour, price, stock)
                  VALUES (?, 'PIM-TEST-SKU', 'S', 'Blue', 299, 9)")->execute([$pimComplete]);
    $db->exec("INSERT INTO products (name, description, meta_title, meta_description, is_active)
               VALUES ('PIM test incomplete', ' ', '', NULL, 0)");
    $pimIncomplete = (int) $db->lastInsertId();

    $afterPim = $pim->summary();
    check('pim: counts shared products and variants', $afterPim['total'] === $beforePim['total'] + 2 && $afterPim['variants'] === $beforePim['variants'] + 1);
    check('pim: finds content and variant gaps',
        $afterPim['complete'] === $beforePim['complete'] + 1 &&
        $afterPim['missing_description'] === $beforePim['missing_description'] + 1 &&
        $afterPim['missing_seo'] === $beforePim['missing_seo'] + 1 &&
        $afterPim['missing_variants'] === $beforePim['missing_variants'] + 1 &&
        $afterPim['unmapped'] === $beforePim['unmapped'] + 1);

    $matches = $pim->products('PIM-TEST-SKU', '', 25, 1);
    check('pim: finds product by variant SKU', $matches['total'] === 1 && (int) $matches['rows'][0]['id'] === $pimComplete);
    $matches = $pim->products('PIM test', 'missing-seo', 25, 1);
    check('pim: data checks link to actual matching records', $matches['total'] === 1 && (int) $matches['rows'][0]['id'] === $pimIncomplete);
    check('pim: active filter excludes inactive product', $pim->products('PIM test', 'active', 25, 1)['total'] === 1);
    $matches = $pim->products('PIM test', '', 1, 10);
    check('pim: page number clamped', $matches['pages'] === 2 && $matches['page'] === 2 && count($matches['rows']) === 1);
    check('pim: unknown product returns null', $pim->product(0) === null);
    check('pim: product detail uses same identity', $pim->product($pimComplete)['name'] === 'PIM test complete');
    check('pim: variants stay linked to product', $pim->variants('', $pimComplete, 25, 1)['total'] === 1);
    check('pim: size and colour summaries exist', isset($pim->attributes()['Size'], $pim->attributes()['Colour']));
    check('pim: channel and sync queries use existing tables', is_array($pim->channels()) && is_array($pim->sync()));
    check('pim: activity returns rows', is_array($pim->activity()));
    $export = iterator_to_array($pim->exportRows(), false);
    check('pim: export includes the shared SKU', count(array_filter($export, fn ($row) => $row[8] === 'PIM-TEST-SKU')) === 1);

    // Flipkart and Amazon: per-company connections, read-only listing checks
    [$fkId, $fkError] = Integrations::save(null, 'flipkart', '', ['company' => 'aggarwal', 'app_id' => 'app', 'app_secret' => 'fk-secret-value'], true);
    check('marketplace: flipkart connection saves with company label', $fkError === '' && Integrations::row($fkId)['label'] === 'Flipkart - Aggarwal');
    check('marketplace: one active connection per company', Integrations::save(null, 'flipkart', '', ['company' => 'aggarwal', 'app_id' => 'b', 'app_secret' => 'c'], true)[1] !== '');
    check('marketplace: connection is found only for its own company', Marketplace::connection('flipkart', 'aggarwal') !== null && Marketplace::connection('flipkart', 'aakirti') === null);
    HttpClient::$fake = function (array $request): array {
        if (str_contains($request['url'], 'oauth')) {
            return ['status' => 200, 'body' => json_encode(['access_token' => 'fk-token-123'])];
        }
        return ['status' => 200, 'body' => json_encode(['available' => ['PIM-TEST-SKU' => ['listing_status' => 'ACTIVE', 'product_id' => 'FSN1', 'price' => ['selling_price' => 279]]], 'unavailable' => []])];
    };
    Marketplace::check($db, 'flipkart', 'aggarwal', 500);
    $mine = Marketplace::variants($db, 'flipkart', 'aggarwal', 'PIM-TEST-SKU', 'listed', 1);
    check('marketplace: listed SKU is saved with id and price', $mine['total'] === 1 && $mine['rows'][0]['external_id'] === 'FSN1' && (float) $mine['rows'][0]['channel_price'] === 279.0);
    check('marketplace: another company is untouched', Marketplace::variants($db, 'flipkart', 'aakirti', 'PIM-TEST-SKU', 'unchecked', 1)['total'] === 1);
    $states = Marketplace::forProducts($db, [$pimComplete])[$pimComplete];
    check('marketplace: product chip states', $states['flipkart']['aggarwal']['state'] === 'listed' && $states['amazon']['aggarwal']['state'] === 'unchecked');

    [$amId, $amError] = Integrations::save(null, 'amazon', '', ['company' => 'shiv-printing', 'seller_id' => 'S1', 'client_id' => 'c', 'client_secret' => 'am-secret-value', 'refresh_token' => 'am-refresh-value'], true);
    HttpClient::$fake = fn (array $request): array => str_contains($request['url'], 'auth/o2')
        ? ['status' => 200, 'body' => json_encode(['access_token' => 'am-token-123'])]
        : (str_contains($request['url'], 'PIM-TEST-SKU')
            ? ['status' => 200, 'body' => json_encode(['summaries' => [['asin' => 'B0TEST', 'status' => ['DISCOVERABLE']]]])]
            : ['status' => 404, 'body' => '{}']);
    Marketplace::check($db, 'amazon', 'shiv-printing', 500);
    check('marketplace: amazon not-buyable listing is inactive', $amError === '' && Marketplace::variants($db, 'amazon', 'shiv-printing', 'PIM-TEST-SKU', 'inactive', 1)['total'] === 1);
    check('marketplace: secrets are not written to the API log', (int) scalar("SELECT COUNT(*) FROM api_logs WHERE CONCAT(url, COALESCE(request_excerpt,''), response_excerpt) REGEXP 'fk-secret-value|am-secret-value|am-refresh-value|fk-token-123|am-token-123'") === 0);
    HttpClient::$fake = null;
    check('marketplace: shopify picture only from the Shopify file server',
        ShopifyClient::normaliseProduct(['title' => 'x', 'featuredImage' => ['url' => 'https://evil.example/x.png']])['image_url'] === '');

    // Adding products and pictures from the PIM
    [$newId, $newError] = PimProducts::create($db, 'PIM new item', 'Soft', [['sku' => 'PIM-NEW-1', 'price' => '199', 'stock' => '3'], ['sku' => '', 'price' => '']]);
    check('pim add: product and variant are created', $newError === '' && (int) scalar('SELECT stock FROM product_variants WHERE sku = ?', ['PIM-NEW-1']) === 3);
    check('pim add: a duplicate SKU saves nothing', PimProducts::create($db, 'PIM clash', '', [['sku' => 'PIM-NEW-1', 'price' => '1']])[1] !== '' && (int) scalar("SELECT COUNT(*) FROM products WHERE name = 'PIM clash'") === 0);
    check('pim add: name and price are required', PimProducts::create($db, '', '', [])[1] !== '' && PimProducts::addVariant($db, $newId, ['sku' => 'PIM-NEW-2']) !== '');
    $picture = tempnam(sys_get_temp_dir(), 'pim');
    file_put_contents($picture, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $imageId = PimImages::add($db, $newId, $picture);
    $image = PimImages::find($db, $imageId);
    check('pim images: upload is stored and becomes the main picture', is_file(PimImages::folder() . '/' . $image['file_key']) && scalar('SELECT image_url FROM products WHERE id = ?', [$newId]) === '/pim/image?id=' . $imageId);
    file_put_contents($picture, '<?php echo 1;');
    check('pim images: a file that is not a picture is refused', throws(fn () => PimImages::add($db, $newId, $picture), 'JPG'));
    PimImages::delete($db, $image);
    check('pim images: remove deletes file and main picture', !is_file(PimImages::folder() . '/' . $image['file_key']) && scalar('SELECT image_url FROM products WHERE id = ?', [$newId]) === null);
    unlink($picture);
    @rmdir(PimImages::folder() . '/products/' . $newId);
    check('pim: reading the catalogue does not modify stock', (int) scalar("SELECT stock FROM product_variants WHERE sku = 'PIM-TEST-SKU'") === 9);
} finally {
    $db->rollBack();
}

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
