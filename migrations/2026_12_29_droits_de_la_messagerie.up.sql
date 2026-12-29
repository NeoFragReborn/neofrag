-- Les droits de la messagerie, enfin en vigueur (2026-12-29).
--
-- « Lire », « Écrire » et « Créer une conversation » se réglaient dans l'administration sans être vérifiés nulle part, et
-- n'avaient donc jamais été posés. Ils le sont maintenant : un membre garde ce qu'il pouvait faire jusqu'ici. Un refus déjà
-- réglé par un administrateur reste un refus (INSERT IGNORE).

INSERT IGNORE INTO `nf_role_permissions` (`role_id`, `permission`, `scope_id`, `authorized`)
SELECT `role_id`, 'talks.create_conversation', 0, 'allow' FROM `nf_roles` WHERE `name` = 'member';

INSERT IGNORE INTO `nf_role_permissions` (`role_id`, `permission`, `scope_id`, `authorized`)
SELECT `role_id`, 'talks.read', 0, 'allow' FROM `nf_roles` WHERE `name` = 'member';

INSERT IGNORE INTO `nf_role_permissions` (`role_id`, `permission`, `scope_id`, `authorized`)
SELECT `role_id`, 'talks.write', 0, 'allow' FROM `nf_roles` WHERE `name` = 'member';
