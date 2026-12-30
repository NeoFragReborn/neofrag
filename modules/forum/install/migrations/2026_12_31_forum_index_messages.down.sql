ALTER TABLE `nf_forum_messages`
  ADD KEY `idx_deleted_at` (`deleted_at`),
  DROP KEY `idx_derniers`,
  DROP KEY `idx_fil`;
