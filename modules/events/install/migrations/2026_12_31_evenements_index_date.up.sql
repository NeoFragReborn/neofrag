-- Les rappels et les listes cherchent les événements par date (2026-12-31).

ALTER TABLE `nf_events`
  ADD KEY `idx_date` (`published`,`date`);
