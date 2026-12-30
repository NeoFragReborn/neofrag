ALTER TABLE `nf_session`
  DROP KEY `idx_activite`,
  DROP KEY `idx_peremption`;

ALTER TABLE `nf_session_history`
  DROP KEY `idx_date`;

ALTER TABLE `nf_user`
  DROP KEY `idx_inscription`;

ALTER TABLE `nf_comment`
  ADD KEY `module` (`module`),
  ADD KEY `idx_comment_deleted` (`deleted_at`),
  DROP KEY `idx_date`,
  DROP KEY `idx_element`;
