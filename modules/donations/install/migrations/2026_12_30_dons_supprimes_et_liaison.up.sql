-- Un don relevé chez un service ne revient plus après sa suppression, et une ancienne commande HelloAsso ne se rejoue plus
-- (audit du 2026-12-29).
--
-- Supprimé, un don venu d'un service reste sous l'état `deleted`, vidé de ce qui désigne le donateur : son identifiant
-- suffit à reconnaître la notification suivante. `provider_refund` : remboursé par le service, qui peut revenir sur son
-- annonce (une contestation gagnée) ; pas par l'association, dont le choix reste.

ALTER TABLE `nf_donations`
  MODIFY `status` enum('pending','completed','refunded','deleted') NOT NULL DEFAULT 'completed',
  ADD COLUMN `provider_refund` tinyint(1) NOT NULL DEFAULT 0 AFTER `status`;

-- Modifié dans l'administration, un don PayPal se disait saisi à la main ; son numéro de transaction dit d'où il vient.
UPDATE `nf_donations` SET `source` = 'paypal' WHERE `source` = 'manual' AND `paypal_txn_id` IS NOT NULL AND `external_id` IS NOT NULL;

-- Relié avant cette version, HelloAsso compte depuis une semaine : une notification peut encore se représenter.
INSERT INTO `nf_settings` (`name`, `site`, `lang`, `value`, `type`)
SELECT 'nf_donations_helloasso_since', '', '', UNIX_TIMESTAMP() - 604800, 'int' FROM `nf_settings` s
WHERE s.`name` = 'nf_donations_helloasso_client_id' AND s.`value` <> ''
  AND NOT EXISTS (SELECT 1 FROM `nf_settings` d WHERE d.`name` = 'nf_donations_helloasso_since')
LIMIT 1;
