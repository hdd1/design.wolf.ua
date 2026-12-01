<?php
/**
 * Стан оплати карткою для плашки на сторінці замовлення (етап 6): GET /orders/{id}/card/{orderReference} → {status, result,
 * text, wait} (CardPayments::state; wait — підтвердження ще не прийшло, опитувати далі). Лише свій платіж свого замовлення,
 * інакше 404. Опитує assets/js/pay-state.js раз на 3 с
 * @var array $params
 */
use Design\CardPayments;
use Design\Guard;
use Design\Http;

$me = Guard::customer();
try {
    $state = CardPayments::state((int)$params['id'], $me, (string)$params['ref']);
} catch (\Throwable $e) {
    error_log('design: стан оплати карткою ' . $params['ref'] . ': ' . $e);
    Http::json(['error' => 'Не вдалося перевірити оплату'], 500);
}
if ($state === null) Http::json(['error' => 'Платіж не знайдено'], 404);
Http::json($state + ['wait' => $state['result'] === CardPayments::RESULT_NONE && $state['text'] === CardPayments::PROCESSING]);
