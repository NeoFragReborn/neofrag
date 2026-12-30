-- Un don rendu en partie compte pour ce qui en reste.
--
-- `refunded_amount` : ce qui a été rendu, du don ou de ses échéances. Deux remboursements de 5 € sur un don de 10 € ne
-- faisaient qu'une ligne au journal chacun, et le don comptait encore en entier.
--
-- `nf_donations_refunds` : chaque avis de remboursement de PayPal, par son numéro. Représenté, il ne se compte pas deux
-- fois ; arrivé avant le don, il l'attend.

ALTER TABLE `nf_donations`
  ADD COLUMN `refunded_amount` decimal(10,2) NOT NULL DEFAULT 0.00 AFTER `amount`;

CREATE TABLE IF NOT EXISTS `nf_donations_refunds` (
  `source` varchar(20) NOT NULL,
  `external_id` varchar(100) NOT NULL,
  `origin_id` varchar(100) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`source`,`external_id`),
  KEY `idx_origin` (`source`,`origin_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ceux que le service avait déjà rendus en entier : une contestation gagnée depuis les fait recompter.
UPDATE `nf_donations` SET `refunded_amount` = `amount` WHERE `status` = 'refunded' AND `provider_refund` = 1;

INSERT IGNORE INTO `nf_donations_refunds` (`source`, `external_id`, `origin_id`, `amount`)
SELECT 'paypal', CONCAT('avant:', `paypal_txn_id`), `paypal_txn_id`, `amount` FROM `nf_donations`
WHERE `source` = 'paypal' AND `paypal_txn_id` IS NOT NULL AND `status` = 'refunded' AND `provider_refund` = 1;
