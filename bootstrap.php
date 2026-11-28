<?php

declare(strict_types=1);

use app\Core\Installer;
use app\Core\Router;
use NexaPressPayments\Controller;

if (!defined('BASE_PATH') || !isset($router) || !$router instanceof Router || !Installer::isInstalled()) {
    return;
}

foreach (['Db', 'Catalog', 'Stripe', 'Ledger', 'Payments', 'Billing', 'Report', 'Controller'] as $file) {
    require_once __DIR__ . '/src/' . $file . '.php';
}

$router->get('/payments/plans', Controller::class . '@plans');
$router->get('/payments/account', Controller::class . '@account');
foreach (['checkout', 'cancel', 'portal', 'webhook'] as $path) {
    $router->post('/payments/' . $path, Controller::class . '@' . $path);
}
$router->post('/' . Controller::ADMIN . '/manage/{action}', Controller::class . '@manage');
$router->get('/' . Controller::ADMIN . '/sales.csv', Controller::class . '@export');
