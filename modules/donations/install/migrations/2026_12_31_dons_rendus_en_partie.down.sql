-- Retour de 2026_12_31_dons_rendus_en_partie : un don rendu en partie compte de nouveau en entier.

DROP TABLE IF EXISTS `nf_donations_refunds`;

ALTER TABLE `nf_donations`
  DROP COLUMN `refunded_amount`;
