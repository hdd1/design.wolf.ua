<?php

namespace Design;

/**
 * Оплата карткою через WayForPay (етап 6, спека «Оплата карткою»): клієнт доплачує карткою недостачу реальних грошей
 * Y = P − max(inv_sum, 0) (Purchases::quote, card), design за підписаним підтвердженням serviceUrl зараховує Y на баланс
 * wolf.ua і одразу проводить звичайну купівлю етапу 5 (Purchases::buy, cardFunded). Рядок design_wfp_payments — на кожну спробу.
 *
 * Гроші й замки. Зарахування — одна транзакція: рядок платежу (FOR UPDATE, ознака credited — повтор підтвердження вдруге не
 * зараховує), потім рядок customers платника (FOR UPDATE: «боржник» і «був у мінусі» — на стані до поповнення; приріст
 * inv_sum = inv_sum + Y), рядок transaction; боржник — result 2 у тій самій транзакції. design_orders тут не блокується.
 * Купівля — після коммиту зарахування, своєю транзакцією buy() (design_orders → design_offers → design_files → customers);
 * buy() рядків платежів не чіпає, тож циклу очікувань немає: зарахування чекає хіба на customers, купівля — ніколи на платежі.
 * Купівлю й запис result веде один виклик — той, що взяв іменований замок GET_LOCK('design_wfp_{id}', 0) (ще під замком рядка
 * платежу): перше Approved або повтор Approved, коли зараховано, а result = 0 (попередній виклик упав). Замок зайнятий — інший
 * виклик ще працює, лише accept. Не вдалась купівля — гроші лишаються на балансі, result = 2 з причиною. Сповіщення callback()
 * не шле — повертає їх як after (сторінка виконує після відповіді WayForPay)
 */
final class CardPayments
{
    /** Сторінка оплати WayForPay (форма Purchase) */
    public const PAY_URL = 'https://secure.wayforpay.com/pay';

    /** design_wfp_payments.result */
    public const RESULT_NONE = 0;
    public const RESULT_BOUGHT = 1;
    public const RESULT_ON_BALANCE = 2;

    public const ERR_NO_CARD = 'Вистачає на балансі — оплатіть з балансу';
    public const ERR_CHANGED = 'Сума змінилася';
    public const ERR_PENDING = 'Попередня оплата карткою ще обробляється — зачекайте кілька хвилин';
    /** Скільки хвилин свіжий незавершений платіж (New, не зараховано) не дає створити новий для того ж замовлення й клієнта */
    public const PENDING_MINUTES = 3;
    public const PAID_NOT_BOUGHT = 'Гроші зараховано на баланс, але покупку не проведено: ';
    /** state(): підтвердження ще не прийшло (сторінка замовлення опитує стан далі) */
    public const PROCESSING = 'Платіж обробляється…';

    /** sweepStuck(): result_text завислої оплати */
    public const STUCK_TEXT = 'Технічна помилка — гроші зараховано на баланс, зверніться до менеджера';

    private const APPROVED = 'Approved';
    /**
     * Статуси, що після зарахування — лише пізнє / не за порядком підтвердження іншої спроби тієї ж сторінки оплати (невдала,
     * прострочена, ще в процесі), а не повернення грошей: тільки raw. Решта не-Approved (Refunded, Voided, RefundInProcessing,
     * невідомі) — куратору
     */
    private const NOT_REVERSAL = ['New', 'InProcessing', 'WaitingAuthComplete', 'Pending', 'Declined', 'Expired'];
    /** Ключ у raw зарахованого платежу: статуси після зарахування, про які куратора вже сповіщено (переноситься з raw у raw) */
    private const ALERTED = 'design_alerted';
    /** Статуси WayForPay, за яких гроші не списано */
    private const FAILED = ['Declined', 'Expired', 'Voided'];

    /**
     * Тести: викликається в транзакції callback() одразу після замка рядка платежу — щоб запустити паралельне підтвердження
     * @internal
     * @var (\Closure(int): void)|null (id платежу)
     */
    public static ?\Closure $afterLock = null;

    /**
     * Новий платіж: ті самі умови, що для купівлі (клієнт замовлення, статус, некуплені макети, не субакаунт), не боржник,
     * карткою є що платити (card > 0) і сума та, яку клієнт бачив (expectedCard), інакше «Сума змінилася». Платіж цього
     * замовлення від цього клієнта, створений менш як PENDING_MINUTES тому і ще не підтверджений (New, не зараховано), —
     * відмова ERR_PENDING (клієнт повернувся з WayForPay раніше за підтвердження й платить удруге); давніший New (покинута
     * сторінка WayForPay) не заважає.
     * Повертає форму Purchase для автоматичної відправки на WayForPay: значення — рядки (productName/productCount/productPrice —
     * списки), amount — рівно той рядок, що підписано
     * @return array{action:string, fields:array<string, string|list<string>>}
     * @throws DesignerException
     * @throws \RuntimeException магазин не налаштовано (немає merchant / domain / секрету; тестовий магазин не на dev)
     */
    public static function create(int $orderId, int $customerId, int $expectedCard): array
    {
        $q = Purchases::quote($orderId, $customerId);
        if ($q === null) {
            $status = Sql::value('SELECT status FROM design_orders WHERE id = ? AND customer_id = ?', [$orderId, $customerId]);
            throw new DesignerException($status === null ? Purchases::ERR_NOT_FOUND
                : ((int)$status === OrderStatus::PURCHASED ? Purchases::ERR_BOUGHT : Purchases::ERR_STATUS));
        }
        if ($q['new_layouts'] === 0) throw new DesignerException(Purchases::ERR_NO_LAYOUTS);
        if (Customers::isSub($customerId)) throw new DesignerException(Purchases::ERR_SUB);
        if ($q['debtor']) throw new DesignerException(Purchases::DEBTOR_TEXT);
        if ($q['card'] <= 0) throw new DesignerException(self::ERR_NO_CARD);
        if ($expectedCard !== $q['card']) throw new DesignerException(self::ERR_CHANGED);
        $pending = Sql::value("SELECT id FROM design_wfp_payments WHERE order_id = ? AND customer_id = ? AND status = 'New' AND credited = 0
                               AND created > NOW() - INTERVAL " . self::PENDING_MINUTES . ' MINUTE LIMIT 1', [$orderId, $customerId]);
        if ($pending !== null) throw new DesignerException(self::ERR_PENDING);

        $merchant = Wfp::usableMerchant();   // порожній або тестовий не на dev — виняток до запису платежу
        $domain = Wfp::domain();
        Wfp::secret();   // немає — виняток до запису платежу
        if ($domain === '') throw new \RuntimeException('Магазин WayForPay не налаштовано (design_wfp_domain)');

        $y = $q['card'];
        $pdo = Sql::pdo();
        $pdo->beginTransaction();
        try {
            // order_reference містить id — спершу тимчасовий унікальний, одразу замінений
            $id = Sql::insert('design_wfp_payments', [
                'order_id' => $orderId,
                'customer_id' => $customerId,
                'order_reference' => 'new-' . bin2hex(random_bytes(12)),
                'amount' => $y,
                'price_client' => $q['amount_client'],
            ]);
            $ref = 'design-' . $orderId . '-' . $id;
            Sql::exec('UPDATE design_wfp_payments SET order_reference = ? WHERE id = ?', [$ref, $id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $amount = (string)$y;
        $fields = [
            'merchantAccount' => $merchant,
            'merchantAuthType' => 'SimpleSignature',
            'merchantDomainName' => $domain,
            'orderReference' => $ref,
            'orderDate' => (string)time(),
            'amount' => $amount,
            'currency' => 'UAH',
            'productName' => ['Майстерня дизайну: макети №' . $orderId],
            'productCount' => ['1'],
            'productPrice' => [$amount],
            'returnUrl' => Config::siteUrl() . '/orders/' . $orderId . '/?pay=' . rawurlencode($ref),
            'serviceUrl' => Config::siteUrl() . '/pay/wayforpay',
            'language' => 'UA',
        ] + self::clientFields($customerId);
        $fields['merchantSignature'] = Wfp::purchaseSignature($fields);
        return ['action' => self::PAY_URL, 'fields' => $fields];
    }

    /**
     * Підтвердження serviceUrl (JSON WayForPay, уже розкодований). Підпис, магазин, orderReference, сума й валюта не ті — 400,
     * нічого не змінено (і в журнал). Немає секрету чи merchant у конфігурації (або тестовий магазин не на dev) — 503, нічого не
     * змінено (WayForPay повторить).
     * Справжнє — raw записується (status — лише до зарахування: зарахований платіж лишається Approved), відповідь — підписаний
     * accept (і для Declined, і для повтору). Approved уперше — зарахування (боржник — result 2 тут же, у тій самій транзакції),
     * потім купівля: result 1 (purchase_id) або 2 (result_text — причина; гроші на балансі). Повтор Approved, коли зараховано, а
     * result ще 0 (попередній виклик упав після коммиту), доводить купівлю. Технічний збій купівлі — 500, result 0 (повторить;
     * перестав повторювати — sweepStuck). Повернення (Refunded, Voided… — не-Approved поза NOT_REVERSAL) для вже зарахованого
     * платежу — гроші не чіпаються, error_log і куратору «повернено/скасовано» — один раз на (платіж, статус): відмічені статуси —
     * ключ ALERTED у raw
     * @return array{code:int, body:array, after:?\Closure}
     */
    public static function callback(array $d): array
    {
        try {
            $valid = Wfp::callbackValid($d);
            $merchant = Wfp::usableMerchant();
        } catch (\RuntimeException $e) {
            error_log('Design\\CardPayments: підтвердження WayForPay не перевірити — ' . $e->getMessage());
            return ['code' => 503, 'body' => ['error' => 'Оплату карткою не налаштовано'], 'after' => null];
        }
        if (!$valid) return self::reject($d, 'невірний підпис');
        // Підписані поля — скаляри (callbackValid)
        if ((string)($d['merchantAccount'] ?? '') !== $merchant) return self::reject($d, 'чужий merchantAccount');
        $ref = (string)($d['orderReference'] ?? '');
        $p = $ref === '' ? null : Sql::one('SELECT id, order_id, customer_id, amount, price_client FROM design_wfp_payments WHERE order_reference = ?', [$ref]);
        if ($p === null) return self::reject($d, 'невідомий orderReference');
        if (($d['currency'] ?? '') !== 'UAH') return self::reject($d, 'валюта не UAH');
        $amount = $d['amount'] ?? '';
        if (is_bool($amount) || !is_numeric($amount) || (float)$amount !== (float)$p['amount']) return self::reject($d, 'сума не збігається');
        $status = mb_substr((string)($d['transactionStatus'] ?? ''), 0, 32);
        if ($status === '') return self::reject($d, 'немає transactionStatus');

        $id = (int)$p['id'];
        $orderId = (int)$p['order_id'];
        $customerId = (int)$p['customer_id'];
        $y = (int)$p['amount'];
        $lock = 'design_wfp_' . $id;
        $json = static fn(array $v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        unset($d[self::ALERTED]);   // службовий ключ raw — лише наш
        $raw = $json($d);

        // 1–3. Замок платежу, запис; Approved і ще не зараховано — поповнення балансу й рядок transaction (боржник — і result 2)
        $creditedNow = false;
        $debtor = false;
        $wasNegative = null;   // inv_sum < 0 до поповнення (cardFunded для buy); null — відомо лише з повтору
        $buy = false;          // купівлю веде цей виклик (тримає іменований замок $lock)
        $alert = false;        // не-Approved після зарахування — куратору (вперше для цього статусу)
        $pdo = Sql::pdo();
        $pdo->beginTransaction();
        try {
            $row = Sql::one('SELECT credited, result, raw FROM design_wfp_payments WHERE id = ? FOR UPDATE', [$id]);
            if (self::$afterLock !== null) (self::$afterLock)($id);
            if ((int)$row['credited'] === 1) {
                // Зарахований платіж статус не знижує (пізній / не за порядком Declined, Refunded тощо) — лише raw; гроші не чіпаються.
                // Повернення (не-Approved поза NOT_REVERSAL) — куратору перевірити баланс, раз на статус: відмічені статуси переносяться з попереднього raw
                $prev = json_decode((string)$row['raw'], true);
                $alerted = is_array($prev) && is_array($prev[self::ALERTED] ?? null)
                    ? array_values(array_filter($prev[self::ALERTED], 'is_string')) : [];
                if ($status !== self::APPROVED && !in_array($status, self::NOT_REVERSAL, true) && !in_array($status, $alerted, true)) {
                    $alerted[] = $status;
                    $alert = true;
                }
                Sql::exec('UPDATE design_wfp_payments SET raw = ? WHERE id = ?', [$alerted ? $json($d + [self::ALERTED => $alerted]) : $raw, $id]);
                $buy = $status === self::APPROVED && (int)$row['result'] === self::RESULT_NONE;
            } else {
                Sql::exec('UPDATE design_wfp_payments SET status = ?, raw = ? WHERE id = ?', [$status, $raw, $id]);
                if ($status === self::APPROVED) {
                    $c = Sql::one('SELECT inv_sum, credit, overdraft_start, overdraft_days FROM customers WHERE id = ? FOR UPDATE', [$customerId]);
                    if ($c === null) throw new \RuntimeException("клієнта id $customerId немає в customers");
                    // Боржник і «був у мінусі» — на стані до поповнення (після нього inv_sum ≥ 0 приховав би і борг, і овердрафт)
                    $debtor = Purchases::debtor($c);
                    $wasNegative = (float)$c['inv_sum'] < 0;
                    Sql::exec('UPDATE customers SET inv_sum = inv_sum + ? WHERE id = ?', [$y, $customerId]);
                    $trId = Sql::insert('transaction', [
                        'customer_id' => $customerId,
                        'orderstatus' => 'COMPLETE',
                        'paymethod' => '[design] Поповнення карткою, замовлення №' . $orderId,
                        'payment_done' => $y,
                        'payu_id' => $ref,
                        'order_id' => null,
                        'type_id' => 0,
                        'user_id' => 0,
                        'created_ts' => time(),
                    ]);
                    Sql::exec('UPDATE design_wfp_payments SET credited = 1, transaction_id = ?, result = ?, result_text = ? WHERE id = ?',
                        [$trId, $debtor ? self::RESULT_ON_BALANCE : self::RESULT_NONE, $debtor ? Purchases::DEBTOR_TEXT : null, $id]);
                    $creditedNow = true;
                    $buy = !$debtor;
                }
            }
            // Замок купівлі — ще під замком рядка платежу: повтор, що прийде слідом, побачить його зайнятим, а не випередить
            if ($buy) $buy = (int)Sql::value('SELECT GET_LOCK(?, 0)', [$lock]) === 1;
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($buy) self::release($lock);
            error_log('Design\\CardPayments: підтвердження ' . $ref . ' не записано: ' . $e);
            return ['code' => 500, 'body' => ['error' => 'Тимчасова помилка'], 'after' => null];
        }

        if ($creditedNow && $debtor) {
            return ['code' => 200, 'body' => Wfp::answer($ref, time()),
                'after' => static fn() => self::notifyOnBalance($orderId, $customerId, $y, Purchases::DEBTOR_TEXT)];
        }
        if ($alert) {
            error_log('Design\\CardPayments: платіж ' . $ref . ' (замовлення №' . $orderId . ', клієнт ' . $customerId . ', ' . $y
                . ' грн) після зарахування отримав статус ' . $status . ' — гроші на балансі не змінено, сповіщено куратора');
            return ['code' => 200, 'body' => Wfp::answer($ref, time()),
                'after' => static fn() => self::notifyReversed($orderId, $customerId, $y, $ref, $status)];
        }
        if (!$buy) return ['code' => 200, 'body' => Wfp::answer($ref, time()), 'after' => null];
        try {
            return self::purchase($id, $ref, $orderId, $customerId, $y, (int)$p['price_client'], $wasNegative);
        } finally {
            self::release($lock);
        }
    }

    /**
     * 4. Купівля після зарахування — під іменованим замком платежу (його тримає виклик). result уже не 0 — нічого. Купівля цього
     * замовлення, проведена вже після поповнення (минулий виклик купив, але не записав результат), — береться як є.
     * Відмова buy() — result 2 з причиною і сповіщення; технічний збій — result 0 і 500 (WayForPay повторить)
     * @return array{code:int, body:array, after:?\Closure}
     */
    private static function purchase(int $id, string $ref, int $orderId, int $customerId, int $y, int $price, ?bool $wasNegative): array
    {
        $accept = static fn(?\Closure $after) => ['code' => 200, 'body' => Wfp::answer($ref, time()), 'after' => $after];
        $cur = Sql::one('SELECT result, transaction_id FROM design_wfp_payments WHERE id = ?', [$id]);
        if ((int)$cur['result'] !== self::RESULT_NONE) return $accept(null);

        $adopt = self::adoptable($orderId, $customerId, (int)$cur['transaction_id']);
        if ($adopt !== null) {
            Sql::exec('UPDATE design_wfp_payments SET result = ?, result_text = NULL, purchase_id = ? WHERE id = ? AND result = 0',
                [self::RESULT_BOUGHT, (int)$adopt, $id]);
            error_log('Design\\CardPayments: платіж ' . $ref . ' — купівлю #' . $adopt . ' уже проведено після поповнення, результат дописано');
            return $accept(null);
        }

        // Повтор: «був у мінусі до поповнення» — з поточного балансу без Y (наближено: між викликами баланс міг змінитися)
        $wasNegative ??= (float)Sql::value('SELECT inv_sum FROM customers WHERE id = ?', [$customerId]) - $y < 0;
        $bought = null;
        $reason = '';
        try {
            $bought = Purchases::buy($orderId, $customerId, $price, cardFunded: $wasNegative);
        } catch (DesignerException $e) {
            $reason = mb_substr($e->getMessage(), 0, 255);
        } catch (\Throwable $e) {
            error_log('Design\\CardPayments: купівля після оплати ' . $ref . ' не вдалась (повторить WayForPay): ' . $e);
            return ['code' => 500, 'body' => ['error' => 'Тимчасова помилка'], 'after' => null];
        }
        $after = $bought !== null
            ? static fn() => Purchases::notifyDesigner($bought, $orderId)
            : static fn() => self::notifyOnBalance($orderId, $customerId, $y, $reason);
        try {
            Sql::exec('UPDATE design_wfp_payments SET result = ?, result_text = ?, purchase_id = ? WHERE id = ? AND result = 0',
                [$bought !== null ? self::RESULT_BOUGHT : self::RESULT_ON_BALANCE, $bought !== null ? null : $reason, $bought['purchase_id'] ?? null, $id]);
        } catch (\Throwable $e) {
            // Не записано — 500, WayForPay повторить: купівлю повтор візьме як є (сповіщення дизайнеру — вже зараз), відмову — перевірить знову
            error_log('Design\\CardPayments: результат платежу ' . $ref . ' не записано (' . ($bought !== null ? 'куплено' : $reason) . '): ' . $e);
            return ['code' => 500, 'body' => ['error' => 'Тимчасова помилка'], 'after' => $bought !== null ? $after : null];
        }
        return $accept($after);
    }

    /** Купівля цього замовлення цим клієнтом, проведена вже після рядка поповнення $transactionId (результат платежу не записано) */
    private static function adoptable(int $orderId, int $customerId, int $transactionId): ?int
    {
        $id = Sql::value('SELECT id FROM design_purchases WHERE order_id = ? AND payer_id = ? AND status = ? AND transaction_client_id > ?
                          ORDER BY id LIMIT 1', [$orderId, $customerId, Purchases::STATUS_DONE, $transactionId]);
        return $id === null ? null : (int)$id;
    }

    /**
     * Крон (щогодини — cron/design_deadline.php у wolf.ua): завислі оплати — зараховано, а результату купівлі немає (credited = 1,
     * result = 0) і рядок не змінювався $minutes хв: технічний збій купівлі, а WayForPay перестав повторювати. Під тим самим
     * замком GET_LOCK('design_wfp_{id}', 0), що й купівля в callback() (зайнятий — пропуск до наступного запуску), рядок
     * перечитується FOR UPDATE; досі завис — купівля, проведена після поповнення, береться як є (result 1, без сповіщень), інакше
     * result 2 «Технічна помилка…»: гроші лишаються на балансі, сповіщення клієнту й куратору. Купівлю сам не повторює.
     * Збій одного рядка — у журнал, решта йде далі. Повертає кількість розібраних рядків
     */
    public static function sweepStuck(int $minutes = 60): int
    {
        $stuck = 'credited = 1 AND result = ' . self::RESULT_NONE . ' AND updated < NOW() - INTERVAL ' . max(1, $minutes) . ' MINUTE';
        $done = 0;
        foreach (Sql::all("SELECT id FROM design_wfp_payments WHERE $stuck ORDER BY id") as $c) {
            $id = (int)$c['id'];
            $lock = 'design_wfp_' . $id;
            if ((int)Sql::value('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) continue;
            $p = null;
            $adopt = null;
            $pdo = Sql::pdo();
            try {
                $pdo->beginTransaction();
                $p = Sql::one("SELECT order_id, customer_id, amount, order_reference, transaction_id FROM design_wfp_payments
                               WHERE id = ? AND $stuck FOR UPDATE", [$id]);
                if ($p !== null) {
                    $adopt = self::adoptable((int)$p['order_id'], (int)$p['customer_id'], (int)$p['transaction_id']);
                    Sql::exec('UPDATE design_wfp_payments SET result = ?, result_text = ?, purchase_id = ? WHERE id = ?',
                        $adopt !== null ? [self::RESULT_BOUGHT, null, $adopt, $id] : [self::RESULT_ON_BALANCE, self::STUCK_TEXT, null, $id]);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Design\\CardPayments: завислий платіж #' . $id . ' не розібрано: ' . $e);
                $p = null;
            } finally {
                self::release($lock);
            }
            if ($p === null) continue;
            $done++;
            $ref = (string)$p['order_reference'];
            if ($adopt !== null) {
                error_log('Design\\CardPayments: завислий платіж ' . $ref . ' — купівлю #' . $adopt . ' уже проведено після поповнення, результат дописано');
                continue;
            }
            error_log('Design\\CardPayments: завислий платіж ' . $ref . ' — купівлю не проведено, гроші на балансі (result 2), сповіщено клієнта й куратора');
            self::notifyOnBalance((int)$p['order_id'], (int)$p['customer_id'], (int)$p['amount'], self::STUCK_TEXT);
        }
        return $done;
    }

    private static function release(string $lock): void
    {
        try {
            Sql::value('SELECT RELEASE_LOCK(?)', [$lock]);
        } catch (\Throwable $e) {
            error_log('Design\\CardPayments: RELEASE_LOCK ' . $lock . ': ' . $e->getMessage());
        }
    }

    /**
     * Стан платежу для сторінки, куди клієнт повернувся з WayForPay: лише свій платіж свого замовлення (інакше null).
     * text — для клієнта: оплачено / гроші на балансі з причиною / не пройшов / обробляється; wait — результату ще немає
     * (сторінка опитує далі, «Купую» вимкнена): не куплено, не на балансі і не «не пройшов»
     * @return array{status:string, result:int, text:string, wait:bool}|null
     */
    public static function state(int $orderId, int $customerId, string $ref): ?array
    {
        if ($ref === '') return null;
        $r = Sql::one(
            'SELECT p.status, p.credited, p.result, p.result_text FROM design_wfp_payments p JOIN design_orders o ON o.id = p.order_id
             WHERE p.order_reference = ? AND p.order_id = ? AND p.customer_id = ? AND o.customer_id = ?',
            [$ref, $orderId, $customerId, $customerId]);
        if ($r === null) return null;
        $result = (int)$r['result'];
        $failed = (int)$r['credited'] === 0 && in_array($r['status'], self::FAILED, true);
        return [
            'status' => (string)$r['status'],
            'result' => $result,
            'text' => match (true) {
                $result === self::RESULT_BOUGHT => 'Оплачено карткою',
                $result === self::RESULT_ON_BALANCE => self::PAID_NOT_BOUGHT . $r['result_text'],
                $failed => 'Платіж не пройшов — гроші не списано',
                default => self::PROCESSING,
            },
            'wait' => $result === self::RESULT_NONE && !$failed,
        ];
    }

    /** Клієнту й куратору: оплату зараховано на баланс, покупку не проведено (after з callback()) */
    private static function notifyOnBalance(int $orderId, int $customerId, int $y, string $reason): void
    {
        $time = ' (' . date('d.m H:i') . ')';
        Notify::send([
            'customer_id' => $customerId,
            'msg' => 'Майстерня дизайну, замовлення №' . $orderId . ': оплату карткою ' . self::money($y) . ' грн отримано. '
                . self::PAID_NOT_BOUGHT . $reason . '. ' . Config::siteUrl() . '/orders/' . $orderId . '/' . $time,
            'msgSMS' => 'Майстерня дизайну, №' . $orderId . ': гроші зараховано на баланс, але покупку не проведено. design.wolf.ua',
        ]);
        $client = Customers::header($customerId)['name'] ?? 'Клієнт';
        Notify::curator($customerId,
            'Майстерня дизайну: клієнт ' . $client . ' (id ' . $customerId . ') оплатив карткою ' . self::money($y) . ' грн за замовлення №'
            . $orderId . '. ' . self::PAID_NOT_BOUGHT . $reason . $time,
            'Майстерня дизайну: оплата карткою №' . $orderId . ' на балансі, покупку не проведено. design.wolf.ua');
    }

    /** Куратору: зарахований платіж WayForPay повернено / скасовано (не-Approved після зарахування; after з callback()) */
    private static function notifyReversed(int $orderId, int $customerId, int $y, string $ref, string $status): void
    {
        $client = Customers::header($customerId)['name'] ?? 'Клієнт';
        Notify::curator($customerId,
            'Майстерня дизайну: Оплату карткою №' . $orderId . ' повернено/скасовано в WayForPay після зарахування — перевірте баланс клієнта '
            . $client . ' (id ' . $customerId . '). Статус ' . $status . ', ' . self::money($y) . ' грн, ' . $ref . ' (' . date('d.m H:i') . ')',
            'Майстерня дизайну: оплату карткою №' . $orderId . ' повернено/скасовано після зарахування — перевірте баланс клієнта. design.wolf.ua');
    }

    /** Ім'я й телефон клієнта для сторінки оплати — лише ті, що є (телефон — 380XXXXXXXXX) */
    private static function clientFields(int $customerId): array
    {
        $c = Sql::one('SELECT first_name, last_name, phone FROM customers WHERE id = ?', [$customerId]) ?? [];
        $out = [];
        foreach (['clientFirstName' => 'first_name', 'clientLastName' => 'last_name'] as $field => $col) {
            $v = trim((string)($c[$col] ?? ''));
            if ($v !== '') $out[$field] = $v;
        }
        $phone = preg_replace('/\D+/', '', (string)($c['phone'] ?? '')) ?? '';
        if (preg_match('/^380\d{9}$/', $phone)) $out['clientPhone'] = $phone;
        return $out;
    }

    /** Відхилене підтвердження — 400 без змін; у журнал (без секрету й підпису) */
    private static function reject(array $d, string $why): array
    {
        $ref = $d['orderReference'] ?? '';
        error_log('Design\\CardPayments: відхилено підтвердження WayForPay (' . $why . '), orderReference '
            . (is_scalar($ref) ? mb_substr((string)$ref, 0, 64) : gettype($ref)));
        return ['code' => 400, 'body' => ['error' => 'Невірний запит'], 'after' => null];
    }

    /** 1020 → «1 020» (нерозривний пробіл) */
    private static function money(int $v): string
    {
        return number_format($v, 0, ',', "\u{00A0}");
    }
}
