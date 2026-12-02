<?php
// Лише для CardHttpTest (сторінка замовлення з ?pay=, коли стан платежу не прочитати): роутер вбудованого `php -S 127.0.0.1:…`.
// Виконує справжню pages/order.php, але в цьому зʼєднанні з БД design_wfp_payments затінено тимчасовою таблицею без потрібних
// колонок (лише сесія цього запиту; справжня таблиця не змінюється) — CardPayments::state кидає PDOException, а сторінка має
// відкритися без плашки оплати (подробиці — у журнал, error_log задає тест через -d error_log=…)
require dirname(__DIR__, 2) . '/helpers/Design/bootstrap.php';

Design\Sql::exec('CREATE TEMPORARY TABLE design_wfp_payments (id int)');
$route = Design\Router::match('GET', parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if ($route === null || $route['page'] !== 'order') {
    http_response_code(404);
    exit;
}
$params = $route['params'];
require dirname(__DIR__, 2) . '/pages/order.php';
