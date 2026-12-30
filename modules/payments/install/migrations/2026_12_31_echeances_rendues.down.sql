-- Retour de 2026_12_31_echeances_rendues : l'état `partial` n'est plus connu, le paiement redevient un paiement reçu.

UPDATE `nf_payments` SET `status` = 'completed' WHERE `status` = 'partial';

ALTER TABLE `nf_payments`
  DROP COLUMN `refunded_cents`;
