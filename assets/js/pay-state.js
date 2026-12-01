// Майстерня дизайну: клієнт повернувся з WayForPay, а підтвердження оплати ще не прийшло (views/partials/pay-state.php,
// етап 6). Опитує GET /orders/{id}/card/{ref} → {status, result, text, wait} раз на data-pay-every мс (3 с), поки не вийде
// data-pay-max мс (2 хв):
// - result 1 (куплено) — сторінка замовлення перечитується з тостом «Оплачено карткою» (?done=card, без ?pay);
// - wait = false (гроші на балансі без покупки, платіж не пройшов) — плашка з текстом причини, опитування зупиняється;
// - час вийшов — «Якщо гроші списано, вони з'являться на балансі — оновіть сторінку пізніше».
// Поки чекаємо, «Купую» вимкнена, а «чий хід» схований (views/partials/workspace.php); причина чи кінець часу — «чий хід»
// знову видно, і подія 'pay:settled' повертає «Купую» (assets/js/workspace-buy.js).
// Збій мережі / 5xx — просто наступна спроба. Текст — лише через textContent.
(function () {
  var box = document.querySelector('[data-pay-state][data-pay-wait]');
  if (!box) return;
  var orderId = box.dataset.order;
  var every = parseInt(box.dataset.payEvery, 10) || 3000;
  var until = Date.now() + (parseInt(box.dataset.payMax, 10) || 120000);
  var text = box.querySelector('[data-pay-state-text]');
  var sub = box.querySelector('[data-pay-state-sub]');
  var icon = box.querySelector('[data-pay-state-icon]');

  function show(kind, t, s, iconCls) {
    box.classList.toggle('info', kind === 'info');
    box.classList.toggle('error', kind === 'error');
    text.textContent = t;
    sub.textContent = s || '';
    sub.hidden = !s;
    icon.className = 'fal ' + iconCls;
  }

  // Чекати більше нічого: «чий хід» і «Купую» — як без оплати карткою
  function settle() {
    document.querySelectorAll('[data-pay-hide]').forEach(function (e) { e.hidden = false; });
    document.dispatchEvent(new CustomEvent('pay:settled'));
  }

  function next() {
    if (Date.now() >= until) {
      show('info', 'Якщо гроші списано, вони з\'являться на балансі — оновіть сторінку пізніше', '', 'fa-clock');
      settle();
      return;
    }
    setTimeout(poll, every);
  }

  function poll() {
    var xhr = new XMLHttpRequest();
    xhr.open('GET', '/orders/' + orderId + '/card/' + encodeURIComponent(box.dataset.ref));
    xhr.onload = function () {
      var s = null;
      try { s = JSON.parse(xhr.responseText); } catch (e) { /* не JSON: 502 тощо */ }
      if (xhr.status !== 200 || !s) { next(); return; }
      if (s.result === 1) { window.location.replace('/orders/' + orderId + '/?done=card'); return; }
      if (s.wait) { next(); return; }
      show('error', s.text, s.result === 2 ? 'Гроші лишаються на балансі wolf.ua. Менеджер Майстерні отримав сповіщення'
        : 'Спробуйте ще раз або оплатіть з балансу', 'fa-exclamation-circle');
      settle();
    };
    xhr.onerror = next;
    xhr.send();
  }

  next();
})();
