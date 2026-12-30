-- « Derniers messages » triait tous les messages du forum pour en montrer trois, et ses statistiques les relisaient tous pour les
-- compter (2026-12-31).

ALTER TABLE `nf_forum_messages`
  ADD KEY `idx_derniers` (`deleted_at`,`date`),
  ADD KEY `idx_fil` (`topic_id`,`deleted_at`,`user_id`),
  DROP KEY `idx_deleted_at`;
