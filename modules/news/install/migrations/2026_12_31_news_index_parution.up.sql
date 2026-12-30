-- La liste des actualités se lit par pages, de la plus récente à la plus ancienne (2026-12-31).

ALTER TABLE `nf_news`
  ADD KEY `idx_parution` (`published`,`deleted_at`,`date`);
