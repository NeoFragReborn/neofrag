<?php
declare(strict_types=1);

/**
 * Une ligne que le produit écrit au journal porte une étiquette que le Monitoring et check-journal.php reconnaissent à sa
 * FORME (NF_JOURNAL_ETIQUETTE). Dix lignes portaient « [ménage du jour] » ou « [widget teamspeak] » : une espace ou un accent,
 * et l'erreur passait pour un bruit du serveur (audit du 2026-12-29).
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../neofrag/helpers/journal.php';

final class EtiquettesDuJournalTest extends TestCase
{
	public function test_toutes_les_etiquettes_ecrites_se_reconnaissent(): void
	{
		$racine = dirname(__DIR__, 2);
		$vues   = 0;
		$fautes = [];

		foreach (['neofrag', 'modules', 'widgets', 'addons', 'themes'] as $dossier)
		{
			if (!is_dir($racine.'/'.$dossier))
			{
				continue;
			}

			foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($racine.'/'.$dossier, FilesystemIterator::SKIP_DOTS)) as $fichier)
			{
				if (!$fichier instanceof SplFileInfo || $fichier->getExtension() !== 'php')
				{
					continue;
				}

				preg_match_all('/(?:nf_journaliser_erreur\(\s*[\'"]|error_log\(\s*[\'"]\[)([^\'"\]$]+)[\'"\]]/', (string) file_get_contents($fichier->getPathname()), $m);

				foreach ($m[1] as $etiquette)
				{
					$vues++;

					if (!preg_match(NF_JOURNAL_ETIQUETTE, '['.$etiquette.'] '))
					{
						$fautes[] = $fichier->getPathname().' : '.$etiquette;
					}
				}
			}
		}

		self::assertGreaterThan(30, $vues, 'le relevé ne lit plus rien');
		self::assertSame([], $fautes);
	}
}
