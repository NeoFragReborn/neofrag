-- Un code de double authentification ne sert qu'une fois (audit de sécurité du 2026-11-02).
--
-- Le code était accepté sur ±2 pas de 30 secondes, et rien ne retenait le dernier accepté : vu par-dessus une épaule ou
-- intercepté, il rouvrait la session pendant deux minutes. Le dernier pas accepté est retenu par membre ; un code de ce
-- pas ou d'un pas plus ancien est refusé.

ALTER TABLE `nf_user`
  ADD COLUMN `totp_last_step` int(10) unsigned DEFAULT NULL AFTER `totp_enabled`;
