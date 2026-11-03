-- Retour arrière de 2026_11_02_totp_anti_rejeu : le dernier pas accepté n'est plus retenu.

ALTER TABLE `nf_user` DROP COLUMN `totp_last_step`;
