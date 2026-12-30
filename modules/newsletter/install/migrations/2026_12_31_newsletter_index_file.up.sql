-- Chaque passage de la tâche planifiée cherche les lettres en attente parmi toutes celles déjà parties (2026-12-31).

ALTER TABLE `nf_newsletter_queue`
  ADD KEY `idx_status` (`status`);
