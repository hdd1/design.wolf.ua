<?php
/**
 * Перехід на сторінку оплати WayForPay (етап 6, pages/order-card.php): форма Purchase (CardPayments::create — значення вже
 * підписано, секрету тут немає), яка відправляється сама; без JS — кнопка «Перейти до оплати». Поля-списки (productName,
 * productCount, productPrice) — name[]
 * @var array{action:string, fields:array<string, string|list<string>>} $form
 * @var int $orderId
 */
use Design\View;

?>
<div class="container page">
  <div class="empty-state card-d narrow pay-redirect">
    <span class="ic" aria-hidden="true"><i class="fal fa-credit-card"></i></span>
    <h1 class="h2">Переходимо до оплати</h1>
    <p class="text-2">Сторінка оплати WayForPay відкриється за мить. Після оплати ви повернетеся до замовлення №<?= (int)$orderId ?>.</p>
    <form id="wfp-pay" method="post" action="<?= View::e($form['action']) ?>" accept-charset="utf-8">
      <?php foreach ($form['fields'] as $name => $value): ?>
        <?php foreach (is_array($value) ? $value : [$value] as $v): ?>
      <input type="hidden" name="<?= View::e($name . (is_array($value) ? '[]' : '')) ?>" value="<?= View::e((string)$v) ?>">
        <?php endforeach ?>
      <?php endforeach ?>
      <button type="submit" class="btn btn-primary btn-lg"><i class="fal fa-external-link"></i> Перейти до оплати</button>
    </form>
    <a class="btn btn-link" href="/orders/<?= (int)$orderId ?>/">Повернутися до замовлення</a>
  </div>
</div>
<script>document.getElementById('wfp-pay').submit();</script>
