<?php

use Design\Designers;
use Design\DesignerStatus;
use Design\OrderStatus;
use Design\Paths;
use Design\Products;
use Design\Sql;
use Design\Wfp;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MoneyFixture.php';

/**
 * Оплата карткою по-справжньому через nginx dev.design.wolf.ua (етап 6, Task 3): вкладка «Visa/Mastercard» у вікні оплати,
 * POST /orders/{id}/card (сторінка з автоформою на WayForPay), POST /pay/wayforpay (підтвердження serviceUrl — без сесії й CSRF,
 * лише підпис), повернення клієнта (POST returnUrl → 303 на GET ?pay=), GET /orders/{id}/card/{ref} (стан для плашки).
 * Клієнт — DESIGN_TEST_CUSTOMER_ID (29), дизайнер — DESIGN_TEST_DESIGNER_ID (25); гроші — MoneyFixture (знімок і повернення,
 * свої рядки transaction і design_*). Підтвердження підписуються ключем магазину dev (Wfp::secret() — той самий, що в php-fpm:
 * cdn.wolf.ua/.env.php, тестовий магазин WayForPay); справжній WayForPay не викликається. Сповіщення «клієнт купив» php-fpm
 * кладе в dev api2 (n_smser) — тест прибирає рядки своїх замовлень
 *
 * @group http
 */
final class CardHttpTest extends TestCase
{
    use MoneyFixture;

    private const UA = 'DesignTest/1';
    private const NB = "\u{00A0}";
    private const DESIGNER_NAME = 'Тест Дизайнер картки';
    private const DEBTOR = 'Спершу погасіть заборгованість на wolf.ua';

    private bool $ownsDesigner = false;
    /** @var list<int> замовлення, де могло піти сповіщення «клієнт купив» */
    private array $bought = [];
    /** @var array<int, string> */
    private static array $csrf = [];

    protected function setUp(): void
    {
        try {
            Wfp::secret();
            if (Wfp::merchant() === '' || Wfp::domain() === '') throw new \RuntimeException('');
        } catch (\RuntimeException) {
            self::markTestSkipped('На dev немає ключів тестового магазину WayForPay (design_wfp_* у cdn.wolf.ua/.env.php)');
        }
        $this->moneySetUp();
        if (Designers::get($this->designer) === null) {
            Sql::insert('design_designers', ['customer_id' => $this->designer, 'status' => DesignerStatus::APPROVED, 'name' => self::DESIGNER_NAME]);
            $this->ownsDesigner = true;
        }
    }

    protected function tearDown(): void
    {
        $orders = $this->orders;
        $this->moneyTearDown([
            function (): void {
                // Сповіщення йде після відповіді (fastcgi_finish_request) — може з'явитися за мить
                foreach (array_unique($this->bought) as $id) {
                    $like = 'Майстерня дизайну: Клієнт купив макети №' . $id . '%';
                    for ($i = 0; $i < 20 && !Sql::value('SELECT id FROM n_smser WHERE customer_id = ? AND messenger_text LIKE ?', [$this->designer, $like]); $i++) {
                        usleep(100000);
                    }
                    Sql::exec('DELETE FROM n_smser WHERE customer_id = ? AND messenger_text LIKE ?', [$this->designer, $like]);
                }
                $this->bought = [];
            },
            function () use ($orders): void {
                // Файлів макетів на диску немає — посилань «Завантажити» php-fpm не створює; про всяк випадок — прибрати й упасти
                $left = [];
                foreach ($orders as $id) array_push($left, ...self::links($id));
                foreach ($left as $l) @unlink($l);
                $this->assertSame([], $left, 'симлінки cloud-links на макети тесту');
            },
            function (): void {
                if ($this->ownsDesigner) Sql::exec('DELETE FROM design_designers WHERE customer_id = ?', [$this->designer]);
                $this->ownsDesigner = false;
            },
        ]);
    }

    // ---------- HTTP ----------

    private static function cookie(int $id): string
    {
        $pass = (string)Sql::value('SELECT customer_pass FROM customers WHERE id = ?', [$id]);
        return 'wolfid=' . $id . '.' . hash_hmac('md5', $pass . self::UA, (string)$id);
    }

    /**
     * @param ?int $as від кого (кука wolfid); null — без куки (WayForPay)
     * @param array|string|null $post поля форми або сире тіло
     * @return array{0:int,1:string,2:string} код, заголовки, тіло
     */
    private static function fetch(string $path, ?int $as, array|string|null $post = null, array $headers = []): array
    {
        $ch = curl_init();
        $opts = [
            CURLOPT_URL            => 'https://dev.design.wolf.ua' . $path,
            CURLOPT_RESOLVE        => ['dev.design.wolf.ua:443:127.0.0.1'],
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_USERAGENT      => self::UA,
            CURLOPT_HTTPHEADER     => [...$headers, ...($as !== null ? ['Cookie: ' . self::cookie($as)] : [])],
            CURLOPT_TIMEOUT        => 60,
        ];
        if ($post !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = is_array($post) ? http_build_query($post) : $post;
        }
        curl_setopt_array($ch, $opts);
        $raw = (string)curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        return [$code, substr($raw, 0, $hs), substr($raw, $hs)];
    }

    /** @return array{0:int,1:array,2:string} код, JSON, заголовки */
    private static function getJson(string $path, int $as): array
    {
        [$code, $h, $body] = self::fetch($path, $as);
        return [$code, (array)json_decode($body, true), $h];
    }

    /** Текст сторінки без тегів, з одинарними пробілами (НБСП — пробіл) */
    private static function text(string $html): string
    {
        $html = preg_replace('~<(script|style)\b.*?</\1>~su', ' ', $html);
        $t = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $t));
    }

    private static function csrf(int $as): string
    {
        if (!isset(self::$csrf[$as])) {
            [, , $html] = self::fetch('/brief/' . Products::visible()[0]['id'] . '/', $as);
            self::$csrf[$as] = preg_match('/name="csrf" value="([0-9a-f]{64})"/', $html, $m) ? $m[1] : '';
        }
        return self::$csrf[$as];
    }

    /** Вміст вкладки «Visa/Mastercard» на сторінці (між data-pay-card і кінцем панелі) */
    private static function cardPanel(string $html): string
    {
        return preg_match('~<div[^>]*data-pay-card[^>]*>(.*?)<p class="chat-error pay-error"~su', $html, $m) ? $m[1] : '';
    }

    /** POST /orders/{id}/card → [код, тіло] */
    private function card(int $orderId, int $as, string|int $card, ?string $csrf = null): array
    {
        [$code, , $body] = self::fetch("/orders/$orderId/card", $as, ['card' => (string)$card, 'csrf' => $csrf ?? self::csrf($as)]);
        return [$code, $body];
    }

    /** Приховані поля автоформи: name → value (name[] — список) */
    private static function formFields(string $html): array
    {
        preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)">~u', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $name, $value]) {
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (str_ends_with($name, '[]')) $out[substr($name, 0, -2)][] = $value;
            else $out[$name] = $value;
        }
        return $out;
    }

    /** Платіж через сторінку: POST /orders/{id}/card → [orderReference, поля форми] */
    private function startPayment(int $orderId, int $card): array
    {
        [$code, $html] = $this->card($orderId, $this->client, $card);
        $this->assertSame(200, $code, self::text($html));
        $f = self::formFields($html);
        $this->assertArrayHasKey('orderReference', $f, self::text($html));
        return [$f['orderReference'], $f];
    }

    /** Тіло підтвердження serviceUrl, як від WayForPay: JSON, підписаний ключем магазину */
    private static function callbackBody(string $ref, int|string $amount, string $status = 'Approved', array $over = [], ?string $secret = null): string
    {
        $d = array_merge([
            'merchantAccount' => Wfp::merchant(),
            'orderReference' => $ref,
            'amount' => $amount,
            'currency' => 'UAH',
            'authCode' => $status === 'Approved' ? '541963' : '',
            'email' => 'client@example.com',
            'phone' => '380501234567',
            'createdDate' => time(),
            'processingDate' => time(),
            'cardPan' => '41****8217',
            'cardType' => 'Visa',
            'issuerBankCountry' => 'Ukraine',
            'issuerBankName' => 'Test',
            'recToken' => '',
            'transactionStatus' => $status,
            'reason' => $status === 'Approved' ? 'Ok' : 'Declined by bank',
            'reasonCode' => $status === 'Approved' ? 1100 : 1101,
            'fee' => 0,
            'paymentSystem' => 'card',
        ], $over);
        $parts = [];
        foreach (['merchantAccount', 'orderReference', 'amount', 'currency', 'authCode', 'cardPan', 'transactionStatus', 'reasonCode'] as $k) {
            $parts[] = (string)$d[$k];
        }
        $d['merchantSignature'] = hash_hmac('md5', implode(';', $parts), $secret ?? Wfp::secret());
        return json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** POST /pay/wayforpay без куки → [код, JSON, сире тіло] */
    private static function wfp(string $body, string $type = 'application/json'): array
    {
        [$code, $h, $out] = self::fetch('/pay/wayforpay', null, $body, ['Content-Type: ' . $type]);
        return [$code, (array)json_decode($out, true), $out, $h];
    }

    private function assertAccepted(array $r, string $ref): void
    {
        [$code, $json, $raw, $h] = $r;
        $this->assertSame(200, $code, $raw);
        $this->assertMatchesRegularExpression('#^content-type:\s*application/json#mi', $h);
        $this->assertSame(['orderReference', 'status', 'time', 'signature'], array_keys($json));
        $this->assertSame([$ref, 'accept'], [$json['orderReference'], $json['status']]);
        $this->assertEqualsWithDelta(time(), $json['time'], 10);
        $this->assertSame(hash_hmac('md5', $ref . ';accept;' . $json['time'], Wfp::secret()), $json['signature']);
    }

    private function payment(string $ref): ?array
    {
        return Sql::one('SELECT * FROM design_wfp_payments WHERE order_reference = ?', [$ref]);
    }

    private function paymentsCount(int $orderId): int
    {
        return (int)Sql::value('SELECT COUNT(*) FROM design_wfp_payments WHERE order_id = ?', [$orderId]);
    }

    /** Симлінки cloud-links (ci і cf) на макети замовлення */
    private static function links(int $orderId): array
    {
        $out = [];
        foreach (['/home/connect/cloud-links/ci', '/home/connect/cloud-links/cf'] as $root) {
            exec('find ' . escapeshellarg($root) . ' -type l -lname ' . escapeshellarg(Paths::root() . "/layouts/$orderId/*"), $out);
        }
        return $out;
    }

    private function status(int $orderId): int
    {
        return (int)Sql::value('SELECT status FROM design_orders WHERE id = ?', [$orderId]);
    }

    // ---------- тести ----------

    /**
     * Вкладка «Visa/Mastercard»: «На балансі X · Сума покупки P · Сплатити карткою Y» і кнопка «Сплатити Y грн карткою» (форма
     * POST /orders/{id}/card), рахунок — «Незабаром»; вистачає реальних грошей — підказка і перехід на «З балансу»; у мінусі в
     * межах кредиту — карткою вся ціна; боржник — вимкнено з поясненням. GET /orders/{id}/buy віддає й свіжу вкладку картки
     */
    public function test_card_tab_amounts_and_debtor(): void
    {
        [$orderId] = $this->order(1200, 1000);
        $this->money($this->client, 500);

        [$code, , $html] = self::fetch("/orders/$orderId/", $this->client);
        $this->assertSame(200, $code);
        // Вкладка картки увімкнена, рахунок — «Незабаром»
        $this->assertMatchesRegularExpression('~<button[^>]*data-pay-tab="card"(?![^>]*disabled)[^>]*>\s*<i class="fal fa-credit-card"></i><span>Visa/Mastercard</span>\s*</button>~u', $html);
        $this->assertMatchesRegularExpression('~<button[^>]*disabled[^>]*><i class="fal fa-file-invoice"></i><span>Виставити рахунок</span> <span class="pay-soon">Незабаром</span></button>~u', $html);
        $card = self::text(self::cardPanel($html));
        foreach (['На балансі 500 грн', 'Сума покупки 1 200 грн', 'Сплатити карткою 700 грн', 'Сплатити 700 грн карткою'] as $s) {
            $this->assertStringContainsString($s, $card, $s);
        }
        $this->assertMatchesRegularExpression('~<form[^>]*method="post"[^>]*action="/orders/' . $orderId . '/card"~', self::cardPanel($html));
        $this->assertMatchesRegularExpression('~<input type="hidden" name="card" value="700">~', self::cardPanel($html));
        $this->assertMatchesRegularExpression('~<input type="hidden" name="csrf" value="[0-9a-f]{64}">~', self::cardPanel($html));

        // Свіжа вкладка картки — з GET /orders/{id}/buy
        [$code, $q] = self::getJson("/orders/$orderId/buy", $this->client);
        $this->assertSame(200, $code);
        $this->assertSame([700, false], [$q['quote']['card'], $q['quote']['debtor']]);
        $this->assertStringContainsString('Сплатити 700 грн карткою', self::text($q['card_html']));
        $this->assertStringNotContainsString(Wfp::secret(), json_encode($q));

        // Вистачає на балансі: картка не потрібна — підказка й перехід на «З балансу», форми немає
        $this->money($this->client, 5000);
        [, $q] = self::getJson("/orders/$orderId/buy", $this->client);
        $this->assertSame(0, $q['quote']['card']);
        $this->assertStringContainsString('Вистачає на балансі — оплатіть з балансу', self::text($q['card_html']));
        $this->assertStringContainsString('data-pay-goto="balance"', $q['card_html']);
        $this->assertStringNotContainsString('<form', $q['card_html']);
        [, , $html] = self::fetch("/orders/$orderId/", $this->client);
        $this->assertStringContainsString('Вистачає на балансі — оплатіть з балансу', self::text(self::cardPanel($html)));

        // У мінусі в межах кредиту: карткою вся ціна (кредит не використовується)
        $this->money($this->client, -300, 1000);
        [, $q] = self::getJson("/orders/$orderId/buy", $this->client);
        $this->assertStringContainsString('Сплатити карткою 1 200 грн', self::text($q['card_html']));
        $this->assertStringContainsString('На балансі -300 грн', self::text($q['card_html']));

        // Боржник: кнопка вимкнена, пояснення, форми немає
        $this->money($this->client, -2000, 1000);
        [, , $html] = self::fetch("/orders/$orderId/", $this->client);
        $panel = self::cardPanel($html);
        $this->assertStringContainsString(self::DEBTOR, self::text($panel));
        $this->assertMatchesRegularExpression('~<button[^>]*data-pay-card-submit[^>]*disabled~', $panel);
        $this->assertStringNotContainsString('<form', $panel);
        [, $q] = self::getJson("/orders/$orderId/buy", $this->client);
        $this->assertTrue($q['quote']['debtor']);
        $this->assertStringContainsString(self::DEBTOR, self::text($q['card_html']));

        // Нічого не створено
        $this->assertSame(0, $this->paymentsCount($orderId));
        $this->assertSame([], $this->transactions());
    }

    /**
     * POST /orders/{id}/card: сторінка з формою на https://secure.wayforpay.com/pay, що відправляється сама (поля Purchase,
     * підпис — ключем магазину, секрету в HTML немає); відмови — сторінка замовлення з текстом і без платежу
     */
    public function test_create_returns_autoform_with_signature_no_secret(): void
    {
        [$orderId] = $this->order(1200, 1000);
        $this->money($this->client, 500);

        [$code, $html] = $this->card($orderId, $this->client, 700);
        $this->assertSame(200, $code, self::text($html));
        $this->assertMatchesRegularExpression('~<form[^>]*id="wfp-pay"[^>]*method="post"[^>]*action="https://secure\.wayforpay\.com/pay"[^>]*accept-charset="utf-8"~', $html);
        $this->assertMatchesRegularExpression('~document\.getElementById\(\'wfp-pay\'\)\.submit\(\)~', $html, 'форма відправляється сама');
        $this->assertStringContainsString('Перейти до оплати', self::text($html), 'без JS — кнопка');
        $this->assertStringNotContainsString(Wfp::secret(), $html);

        $f = self::formFields($html);
        $p = Sql::one('SELECT * FROM design_wfp_payments WHERE order_id = ?', [$orderId]);
        $this->assertNotNull($p);
        $ref = 'design-' . $orderId . '-' . $p['id'];
        $this->assertSame([700, 1200, 'New', 0, 0], [(int)$p['amount'], (int)$p['price_client'], $p['status'], (int)$p['credited'], (int)$p['result']]);
        $this->assertSame(Wfp::merchant(), $f['merchantAccount']);
        $this->assertSame(Wfp::domain(), $f['merchantDomainName']);
        $this->assertSame($ref, $f['orderReference']);
        $this->assertSame(['700', 'UAH', 'UA'], [$f['amount'], $f['currency'], $f['language']]);
        $this->assertSame(['Майстерня дизайну: макети №' . $orderId], $f['productName']);
        $this->assertSame([['1'], ['700']], [$f['productCount'], $f['productPrice']]);
        $this->assertSame('https://dev.design.wolf.ua/orders/' . $orderId . '/?pay=' . $ref, $f['returnUrl']);
        $this->assertSame('https://dev.design.wolf.ua/pay/wayforpay', $f['serviceUrl']);
        $this->assertEqualsWithDelta(time(), (int)$f['orderDate'], 10);
        $sign = implode(';', [$f['merchantAccount'], $f['merchantDomainName'], $f['orderReference'], $f['orderDate'], $f['amount'], $f['currency'],
            ...$f['productName'], ...$f['productCount'], ...$f['productPrice']]);
        $this->assertSame(hash_hmac('md5', $sign, Wfp::secret()), $f['merchantSignature'], 'незалежний HMAC-MD5');

        // Відмови: сума змінилась, застаріла сесія, сміття в сумі, боржник, не клієнт — платежу немає
        $n = $this->paymentsCount($orderId);
        [$code, $html] = $this->card($orderId, $this->client, 600);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('Сума змінилася', self::text($html));
        $this->assertStringContainsString('Оплата: звідки?', self::text($html), 'та сама сторінка замовлення');
        [$code, $html] = $this->card($orderId, $this->client, 700, str_repeat('0', 64));
        $this->assertSame(403, $code);
        $this->assertStringContainsString('Сесія застаріла', self::text($html));
        foreach (['', '0', '-700', '700.5', '7e2', '9999999999'] as $bad) {
            [$code, $html] = $this->card($orderId, $this->client, $bad);
            $this->assertSame(422, $code, "card '$bad'");
            $this->assertStringContainsString('Сума змінилася', self::text($html), "card '$bad'");
        }
        $this->money($this->client, -2000, 1000);
        [$code, $html] = $this->card($orderId, $this->client, 1200);
        $this->assertSame(422, $code);
        $this->assertStringContainsString(self::DEBTOR, self::text($html));
        [$code] = $this->card($orderId, $this->designer, 700);
        $this->assertSame(404, $code, 'дизайнер платіж клієнта не створює');
        $this->assertSame($n, $this->paymentsCount($orderId));
        $this->assertSame([], $this->transactions());
    }

    /**
     * Повний шлях: платіж зі сторінки → підтвердження WayForPay (JSON без куки й CSRF, підписаний ключем магазину) → accept,
     * поповнення Y, купівля, «Куплено»; повтор — accept без змін; клієнт повертається POST-ом на returnUrl → 303 на GET і
     * бачить «Оплачено карткою»
     */
    public function test_callback_endpoint_full_flow(): void
    {
        [$orderId] = $this->order(1200, 1000);
        $this->money($this->client, 500);
        $this->money($this->designer, 70);
        $this->bought[] = $orderId;
        [$ref] = $this->startPayment($orderId, 700);

        // Клієнт повернувся раніше за підтвердження: POST returnUrl (без куки, без csrf) → 303 на ту саму адресу GET-ом, нічого не змінено
        [$code, $h] = self::fetch("/orders/$orderId/?pay=" . rawurlencode($ref), null,
            ['orderReference' => $ref, 'transactionStatus' => 'Approved', 'merchantSignature' => 'x']);
        $this->assertSame(303, $code);
        $this->assertMatchesRegularExpression('~^location:\s*/orders/' . $orderId . '/\?pay=' . preg_quote($ref, '~') . '\s*$~mi', $h);
        [$code, $h] = self::fetch("/orders/$orderId/?pay=evil%22%3E", null, ['x' => '1']);
        $this->assertSame(303, $code);
        $this->assertMatchesRegularExpression('~^location:\s*/orders/' . $orderId . '/\s*$~mi', $h, 'сміття в pay — без нього');
        $this->assertSame([], $this->transactions());
        [, , $html] = self::fetch("/orders/$orderId/?pay=" . rawurlencode($ref), $this->client);
        $this->assertStringContainsString('Платіж обробляється…', self::text($html));
        $this->assertMatchesRegularExpression('~data-pay-state[^>]*data-pay-wait~', $html);
        $this->assertStringContainsString('/assets/js/pay-state.js', $html);
        // Поки чекаємо: «Купую» вимкнена з «Чекаємо підтвердження оплати карткою», «натисніть «Купую»» схована
        $this->assertMatchesRegularExpression('~<button[^>]*data-ws-buy[^>]*data-pay-waiting[^>]*disabled~', $html);
        $this->assertMatchesRegularExpression('~<div class="ws-soon"[^>]*data-ws-buy-wait>Чекаємо підтвердження оплати карткою</div>~u', $html);
        $this->assertMatchesRegularExpression('~<div class="ws-soon"[^>]*data-ws-buy-hint hidden>~', $html);
        $this->assertMatchesRegularExpression('~<div class="alert-d [a-z]+ ws-turn" data-ws-turn[^>]*data-pay-hide hidden>~', $html);
        // Без ?pay — звичайний вигляд; повторна оплата карткою протягом 3 хв — відмова сервера
        [, , $plain] = self::fetch("/orders/$orderId/", $this->client);
        $this->assertMatchesRegularExpression('~<button[^>]*data-ws-buy(?![^>]*disabled)[^>]*>~', $plain);
        $this->assertDoesNotMatchRegularExpression('~data-pay-waiting|data-pay-hide~', $plain);
        [$code, $again] = $this->card($orderId, $this->client, 700);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('Попередня оплата карткою ще обробляється — зачекайте кілька хвилин', self::text($again));
        $this->assertSame(1, $this->paymentsCount($orderId));

        // Підтвердження: amount — число в JSON
        $r = self::wfp(self::callbackBody($ref, 700));
        $this->assertAccepted($r, $ref);
        $this->assertSame(OrderStatus::PURCHASED, $this->status($orderId));
        $this->assertSame(['inv_sum' => 0, 'credit' => 0], array_intersect_key($this->balance($this->client), ['inv_sum' => 1, 'credit' => 1]));
        $this->assertSame(1070, $this->balance($this->designer)['inv_sum']);
        $tr = $this->transactions();
        $this->assertSame([
            [$this->client, 700, '[design] Поповнення карткою, замовлення №' . $orderId, $ref],
            [$this->client, -1200, "[design] Оплата замовлення №$orderId", null],
            [$this->designer, 1000, "[design] Гонорар за замовлення №$orderId", null],
        ], array_map(static fn($t) => [(int)$t['customer_id'], (int)$t['payment_done'], $t['paymethod'], $t['paymethod'] === '[design] Поповнення карткою, замовлення №' . $orderId ? $t['payu_id'] : null], $tr));
        $p = $this->payment($ref);
        $this->assertSame(['Approved', 1, 1], [$p['status'], (int)$p['credited'], (int)$p['result']]);
        $this->assertCount(1, $this->purchases($orderId));

        // Повтор — accept, нічого не змінено
        $r = self::wfp(self::callbackBody($ref, 700));
        $this->assertAccepted($r, $ref);
        $this->assertCount(3, $this->transactions());
        $this->assertCount(1, $this->purchases($orderId));

        // Стан для опитування і сторінка після повернення
        [$code, $s] = self::getJson("/orders/$orderId/card/" . rawurlencode($ref), $this->client);
        $this->assertSame(200, $code);
        $this->assertSame(['status' => 'Approved', 'result' => 1, 'text' => 'Оплачено карткою', 'wait' => false], $s);
        [, , $html] = self::fetch("/orders/$orderId/?pay=" . rawurlencode($ref), $this->client);
        $text = self::text($html);
        $this->assertStringContainsString('Оплачено карткою — макети ваші', $text, 'тост');
        $this->assertStringNotContainsString('Платіж обробляється', $text);
        $this->assertStringNotContainsString('pay-state.js', $html);
        $this->assertStringContainsString('Макети ваші', $text);
        $this->assertStringNotContainsString('data-ws-buy', $html);
        [, , $html] = self::fetch("/orders/$orderId/?done=card", $this->client);
        $this->assertStringContainsString('Оплачено карткою — макети ваші', self::text($html));
    }

    /**
     * Підробка: невірний підпис / чужий ключ, чужий merchantAccount, інша сума, невідомий orderReference, не JSON, порожнє тіло —
     * 400 без змін; GET — 404. Секрету у відповідях немає
     */
    public function test_callback_endpoint_rejects_forgery(): void
    {
        [$orderId] = $this->order(1200, 1000);
        $this->money($this->client, 500);
        $this->money($this->designer, 70);
        [$ref] = $this->startPayment($orderId, 700);
        $before = $this->payment($ref);
        $balances = [$this->balance($this->client), $this->balance($this->designer)];

        $good = json_decode(self::callbackBody($ref, 700), true);
        $cases = [
            'чужий ключ' => self::callbackBody($ref, 700, 'Approved', [], 'not-the-shop-secret'),
            'зіпсований підпис' => json_encode(['merchantSignature' => str_repeat('a', 32)] + $good),
            'без підпису' => json_encode(array_diff_key($good, ['merchantSignature' => 1])),
            'змінена сума після підпису' => json_encode(['amount' => 1] + $good),
            'чужий магазин' => self::callbackBody($ref, 700, 'Approved', ['merchantAccount' => 'other_shop']),
            'інша сума' => self::callbackBody($ref, 600),
            'інша валюта' => self::callbackBody($ref, 700, 'Approved', ['currency' => 'USD']),
            'невідомий orderReference' => self::callbackBody('design-' . $orderId . '-999999999', 700),
            'не JSON' => 'orderReference=' . $ref . '&transactionStatus=Approved',
            'порожнє тіло' => '',
            'JSON-рядок' => '"Approved"',
        ];
        foreach ($cases as $name => $body) {
            [$code, $json, $raw] = self::wfp($body);
            $this->assertSame(400, $code, "$name: $raw");
            $this->assertSame(['error' => 'Невірний запит'], $json, $name);
            $this->assertStringNotContainsString(Wfp::secret(), $raw, $name);
        }
        // Справжнє тіло з типом форми (як може надіслати WayForPay) — теж читається з php://input; Declined — accept без грошей
        $r = self::wfp(self::callbackBody($ref, 700, 'Declined'), 'application/x-www-form-urlencoded');
        $this->assertAccepted($r, $ref);
        $this->assertSame(404, self::fetch('/pay/wayforpay', null)[0], 'GET — немає такої сторінки');

        $this->assertSame($balances, [$this->balance($this->client), $this->balance($this->designer)]);
        $this->assertSame([], $this->transactions());
        $this->assertSame([], $this->purchases($orderId));
        $after = $this->payment($ref);
        $this->assertSame(['Declined', 0, 0], [$after['status'], (int)$after['credited'], (int)$after['result']]);
        $this->assertSame(array_diff_key($before, ['status' => 1, 'raw' => 1, 'updated' => 1]), array_diff_key($after, ['status' => 1, 'raw' => 1, 'updated' => 1]));
        $this->assertSame(OrderStatus::IN_WORK, $this->status($orderId));
    }

    /**
     * GET /orders/{id}/card/{ref}: лише свій платіж свого замовлення ({status, result, text, wait} — без сум, raw і секрету);
     * чужий, з іншого замовлення, невідомий — 404. Плашка на сторінці — лише для свого платежу; Declined — «не пройшов»
     */
    public function test_state_endpoint_own_only(): void
    {
        [$orderId] = $this->order(1200, 1000);
        [$otherOrder] = $this->order(800, 640);
        $this->money($this->client, 500);
        [$ref] = $this->startPayment($orderId, 700);

        [$code, $s, $h] = self::getJson("/orders/$orderId/card/" . rawurlencode($ref), $this->client);
        $this->assertSame(200, $code);
        $this->assertMatchesRegularExpression('#^content-type:\s*application/json#mi', $h);
        $this->assertSame(['status' => 'New', 'result' => 0, 'text' => 'Платіж обробляється…', 'wait' => true], $s);

        $this->assertSame(404, self::getJson("/orders/$orderId/card/" . rawurlencode($ref), $this->designer)[0], 'чужий клієнт');
        $this->assertSame(404, self::getJson("/orders/$otherOrder/card/" . rawurlencode($ref), $this->client)[0], 'інше замовлення');
        $this->assertSame(404, self::getJson("/orders/$orderId/card/design-$orderId-999999999", $this->client)[0], 'невідомий');
        [$code, $s] = self::getJson("/orders/$orderId/card/x", $this->client);
        $this->assertSame([404, 'Платіж не знайдено'], [$code, $s['error'] ?? null]);

        // Сторінка: свій ref — плашка, чужий — нічого
        [, , $html] = self::fetch("/orders/$otherOrder/?pay=" . rawurlencode($ref), $this->client);
        $this->assertStringNotContainsString('data-pay-state', $html);
        $this->assertStringNotContainsString('Платіж обробляється', self::text($html));
        [, , $html] = self::fetch("/orders/$orderId/?pay=" . rawurlencode($ref), $this->client);
        $this->assertMatchesRegularExpression('~data-pay-state[^>]*data-order="' . $orderId . '"[^>]*data-ref="' . preg_quote($ref, '~') . '"[^>]*data-pay-wait~', $html);

        // Declined — «не пройшов», без опитування
        $r = self::wfp(self::callbackBody($ref, 700, 'Declined'));
        $this->assertSame(200, $r[0]);
        [, $s] = self::getJson("/orders/$orderId/card/" . rawurlencode($ref), $this->client);
        $this->assertSame(['status' => 'Declined', 'result' => 0, 'text' => 'Платіж не пройшов — гроші не списано', 'wait' => false], $s);
        [, , $html] = self::fetch("/orders/$orderId/?pay=" . rawurlencode($ref), $this->client);
        $this->assertStringContainsString('Платіж не пройшов — гроші не списано', self::text($html));
        $this->assertDoesNotMatchRegularExpression('~data-pay-wait~', $html);
        $this->assertStringNotContainsString('pay-state.js', $html);
    }

    /** Вкладка картки: доопрацювання без доплати (P = 0) — «Доплата не потрібна» і перехід; немає нових макетів — причина, без форми */
    public function test_card_tab_no_extra_and_no_layouts(): void
    {
        $this->money($this->client, 0);
        [$free] = $this->order(1200, 1000, 1, OrderStatus::REWORK, ['paid_client' => 1200, 'paid_designer' => 1000]);
        [$code, $q] = self::getJson("/orders/$free/buy", $this->client);
        $this->assertSame(200, $code);
        $this->assertSame([0, 0], [$q['quote']['amount_client'], $q['quote']['card']]);
        $text = self::text($q['card_html']);
        $this->assertStringContainsString('Доплата не потрібна', $text);
        $this->assertStringContainsString('Перейти до «З балансу»', $text);
        $this->assertStringContainsString('data-pay-goto="balance"', $q['card_html']);
        $this->assertStringNotContainsString('<form', $q['card_html']);
        $this->assertStringNotContainsString('Сплатити', $text);

        [$empty] = $this->order(1200, 1000, 0);
        [$code, $q] = self::getJson("/orders/$empty/buy", $this->client);
        $this->assertSame(200, $code);
        $this->assertSame(0, $q['quote']['new_layouts']);
        $this->assertStringContainsString('Немає макетів для купівлі', self::text($q['card_html']));
        $this->assertMatchesRegularExpression('~<button[^>]*data-pay-card-submit[^>]*disabled~', $q['card_html']);
        $this->assertStringNotContainsString('<form', $q['card_html']);
        $this->assertSame(0, $this->paymentsCount($free) + $this->paymentsCount($empty));
    }

    /**
     * Без робочого простору (замовлення скасовано, поки клієнт платив): ще чекаємо — нейтральний рядок «Платіж обробляється…»,
     * опитування немає; не пройшов — причина
     */
    public function test_no_workspace_shows_notice(): void
    {
        [$orderId] = $this->order(1200, 1000);
        $this->money($this->client, 500);
        [$ref] = $this->startPayment($orderId, 700);
        Sql::exec('UPDATE design_orders SET status = ?, cancel_reason = ?, cancelled_at = NOW() WHERE id = ?',
            [OrderStatus::CANCELLED, 'Клієнт передумав', $orderId]);
        [$code, , $html] = self::fetch("/orders/$orderId/?pay=" . rawurlencode($ref), $this->client);
        $this->assertSame(200, $code);
        $this->assertStringContainsString("Платіж обробляється… Якщо гроші списано, вони з'являться на балансі wolf.ua", self::text($html));
        $this->assertStringContainsString('data-pay-notice', $html);
        $this->assertStringNotContainsString('pay-state.js', $html);
        $this->assertStringNotContainsString('data-ws-buy', $html);

        $this->assertSame(200, self::wfp(self::callbackBody($ref, 700, 'Declined'))[0]);
        [, , $html] = self::fetch("/orders/$orderId/?pay=" . rawurlencode($ref), $this->client);
        $this->assertStringContainsString('Платіж не пройшов — гроші не списано', self::text($html));
        $this->assertStringNotContainsString('data-pay-notice', $html);
        $this->assertSame([], $this->transactions());
    }

    /**
     * Виняток, що вийшов із CardPayments::callback (тут — зламана конфігурація, tests/fixtures/pay-wayforpay-page.php під
     * вбудованим `php -S`), — 500 {error: «Тимчасова помилка»} без тексту винятку; текст — лише в журналі
     */
    public function test_callback_endpoint_500_hides_exception(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $log = (string)tempnam(sys_get_temp_dir(), 'wfp500');
        $root = dirname(__DIR__, 2);
        $proc = proc_open(['php', '-d', 'error_log=' . $log, '-d', 'log_errors=1', '-d', 'display_errors=0', '-S', "127.0.0.1:$port",
            $root . '/tests/fixtures/pay-wayforpay-page.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root);
        try {
            $body = json_encode(['merchantAccount' => 'x', 'orderReference' => 'design-1-1', 'amount' => 700, 'currency' => 'UAH',
                'transactionStatus' => 'Approved', 'merchantSignature' => str_repeat('a', 32)]);
            $out = false;
            $code = 0;
            for ($i = 0; $i < 50 && $out === false; $i++) {
                usleep(100000);
                $ch = curl_init("http://127.0.0.1:$port/pay/wayforpay");
                curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 10]);
                $out = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);
            }
            $this->assertSame(500, $code, (string)$out);
            $this->assertSame(['error' => 'Тимчасова помилка'], json_decode((string)$out, true));
            $this->assertStringNotContainsString('LEAK', (string)$out);
            $this->assertStringNotContainsString('LogicException', (string)$out);
            usleep(200000);
            $this->assertStringContainsString('LEAK-SECRET-0123456789', (string)file_get_contents($log), 'подробиці — у журналі');
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            @unlink($log);
        }
    }

    /**
     * Сторінка замовлення з ?pay=, а стан платежу не прочитати (збій БД; tests/fixtures/order-page-state-fails.php під
     * вбудованим `php -S`) — 200 без плашки оплати, а не 500; подробиці — лише в журналі
     */
    public function test_order_page_survives_state_failure(): void
    {
        [$orderId] = $this->order(1200, 960);
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $log = (string)tempnam(sys_get_temp_dir(), 'ordst');
        $root = dirname(__DIR__, 2);
        $proc = proc_open(['php', '-d', 'error_log=' . $log, '-d', 'log_errors=1', '-d', 'display_errors=0', '-S', "127.0.0.1:$port",
            $root . '/tests/fixtures/order-page-state-fails.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root);
        try {
            $ref = 'design-' . $orderId . '-999999';
            $out = false;
            $code = 0;
            for ($i = 0; $i < 50 && $out === false; $i++) {
                usleep(100000);
                $ch = curl_init("http://127.0.0.1:$port/orders/$orderId/?pay=" . rawurlencode($ref));
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => self::UA,
                    CURLOPT_HTTPHEADER => ['Cookie: ' . self::cookie($this->client)], CURLOPT_TIMEOUT => 20]);
                $out = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);
            }
            $this->assertSame(200, $code, mb_substr((string)$out, 0, 500));
            $this->assertStringContainsString('№' . $orderId, self::text((string)$out));
            $this->assertStringNotContainsString('data-pay-state', (string)$out);
            $this->assertStringNotContainsString('PDOException', (string)$out);
            usleep(200000);
            $this->assertStringContainsString('стан оплати карткою "' . $ref . '" замовлення ' . $orderId, (string)file_get_contents($log));
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            @unlink($log);
        }
        $this->assertSame(['id', 'order_id'], array_slice(array_column(Sql::all('SHOW COLUMNS FROM design_wfp_payments'), 'Field'), 0, 2), 'справжня таблиця на місці');
    }
}
