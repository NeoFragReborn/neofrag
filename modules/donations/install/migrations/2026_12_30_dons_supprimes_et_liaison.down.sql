-- Retour de 2026_12_30_dons_supprimes_et_liaison : les dons supprimés, gardés vides, s'en vont pour de bon.

DELETE FROM `nf_donations` WHERE `status` = 'deleted';

ALTER TABLE `nf_donations`
  DROP COLUMN `provider_refund`,
  MODIFY `status` enum('pending','completed','refunded') NOT NULL DEFAULT 'completed';

DELETE FROM `nf_settings` WHERE `name` = 'nf_donations_helloasso_since';
