-- Des index pour les gros sites (2026-12-30).
--
-- Chaque page vue cherche les sessions périmées et les visiteurs présents, et relisait pour cela toute la table. L'historique
-- des connexions se purge par date, et « Derniers membres » triait tous les comptes pour en montrer cinq. Les commentaires se
-- comptent par élément commenté, et n'avaient d'index que sur le module : chaque compteur relisait tous ceux des actualités ;
-- « Derniers commentaires » les triait tous.

ALTER TABLE `nf_session`
  ADD KEY `idx_activite` (`last_activity`,`user_id`),
  ADD KEY `idx_peremption` (`remember`,`last_activity`);

ALTER TABLE `nf_session_history`
  ADD KEY `idx_date` (`date`);

ALTER TABLE `nf_user`
  ADD KEY `idx_inscription` (`registration_date`);

ALTER TABLE `nf_comment`
  ADD KEY `idx_element` (`module`,`module_id`,`deleted_at`),
  ADD KEY `idx_date` (`deleted_at`,`date`),
  DROP KEY `idx_comment_deleted`,
  DROP KEY `module`;
