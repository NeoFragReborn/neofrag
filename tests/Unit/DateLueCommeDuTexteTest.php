<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Une date d'un modèle (`$membre->registration_date`) est un objet `Date`, dont le texte est une balise `<time>` :
 * `strtotime((string) $objet->date)` n'y lit rien et rend FALSE sans un mot. Tout le forum était « non lu » pour un nouveau
 * membre (2026-12-30). Elle se lit par `->timestamp()`.
 */
final class DateLueCommeDuTexteTest extends TestCase
{
	private const MOTIF = '#strtotime\s*\(\s*\(string\)\s*\$[\w>-]*->\w+\s*[,)]#';

	public function test_le_motif_reconnait_la_faute(): void
	{
		$this->assertMatchesRegularExpression(self::MOTIF, 'strtotime((string) $this->user->registration_date)');
		$this->assertDoesNotMatchRegularExpression(self::MOTIF, 'strtotime((string) $ligne[\'date\'])');
	}

	public function test_aucune_date_d_un_modele_lue_comme_du_texte(): void
	{
		$racine = dirname(__DIR__, 2);
		$fautes = [];

		foreach (['modules', 'neofrag', 'themes', 'widgets'] as $dossier)
		{
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($racine.'/'.$dossier, \FilesystemIterator::SKIP_DOTS)) as $fichier)
			{
				if ($fichier->getExtension() === 'php' && preg_match(self::MOTIF, (string) file_get_contents($fichier->getPathname())))
				{
					$fautes[] = substr($fichier->getPathname(), strlen($racine) + 1);
				}
			}
		}

		$this->assertSame([], $fautes);
	}
}
