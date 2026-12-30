-- Retour de 2026_12_30_image_de_palmares : l'image emporte de nouveau le palmarès.

ALTER TABLE `nf_awards` DROP FOREIGN KEY `nf_awards_ibfk_3`;

ALTER TABLE `nf_awards`
  ADD CONSTRAINT `nf_awards_ibfk_3` FOREIGN KEY (`image_id`) REFERENCES `nf_file` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;
