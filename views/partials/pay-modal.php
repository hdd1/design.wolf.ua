<?php
/**
 * Вікно «Оплата: звідки?» для «Купую» (етап 5, спека «Оплата з балансу»; етап 6 — «Оплата карткою»): вкладки «З балансу»
 * (відкрита спершу, вміст — partials/pay-balance), «Visa/Mastercard» (partials/pay-card: доплата карткою через WayForPay) і
 * «Виставити рахунок» — неактивна, «Незабаром». На телефоні — аркуш знизу.
 * Оживляє assets/js/workspace-buy.js: «Купую» відкриває вікно й перечитує обидві вкладки (GET /orders/{id}/buy), перемикає
 * вкладки, «Оплатити» — POST /orders/{id}/buy; «Сплатити Y грн карткою» — звичайна форма POST /orders/{id}/card
 * @var int $orderId
 * @var array $quote Purchases::quote
 * @var string $csrf
 */
use Design\View;

$id = (int)$orderId;
?>
<div class="modal fade choose-modal pay-modal" id="pay-<?= $id ?>" tabindex="-1" aria-labelledby="pay-<?= $id ?>-t" aria-hidden="true"
  data-pay data-order="<?= $id ?>" data-csrf="<?= View::e($csrf) ?>">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <span class="cm-grip" aria-hidden="true"></span>
      <div class="cm-head">
        <h2 id="pay-<?= $id ?>-t">Оплата: звідки?</h2>
        <button type="button" class="icon-btn" data-bs-dismiss="modal" aria-label="Закрити"><i class="fal fa-times"></i></button>
      </div>
      <div class="pay-tabs" role="tablist" aria-label="Спосіб оплати">
        <button type="button" role="tab" class="pay-tab active" id="pay-<?= $id ?>-tab-balance" aria-selected="true" aria-controls="pay-<?= $id ?>-balance" data-pay-tab="balance"><i class="fal fa-wallet"></i><span>З балансу</span></button>
        <button type="button" role="tab" class="pay-tab" id="pay-<?= $id ?>-tab-card" aria-selected="false" aria-controls="pay-<?= $id ?>-card" data-pay-tab="card" tabindex="-1">
          <i class="fal fa-credit-card"></i><span>Visa/Mastercard</span>
        </button>
        <button type="button" role="tab" class="pay-tab" aria-selected="false" disabled><i class="fal fa-file-invoice"></i><span>Виставити рахунок</span> <span class="pay-soon">Незабаром</span></button>
      </div>
      <div class="pay-body" id="pay-<?= $id ?>-balance" role="tabpanel" aria-labelledby="pay-<?= $id ?>-tab-balance" aria-live="polite" data-pay-body data-pay-panel="balance">
        <?php View::render('partials/pay-balance', ['quote' => $quote]) ?>
      </div>
      <div class="pay-body" id="pay-<?= $id ?>-card" role="tabpanel" aria-labelledby="pay-<?= $id ?>-tab-card" aria-live="polite" data-pay-card data-pay-panel="card" hidden>
        <?php View::render('partials/pay-card', ['quote' => $quote, 'orderId' => $id, 'csrf' => $csrf]) ?>
      </div>
      <p class="chat-error pay-error" data-pay-error role="alert" hidden></p>
    </div>
  </div>
</div>
