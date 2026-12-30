-- Retirer l'image d'un palmarès, ou la supprimer de la bibliothèque, supprimait le palmarès entier avec elle (audit du
-- 2026-12-29) : partout ailleurs, le contenu reste, sans image.

ALTER TABLE `nf_awards` DROP FOREIGN KEY `nf_awards_ibfk_3`;

ALTER TABLE `nf_awards`
  ADD CONSTRAINT `nf_awards_ibfk_3` FOREIGN KEY (`image_id`) REFERENCES `nf_file` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;
