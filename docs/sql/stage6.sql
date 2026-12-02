-- Майстерня дизайну (design.wolf.ua), етап 6: оплата карткою через WayForPay — платежі.
-- Запускає власник на dev і на проді (база w2p). Повторний запуск безпечний.
-- Ключі магазину — не тут, а в cdn.wolf.ua/.env.php: design_wfp_merchant, design_wfp_secret, design_wfp_domain.

CREATE TABLE IF NOT EXISTS `design_wfp_payments` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int unsigned NOT NULL COMMENT 'design_orders.id',
  `customer_id` int NOT NULL COMMENT 'customers.id — хто платить карткою',
  `order_reference` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'orderReference у WayForPay, напр. design-{orderId}-{id}',
  `amount` int NOT NULL COMMENT 'Y — сума картою, грн',
  `price_client` int NOT NULL COMMENT 'P на момент спроби — очікувана сума покупки, грн',
  `status` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'New' COMMENT 'transactionStatus WayForPay: New, Approved, Declined, Expired, Refunded…',
  `credited` tinyint NOT NULL DEFAULT '0' COMMENT '1 — Y зараховано на баланс (захист від повторного підтвердження)',
  `result` tinyint NOT NULL DEFAULT '0' COMMENT '0 ще ні, 1 покупку проведено, 2 гроші на балансі, покупку не проведено',
  `result_text` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Причина, чому покупку не проведено',
  `transaction_id` int DEFAULT NULL COMMENT 'transaction.id — рядок поповнення',
  `purchase_id` int unsigned DEFAULT NULL COMMENT 'design_purchases.id — покупка після зарахування',
  `raw` json DEFAULT NULL COMMENT 'Останнє підтвердження serviceUrl як є',
  `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_reference` (`order_reference`),
  KEY `idx_order` (`order_id`),
  KEY `idx_customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Майстерня дизайну: оплати карткою WayForPay (рядок на кожну спробу)';
