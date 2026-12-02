<?php
/**
 * Підтвердження оплати від WayForPay (serviceUrl, етап 6): POST /pay/wayforpay, тіло — JSON (php://input; WayForPay може
 * надіслати його і з типом форми). Без Guard і CSRF: у WayForPay немає сесії, справжність — лише підпис (CardPayments::callback:
 * підпис, магазин, orderReference, сума, валюта; зарахування і купівля). Відповідь — те, що повернув callback (підписаний
 * accept, 400 підробка, 503 магазин не налаштовано, 500 тимчасовий збій — WayForPay повторить); сповіщення — після відповіді
 * (Http::respond). Подробиці збоїв — лише в журнал
 */
use Design\CardPayments;
use Design\Http;

$raw = (string)file_get_contents('php://input', false, null, 0, 65536);
$data = json_decode($raw, true);
if (!is_array($data)) {
    error_log('design: /pay/wayforpay — тіло не JSON-об\'єкт (' . strlen($raw) . ' байт)');
    Http::respond(['error' => 'Невірний запит'], 400);
    exit;
}

try {
    $r = CardPayments::callback($data);
} catch (\Throwable $e) {
    error_log('design: /pay/wayforpay — збій обробки: ' . $e);
    Http::respond(['error' => 'Тимчасова помилка'], 500);
    exit;
}
Http::respond($r['body'], $r['code'], $r['after']);
exit;
