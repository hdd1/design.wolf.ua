<?php
// Лише для CardHttpTest (шлях 500 сторінки /pay/wayforpay): роутер вбудованого `php -S 127.0.0.1:…` (nginx тестів не віддає).
// Виконує справжню pages/pay-wayforpay.php, але конфігурація магазину кидає не RuntimeException (той CardPayments::callback
// сам перетворює на 503), а LogicException з «секретом» у тексті — виняток виходить із callback, і сторінка має відповісти 500
// без подробиць (текст винятку — лише в журнал, error_log задає тест через -d error_log=…)
require dirname(__DIR__, 2) . '/helpers/Design/bootstrap.php';

foreach (['DESIGN_WFP_MERCHANT', 'DESIGN_WFP_SECRET', 'DESIGN_WFP_DOMAIN'] as $k) putenv($k);
Design\Wfp::$fallback = static function (string $key): string {
    throw new LogicException('конфігурація зламалась: ' . $key . ' = LEAK-SECRET-0123456789');
};

$params = [];
require dirname(__DIR__, 2) . '/pages/pay-wayforpay.php';
