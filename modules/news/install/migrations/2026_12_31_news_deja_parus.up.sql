-- Écrite dans une autre langue que celle de la tâche planifiée, une actualité programmée n'était jamais annoncée (2026-12-31).
-- La correction les annoncerait toutes d'un coup, des mois après, par notifications et sur Discord : celles parues depuis plus
-- d'un jour sont tenues pour annoncées. Celles de la corbeille aussi : restaurées, elles ne doivent pas l'être non plus.

UPDATE `nf_news` SET `announced_at` = NOW()
WHERE `published` = '1' AND `announced_at` IS NULL AND `date` < NOW() - INTERVAL 1 DAY;
