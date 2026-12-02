<?php
/**
 * Плашка оплати карткою на сторінці замовлення (етап 6): клієнт повернувся з WayForPay (?pay={orderReference}).
 * wait — підтвердження ще не прийшло: «Платіж обробляється…», assets/js/pay-state.js опитує GET /orders/{id}/card/{ref} раз на
 * data-pay-every мс до data-pay-max мс (3 с, 2 хв): куплено — сторінка перечитується з тостом «Оплачено карткою», гроші на
 * балансі без покупки або платіж не пройшов — текст причини, час вийшов — «Якщо гроші списано…». Інакше — причина одразу
 * (без опитування). Текст — CardPayments::state (екранований; JS — textContent)
 * @var int $orderId
 * @var array{ref:string, status:string, result:int, text:string, wait:bool} $pay
 */
use Design\CardPayments;
use Design\View;

$onBalance = $pay['result'] === CardPayments::RESULT_ON_BALANCE;
$sub = match (true) {
    $pay['wait'] => 'Чекаємо підтвердження від WayForPay — макети відкриються самі, сторінку оновлювати не треба',
    $onBalance => 'Гроші лишаються на балансі wolf.ua. Менеджер Майстерні отримав сповіщення',
    default => 'Спробуйте ще раз або оплатіть з балансу',
};
?>
<div class="alert-d <?= $pay['wait'] ? 'info' : 'error' ?> ws-turn pay-state" role="status" aria-live="polite" data-pay-state
  data-order="<?= (int)$orderId ?>" data-ref="<?= View::e($pay['ref']) ?>"<?= $pay['wait'] ? ' data-pay-wait data-pay-every="3000" data-pay-max="120000"' : '' ?>>
  <span class="ic"><i class="fal <?= $pay['wait'] ? 'fa-spinner-third fa-spin' : 'fa-exclamation-circle' ?>" data-pay-state-icon></i></span>
  <div><div class="t" data-pay-state-text><?= View::e($pay['text']) ?></div><div class="text-2 small" data-pay-state-sub><?= View::e($sub) ?></div></div>
</div>
