<?php
/**
 * Повернення клієнта з WayForPay (returnUrl, етап 6): WayForPay відкриває /orders/{id}/?pay={orderReference} POST-ом з даними
 * оплати. Це не доказ оплати (гроші — лише за підписаним serviceUrl), тож тут нічого не читається і не змінюється: 303 на ту
 * саму сторінку GET-ом (там — плашка «Платіж обробляється…» і опитування стану). Без Guard і CSRF: запит іде з сайту WayForPay
 * (куки SameSite=Lax до POST з чужого сайту не доходять — дійдуть уже до GET). pay не схожий на наш orderReference — без нього
 * @var array $params
 */
use Design\Http;

$orderId = (int)$params['id'];
$ref = Http::str($_GET, 'pay');
Http::redirect('/orders/' . $orderId . '/' . (preg_match('/^design-\d{1,9}-\d{1,12}$/D', $ref) ? '?pay=' . $ref : ''), 303);
