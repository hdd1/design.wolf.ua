<?php

use Design\Wfp;
use PHPUnit\Framework\TestCase;

/**
 * Підписи WayForPay (HMAC-MD5, поля через «;», UTF-8).
 * Вектори: приклад Purchase з документації (https://wiki.wayforpay.com/ru/view/852102) і публічний тестовий магазин
 * test_merch_n1 зі сторінки «Тестові реквізити» (https://wiki.wayforpay.com/view/852472). Очікувані підписи —
 * літерали, пораховані окремо від класу (php -r 'echo hash_hmac("md5", "...", "...");').
 */
final class WfpTest extends TestCase
{
    private const TEST_MERCHANT = 'test_merch_n1';
    private const TEST_SECRET = 'flk3409refn54t54t*FNJRET';
    private const ENV = ['DESIGN_WFP_MERCHANT', 'DESIGN_WFP_SECRET', 'DESIGN_WFP_DOMAIN'];

    private array $oldEnv = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $k) $this->oldEnv[$k] = getenv($k);
        putenv('DESIGN_WFP_MERCHANT=' . self::TEST_MERCHANT);
        putenv('DESIGN_WFP_SECRET=' . self::TEST_SECRET);
        putenv('DESIGN_WFP_DOMAIN=dev.design.wolf.ua');
    }

    protected function tearDown(): void
    {
        foreach ($this->oldEnv as $k => $v) putenv($v === false ? $k : "$k=$v");
        Wfp::$fallback = null;
    }

    public function test_purchase_signature_matches_docs_example(): void
    {
        // Приклад з документації: два товари, власний ключ прикладу, результат 3f787303ac524389b4a76383f9508251
        putenv('DESIGN_WFP_SECRET=dhkq3vUi94{Z!5frxs(02ML');
        $this->assertSame('3f787303ac524389b4a76383f9508251', Wfp::purchaseSignature([
            'merchantAccount' => 'test_merchant',
            'merchantDomainName' => 'www.market.ua',
            'orderReference' => 'DH783023',
            'orderDate' => '1415379863',
            'amount' => '1547.36',
            'currency' => 'UAH',
            'productName' => ['Процессор Intel Core i5-4670 3.4GHz', 'Память Kingston DDR3-1600 4096MB PC3-12800'],
            'productCount' => ['1', '1'],
            'productPrice' => ['1000', '547.36'],
            // Поля поза підписом не впливають
            'returnUrl' => 'https://example.com/back',
            'language' => 'UA',
        ]));

        // Один товар, як у формі design (тестовий магазин): суми цілі, рядком як у формі
        putenv('DESIGN_WFP_SECRET=' . self::TEST_SECRET);
        $f = [
            'merchantAccount' => self::TEST_MERCHANT,
            'merchantDomainName' => 'dev.design.wolf.ua',
            'orderReference' => 'design-7-3',
            'orderDate' => 1764590000,
            'amount' => 500,
            'currency' => 'UAH',
            'productName' => ['Майстерня дизайну: макети №7'],
            'productCount' => [1],
            'productPrice' => [500],
        ];
        $this->assertSame('1dbc0339822653764a24a06a027a643e', Wfp::purchaseSignature($f));
        $this->assertNotSame('1dbc0339822653764a24a06a027a643e', Wfp::purchaseSignature(['amount' => 501] + $f));
    }

    private function sampleCallback(): array
    {
        return [
            'merchantAccount' => self::TEST_MERCHANT,
            'orderReference' => 'DH783023',
            'merchantSignature' => 'ee460de4b316672fa974295ed4dba738',
            'amount' => 1547.36,
            'currency' => 'UAH',
            'authCode' => '541963',
            'email' => 'client@example.com',
            'phone' => '380501234567',
            'createdDate' => 1415379863,
            'processingDate' => 1415379863,
            'cardPan' => '41****8217',
            'cardType' => 'Visa',
            'issuerBankCountry' => '980',
            'issuerBankName' => 'Privatbank',
            'transactionStatus' => 'Approved',
            'reason' => 'Ok',
            'reasonCode' => 1100,
            'fee' => 0,
            'paymentSystem' => 'card',
        ];
    }

    public function test_callback_valid_and_tampered(): void
    {
        $d = $this->sampleCallback();
        $this->assertTrue(Wfp::callbackValid($d));

        // Поля поза підписом можна міняти
        $this->assertTrue(Wfp::callbackValid(['email' => 'x@y.z', 'fee' => 10] + $d));

        $tampered = [
            'merchantAccount' => 'test_merch_n2',
            'orderReference' => 'DH783024',
            'amount' => 1547.37,
            'currency' => 'USD',
            'authCode' => '541964',
            'cardPan' => '41****8218',
            'transactionStatus' => 'Declined',
            'reasonCode' => 1101,
        ];
        foreach ($tampered as $k => $v) {
            $this->assertFalse(Wfp::callbackValid([$k => $v] + $d), "підміна $k");
        }
        $this->assertFalse(Wfp::callbackValid(['merchantSignature' => 'ee460de4b316672fa974295ed4dba739'] + $d), 'чужий підпис');
        $this->assertFalse(Wfp::callbackValid(['merchantSignature' => ''] + $d), 'порожній підпис');
        $missing = $d;
        unset($missing['merchantSignature']);
        $this->assertFalse(Wfp::callbackValid($missing), 'без підпису');
        $this->assertFalse(Wfp::callbackValid(['merchantSignature' => ['ee460de4b316672fa974295ed4dba738']] + $d), 'підпис не рядком');

        // Інший секрет — той самий запит недійсний
        putenv('DESIGN_WFP_SECRET=other-secret');
        $this->assertFalse(Wfp::callbackValid($d));
    }

    public function test_answer_signature(): void
    {
        $this->assertSame([
            'orderReference' => 'DH783023',
            'status' => 'accept',
            'time' => 1415379863,
            'signature' => 'bd8d3443f99fb2c7a8b610ac600c80b0',
        ], Wfp::answer('DH783023', 1415379863));
    }

    public function test_config_env_override_and_missing_secret(): void
    {
        Wfp::$fallback = fn(string $key) => ['design_wfp_merchant' => 'cfg_merchant', 'design_wfp_secret' => 'cfg-secret', 'design_wfp_domain' => 'cfg.example'][$key] ?? null;

        // env першим
        $this->assertSame(self::TEST_MERCHANT, Wfp::merchant());
        $this->assertSame(self::TEST_SECRET, Wfp::secret());
        $this->assertSame('dev.design.wolf.ua', Wfp::domain());

        // без env (і з порожнім env) — конфігурація cdn.wolf.ua
        putenv('DESIGN_WFP_MERCHANT');
        putenv('DESIGN_WFP_SECRET=');
        putenv('DESIGN_WFP_DOMAIN');
        $this->assertSame('cfg_merchant', Wfp::merchant());
        $this->assertSame('cfg-secret', Wfp::secret());
        $this->assertSame('cfg.example', Wfp::domain());

        // немає секрету ніде — виняток, а не підпис порожнім ключем; секрет у повідомленні не з'являється
        Wfp::$fallback = fn(string $key) => null;
        putenv('DESIGN_WFP_SECRET');
        try {
            Wfp::secret();
            $this->fail('очікували RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString(self::TEST_SECRET, $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        Wfp::answer('DH783023', 1415379863);
    }
}
