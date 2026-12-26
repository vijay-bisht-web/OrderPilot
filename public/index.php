<?php

require __DIR__ . '/../app/bootstrap.php';

$router = new Router();

// Health check for uptime monitors: no login, no details, only "is the app and database alive"
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/health') {
    header('Content-Type: application/json');
    try {
        getConnection()->query('SELECT 1');
        echo json_encode(['status' => 'ok']);
    } catch (Throwable $exception) {
        http_response_code(503);
        echo json_encode(['status' => 'down']);
    }
    exit;
}

// Every form submission must carry the secret token, except store webhooks (they use signatures instead).
// Checked here once, so a new page can never forget it.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && !in_array(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), ['/webhooks/shopify', '/webhooks/woocommerce'], true)) {
    checkCsrf();
}

/** Registers a page that needs login: GET or POST, controller class and method. */
$page = function (string $method, string $path, string $controller, string $action, ?callable $args = null) use ($router): void {
    $router->{strtolower($method)}($path, function () use ($controller, $action, $args) {
        requireLogin();
        (new $controller())->$action(...($args ? $args() : []));
    });
};

// Dashboard
$page('GET', '/', 'DashboardController', 'index');
$page('GET', '/dashboard/data', 'DashboardController', 'data');

// PIM workspace: read-only catalogue and product operations diagnostics
$page('GET', '/pim', 'PimController', 'dashboard');
$page('GET', '/pim/catalogue', 'PimController', 'catalogue');
$page('GET', '/pim/export', 'PimController', 'export');
$page('GET', '/pim/product', 'PimController', 'product');
$page('GET', '/pim/variants', 'PimController', 'variants');
$page('GET', '/pim/product/new', 'PimProductController', 'create');
$page('POST', '/pim/product/new', 'PimProductController', 'store');
$page('POST', '/pim/product/save', 'PimProductController', 'update');
$page('POST', '/pim/product/variant', 'PimProductController', 'addVariant');
$page('POST', '/pim/product/image', 'PimProductController', 'upload');
$page('POST', '/pim/product/image-action', 'PimProductController', 'imageAction');
$page('GET', '/pim/image', 'PimProductController', 'image');
$page('GET', '/pim/make-catalogue', 'PimProductController', 'maker');
$page('GET', '/pim/make-catalogue/view', 'PimProductController', 'sheet');
$page('GET', '/pim/attributes', 'PimController', 'attributes');
$page('GET', '/pim/assets', 'PimController', 'assets');
$page('GET', '/pim/channels', 'PimController', 'channels');
$page('GET', '/pim/flipkart', 'PimController', 'flipkart');
$page('GET', '/pim/amazon', 'PimController', 'amazon');
$page('POST', '/pim/marketplace/check', 'PimController', 'checkListings');
$page('POST', '/pim/shopify-sync', 'PimController', 'shopifySync');
$page('GET', '/pim/sync', 'PimController', 'sync');
$page('GET', '/pim/data-check', 'PimController', 'dataCheck');
$page('GET', '/pim/logs', 'PimController', 'logs');
$page('GET', '/pim/settings', 'PimController', 'settings');

// Products and variants
$page('GET', '/products', 'ProductController', 'index');
$page('GET', '/products/export', 'ProductController', 'export');
$page('POST', '/products', 'ProductController', 'store');
$page('GET', '/products/variants', 'ProductController', 'variants', fn () => [(int) ($_GET['id'] ?? 0)]);
$page('POST', '/products/variants', 'ProductController', 'storeVariant');
$page('POST', '/products/save', 'ProductController', 'save');
$page('POST', '/products/seo-autofill', 'ProductController', 'seoAutofill');
$page('POST', '/products/shopify-push', 'ProductController', 'shopifyPush');
$page('GET', '/products/seo-export', 'ProductController', 'seoExport');

// Inventory
$page('GET', '/inventory', 'InventoryController', 'index');
$page('GET', '/inventory/export', 'InventoryController', 'export');
$page('GET', '/inventory/history', 'InventoryController', 'history');
$page('GET', '/inventory/log', 'InventoryController', 'log');
$page('GET', '/inventory/log/export', 'InventoryController', 'logExport');
$page('POST', '/inventory/save', 'InventoryController', 'save');
$page('POST', '/inventory/shopify-import', 'InventoryController', 'shopifyImport');
$page('POST', '/inventory/shopify-push', 'InventoryController', 'shopifyPush');
$page('POST', '/inventory/bulk', 'InventoryController', 'bulk');
$page('POST', '/inventory/undo', 'InventoryController', 'undo');

// Customers
$page('GET', '/customers', 'CustomerController', 'index');
$page('GET', '/customers/export', 'CustomerController', 'export');
$page('POST', '/customers', 'CustomerController', 'store');
$page('GET', '/customers/pincode', 'CustomerController', 'pincode');

// Orders
$page('GET', '/orders', 'OrderController', 'index');
$page('GET', '/orders/new', 'OrderController', 'create');
$page('GET', '/orders/view', 'OrderController', 'show');
$page('GET', '/orders/export', 'OrderController', 'export');
$page('POST', '/orders/status', 'OrderController', 'updateStatus');
$page('POST', '/orders', 'OrderController', 'store');

// Bulk import
$page('GET', '/import/template', 'ImportController', 'template');
$page('POST', '/import', 'ImportController', 'upload');

// Shipments (Delhivery)
$page('GET', '/shipments', 'ShipmentController', 'index');
$page('POST', '/shipments/create', 'ShipmentController', 'create');
$page('POST', '/shipments/bulk-create', 'ShipmentController', 'bulkCreate');
$page('POST', '/shipments/cancel', 'ShipmentController', 'cancel');
$page('POST', '/shipments/track', 'ShipmentController', 'track');
$page('POST', '/shipments/pickup', 'ShipmentController', 'pickup');
$page('GET', '/shipments/label', 'ShipmentController', 'label');
$page('GET', '/shipments/pincode', 'ShipmentController', 'pincode');

// Failed deliveries and courier returns
$page('GET', '/ndr', 'NdrController', 'index');
$page('POST', '/ndr/action', 'NdrController', 'action');
$page('POST', '/ndr/resolve', 'NdrController', 'resolve');
$page('GET', '/rto', 'RtoController', 'index');
$page('POST', '/rto/received', 'RtoController', 'received');

// Payments, returns, refunds
$page('GET', '/payments', 'PaymentController', 'index');
$page('POST', '/payments/mark-paid', 'PaymentController', 'markPaid');
$page('POST', '/payments/remittance', 'PaymentController', 'uploadRemittance');
$page('GET', '/payments/remittance-template', 'PaymentController', 'remittanceTemplate');
$page('POST', '/payments/accept', 'PaymentController', 'acceptRemittance');
$page('POST', '/payments/settle', 'PaymentController', 'settleUpTo');
$page('POST', '/payments/sync', 'PaymentController', 'sync');
$page('GET', '/payments/remittances', 'PaymentController', 'remittances');
$page('GET', '/payments/remittances/view', 'PaymentController', 'remittanceView');
$page('GET', '/returns', 'ReturnController', 'index');
$page('POST', '/returns/create', 'ReturnController', 'create');
$page('POST', '/returns/status', 'ReturnController', 'setStatus');
$page('POST', '/refunds/create', 'ReturnController', 'refund');

// Account and security
$page('GET', '/account', 'AccountController', 'index');
$page('POST', '/account/password', 'AccountController', 'changePassword');
$page('POST', '/account/2fa/start', 'AccountController', 'startTwoFactor');
$page('POST', '/account/2fa/enable', 'AccountController', 'enableTwoFactor');
$page('POST', '/account/2fa/disable', 'AccountController', 'disableTwoFactor');

// Reports, logs, settings
$page('GET', '/reports', 'ReportController', 'index');
$page('GET', '/reports/export', 'ReportController', 'export');
$page('GET', '/logs', 'LogsController', 'index');
$page('GET', '/data-check', 'DataCheckController', 'index');
$page('POST', '/data-check/fix', 'DataCheckController', 'fix');
$page('GET', '/settings', 'SettingsController', 'index');
$page('GET', '/settings/edit', 'SettingsController', 'form');
$page('GET', '/settings/unlock', 'SettingsController', 'unlockForm');
$page('POST', '/settings/unlock', 'SettingsController', 'unlock');
$page('GET', '/security', 'SecurityController', 'index');
$page('POST', '/security/unblock', 'SecurityController', 'unblock');
$page('POST', '/security/block', 'SecurityController', 'block');
$page('POST', '/settings/save', 'SettingsController', 'save');
$page('POST', '/settings/test', 'SettingsController', 'test');
$page('POST', '/settings/sync', 'SettingsController', 'sync');
$page('POST', '/sync/run', 'SyncController', 'run');
$page('GET', '/settings/delhivery-tools', 'SettingsController', 'delhiveryTools');
$page('POST', '/settings/delhivery-sync', 'SettingsController', 'delhiverySync');
$page('POST', '/settings/delete', 'SettingsController', 'delete');

// Store webhooks: no login, they prove themselves with a signature
$router->post('/webhooks/shopify', fn () => (new WebhookController())->shopify());
$router->post('/webhooks/woocommerce', fn () => (new WebhookController())->woocommerce());

// Login and logout
$router->get('/login', fn () => (new AuthController())->showLogin());
$router->post('/login', fn () => (new AuthController())->login());
$router->get('/login/2fa', fn () => (new AuthController())->showTwoFactor());
$router->post('/login/2fa', fn () => (new AuthController())->verifyTwoFactor());
$router->post('/logout', fn () => (new AuthController())->logout());

$router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
