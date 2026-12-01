<?php
/**
 * «Сплатити Y грн карткою» (етап 6, вкладка «Visa/Mastercard» вікна оплати): POST /orders/{id}/card — card (сума картою, яку
 * клієнт бачив, ціле > 0), csrf. Лише клієнт замовлення. CardPayments::create записує платіж і дає форму Purchase — сторінка
 * views/pay-redirect.php відправляє її на https://secure.wayforpay.com/pay сама (без JS — кнопка «Перейти до оплати»).
 * Відмова (сума змінилась, боржник, вистачає на балансі, уже куплено…) — сторінка замовлення з текстом (422; застарілий CSRF —
 * 403), платежу немає. Магазин не налаштовано / збій — та сама сторінка з загальним текстом (500), подробиці — у журнал
 * @var array $params
 */
use Design\CardPayments;
use Design\DesignerException;
use Design\Guard;
use Design\Http;
use Design\Messages;
use Design\View;
use Design\Workspace;

$me = Guard::customer();
$orderId = (int)$params['id'];
$access = Workspace::access($orderId, $me);
if ($access === null || $access['role'] !== Messages::ROLE_CLIENT) Http::notFound();
$fresh = Guard::csrfOk($me);

try {
    if (!$fresh) throw new DesignerException(Guard::STALE);
    $card = Http::str($_POST, 'card');
    if (preg_match('/^[1-9]\d{0,8}$/D', $card) !== 1) throw new DesignerException(CardPayments::ERR_CHANGED);
    $form = CardPayments::create($orderId, $me, (int)$card);
} catch (\Throwable $e) {
    if ($e instanceof DesignerException) {
        if ($fresh) http_response_code(422);
        $posted = ['error' => $e->getMessage()];
    } else {
        error_log("design: оплата карткою замовлення $orderId від $me: " . $e);
        http_response_code(500);
        $posted = ['error' => 'Оплата карткою зараз недоступна — спробуйте пізніше або оплатіть з балансу'];
    }
    $params = ['id' => (string)$orderId];
    require __DIR__ . '/order.php';
    exit;
}

View::render('layout', [
    'title' => 'Перехід до оплати',
    'active' => 'orders',
    'body' => View::fetch('pay-redirect', ['form' => $form, 'orderId' => $orderId]),
]);
