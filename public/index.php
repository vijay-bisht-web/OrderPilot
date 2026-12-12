<?php

require __DIR__ . '/../app/bootstrap.php';

$router = new Router();

/** Registers a page that needs login: GET or POST, controller class and method. */
$page = function (string $method, string $path, string $controller, string $action, ?callable $args = null) use ($router): void {
    $router->{strtolower($method)}($path, function () use ($controller, $action, $args) {
        requireLogin();
        (new $controller())->$action(...($args ? $args() : []));
    });
};

// Dashboard
$page('GET', '/', 'DashboardController', 'index');

// Products and variants
$page('GET', '/products', 'ProductController', 'index');
$page('GET', '/products/export', 'ProductController', 'export');
$page('POST', '/products', 'ProductController', 'store');
$page('GET', '/products/variants', 'ProductController', 'variants', fn () => [(int) ($_GET['id'] ?? 0)]);
$page('POST', '/products/variants', 'ProductController', 'storeVariant');

// Customers
$page('GET', '/customers', 'CustomerController', 'index');
$page('GET', '/customers/export', 'CustomerController', 'export');
$page('POST', '/customers', 'CustomerController', 'store');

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
$page('GET', '/returns', 'ReturnController', 'index');
$page('POST', '/returns/create', 'ReturnController', 'create');
$page('POST', '/returns/status', 'ReturnController', 'setStatus');
$page('POST', '/refunds/create', 'ReturnController', 'refund');

// Reports, logs, settings
$page('GET', '/reports', 'ReportController', 'index');
$page('GET', '/reports/export', 'ReportController', 'export');
$page('GET', '/logs', 'LogsController', 'index');
$page('GET', '/settings', 'SettingsController', 'index');
$page('GET', '/settings/edit', 'SettingsController', 'form');
$page('POST', '/settings/save', 'SettingsController', 'save');
$page('POST', '/settings/test', 'SettingsController', 'test');
$page('POST', '/settings/sync', 'SettingsController', 'sync');
$page('POST', '/settings/delete', 'SettingsController', 'delete');

// Store webhooks: no login, they prove themselves with a signature
$router->post('/webhooks/shopify', fn () => (new WebhookController())->shopify());
$router->post('/webhooks/woocommerce', fn () => (new WebhookController())->woocommerce());

// Login and logout
$router->get('/login', fn () => (new AuthController())->showLogin());
$router->post('/login', fn () => (new AuthController())->login());
$router->post('/logout', fn () => (new AuthController())->logout());

$router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
