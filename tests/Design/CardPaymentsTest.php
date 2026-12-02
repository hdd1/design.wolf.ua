<?php

use Design\CardPayments;
use Design\Config;
use Design\Notify;
use Design\OrderStatus;
use Design\Purchases;
use Design\Sql;
use Design\Wfp;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MoneyFixture.php';

/**
 * Оплата карткою (етап 6, Task 2): платіж WayForPay, підтвердження serviceUrl, стан. Справжні гроші на dev — клієнт
 * DESIGN_TEST_CUSTOMER_ID (29), дизайнер DESIGN_TEST_DESIGNER_ID (25), як у PurchasesTest: тест ставить їм inv_sum / credit /
 * overdraft_*, а в tearDown (і при падінні) повертає все як було, видаляє свої рядки transaction (id > max до тесту,
 * paymethod '[design]%' — і поповнення карткою) і свої design_* (зокрема design_wfp_payments).
 * Підтвердження підписуються тестовим секретом через env DESIGN_WFP_SECRET; справжній WayForPay не викликається.
 * @group db
 */
final class CardPaymentsTest extends TestCase
{
    use MoneyFixture;

    private const MERCHANT = 'test_merch_n1';
    private const SECRET = 'phpunit-wfp-secret-not-real-0123456789';
    private const DOMAIN = 'dev.design.wolf.ua';
    private const ENV = ['DESIGN_WFP_MERCHANT', 'DESIGN_WFP_SECRET', 'DESIGN_WFP_DOMAIN'];
    private const DEBTOR = 'Спершу погасіть заборгованість на wolf.ua';
    private const PAID_NOT_BOUGHT = 'Гроші зараховано на баланс, але покупку не проведено: ';

    private array $oldEnv = [];
    private string $oldMarker = '';
    private string $log = '';
    private string|false $oldLog = false;

    protected function setUp(): void
    {
        // Журнал (відхилені підтвердження) — у тимчасовий файл: перевіряємо його і не засмічуємо вивід
        $this->log = (string)tempnam(sys_get_temp_dir(), 'ncardpay');
        $this->oldLog = ini_set('error_log', $this->log);
        foreach (self::ENV as $k) $this->oldEnv[$k] = getenv($k);
        putenv('DESIGN_WFP_MERCHANT=' . self::MERCHANT);
        putenv('DESIGN_WFP_SECRET=' . self::SECRET);
        putenv('DESIGN_WFP_DOMAIN=' . self::DOMAIN);
        // Тестовий магазин test_merch_n1 дозволено лише на dev (Wfp::usableMerchant) — тут «dev»: каталог-маркер існує
        $this->oldMarker = Config::$devMarker;
        Config::$devMarker = __DIR__;
        $this->moneySetUp();
    }

    protected function tearDown(): void
    {
        $this->moneyTearDown([
            static function (): void {
                CardPayments::$afterLock = null;
                Purchases::$afterLock = null;
                Wfp::$fallback = null;
            },
            function (): void {
                foreach ($this->oldEnv as $k => $v) putenv($v === false ? $k : "$k=$v");
                Config::$devMarker = $this->oldMarker;
            },
            function (): void {
                ini_set('error_log', $this->oldLog === false ? '' : $this->oldLog);
                if ($this->log !== '') @unlink($this->log);
            },
        ]);
    }

    // ---------- підготовка: MoneyFixture (гроші 29/25, замовлення, макети, баланси, transaction) + платежі ----------

    private function payment(string $ref): ?array
    {
        return Sql::one('SELECT * FROM design_wfp_payments WHERE order_reference = ?', [$ref]);
    }

    private function payments(int $orderId): array
    {
        return Sql::all('SELECT * FROM design_wfp_payments WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    /** Платіж для замовлення з поточною недостачею (як вкладка картки): ref і сума Y */
    private function pay(int $orderId): array
    {
        $card = Purchases::quote($orderId, $this->client)['card'];
        $r = CardPayments::create($orderId, $this->client, $card);
        return [$r['fields']['orderReference'], $card];
    }

    /**
     * Підтвердження serviceUrl, як від WayForPay: підписане секретом магазину (env). $amountSigned — як WayForPay записав
     * суму в рядок підпису (null — strval суми з JSON)
     */
    private function cb(string $ref, int|float|string $amount, string $status = 'Approved', array $over = [], ?string $amountSigned = null): array
    {
        $d = array_merge([
            'merchantAccount' => self::MERCHANT,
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
            'transactionStatus' => $status,
            'reason' => $status === 'Approved' ? 'Ok' : 'Declined by bank',
            'reasonCode' => $status === 'Approved' ? 1100 : 1101,
            'fee' => 0,
            'paymentSystem' => 'card',
        ], $over);
        $fields = [];
        foreach (['merchantAccount', 'orderReference', 'amount', 'currency', 'authCode', 'cardPan', 'transactionStatus', 'reasonCode'] as $k) {
            $fields[] = $k === 'amount' && $amountSigned !== null ? $amountSigned : (string)$d[$k];
        }
        $d['merchantSignature'] = hash_hmac('md5', implode(';', $fields), Wfp::secret());
        return $d;
    }

    /** Відповідь «accept» на ref, підписана тим самим секретом */
    private function assertAccepted(array $r, string $ref): void
    {
        $this->assertSame(200, $r['code']);
        $this->assertSame(['orderReference', 'status', 'time', 'signature'], array_keys($r['body']));
        $this->assertSame([$ref, 'accept'], [$r['body']['orderReference'], $r['body']['status']]);
        $this->assertEqualsWithDelta(time(), $r['body']['time'], 5);
        $this->assertSame(hash_hmac('md5', $ref . ';accept;' . $r['body']['time'], self::SECRET), $r['body']['signature']);
    }

    /** Нічого не рушилось: баланси, transaction, покупки, рядок платежу */
    private function assertUntouched(string $ref, array $paymentBefore, array $clientBefore, array $designerBefore): void
    {
        $this->assertSame($clientBefore, $this->balance($this->client));
        $this->assertSame($designerBefore, $this->balance($this->designer));
        $this->assertSame([], $this->transactions());
        $this->assertSame($paymentBefore, $this->payment($ref));
        $this->assertSame([], $this->purchases((int)$paymentBefore['order_id']));
    }

    // ---------- create ----------

    public function test_create_amount_is_shortfall(): void
    {
        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $t0 = time();

        $r = CardPayments::create($orderId, $this->client, 700);

        $this->assertSame('https://secure.wayforpay.com/pay', $r['action']);
        $f = $r['fields'];
        $rows = $this->payments($orderId);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $ref = "design-$orderId-{$row['id']}";
        $this->assertSame($ref, $f['orderReference']);
        $this->assertSame([$this->client, $ref, 700, 1200, 'New', 0, 0, null, null, null, null],
            [(int)$row['customer_id'], $row['order_reference'], (int)$row['amount'], (int)$row['price_client'], $row['status'],
             (int)$row['credited'], (int)$row['result'], $row['result_text'], $row['transaction_id'], $row['purchase_id'], $row['raw']]);

        $this->assertSame(self::MERCHANT, $f['merchantAccount']);
        $this->assertSame(self::DOMAIN, $f['merchantDomainName']);
        $this->assertSame('700', $f['amount'], 'сума у формі — рядком, тим самим, що в підписі');
        $this->assertSame('UAH', $f['currency']);
        $this->assertEqualsWithDelta($t0, (int)$f['orderDate'], 5);
        $this->assertSame(["Майстерня дизайну: макети №$orderId"], $f['productName']);
        $this->assertSame(['1'], $f['productCount']);
        $this->assertSame(['700'], $f['productPrice']);
        $this->assertSame(Config::siteUrl() . "/orders/$orderId/?pay=$ref", $f['returnUrl']);
        $this->assertSame(Config::siteUrl() . '/pay/wayforpay', $f['serviceUrl']);
        $this->assertSame('UA', $f['language']);
        // Підпис — рівно від тих рядків, що підуть у форму (незалежно від класу)
        $line = implode(';', [self::MERCHANT, self::DOMAIN, $ref, $f['orderDate'], '700', 'UAH', "Майстерня дизайну: макети №$orderId", '1', '700']);
        $this->assertSame(hash_hmac('md5', $line, self::SECRET), $f['merchantSignature']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        foreach ($f as $k => $v) {
            $this->assertTrue(is_string($v) || (is_array($v) && array_is_list($v) && array_filter($v, 'is_string') === $v), "поле $k — рядок або список рядків");
        }
        // Дані клієнта — лише якщо є (ім'я, телефон 380…)
        $c = Sql::one('SELECT first_name, last_name, phone FROM customers WHERE id = ?', [$this->client]);
        if (trim((string)$c['first_name']) !== '') $this->assertSame(trim((string)$c['first_name']), $f['clientFirstName']);
        else $this->assertArrayNotHasKey('clientFirstName', $f);
        if (isset($f['clientPhone'])) $this->assertMatchesRegularExpression('/^380\d{9}$/', $f['clientPhone']);

        // Створення платежу гроші не рухає
        $this->assertSame(500, $this->balance($this->client)['inv_sum']);
        $this->assertSame([], $this->transactions());

        // Баланс у мінусі (в межах кредиту) — карткою вся ціна; кожна спроба — новий рядок (попередня — покинута понад 3 хв тому)
        $this->money($this->client, -300, 1000);
        Sql::exec('UPDATE design_wfp_payments SET created = NOW() - INTERVAL 10 MINUTE WHERE order_reference = ?', [$ref]);
        $r2 = CardPayments::create($orderId, $this->client, 1200);
        $this->assertSame(['1200', ['1200']], [$r2['fields']['amount'], $r2['fields']['productPrice']]);
        $this->assertNotSame($ref, $r2['fields']['orderReference']);
        $this->assertCount(2, $this->payments($orderId));
        $this->assertSame([1200, 1200], [(int)$this->payment($r2['fields']['orderReference'])['amount'],
            (int)$this->payment($r2['fields']['orderReference'])['price_client']]);

        // Доопрацювання з доплатою: P — різниця з уже сплаченим, Y — її недостача
        [$rework] = $this->order(1000, 800, 0, OrderStatus::REWORK, ['paid_client' => 800, 'paid_designer' => 640]);
        $this->layout($rework, 'Новий');
        $this->money($this->client, 50);
        $r3 = CardPayments::create($rework, $this->client, 150);
        $this->assertSame('150', $r3['fields']['amount']);
        $this->assertSame([150, 200], [(int)$this->payment($r3['fields']['orderReference'])['amount'],
            (int)$this->payment($r3['fields']['orderReference'])['price_client']]);
    }

    public function test_create_refuses_debtor_and_no_card_needed(): void
    {
        [$orderId] = $this->order(1200, 960);

        // Боржник: за межею кредиту або з простроченим овердрафтом
        $this->money($this->client, -1500, 1000);
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 1200), self::DEBTOR);
        $this->money($this->client, -100, 100000, ['overdraft_start' => date('Y-m-d', strtotime('-40 days')), 'overdraft_days' => 30]);
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 1200), self::DEBTOR);

        // Вистачає реальних грошей — картка не потрібна
        $this->money($this->client, 1200);
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 0), 'Вистачає на балансі — оплатіть з балансу');
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 700), 'Вистачає на балансі — оплатіть з балансу');
        [$zero] = $this->order(800, 640, 1, OrderStatus::REWORK, ['paid_client' => 800, 'paid_designer' => 640]);
        $this->money($this->client, 0);
        $this->assertRefused(fn() => CardPayments::create($zero, $this->client, 0), 'Вистачає на балансі — оплатіть з балансу');

        // Ті самі умови, що для купівлі з балансу
        [$empty] = $this->order(1200, 960, 0);
        $this->assertRefused(fn() => CardPayments::create($empty, $this->client, 1200), 'Немає макетів для купівлі');
        $this->money($this->client, 0, 0, ['parent_id' => $this->designer]);
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 1200), 'З субакаунта купити не можна — потрібен основний акаунт wolf.ua');
        $this->money($this->client, 0);
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->designer, 1200), 'Замовлення не знайдено');
        $this->assertRefused(fn() => CardPayments::create($orderId + 1000000, $this->client, 1200), 'Замовлення не знайдено');
        Sql::exec('UPDATE design_orders SET status = ? WHERE id = ?', [OrderStatus::PURCHASED, $orderId]);
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 1200), 'Макети вже куплено');
        foreach ([OrderStatus::CANCELLED, OrderStatus::COLLECTING] as $status) {
            Sql::exec('UPDATE design_orders SET status = ? WHERE id = ?', [$status, $orderId]);
            $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 1200), 'Замовлення зараз не можна купити');
        }

        $this->assertSame(0, (int)Sql::value('SELECT COUNT(*) FROM design_wfp_payments WHERE order_id IN (' . implode(',', $this->orders) . ')'));
        $this->assertSame([], $this->transactions());
    }

    public function test_create_price_changed(): void
    {
        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 600), 'Сума змінилася');
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 1200), 'Сума змінилася');
        // Баланс змінився, поки вікно було відкрите
        $this->money($this->client, 600);
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 700), 'Сума змінилася');
        $this->assertSame([], $this->payments($orderId));
        CardPayments::create($orderId, $this->client, 600);
        $this->assertCount(1, $this->payments($orderId));
    }

    /**
     * Попередня оплата карткою ще обробляється (New, не зараховано, створена < 3 хв тому) — новий платіж того ж замовлення
     * не створюється; давніший New (покинута сторінка WayForPay), не-New (Declined), зарахований чи платіж іншого замовлення — не заважають
     */
    public function test_create_refuses_while_previous_pending(): void
    {
        $pending = 'Попередня оплата карткою ще обробляється — зачекайте кілька хвилин';
        [$orderId] = $this->order(1200, 960);
        [$other] = $this->order(800, 640);
        $this->money($this->client, 500);
        $first = CardPayments::create($orderId, $this->client, 700)['fields']['orderReference'];
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 700), $pending);
        $this->assertCount(1, $this->payments($orderId));
        CardPayments::create($other, $this->client, 300);   // інше замовлення — можна
        $this->assertCount(1, $this->payments($other));

        // Межа вікна: 2 хв 50 с тому — ще чекаємо; 3 хв 10 с тому — уже ні
        Sql::exec('UPDATE design_wfp_payments SET created = NOW() - INTERVAL 170 SECOND WHERE order_reference = ?', [$first]);
        $this->assertRefused(fn() => CardPayments::create($orderId, $this->client, 700), $pending);
        Sql::exec('UPDATE design_wfp_payments SET created = NOW() - INTERVAL 190 SECOND WHERE order_reference = ?', [$first]);
        $second = CardPayments::create($orderId, $this->client, 700)['fields']['orderReference'];
        $this->assertCount(2, $this->payments($orderId));

        // Свіжий, але вже Declined (підтвердження прийшло) — не заважає; зарахований — теж
        Sql::exec("UPDATE design_wfp_payments SET status = 'Declined' WHERE order_reference = ?", [$second]);
        $third = CardPayments::create($orderId, $this->client, 700)['fields']['orderReference'];
        Sql::exec("UPDATE design_wfp_payments SET status = 'Approved', credited = 1 WHERE order_reference = ?", [$third]);
        CardPayments::create($orderId, $this->client, 700);
        $this->assertCount(4, $this->payments($orderId));
        $this->assertSame([], $this->transactions());
    }

    // ---------- callback ----------

    public function test_callback_bad_signature_400_nothing_changes(): void
    {
        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $this->money($this->designer, 0);
        [$ref] = $this->pay($orderId);
        $before = $this->payment($ref);
        $c = $this->balance($this->client);
        $d = $this->balance($this->designer);

        $good = $this->cb($ref, 700);
        $forged = [
            'чужий підпис' => ['merchantSignature' => hash_hmac('md5', 'x', self::SECRET)] + $good,
            'підпис чужим ключем' => ['merchantSignature' => hash_hmac('md5', implode(';', [self::MERCHANT, $ref, '700', 'UAH', '541963', '41****8217', 'Approved', '1100']), 'other')] + $good,
            'без підпису' => array_diff_key($good, ['merchantSignature' => 1]),
            'підміна статусу' => ['transactionStatus' => 'Approved'] + $this->cb($ref, 700, 'Declined'),
            'підміна суми' => ['amount' => 70000] + $good,
            'порожньо' => [],
            'масив замість рядка' => ['orderReference' => [$ref]] + $good,
        ];
        foreach ($forged as $what => $data) {
            $r = CardPayments::callback($data);
            $this->assertSame(400, $r['code'], $what);
            $this->assertNull($r['after'], $what);
            $this->assertArrayNotHasKey('signature', $r['body'], $what);
            $this->assertStringNotContainsString(self::SECRET, json_encode($r['body']), $what);
            $this->assertUntouched($ref, $before, $c, $d);
        }

        $log = (string)file_get_contents($this->log);
        $this->assertStringContainsString('невірний підпис', $log);
        $this->assertStringContainsString($ref, $log);
        $this->assertStringNotContainsString(self::SECRET, $log);
        $this->assertStringNotContainsString($good['merchantSignature'], $log, 'підпис у журнал не пишемо');

        // Секрету немає ніде — 503 (WayForPay повторить), нічого не змінено
        putenv('DESIGN_WFP_SECRET');
        Wfp::$fallback = static fn(string $key) => null;
        $r = CardPayments::callback($good);
        $this->assertSame(503, $r['code']);
        $this->assertNull($r['after']);
        $this->assertUntouched($ref, $before, $c, $d);
        putenv('DESIGN_WFP_SECRET=' . self::SECRET);
        Wfp::$fallback = null;

        // Секрет є, а merchant у конфігурації немає — теж 503 (не «чужий магазин»), нічого не змінено
        putenv('DESIGN_WFP_MERCHANT');
        Wfp::$fallback = static fn(string $key) => null;
        $r = CardPayments::callback($good);
        $this->assertSame(503, $r['code']);
        $this->assertNull($r['after']);
        $this->assertUntouched($ref, $before, $c, $d);
        putenv('DESIGN_WFP_MERCHANT=' . self::MERCHANT);
        Wfp::$fallback = null;

        // Справжнє — проходить
        $this->assertAccepted(CardPayments::callback($good), $ref);
        $this->assertSame(1, (int)$this->payment($ref)['result']);
    }

    public function test_callback_wrong_amount_or_currency_or_merchant(): void
    {
        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $this->money($this->designer, 0);
        [$ref, $card] = $this->pay($orderId);
        $this->assertSame(700, $card);
        $before = $this->payment($ref);
        $c = $this->balance($this->client);
        $d = $this->balance($this->designer);

        // Підписано правильно, але дані не наші
        $cases = [
            'менша сума' => $this->cb($ref, 699),
            'більша сума' => $this->cb($ref, 700.01),
            'ціна покупки замість недостачі' => $this->cb($ref, 1200),
            'нечислова сума' => $this->cb($ref, 'abc'),
            'валюта' => $this->cb($ref, 700, 'Approved', ['currency' => 'USD']),
            'чужий магазин' => $this->cb($ref, 700, 'Approved', ['merchantAccount' => 'other_merchant']),
            'невідомий orderReference' => $this->cb("design-$orderId-999999999", 700),
            'порожній orderReference' => $this->cb('', 700),
        ];
        foreach ($cases as $what => $data) {
            $r = CardPayments::callback($data);
            $this->assertSame(400, $r['code'], $what);
            $this->assertNull($r['after'], $what);
            $this->assertUntouched($ref, $before, $c, $d);
        }
        $log = (string)file_get_contents($this->log);
        foreach (['сума не збігається', 'валюта не UAH', 'чужий merchantAccount', 'невідомий orderReference'] as $why) {
            $this->assertStringContainsString($why, $log);
        }
    }

    public function test_callback_approved_credits_and_buys(): void
    {
        [$orderId, $offerId] = $this->order(1200, 960, 2);
        $this->money($this->client, 500);
        $this->money($this->designer, 0);
        [$ref, $card] = $this->pay($orderId);
        $this->assertSame(700, $card);
        $t0 = time();

        // Ціла сума: у JSON — число 700, а WayForPay підписав «700.00»
        $data = $this->cb($ref, 700, 'Approved', [], '700.00');
        $r = CardPayments::callback($data);

        $this->assertAccepted($r, $ref);
        $this->assertSame(0, $this->balance($this->client)['inv_sum'], '500 + 700 карткою − 1200');
        $this->assertSame(960, $this->balance($this->designer)['inv_sum']);
        $this->assertNull($this->balance($this->client)['overdraft_start']);

        $tr = $this->transactions();
        $this->assertCount(3, $tr);
        [$top, $pay, $fee] = $tr;
        $this->assertSame([$this->client, 'COMPLETE', "[design] Поповнення карткою, замовлення №$orderId", 700, null, 0, 0, $ref],
            [(int)$top['customer_id'], $top['orderstatus'], $top['paymethod'], (int)$top['payment_done'], $top['order_id'],
             (int)$top['type_id'], (int)$top['user_id'], $top['payu_id']]);
        $this->assertEqualsWithDelta($t0, (int)$top['created_ts'], 5);
        $this->assertSame([$this->client, -1200, "[design] Оплата замовлення №$orderId"], [(int)$pay['customer_id'], (int)$pay['payment_done'], $pay['paymethod']]);
        $this->assertSame([$this->designer, 960], [(int)$fee['customer_id'], (int)$fee['payment_done']]);

        $p = $this->purchases($orderId);
        $this->assertCount(1, $p);
        $this->assertSame([1200, 960, Purchases::STATUS_DONE], [(int)$p[0]['amount_client'], (int)$p[0]['amount_designer'], (int)$p[0]['status']]);
        $this->assertSame(OrderStatus::PURCHASED, (int)Sql::value('SELECT status FROM design_orders WHERE id = ?', [$orderId]));
        $this->assertSame(0, (int)Sql::value('SELECT COUNT(*) FROM design_files WHERE order_id = ? AND purchase_id IS NULL', [$orderId]));

        $row = $this->payment($ref);
        $this->assertSame(['Approved', 1, 1, null, (int)$top['id'], (int)$p[0]['id']],
            [$row['status'], (int)$row['credited'], (int)$row['result'], $row['result_text'], (int)$row['transaction_id'], (int)$row['purchase_id']]);
        $this->assertEquals($data, json_decode($row['raw'], true), 'raw — підтвердження як є');

        // Сповіщення — лише після відповіді (after), дизайнеру як на етапі 5
        $this->assertSame([], Notify::$sent);
        $this->assertInstanceOf(\Closure::class, $r['after']);
        ($r['after'])();
        $this->assertCount(1, Notify::$sent);
        $this->assertSame($this->designer, Notify::$sent[0]['customer_id']);
        $this->assertStringContainsString("Клієнт купив макети №$orderId, +960 грн", Notify::$sent[0]['msg']);

        $this->assertSame(['status' => 'Approved', 'result' => 1, 'text' => 'Оплачено карткою', 'wait' => false], CardPayments::state($orderId, $this->client, $ref));
        $msgs = \Design\Messages::list($offerId);
        $this->assertSame('Клієнт купив макети за 1' . "\u{00A0}" . '200 грн', end($msgs)['text']);

        // Пізніше (не за порядком) — Declined на той самий orderReference: accept, raw — нове, але статус лишається Approved
        $late = $this->cb($ref, 700, 'Declined');
        $r = CardPayments::callback($late);
        $this->assertAccepted($r, $ref);
        $this->assertNull($r['after']);
        $row = $this->payment($ref);
        $this->assertSame(['Approved', 1, 1], [$row['status'], (int)$row['credited'], (int)$row['result']]);
        $this->assertEquals($late, json_decode($row['raw'], true));
        $this->assertSame(0, $this->balance($this->client)['inv_sum']);
        $this->assertCount(3, $this->transactions());
    }

    /**
     * Збій після коммиту зарахування (процес упав / тайм-аут до купівлі): credited = 1, result = 0. Повтор Approved від WayForPay
     * доводить купівлю: поки іменований замок платежу тримає інший (перший ще працює) — лише accept; потім — купівля,
     * result 1, сповіщення дизайнеру; ще повтор — нічого
     */
    public function test_credited_not_bought_recovers_on_repeat(): void
    {
        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $this->money($this->designer, 0);
        [$ref] = $this->pay($orderId);
        $this->creditedOnly($ref, 700);
        $id = (int)$this->payment($ref)['id'];

        // Перший виклик «ще працює» — тримає іменований замок у своєму зʼєднанні
        $other = $this->connection();
        $this->assertSame(1, (int)$other->query("SELECT GET_LOCK('design_wfp_$id', 0)")->fetchColumn());
        $r = CardPayments::callback($this->cb($ref, 700));
        $this->assertAccepted($r, $ref);
        $this->assertNull($r['after']);
        $this->assertSame([1, 0, null], [(int)$this->payment($ref)['credited'], (int)$this->payment($ref)['result'], $this->payment($ref)['purchase_id']]);
        $this->assertSame([], $this->purchases($orderId));
        $other->query("SELECT RELEASE_LOCK('design_wfp_$id')");

        $r = CardPayments::callback($this->cb($ref, 700));
        $this->assertAccepted($r, $ref);
        $p = $this->purchases($orderId);
        $this->assertCount(1, $p);
        $row = $this->payment($ref);
        $this->assertSame([1, 1, (int)$p[0]['id']], [(int)$row['credited'], (int)$row['result'], (int)$row['purchase_id']]);
        $this->assertSame(0, $this->balance($this->client)['inv_sum']);
        $this->assertSame(960, $this->balance($this->designer)['inv_sum']);
        $this->assertSame([700, -1200, 960], array_map(static fn($t) => (int)$t['payment_done'], $this->transactions()), 'поповнення не повторилось');
        $this->assertInstanceOf(\Closure::class, $r['after']);
        ($r['after'])();
        $this->assertSame([$this->designer], array_column(Notify::$sent, 'customer_id'));
        // Замок звільнено — інше зʼєднання бере його одразу
        $this->assertSame(1, (int)$other->query("SELECT GET_LOCK('design_wfp_$id', 0)")->fetchColumn());
        $other->query("SELECT RELEASE_LOCK('design_wfp_$id')");

        $again = CardPayments::callback($this->cb($ref, 700));
        $this->assertAccepted($again, $ref);
        $this->assertNull($again['after']);
        $this->assertCount(1, $this->purchases($orderId));

        // Не-Approved повтор купівлю не доводить
        [$second] = $this->order(1200, 960);
        $this->money($this->client, 0);
        [$ref2] = $this->pay($second);
        $this->creditedOnly($ref2, 1200);
        $this->assertNull(CardPayments::callback($this->cb($ref2, 1200, 'Declined'))['after']);
        $this->assertSame(0, (int)$this->payment($ref2)['result']);
        $this->assertSame([], $this->purchases($second));
    }

    /**
     * Купівля пройшла, а результат не записано (збій після коммиту buy()): повтор знаходить купівлю цього замовлення, проведену
     * після поповнення, і бере її (result 1) — не купує вдруге і не пише «Макети вже куплено»
     */
    public function test_recovery_adopts_purchase_made_after_credit(): void
    {
        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $this->money($this->designer, 0);
        [$ref] = $this->pay($orderId);
        $this->creditedOnly($ref, 700);
        $bought = Purchases::buy($orderId, $this->client, 1200, cardFunded: true);

        $r = CardPayments::callback($this->cb($ref, 700));

        $this->assertAccepted($r, $ref);
        $row = $this->payment($ref);
        $this->assertSame([1, $bought['purchase_id'], null], [(int)$row['result'], (int)$row['purchase_id'], $row['result_text']]);
        $this->assertCount(1, $this->purchases($orderId));
        $this->assertSame(0, $this->balance($this->client)['inv_sum']);
    }

    /**
     * Технічний збій купівлі (не відмова): result лишається 0, відповідь 500 — WayForPay повторить; повтор доводить купівлю
     */
    public function test_technical_failure_retried(): void
    {
        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $this->money($this->designer, 0);
        [$ref] = $this->pay($orderId);
        Purchases::$afterLock = static function (): void {
            throw new \RuntimeException('тестовий збій купівлі');
        };

        $r = CardPayments::callback($this->cb($ref, 700));

        $this->assertSame(500, $r['code']);
        $this->assertNull($r['after']);
        $row = $this->payment($ref);
        $this->assertSame(['Approved', 1, 0], [$row['status'], (int)$row['credited'], (int)$row['result']]);
        $this->assertSame(1200, $this->balance($this->client)['inv_sum'], 'гроші зараховано');
        $this->assertSame([], $this->purchases($orderId));
        $this->assertStringContainsString('тестовий збій купівлі', (string)file_get_contents($this->log));

        Purchases::$afterLock = null;
        $r = CardPayments::callback($this->cb($ref, 700));
        $this->assertAccepted($r, $ref);
        $this->assertSame(1, (int)$this->payment($ref)['result']);
        $this->assertSame([700, -1200, 960], array_map(static fn($t) => (int)$t['payment_done'], $this->transactions()));
    }

    /**
     * Стан «зараховано, але ще не куплено», як після падіння процесу одразу після коммиту зарахування: баланс + Y, рядок
     * поповнення, платіж Approved / credited = 1 / result = 0
     */
    private function creditedOnly(string $ref, int $y): void
    {
        $p = $this->payment($ref);
        Sql::exec('UPDATE customers SET inv_sum = inv_sum + ? WHERE id = ?', [$y, $this->client]);
        $tr = Sql::insert('transaction', [
            'customer_id' => $this->client, 'orderstatus' => 'COMPLETE', 'paymethod' => '[design] Поповнення карткою, замовлення №' . $p['order_id'],
            'payment_done' => $y, 'payu_id' => $ref, 'order_id' => null, 'type_id' => 0, 'user_id' => 0, 'created_ts' => time(),
        ]);
        Sql::exec("UPDATE design_wfp_payments SET status = 'Approved', credited = 1, transaction_id = ? WHERE id = ?", [$tr, $p['id']]);
    }

    /** Окреме зʼєднання з тією ж базою (інший «процес») */
    private function connection(): \PDO
    {
        return new \PDO(
            'mysql:host=' . \CdnConfig::get('db_host') . ';port=' . \CdnConfig::get('db_port') . ';dbname=' . Sql::value('SELECT DATABASE()') . ';charset=utf8mb4',
            \CdnConfig::get('db_username'), \CdnConfig::get('db_password'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * Повтор підтвердження: друге — окремий процес PHP зі своїм зʼєднанням — приходить, поки перше тримає замок рядка
     * платежу (хук після SELECT … FOR UPDATE), і чекає на ньому (performance_schema.data_lock_waits); після коммиту бачить
     * «зараховано» і лише відповідає accept. Потім — ще й повтор підряд. Зарахування одне, покупка одна
     */
    public function test_callback_repeat_and_parallel_single_credit(): void
    {
        if (!function_exists('proc_open')) self::markTestSkipped('proc_open недоступна — паралельне підтвердження не запустити');
        $db = (string)Sql::value('SELECT DATABASE()');
        $watch = new \PDO(
            'mysql:host=' . \CdnConfig::get('db_host') . ';port=' . \CdnConfig::get('db_port') . ';dbname=' . $db . ';charset=utf8mb4',
            \CdnConfig::get('db_username'), \CdnConfig::get('db_password'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        try {
            $psOn = (int)$watch->query('SELECT @@performance_schema')->fetchColumn() === 1;
            $watch->query('SELECT COUNT(*) FROM performance_schema.data_lock_waits w
                JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID')->fetchColumn();
        } catch (\PDOException $e) {
            self::markTestSkipped('performance_schema.data_lock_waits недоступна (' . $e->getMessage() . ') — очікування на замку не перевірити');
        }
        if (!$psOn) self::markTestSkipped('performance_schema вимкнено — очікування на замку не перевірити');

        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $this->money($this->designer, 0);
        [$ref] = $this->pay($orderId);
        $paymentId = (int)$this->payment($ref)['id'];
        $data = $this->cb($ref, 700);

        $code = 'require ' . var_export(dirname(__DIR__) . '/bootstrap.php', true) . ';'
            . 'Design\\Config::$devMarker = ' . var_export(__DIR__, true) . ';'   // тестовий магазин — лише на «dev»
            . 'Design\Sql::exec("SET SESSION innodb_lock_wait_timeout = 15");'
            . '$r = Design\CardPayments::callback(json_decode($argv[1], true));'
            . 'echo json_encode(["code" => $r["code"], "body" => $r["body"], "after" => $r["after"] !== null], JSON_UNESCAPED_UNICODE);';
        $pipes = [];
        $waited = false;
        CardPayments::$afterLock = function (int $id) use ($paymentId, $code, $data, $watch, $db, &$pipes, &$waited): void {
            if ($waited) return;
            $this->assertSame($paymentId, $id);
            $this->assertTrue(Sql::pdo()->inTransaction());
            $this->child = proc_open([PHP_BINARY, '-r', $code, json_encode($data, JSON_UNESCAPED_UNICODE)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline) {
                $n = (int)$watch->query("SELECT COUNT(*) FROM performance_schema.data_lock_waits w
                    JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                    WHERE l.OBJECT_SCHEMA = " . $watch->quote($db) . " AND l.OBJECT_NAME = 'design_wfp_payments' AND l.LOCK_DATA = '$paymentId'")->fetchColumn();
                if ($n > 0) { $waited = true; return; }
                if (!proc_get_status($this->child)['running']) {
                    $this->fail('друге підтвердження завершилось, не чекаючи замка: ' . stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
                }
                usleep(20000);
            }
            $this->fail('друге підтвердження не стало чекати на замку платежу');
        };

        $first = CardPayments::callback($data);
        CardPayments::$afterLock = null;
        $this->assertTrue($waited);
        $this->assertAccepted($first, $ref);
        $this->assertNotNull($first['after']);

        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($this->child);
        $this->child = null;
        $second = json_decode($out, true);
        $this->assertIsArray($second, "вивід другого підтвердження: $out $err");
        $this->assertAccepted(['code' => $second['code'], 'body' => $second['body']], $ref);
        $this->assertFalse($second['after'], 'повтор нічого не сповіщає');

        // Ще раз підряд — те саме
        $third = CardPayments::callback($data);
        $this->assertAccepted($third, $ref);
        $this->assertNull($third['after']);

        $this->assertSame(0, $this->balance($this->client)['inv_sum']);
        $this->assertSame(960, $this->balance($this->designer)['inv_sum']);
        $tr = $this->transactions();
        $this->assertSame([700, -1200, 960], array_map(static fn($t) => (int)$t['payment_done'], $tr));
        $this->assertCount(1, $this->purchases($orderId));
        $row = $this->payment($ref);
        $this->assertSame([1, 1, (int)$this->purchases($orderId)[0]['id']], [(int)$row['credited'], (int)$row['result'], (int)$row['purchase_id']]);
    }

    public function test_callback_declined_only_recorded_but_accepted(): void
    {
        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $this->money($this->designer, 0);
        [$ref] = $this->pay($orderId);
        $c = $this->balance($this->client);
        $d = $this->balance($this->designer);

        foreach (['Declined', 'Expired'] as $status) {
            $data = $this->cb($ref, 700, $status);
            $r = CardPayments::callback($data);
            $this->assertAccepted($r, $ref);
            $this->assertNull($r['after']);
            $row = $this->payment($ref);
            $this->assertSame([$status, 0, 0, null, null], [$row['status'], (int)$row['credited'], (int)$row['result'], $row['transaction_id'], $row['purchase_id']]);
            $this->assertEquals($data, json_decode($row['raw'], true));
            $this->assertSame($c, $this->balance($this->client));
            $this->assertSame($d, $this->balance($this->designer));
            $this->assertSame([], $this->transactions());
            $this->assertSame([], $this->purchases($orderId));
            $this->assertSame(0, CardPayments::state($orderId, $this->client, $ref)['result']);
        }
        $this->assertSame([], Notify::$sent);

        // Та сама сторінка оплати, друга спроба вдалась — зараховано й куплено
        $r = CardPayments::callback($this->cb($ref, 700));
        $this->assertAccepted($r, $ref);
        $this->assertSame(1, (int)$this->payment($ref)['result']);
        $this->assertSame(0, $this->balance($this->client)['inv_sum']);
    }

    /**
     * Оплатив, а купити не можна: між створенням платежу й підтвердженням — нова ціна доопрацювання / купив з балансу в іншій
     * вкладці / замовлення скасовано / клієнт став боржником. Гроші — на балансі (рядок поповнення є), покупки немає,
     * result = 2 з причиною, сповіщення клієнту й куратору (лише в after)
     */
    public function test_paid_but_cannot_buy_money_stays(): void
    {
        $this->money($this->designer, 0);
        $scenarios = [
            'нова ціна доопрацювання' => [
                fn() => $this->order(1000, 800, 0, OrderStatus::REWORK, ['paid_client' => 800, 'paid_designer' => 640]),
                function (int $orderId, int $offerId): void {
                    Sql::exec('UPDATE design_offers SET price_client = 1100, price_designer = 880 WHERE id = ?', [$offerId]);
                },
                'Ціна змінилася — перевірте суму',
            ],
            'куплено в іншій вкладці' => [
                fn() => $this->order(1200, 960),
                function (int $orderId): void {
                    $this->money($this->client, 1200);
                    Purchases::buy($orderId, $this->client, 1200);
                },
                'Макети вже куплено',
            ],
            'скасовано' => [
                fn() => $this->order(1200, 960),
                function (int $orderId): void {
                    Sql::exec('UPDATE design_orders SET status = ? WHERE id = ?', [OrderStatus::CANCELLED, $orderId]);
                },
                'Замовлення зараз не можна купити',
            ],
            'став боржником' => [
                fn() => $this->order(1200, 960),
                function (int $orderId): void {
                    // Кредиту вистачило б на купівлю — відмовляє саме перевірка боржника
                    $this->money($this->client, -100, 100000, ['overdraft_start' => date('Y-m-d', strtotime('-40 days')), 'overdraft_days' => 30]);
                    // Вердикт «боржник» пишеться в транзакції зарахування — до купівлі справа не доходить
                    Purchases::$afterLock = function (): void {
                        $this->fail('боржнику купівля не запускається');
                    };
                },
                self::DEBTOR,
            ],
        ];
        $curator = (int)Sql::value('SELECT curator_id FROM customers WHERE id = ?', [$this->client]);

        foreach ($scenarios as $what => [$make, $meanwhile, $reason]) {
            [$orderId, $offerId] = $make();
            if ($what === 'нова ціна доопрацювання') $this->layout($orderId, 'Новий');
            $this->money($this->client, 0);
            [$ref, $card] = $this->pay($orderId);
            $meanwhile($orderId, $offerId);
            $balanceBefore = $this->balance($this->client)['inv_sum'];
            $trBefore = count($this->transactions());
            $purchasesBefore = count($this->purchases($orderId));
            Notify::$sent = [];

            $r = CardPayments::callback($this->cb($ref, $card));

            $this->assertAccepted($r, $ref);
            $this->assertSame($balanceBefore + $card, $this->balance($this->client)['inv_sum'], "$what: гроші на балансі");
            $tr = array_slice($this->transactions(), $trBefore);
            $this->assertCount(1, $tr, "$what: лише поповнення");
            $this->assertSame([$this->client, $card, $ref], [(int)$tr[0]['customer_id'], (int)$tr[0]['payment_done'], $tr[0]['payu_id']]);
            $this->assertCount($purchasesBefore, $this->purchases($orderId), "$what: нової покупки немає");
            $row = $this->payment($ref);
            $this->assertSame(['Approved', 1, 2, $reason, (int)$tr[0]['id'], null],
                [$row['status'], (int)$row['credited'], (int)$row['result'], $row['result_text'], (int)$row['transaction_id'], $row['purchase_id']], $what);
            $this->assertSame(['status' => 'Approved', 'result' => 2, 'text' => self::PAID_NOT_BOUGHT . $reason, 'wait' => false],
                CardPayments::state($orderId, $this->client, $ref), $what);

            $this->assertSame([], Notify::$sent, "$what: сповіщення — лише після відповіді");
            ($r['after'])();
            $toClient = array_values(array_filter(Notify::$sent, fn($n) => ($n['customer_id'] ?? null) === $this->client));
            $this->assertCount(1, $toClient, $what);
            $this->assertStringContainsString(self::PAID_NOT_BOUGHT . $reason, $toClient[0]['msg']);
            $this->assertStringContainsString("№$orderId", $toClient[0]['msg']);
            $this->assertStringContainsString("№$orderId", $toClient[0]['msgSMS']);
            if ($curator > 0) {
                $toCurator = array_values(array_filter(Notify::$sent, static fn($n) => ($n['user_id'] ?? null) === $curator));
                $this->assertCount(1, $toCurator, $what);
                $this->assertStringContainsString($reason, $toCurator[0]['msg']);
                $this->assertStringContainsString("№$orderId", $toCurator[0]['msg']);
            }
            $this->assertSame([], array_filter(Notify::$sent, fn($n) => ($n['customer_id'] ?? null) === $this->designer), "$what: дизайнеру — нічого");

            // Повтор — нічого вдруге
            $again = CardPayments::callback($this->cb($ref, $card));
            $this->assertAccepted($again, $ref);
            $this->assertNull($again['after']);
            $this->assertSame($balanceBefore + $card, $this->balance($this->client)['inv_sum']);
        }
    }

    /** −300, кредит 1000, P = 500 → карткою 500, після покупки знову −300, overdraft_start прежній */
    public function test_negative_within_credit_keeps_overdraft_start(): void
    {
        [$orderId] = $this->order(500, 400);
        $start = date('Y-m-d', strtotime('-5 days'));
        $this->money($this->client, -300, 1000, ['overdraft_start' => $start, 'overdraft_days' => 30]);
        $this->money($this->designer, 0);
        [$ref, $card] = $this->pay($orderId);
        $this->assertSame(500, $card);

        $r = CardPayments::callback($this->cb($ref, 500));

        $this->assertAccepted($r, $ref);
        $this->assertSame(1, (int)$this->payment($ref)['result']);
        $this->assertSame(['inv_sum' => -300, 'credit' => 1000, 'overdraft_start' => $start, 'overdraft_days' => 30], $this->balance($this->client));
        $this->assertSame([500, -500, 400], array_map(static fn($t) => (int)$t['payment_done'], $this->transactions()));
    }

    /**
     * Був ≥ 0 зі старою датою овердрафту (−100 днів) і, поки платив карткою, витратив частину грошей на wolf.ua (лишився ≥ 0):
     * поповнення + купівля в кредит → мінус; до картки в мінусі не був — це новий овердрафт, дата сьогоднішня (правило етапу 5)
     */
    public function test_was_not_negative_stale_overdraft_starts_today(): void
    {
        [$orderId] = $this->order(1200, 960);
        $stale = date('Y-m-d', strtotime('-100 days'));
        $this->money($this->client, 100, 1000, ['overdraft_start' => $stale, 'overdraft_days' => 30]);
        $this->money($this->designer, 0);
        [$ref, $card] = $this->pay($orderId);
        $this->assertSame(1100, $card);
        $this->money($this->client, 50, 1000, ['overdraft_start' => $stale, 'overdraft_days' => 30]);

        $r = CardPayments::callback($this->cb($ref, 1100));

        $this->assertAccepted($r, $ref);
        $this->assertSame(1, (int)$this->payment($ref)['result']);
        $this->assertSame(['inv_sum' => -50, 'credit' => 1000, 'overdraft_start' => date('Y-m-d'), 'overdraft_days' => 30], $this->balance($this->client));
    }

    public function test_state_only_own(): void
    {
        [$orderId] = $this->order(1200, 960);
        [$other] = $this->order(1200, 960);
        $this->money($this->client, 0);
        [$ref] = $this->pay($orderId);
        [$otherRef] = $this->pay($other);

        $this->assertSame(['status' => 'New', 'result' => 0, 'text' => 'Платіж обробляється…', 'wait' => true], CardPayments::state($orderId, $this->client, $ref));
        $this->assertNull(CardPayments::state($orderId, $this->designer, $ref), 'чужий клієнт');
        $this->assertNull(CardPayments::state($orderId, $this->client, $otherRef), 'платіж іншого замовлення');
        $this->assertNull(CardPayments::state($other, $this->client, $ref), 'платіж іншого замовлення');
        $this->assertNull(CardPayments::state($orderId, $this->client, 'design-0-0'));
        $this->assertNull(CardPayments::state($orderId, $this->client, ''));
        // Замовлення передали іншому клієнту (рядок платежу лишився) — теж ні
        Sql::exec('UPDATE design_orders SET customer_id = ? WHERE id = ?', [$this->designer, $other]);
        $this->assertNull(CardPayments::state($other, $this->client, $otherRef));
        $this->assertNull(CardPayments::state($other, $this->designer, $otherRef));

        // Відмова банку — «не пройшов», без секрету й зайвого
        CardPayments::callback($this->cb($ref, 1200, 'Declined'));
        $s = CardPayments::state($orderId, $this->client, $ref);
        $this->assertSame(['status' => 'Declined', 'result' => 0, 'text' => 'Платіж не пройшов — гроші не списано', 'wait' => false], $s);
    }

    // ---------- після фінального рев'ю ----------

    /**
     * Завислі оплати (sweepStuck): зараховано, result 0, рядок не змінювався довше порогу → result 2 «Технічна помилка…», гроші
     * на балансі, сповіщення клієнту й куратору; свіжий — не чіпається; замок зайнятий (callback ще працює) — пропуск до
     * наступного запуску; купівлю, проведену після поповнення, бере як є (result 1, без сповіщень)
     */
    public function test_sweep_stuck(): void
    {
        $this->money($this->designer, 0);
        $stuck = function (int $agoMinutes): array {
            [$orderId] = $this->order(1200, 960);
            $this->money($this->client, 500);
            [$ref] = $this->pay($orderId);
            $this->creditedOnly($ref, 700);
            $id = (int)$this->payment($ref)['id'];
            Sql::exec('UPDATE design_wfp_payments SET updated = NOW() - INTERVAL ? MINUTE WHERE id = ?', [$agoMinutes, $id]);
            return [$orderId, $ref, $id];
        };
        [$oldOrder, $oldRef] = $stuck(120);
        [$freshOrder, $freshRef] = $stuck(10);
        [$busyOrder, $busyRef, $busyId] = $stuck(120);
        $trBefore = count($this->transactions());
        $balance = $this->balance($this->client)['inv_sum'];
        Notify::$sent = [];

        $other = $this->connection();
        $this->assertSame(1, (int)$other->query("SELECT GET_LOCK('design_wfp_$busyId', 0)")->fetchColumn());
        $this->assertSame(1, CardPayments::sweepStuck(60));
        $other->query("SELECT RELEASE_LOCK('design_wfp_$busyId')");

        $row = $this->payment($oldRef);
        $this->assertSame(['Approved', 1, 2, CardPayments::STUCK_TEXT, null], [$row['status'], (int)$row['credited'], (int)$row['result'], $row['result_text'], $row['purchase_id']]);
        $this->assertSame(['status' => 'Approved', 'result' => 2, 'text' => self::PAID_NOT_BOUGHT . CardPayments::STUCK_TEXT, 'wait' => false],
            CardPayments::state($oldOrder, $this->client, $oldRef));
        $this->assertSame([0, null], [(int)$this->payment($freshRef)['result'], $this->payment($freshRef)['result_text']], 'свіжий не чіпається');
        $this->assertSame([0, null], [(int)$this->payment($busyRef)['result'], $this->payment($busyRef)['result_text']], 'замок зайнятий — пропуск');
        $this->assertSame($balance, $this->balance($this->client)['inv_sum'], 'гроші на балансі');
        $this->assertCount($trBefore, $this->transactions());
        $this->assertSame([], $this->purchases($oldOrder));

        $toClient = array_values(array_filter(Notify::$sent, fn($n) => ($n['customer_id'] ?? null) === $this->client));
        $this->assertCount(1, $toClient);
        $this->assertStringContainsString(self::PAID_NOT_BOUGHT . CardPayments::STUCK_TEXT, $toClient[0]['msg']);
        $this->assertStringContainsString("№$oldOrder", $toClient[0]['msg']);
        $this->assertStringContainsString("№$oldOrder", $toClient[0]['msgSMS']);
        $curator = (int)Sql::value('SELECT curator_id FROM customers WHERE id = ?', [$this->client]);
        if ($curator > 0) {
            $toCurator = array_values(array_filter(Notify::$sent, static fn($n) => ($n['user_id'] ?? null) === $curator));
            $this->assertCount(1, $toCurator);
            $this->assertStringContainsString(CardPayments::STUCK_TEXT, $toCurator[0]['msg']);
            $this->assertStringContainsString("№$oldOrder", $toCurator[0]['msg']);
        }
        $this->assertCount($curator > 0 ? 2 : 1, Notify::$sent);

        // Пізній повтор Approved після розбору — лише accept: не купує, не сповіщає
        $r = CardPayments::callback($this->cb($oldRef, 700));
        $this->assertAccepted($r, $oldRef);
        $this->assertNull($r['after']);
        $this->assertSame([], $this->purchases($oldOrder));
        $this->assertSame(2, (int)$this->payment($oldRef)['result']);

        // Замок вільний — наступний запуск бере пропущений; розібране вдруге не чіпає
        Notify::$sent = [];
        $this->assertSame(1, CardPayments::sweepStuck(60));
        $this->assertSame(2, (int)$this->payment($busyRef)['result']);
        $this->assertSame(0, (int)$this->payment($freshRef)['result']);
        $this->assertSame(0, CardPayments::sweepStuck(60));
        $this->assertSame(1, CardPayments::sweepStuck(5), 'поріг 5 хв — і «свіжий» (10 хв) уже завислий');

        // Купівля пройшла, а результат не записано — береться як є, без сповіщень
        [$adoptOrder, $adoptRef] = $stuck(120);
        $bought = Purchases::buy($adoptOrder, $this->client, 1200, cardFunded: true);
        Notify::$sent = [];
        $this->assertSame(1, CardPayments::sweepStuck(60));
        $row = $this->payment($adoptRef);
        $this->assertSame([1, $bought['purchase_id'], null], [(int)$row['result'], (int)$row['purchase_id'], $row['result_text']]);
        $this->assertSame([], Notify::$sent);
        $this->assertSame(2, (int)$this->payment($oldRef)['result']);
    }

    /**
     * Підписаний Refunded / Voided (будь-який не-Approved) для вже зарахованого платежу: гроші не чіпаються (баланс, transaction,
     * покупка, status Approved, result), у журнал і куратору «повернено/скасовано» — раз на (платіж, статус); клієнту нічого
     */
    public function test_reversed_after_credit_alerts_curator_once(): void
    {
        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $this->money($this->designer, 0);
        [$ref] = $this->pay($orderId);
        $this->assertAccepted(CardPayments::callback($this->cb($ref, 700)), $ref);
        $this->assertSame(1, (int)$this->payment($ref)['result']);
        $c = $this->balance($this->client);
        $d = $this->balance($this->designer);
        $tr = $this->transactions();
        $purchases = $this->purchases($orderId);
        $curator = (int)Sql::value('SELECT curator_id FROM customers WHERE id = ?', [$this->client]);
        $untouched = function () use ($ref, $c, $d, $tr, $purchases, $orderId): void {
            $this->assertSame($c, $this->balance($this->client));
            $this->assertSame($d, $this->balance($this->designer));
            $this->assertSame($tr, $this->transactions());
            $this->assertSame($purchases, $this->purchases($orderId));
            $row = $this->payment($ref);
            $this->assertSame(['Approved', 1, 1], [$row['status'], (int)$row['credited'], (int)$row['result']]);
        };

        foreach (['Refunded', 'Voided'] as $status) {
            Notify::$sent = [];
            $r = CardPayments::callback($this->cb($ref, 700, $status));
            $this->assertAccepted($r, $ref);
            $untouched();
            $this->assertSame([], Notify::$sent, 'сповіщення — лише після відповіді');
            $this->assertInstanceOf(\Closure::class, $r['after'], $status);
            ($r['after'])();
            if ($curator > 0) {
                $this->assertCount(1, Notify::$sent);
                $this->assertSame($curator, Notify::$sent[0]['user_id'] ?? null);
                $this->assertStringContainsString("Оплату карткою №$orderId повернено/скасовано в WayForPay після зарахування — перевірте баланс клієнта",
                    Notify::$sent[0]['msg']);
                $this->assertStringContainsString($status, Notify::$sent[0]['msg']);
                $this->assertStringContainsString("№$orderId", Notify::$sent[0]['msgSMS']);
            } else {
                $this->assertSame([], Notify::$sent);
            }
            $this->assertStringContainsString("платіж $ref", (string)file_get_contents($this->log));
            $this->assertStringContainsString("статус $status", (string)file_get_contents($this->log));
            $this->assertSame($status, json_decode($this->payment($ref)['raw'], true)['transactionStatus']);

            // Той самий статус удруге — без сповіщення
            $again = CardPayments::callback($this->cb($ref, 700, $status));
            $this->assertAccepted($again, $ref);
            $this->assertNull($again['after'], "$status удруге");
            $untouched();
        }

        // Approved-повтор між ними не скидає відмітки: Refunded утретє — теж тихо
        $this->assertNull(CardPayments::callback($this->cb($ref, 700))['after']);
        $this->assertSame(['Refunded', 'Voided'], json_decode($this->payment($ref)['raw'], true)['design_alerted']);
        $this->assertNull(CardPayments::callback($this->cb($ref, 700, 'Refunded'))['after']);
        $untouched();
        $this->assertSame(1, substr_count((string)file_get_contents($this->log), 'статус Refunded'));
    }

    /**
     * Тестовий магазин test_merch_n1 не на dev — помилка конфігурації: підтвердження — 503 без змін (як без секрету), create()
     * — RuntimeException (сторінка — загальний текст), платежу немає. На dev — працює
     */
    public function test_test_merchant_refused_outside_dev(): void
    {
        [$orderId] = $this->order(1200, 960);
        $this->money($this->client, 500);
        $this->money($this->designer, 0);
        [$ref] = $this->pay($orderId);
        $before = $this->payment($ref);
        $c = $this->balance($this->client);
        $d = $this->balance($this->designer);

        Config::$devMarker = '/немає-маркера-dev-сервера';   // «прод»
        $this->assertFalse(Config::isDev());
        $r = CardPayments::callback($this->cb($ref, 700));
        $this->assertSame(503, $r['code']);
        $this->assertSame(['error' => 'Оплату карткою не налаштовано'], $r['body']);
        $this->assertNull($r['after']);
        $this->assertUntouched($ref, $before, $c, $d);
        $this->assertStringContainsString('Тестовий магазин WayForPay', (string)file_get_contents($this->log));

        [$second] = $this->order(1200, 960);
        try {
            CardPayments::create($second, $this->client, 700);
            $this->fail('очікували RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(\Design\DesignerException::class, $e);
        }
        $this->assertSame([], $this->payments($second));

        // Бойовий магазин на проді — можна
        putenv('DESIGN_WFP_MERCHANT=design_wolf_ua');
        $this->assertSame('design_wolf_ua', Wfp::usableMerchant());
        putenv('DESIGN_WFP_MERCHANT=' . self::MERCHANT);

        Config::$devMarker = __DIR__;   // dev — те саме підтвердження проходить
        $this->assertAccepted(CardPayments::callback($this->cb($ref, 700)), $ref);
        $this->assertSame(1, (int)$this->payment($ref)['result']);
    }
}
