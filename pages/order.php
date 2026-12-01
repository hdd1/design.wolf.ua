<?php
/**
 * Сторінка замовлення клієнта: GET /orders/{id}/. Чернетка — форма брифу; опубліковане — бриф, пропозиції з листуванням
 * і вибором (макет 6.4), стани режиму 2 «чекаємо відповіді дизайнера» / «дизайнер відмовився» / «дизайнер назвав ціну»
 * (крім «Обрати» — другорядні «Запросити іншого дизайнера» і «Збирати пропозиції», рішення власника 2026-11-19).
 * ?chat={id пропозиції} — відкрите листування (на телефоні — окремий екран), ?chat=0 — без бокової панелі; ?done=… — тост.
 * Замовлення з обраним дизайнером «В роботі», «Куплено», «Доопрацювання» — робочий простір (макет 6.5,
 * views/partials/workspace.php): шапка з ціною, «Купую» з вікном оплати (views/partials/pay-modal.php, Purchases::quote — поки
 * замовлення можна купити), «чий хід» з фактичною кількістю макетів, стрічка обраного листування і панель «Макети»
 * («Завантажити» в куплених). Доопрацювання: «Прийняти» / «Відмовитися» на пропозицію дизайнера, «Скасувати доопрацювання»
 * (POST /orders/{id}/rework; після помилки сторінку рендерить pages/order-rework.php з $posted)
 * «Скасувати замовлення» (статуси 1–4; ?form=cancel — форма partials/order-cancel, POST /orders/{id}/cancel; у чернетки — теж
 * ця сторінка, а не форма брифу) і «Скарга» в робочому просторі після купівлі (?form=complaint, POST /orders/{id}/complaint,
 * «Скаргу надіслано {дата}»). Скасоване — «Скасовано: {причина}», бриф, пропозиції й листування лише для читання (без
 * робочого простору: прев'ю й макети видалено з диска).
 * ?pay={orderReference} — клієнт повернувся з WayForPay (етап 6, returnUrl; POST спершу перенаправляє pages/order-pay-return.php):
 * свій платіж цього замовлення (CardPayments::state) ще не підтверджено — плашка «Платіж обробляється…» (partials/pay-state),
 * «Купую» вимкнена, «чий хід» схований, опитування стану (assets/js/pay-state.js); куплено — тост «Оплачено карткою»; гроші на
 * балансі без покупки або платіж не пройшов — плашка з причиною. Без робочого простору — рядок «обробляється» або причина.
 * Чужий / невідомий ref — нічого.
 * Після помилки POST сторінку рендерить pages/order-update.php (pages/order-rework.php, order-cancel.php, order-complaint.php,
 * order-card.php) з $posted
 * @var array $params
 * @var ?array{error:string, form?:string, text?:string} $posted  form = cancel | complaint — відкрита форма, text — введене
 */
use Design\BriefPage;
use Design\CardPayments;
use Design\Chat;
use Design\ChunkUpload;
use Design\Complaints;
use Design\Csrf;
use Design\Guard;
use Design\Http;
use Design\Messages;
use Design\Offers;
use Design\OfferStatus;
use Design\Orders;
use Design\OrderStatus;
use Design\Products;
use Design\Purchases;
use Design\Rework;
use Design\View;
use Design\Workspace;

$me = Guard::customer();
$order = Orders::get((int)$params['id'], $me);
if ($order === null) Http::notFound();
$posted ??= null;
$form = $posted['form'] ?? Http::str($_GET, 'form');
$canCancel = in_array($order['status'], Orders::CANCELLABLE, true);
$cancelForm = $canCancel && $form === 'cancel';

if ($order['status'] === OrderStatus::DRAFT && !$cancelForm) {
    $saved = isset($_GET['saved']);
    BriefPage::render([
        'productName' => $order['product_name'],
        'productId' => null,
        'postTo' => '/orders/' . $order['id'],
        'title' => $order['title'] !== $order['product_name'] ? $order['title'] : '',
        'fields' => BriefPage::fromSnapshot($order['answers'], Products::get($order['product_id'])),
        'csrf' => Csrf::token($me),
        'savedAt' => $saved ? date('H:i') : null,
        'cancelUrl' => '/orders/' . $order['id'] . '/?form=cancel#order-cancel',
    ], $saved ? 'Чернетку збережено. Її видно в «Мої замовлення»' : null);
    exit;
}

$id = $order['id'];
// Повернення з WayForPay: стан свого платежу (після помилки POST — ні)
$payRef = $posted === null ? Http::str($_GET, 'pay') : '';
$pay = null;
if ($payRef !== '') {
    try {
        $pay = CardPayments::state($id, $me, $payRef);
    } catch (\Throwable $e) {
        // Збій БД не ламає сторінку замовлення — лише без плашки оплати
        error_log('design: стан оплати карткою ' . json_encode(mb_substr($payRef, 0, 64), JSON_UNESCAPED_UNICODE) . " замовлення $id для $me не прочитано: " . $e);
    }
}
if ($pay !== null) $pay['ref'] = $payRef;
$cancelled = $order['status'] === OrderStatus::CANCELLED;
$orderCancel = $canCancel ? ['form' => $cancelForm, 'reason' => ($posted['form'] ?? '') === 'cancel' ? (string)$posted['text'] : ''] : null;
$complaint = in_array($order['status'], [OrderStatus::PURCHASED, OrderStatus::REWORK], true)
    ? ['form' => $form === 'complaint', 'text' => ($posted['form'] ?? '') === 'complaint' ? (string)$posted['text'] : '',
       'last' => Complaints::lastForOrder($order['id'])['created'] ?? null]
    : null;
$csrf = Csrf::token($me);
$mode2 = Offers::mode2State($id, $me);
$state = $mode2['state'] ?? null;

// Відмова від запрошення режиму 2 — не пропозиція: у списку її немає. Закрита клієнтом «Запросити іншого» (обрано іншого,
// поки нікого не обрано) — теж: стара ціна без «Обрати» лише плутає
$all = Offers::forOrder($id, $me);
$anyChosen = in_array(OfferStatus::CHOSEN, array_column($all, 'status'), true);
$cards = array_values(array_filter($all, static fn(array $c): bool => $c['status'] !== OfferStatus::DECLINED
    && ($anyChosen || $c['status'] !== OfferStatus::OTHER_CHOSEN)));
$chosen = null;
foreach ($cards as $c) if ($c['status'] === OfferStatus::CHOSEN) $chosen = $c;
$choosable = static fn(array $c): bool => $c['status'] === OfferStatus::SENT && $c['available']
    && $order['status'] === OrderStatus::COLLECTING && $chosen === null;
$open = count(array_filter($cards, $choosable));
// Список пропозицій — скрізь, крім «чекаємо відповіді» і «дизайнер відмовився» режиму 2
$list = $state !== 'waiting' && $state !== 'declined';
// Робочий простір: замовлення в роботі — листування обраного дизайнера; закрите листування з іншим (?chat={id}) — як на етапі 3
$asked = Http::str($_GET, 'chat');
$ws = $chosen !== null && in_array($order['status'], Workspace::STATUSES, true) && ($asked === '' || $asked === (string)$chosen['id']);

// Відкрите листування: ?chat= (лише пропозиція зі списку цього замовлення; 0 — закрите), інакше обраний дизайнер
// або перша пропозиція, яку можна обрати
$byId = array_column($cards, null, 'id');
$explicit = !$ws && $list && preg_match('/^\d{1,9}$/', $asked) === 1;
$sel = $explicit ? (int)$asked : 0;
if ($list && !isset($byId[$sel]) && !($explicit && $sel === 0)) {
    $explicit = false;
    $sel = $chosen['id'] ?? (array_values(array_filter($cards, $choosable))[0]['id'] ?? 0);
}

$chat = null;
if (isset($byId[$sel])) {
    $card = $byId[$sel];
    $access = Offers::access($sel, $me);
    $messages = Chat::messages($access);
    Messages::seen($sel, Messages::ROLE_CLIENT);
    $footer = null;
    if ($choosable($card)) {
        $footer = '<button type="button" class="btn btn-outline-blue w-100" data-bs-toggle="modal" data-bs-target="#choose-' . $sel . '">'
            . 'Обрати за ' . View::e(View::price($card['price_client'])) . '</button>';
    } elseif ($chosen !== null && $card['status'] !== OfferStatus::CHOSEN) {
        $footer = '<p class="chat-other"><i class="fal fa-user-check"></i> Вже обрано іншого дизайнера</p>';
    }
    $chat = [
        'offerId' => $sel,
        'title' => $card['designer_name'] !== '' ? $card['designer_name'] : 'Дизайнер',
        'subtitle' => $card['price_client'] > 0
            ? View::price($card['price_client']) . ($card['deadline'] ? ' · до ' . View::date($card['deadline']) : '') : '',
        'note' => $card['status'] === OfferStatus::CHOSEN || $cancelled ? null : 'До вибору — лише текстові повідомлення. Файли і прев\'ю — після вибору дизайнера',
        'csrf' => $csrf,
        'messages' => $messages,
        'write' => $access['write'],
        'footer' => $footer,
        // Робочий простір — листування обраного дизайнера: прев'ю, цитати, перегляд (клієнт лише дивиться й коментує).
        // Скасоване — звичайне листування для читання (картинок прев'ю вже немає)
        'workspace' => $card['status'] === OfferStatus::CHOSEN && !$cancelled
            ? ['orderId' => $id, 'upload' => false, 'hide' => false, 'chunk' => ChunkUpload::partSize()] : null,
    ];
}

// Режим 2, відмова: причина — лише позначене повідомлення відмови цього раунду запрошення (не будь-яке повідомлення дизайнера)
$refused = $state === 'declined' ? $mode2['offer'] : null;
$reason = $refused !== null ? Offers::declineReason($refused['id']) : null;

// Плашка «чий хід»
$alert = match (true) {
    $cancelled => ['mine' => false, 'kind' => 'cancelled', 'icon' => 'fa-ban', 'title' => OrderStatus::cancelled((string)$order['cancel_reason']),
        'sub' => 'Скасовано ' . View::when($order['cancelled_at']) . '. Бриф і листування — лише для читання'],
    $state === 'waiting' => ['mine' => false, 'icon' => 'fa-hourglass-half', 'title' => 'Чекаємо відповіді дизайнера',
        'sub' => 'Дизайнер отримав запрошення і сповіщення. Зазвичай відповідають за кілька годин'],
    $state === 'declined' => ['mine' => true, 'icon' => 'fa-hand-paper', 'title' => 'Ваш хід: оберіть, як продовжити',
        'sub' => ($refused !== null && $refused['designer_name'] !== '' ? $refused['designer_name'] : 'Дизайнер') . ' не може взяти замовлення'],
    $open > 0 => ['mine' => true, 'icon' => 'fa-hand-paper', 'title' => 'Ваш хід: оберіть дизайнера',
        'sub' => $state === 'offer' ? 'Дизайнер назвав ціну і термін — підтвердіть вибір'
            : $open . ' ' . OrderStatus::plural($open, 'пропозиція', 'пропозиції', 'пропозицій') . '. Порівняйте ціну, термін і портфоліо'],
    $order['status'] === OrderStatus::COLLECTING => ['mine' => false, 'icon' => 'fa-hourglass-half', 'title' => 'Чекаємо пропозицій від дизайнерів',
        'sub' => 'Опубліковано ' . View::when($order['published_at'])],
    default => ['mine' => false, 'icon' => 'fa-pencil-ruler', 'title' => OrderStatus::turn($order['status'])['text'],
        'sub' => $chosen === null ? '' : ($chosen['designer_name'] !== '' ? $chosen['designer_name'] . ' · ' : '')
            . View::price($chosen['price_client']) . ($chosen['deadline'] ? ' · до ' . View::date($chosen['deadline']) : '')],
};

$toasts = [
    'chosen' => 'Дизайнера обрано — він отримав сповіщення',
    'invited' => 'Запрошення надіслано — дизайнер отримав сповіщення',
    'collect' => 'Бриф опубліковано — дизайнери вже бачать його',
    'rework-accepted' => 'Доопрацювання прийнято — дизайнер отримав сповіщення',
    'rework-declined' => 'Ви відмовилися від доопрацювання',
    'rework-cancelled' => 'Доопрацювання скасовано',
    'cancelled' => 'Замовлення скасовано — дизайнери отримали сповіщення',
    'complaint' => 'Скаргу надіслано — менеджер Майстерні зв\'яжеться з вами',
    'card' => 'Оплачено карткою — макети ваші',
];
$toast = $posted === null ? ($toasts[Http::str($_GET, 'done')] ?? null) : null;
if (($pay['result'] ?? null) === CardPayments::RESULT_BOUGHT) {
    $toast = $toasts['card'];
    $pay = null;
}

$workspace = null;
if ($ws && $chat !== null && $chat['workspace'] !== null) {
    $quote = Purchases::quote($id, $me);
    $reworkOrder = Rework::order($id);
    $workspace = [
        'role' => 'client',
        'order' => $order,
        'offer' => $access['offer'],
        'back' => ['href' => '/orders/', 'label' => 'Мої замовлення'],
        'who' => trim('Дизайнер ' . $chosen['designer_name']),
        'whoName' => $chosen['designer_name'] !== '' ? $chosen['designer_name'] : 'Дизайнер',
        'turn' => Workspace::turn($access['offer'], Messages::ROLE_CLIENT, $reworkOrder),
        'chat' => $chat,
        'panel' => Workspace::layouts($id, true),
        'edit' => false,
        'csrf' => $csrf,
        'chunk' => $chat['workspace']['chunk'],
        'error' => $posted['error'] ?? null,
        'quote' => $quote,
        'rework' => Workspace::rework($access['offer'], Messages::ROLE_CLIENT, $reworkOrder),
        'orderCancel' => $orderCancel,
        'complaint' => $complaint,
        'pay' => $pay,
    ];
}

View::render('layout', [
    'title' => $order['title'],
    'active' => 'orders',
    'scripts' => match (true) {
        $chat === null => [],
        $chat['workspace'] === null => ['/assets/js/chat.js'],
        default => ['/assets/js/chat.js', '/assets/js/workspace-layouts.js', '/assets/js/workspace.js',
            ...(($workspace['quote'] ?? null) !== null ? ['/assets/js/workspace-buy.js'] : []),
            ...($workspace !== null && ($pay['wait'] ?? false) ? ['/assets/js/pay-state.js'] : [])],
    },
    'toast' => $toast,
    'body' => View::fetch('order', [
        'order' => $order,
        'state' => $state,
        'alert' => $alert,
        // Без робочого простору (напр. скасовано, поки платили): гроші на балансі / не пройшов — як помилка, ще чекаємо — рядок
        'error' => $posted['error'] ?? ($workspace === null && $pay !== null && !$pay['wait'] ? $pay['text'] : null),
        'notice' => $workspace === null && ($pay['wait'] ?? false)
            ? CardPayments::PROCESSING . ' Якщо гроші списано, вони з\'являться на балансі wolf.ua' : null,
        'list' => $list,
        'cards' => $cards,
        'chosen' => $chosen,
        'choosable' => $choosable,
        'waiting' => $state === 'waiting' ? $mode2['offer'] : null,
        'refused' => $refused,
        'offered' => $state === 'offer' ? $mode2['offer'] : null,
        'reason' => $reason,
        'sel' => $sel,
        'chat' => $chat,
        'chatOpen' => $explicit && $chat !== null,
        'csrf' => $csrf,
        'workspace' => $workspace,
        'orderCancel' => $orderCancel,
    ]),
]);
