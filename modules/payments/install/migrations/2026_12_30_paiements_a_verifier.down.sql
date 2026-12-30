-- Retour de 2026_12_30_paiements_a_verifier. Un paiement jamais attribué reste, comme traité : le rendre « à faire » le
-- créditerait à qui le représenterait.

ALTER TABLE `nf_payments`
  DROP KEY `idx_status`,
  DROP KEY `idx_intent`,
  DROP COLUMN `covers_until`,
  DROP COLUMN `covers_from`,
  DROP COLUMN `withdrawn_at`,
  DROP COLUMN `treated_at`,
  DROP COLUMN `reason`,
  DROP COLUMN `currency`,
  DROP COLUMN `amount_cents`,
  DROP COLUMN `payment_intent`,
  DROP COLUMN `source`;
