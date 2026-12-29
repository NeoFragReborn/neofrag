-- Les droits posés par la montée s'en vont : le code d'avant ne les lisait pas.

DELETE p FROM `nf_role_permissions` p
JOIN `nf_roles` r ON r.`role_id` = p.`role_id`
WHERE r.`name` = 'member' AND p.`scope_id` = 0 AND p.`authorized` = 'allow'
  AND p.`permission` IN ('talks.create_conversation', 'talks.read', 'talks.write');
