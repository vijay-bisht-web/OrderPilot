<?php

session_start();

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../app/Core/helpers.php';
require __DIR__ . '/../app/Core/Router.php';
require __DIR__ . '/../app/Controllers/AuthController.php';
require __DIR__ . '/../app/Controllers/DashboardController.php';
require __DIR__ . '/../app/Controllers/ProductController.php';
require __DIR__ . '/../app/Controllers/CustomerController.php';
require __DIR__ . '/../app/Controllers/OrderController.php';
require __DIR__ . '/../app/Controllers/ImportController.php';

$router = new Router();

// Dashboard
$router->get('/', function () {
    requireLogin();
    (new DashboardController())->index();
});

// Products
$router->get('/products', function () {
    requireLogin();
    (new ProductController())->index();
});

$router->get('/products/export', function () {
    requireLogin();
    (new ProductController())->export();
});

$router->post('/products', function () {
    requireLogin();
    (new ProductController())->store();
});

// Variants
$router->get('/products/variants', function () {
    requireLogin();
    (new ProductController())->variants((int) ($_GET['id'] ?? 0));
});

$router->post('/products/variants', function () {
    requireLogin();
    (new ProductController())->storeVariant();
});

// Customers
$router->get('/customers', function () {
    requireLogin();
    (new CustomerController())->index();
});

$router->get('/customers/export', function () {
    requireLogin();
    (new CustomerController())->export();
});

$router->post('/customers', function () {
    requireLogin();
    (new CustomerController())->store();
});
// Orders
$router->get('/orders', function () {
    requireLogin();
    (new OrderController())->index();
});

$router->get('/orders/new', function () {
    requireLogin();
    (new OrderController())->create();
});

$router->get('/orders/export', function () {
    requireLogin();
    (new OrderController())->export();
});

$router->post('/orders/status', function () {
    requireLogin();
    (new OrderController())->updateStatus();
});

$router->post('/orders', function () {
    requireLogin();
    (new OrderController())->store();
});

// Bulk import
$router->get('/import', function () {
    requireLogin();
    (new ImportController())->index();
});

$router->get('/import/template', function () {
    requireLogin();
    (new ImportController())->template();
});

$router->post('/import', function () {
    requireLogin();
    (new ImportController())->upload();
});

// Login and logout
$router->get('/login', fn () => (new AuthController())->showLogin());
$router->post('/login', fn () => (new AuthController())->login());
$router->post('/logout', fn () => (new AuthController())->logout());

$router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);