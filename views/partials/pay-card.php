<?php
/**
 * Вкладка «Visa/Mastercard» вікна оплати (етап 6, спека «Оплата карткою»): «На балансі X», «Сума покупки P», «Сплатити карткою Y»
 * (Y = P − max(X, 0) — Purchases::quote, card; кредит не використовується) і кнопка «Сплатити Y грн карткою» — звичайна форма
 * POST /orders/{id}/card (pages/order-card.php → сторінка WayForPay). Y = 0 — «Вистачає на балансі — оплатіть з балансу» і
 * кнопка переходу на вкладку «З балансу» (data-pay-goto); боржник — пояснення і вимкнена кнопка; немає нових макетів — причина.
 * Той самий вміст віддає GET /orders/{id}/buy (card_html) — assets/js/workspace-buy.js підставляє його у вікно
 * @var array{amount_client:int, balance:int, card:int, debtor:bool, debtor_text:string, new_layouts:int} $quote Purchases::quote
 * @var int $orderId
 * @var string $csrf
 */
use Design\Purchases;
use Design\View;

$p = $quote['amount_client'];
$y = $quote['card'];
$refusal = match (true) {
    $quote['new_layouts'] === 0 => Purchases::ERR_NO_LAYOUTS,
    $quote['debtor'] => $quote['debtor_text'],
    default => '',
};
$goto = '<button type="button" class="btn btn-outline-blue btn-lg w-100" data-pay-goto="balance"><i class="fal fa-wallet"></i> %s</button>';
?>
<?php if ($p === 0 && $refusal === ''): ?>
<div class="pay-free">
  <span class="ic"><i class="fal fa-lock-open-alt"></i></span>
  <div><div class="t">Доплата не потрібна</div>
  <div class="text-2 small">Нові макети відкриються без оплати — на вкладці «З балансу».</div></div>
</div>
<?= sprintf($goto, 'Перейти до «З балансу»') ?>
<?php else: ?>
<dl class="pay-sum">
  <div><dt>На балансі</dt> <dd><?= View::e(View::price($quote['balance'])) ?></dd></div>
  <div><dt>Сума покупки</dt> <dd><?= View::e(View::price($p)) ?></dd></div>
  <?php if ($refusal === '' && $y > 0): ?>
  <div class="pay-total"><dt>Сплатити карткою</dt> <dd><?= View::e(View::price($y)) ?></dd></div>
  <?php endif ?>
</dl>
<?php if ($refusal !== ''): ?>
<div class="alert-d error pay-reason" role="alert"><i class="fal fa-exclamation-circle"></i><div class="fw-semibold"><?= View::e($refusal) ?></div></div>
<button type="button" class="btn btn-primary btn-lg w-100" data-pay-card-submit disabled><i class="fal fa-credit-card"></i> Сплатити карткою</button>
<?php elseif ($y === 0): ?>
<div class="pay-free">
  <span class="ic"><i class="fal fa-check-circle"></i></span>
  <div><div class="t">Вистачає на балансі — оплатіть з балансу</div>
  <div class="text-2 small">Картка не потрібна: сума спишеться з балансу wolf.ua.</div></div>
</div>
<?= sprintf($goto, 'Оплатити з балансу') ?>
<?php else: ?>
<p class="pay-note">Оплата — на захищеній сторінці WayForPay (Visa, Mastercard, Apple Pay, Google Pay). Гроші надійдуть на баланс
  wolf.ua, і макети відкриються самі — ви повернетеся до замовлення.</p>
<form method="post" action="/orders/<?= (int)$orderId ?>/card" data-pay-card-form>
  <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
  <input type="hidden" name="card" value="<?= $y ?>">
  <button type="submit" class="btn btn-primary btn-lg w-100" data-pay-card-submit><i class="fal fa-credit-card"></i> Сплатити <?= View::e(View::price($y)) ?> карткою</button>
</form>
<?php endif ?>
<?php endif ?>
