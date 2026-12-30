-- Une adhésion HelloAsso payée en plusieurs fois, dont une échéance a été rendue, remonte dans « Paiements à vérifier ».
--
-- `refunded_cents` : ce que le service dit rendu. Une fois classé, le paiement ne revient dans la liste que si ce montant
-- grandit : chaque échéance suivante redit la même chose.

ALTER TABLE `nf_payments`
  ADD COLUMN `refunded_cents` int(11) NOT NULL DEFAULT 0 AFTER `currency`;
