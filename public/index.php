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

$router->post('/orders', function () {
    requireLogin();
    (new OrderController())->store();
});

// Login and logout
$router->get('/login', fn () => (new AuthController())->showLogin());
$router->post('/login', fn () => (new AuthController())->login());
$router->post('/logout', fn () => (new AuthController())->logout());

$router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);