<?php

namespace Design;

/**
 * WayForPay: конфігурація магазину і підписи (HMAC-MD5 секретним ключем, поля через «;», UTF-8).
 * Документація: https://wiki.wayforpay.com/ru/view/852102 (Purchase, serviceUrl, відповідь на serviceUrl).
 * Секрет — лише тут, для підпису; ніколи не виводиться в HTML/JSON/журнал.
 */
final class Wfp
{
    /** Запасне джерело конфігурації (тести підміняють); null — \CdnConfig::get з cdn.wolf.ua/.env.php */
    public static ?\Closure $fallback = null;

    /** Тестовий магазин WayForPay («Тестові реквізити», https://wiki.wayforpay.com/view/852472) — лише для dev */
    public const TEST_MERCHANT = 'test_merch_n1';

    /** merchantAccount: env DESIGN_WFP_MERCHANT, інакше design_wfp_merchant */
    public static function merchant(): string
    {
        return self::conf('DESIGN_WFP_MERCHANT', 'design_wfp_merchant');
    }

    /**
     * merchant() для платежу й підтвердження: порожній — магазин не налаштовано; тестовий магазин не на dev (Config::isDev) —
     * помилка конфігурації (на проді гроші «тестового» магазину не справжні — зараховувати за ними не можна)
     * @throws \RuntimeException
     */
    public static function usableMerchant(): string
    {
        $merchant = self::merchant();
        if ($merchant === '') throw new \RuntimeException('Магазин WayForPay не налаштовано (design_wfp_merchant)');
        if ($merchant === self::TEST_MERCHANT && !Config::isDev()) {
            throw new \RuntimeException('Тестовий магазин WayForPay ' . self::TEST_MERCHANT . ' не на dev — перевірте design_wfp_merchant');
        }
        return $merchant;
    }

    /** Секретний ключ магазину: env DESIGN_WFP_SECRET, інакше design_wfp_secret. Порожній — виняток (підпис порожнім ключем підробляється) */
    public static function secret(): string
    {
        $secret = self::conf('DESIGN_WFP_SECRET', 'design_wfp_secret');
        if ($secret === '') throw new \RuntimeException('Секретний ключ WayForPay не налаштовано (design_wfp_secret)');
        return $secret;
    }

    /** merchantDomainName: env DESIGN_WFP_DOMAIN, інакше design_wfp_domain */
    public static function domain(): string
    {
        return self::conf('DESIGN_WFP_DOMAIN', 'design_wfp_domain');
    }

    /**
     * merchantSignature форми Purchase: merchantAccount;merchantDomainName;orderReference;orderDate;amount;currency;
     * productName[0..n];productCount[0..n];productPrice[0..n]. Значення — рядками, як у формі.
     */
    public static function purchaseSignature(array $f): string
    {
        $parts = [
            $f['merchantAccount'] ?? '',
            $f['merchantDomainName'] ?? '',
            $f['orderReference'] ?? '',
            $f['orderDate'] ?? '',
            $f['amount'] ?? '',
            $f['currency'] ?? '',
        ];
        foreach (['productName', 'productCount', 'productPrice'] as $k) {
            foreach ((array)($f[$k] ?? []) as $v) $parts[] = $v;
        }
        return self::sign($parts);
    }

    /**
     * Підпис запиту serviceUrl: merchantAccount;orderReference;amount;currency;authCode;cardPan;transactionStatus;reasonCode.
     * amount у JSON — число (500 або 1547.36), а в рядок підпису WayForPay може записати його і як «500», і як «500.00» —
     * приймаються обидва вигляди (як прийшло, number_format(…, 2, '.', '') і число без нулів у дробі)
     */
    public static function callbackValid(array $d): bool
    {
        $given = $d['merchantSignature'] ?? null;
        if (!is_string($given) || $given === '') return false;
        $given = strtolower($given);
        $parts = [];
        foreach (['merchantAccount', 'orderReference', 'amount', 'currency', 'authCode', 'cardPan', 'transactionStatus', 'reasonCode'] as $k) {
            $v = $d[$k] ?? '';
            if (!is_scalar($v)) return false;
            $parts[$k] = $v;
        }
        if (hash_equals(self::sign($parts), $given)) return true;
        $amount = $parts['amount'];
        if (!is_bool($amount) && is_numeric($amount)) {
            foreach (array_unique([number_format((float)$amount, 2, '.', ''), (string)(float)$amount]) as $form) {
                if ($form === (string)$amount) continue;
                $parts['amount'] = $form;
                if (hash_equals(self::sign($parts), $given)) return true;
            }
        }
        return false;
    }

    /** Відповідь на serviceUrl: {orderReference, status: accept, time, signature(orderReference;status;time)} */
    public static function answer(string $orderReference, int $time): array
    {
        return [
            'orderReference' => $orderReference,
            'status' => 'accept',
            'time' => $time,
            'signature' => self::sign([$orderReference, 'accept', $time]),
        ];
    }

    private static function sign(array $parts): string
    {
        return hash_hmac('md5', implode(';', array_map('strval', $parts)), self::secret());
    }

    private static function conf(string $env, string $key): string
    {
        $v = getenv($env);
        if ($v !== false && trim($v) !== '') return trim($v);
        $v = self::$fallback !== null ? (self::$fallback)($key) : \CdnConfig::get($key);
        return is_scalar($v) ? trim((string)$v) : '';
    }
}
