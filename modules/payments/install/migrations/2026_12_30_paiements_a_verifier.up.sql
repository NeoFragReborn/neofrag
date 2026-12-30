-- Les paiements que le site ne sait pas créditer seul, et ceux que l'on rend (audit du 2026-12-29).
--
-- Un paiement reçu sans membre correspondant ne laissait aucune trace, et un remboursement Stripe ne se reliait à rien :
-- la ligne garde maintenant d'où vient l'argent, son identifiant chez Stripe, son montant, et ce qui reste à en faire.

ALTER TABLE `nf_payments`
  ADD COLUMN `source` varchar(20) NOT NULL DEFAULT 'stripe' AFTER `event_id`,
  ADD COLUMN `payment_intent` varchar(255) DEFAULT NULL AFTER `session_id`,
  ADD COLUMN `amount_cents` int(11) DEFAULT NULL AFTER `units`,
  ADD COLUMN `currency` varchar(3) DEFAULT NULL AFTER `amount_cents`,
  ADD COLUMN `reason` varchar(20) DEFAULT NULL AFTER `status`,
  ADD COLUMN `treated_at` datetime DEFAULT NULL AFTER `reason`,
  ADD COLUMN `withdrawn_at` datetime DEFAULT NULL AFTER `treated_at`,
  ADD COLUMN `covers_from` datetime DEFAULT NULL AFTER `withdrawn_at`,
  ADD COLUMN `covers_until` datetime DEFAULT NULL AFTER `covers_from`,
  ADD KEY `idx_intent` (`payment_intent`),
  ADD KEY `idx_status` (`status`,`treated_at`);

UPDATE `nf_payments` SET `source` = 'helloasso' WHERE `event_id` LIKE 'helloasso:%';

-- Une adhésion arrêtée puis reprise repart du paiement qui l'a rouverte : celui depuis lequel les jours payés mènent, à un
-- jour près, à l'échéance d'aujourd'hui. Sa date attend dans `covers_until`, que la requête suivante remplit pour de bon.
UPDATE `nf_payments` p
  INNER JOIN (
    SELECT r.`user_id`, MIN(r.`created_at`) AS reprise
    FROM (
      SELECT j.`id`, j.`user_id`, j.`created_at`, j.`created_at` + INTERVAL SUM(k.`units`) DAY AS fin
      FROM `nf_payments` j
      INNER JOIN `nf_payments` k ON k.`user_id` = j.`user_id` AND k.`kind` = 'adhesion' AND k.`id` >= j.`id`
      WHERE j.`kind` = 'adhesion'
      GROUP BY j.`id`, j.`user_id`, j.`created_at`
    ) r
    INNER JOIN `nf_adhesions` e ON e.`user_id` = r.`user_id`
    WHERE r.`fin` BETWEEN e.`expires_at` - INTERVAL 1 DAY AND e.`expires_at` + INTERVAL 1 DAY
    GROUP BY r.`user_id`
  ) s ON s.`user_id` = p.`user_id`
SET p.`covers_until` = s.`reprise`
WHERE p.`kind` = 'adhesion';

-- La période que chaque adhésion déjà payée couvre, depuis le jour du paiement ou la fin du précédent : un remboursement ne
-- reprend que ce qui en reste. Les cotisations enregistrées à la main ne laissent pas de ligne ici : comptée à rebours depuis
-- l'échéance, la période d'un paiement prenait la leur. Jamais au-delà de l'échéance, avancée si l'adhésion a été arrêtée, ni
-- de la reprise pour les paiements d'avant elle.
UPDATE `nf_payments` p
  INNER JOIN `nf_adhesions` a ON a.`user_id` = p.`user_id`
  INNER JOIN (
    SELECT t.`id`, MAX(t.`fin`) AS fin, MAX(t.`borne`) AS borne
    FROM (
      SELECT i.`id`, j.`created_at` + INTERVAL SUM(k.`units`) DAY AS fin,
        CASE WHEN i.`created_at` < i.`covers_until` THEN i.`covers_until` END AS borne
      FROM `nf_payments` i
      INNER JOIN `nf_payments` j ON j.`user_id` = i.`user_id` AND j.`kind` = 'adhesion' AND j.`id` <= i.`id`
        AND (i.`covers_until` IS NULL OR i.`created_at` < i.`covers_until` OR j.`created_at` >= i.`covers_until`)
      INNER JOIN `nf_payments` k ON k.`user_id` = i.`user_id` AND k.`kind` = 'adhesion' AND k.`id` BETWEEN j.`id` AND i.`id`
      WHERE i.`kind` = 'adhesion'
      GROUP BY i.`id`, i.`created_at`, i.`covers_until`, j.`id`, j.`created_at`
    ) t
    GROUP BY t.`id`
  ) d ON d.`id` = p.`id`
SET p.`covers_from` = LEAST(d.`fin` - INTERVAL p.`units` DAY, a.`expires_at`, COALESCE(d.`borne`, a.`expires_at`)),
    p.`covers_until` = LEAST(d.`fin`, a.`expires_at`, COALESCE(d.`borne`, a.`expires_at`));

-- Une adhésion payée sur HelloAsso se disait payée par Stripe : celle dont le dernier paiement en vient reprend son origine.
UPDATE `nf_adhesions` a
  INNER JOIN `nf_payments` p ON p.`user_id` = a.`user_id` AND p.`kind` = 'adhesion' AND p.`source` = 'helloasso'
  LEFT JOIN `nf_payments` q ON q.`user_id` = a.`user_id` AND q.`kind` = 'adhesion' AND q.`id` > p.`id`
SET a.`source` = 'helloasso'
WHERE a.`source` = 'stripe' AND q.`id` IS NULL;
