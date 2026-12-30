<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use NF\Modules\Ads\Ads;
use NF\Modules\Recruits\Lib\Offre;
use PHPUnit\Framework\TestCase;

/**
 * Une date saisie au jour vaut jusqu'au soir (2026-12-30) : comparée à l'instant présent, elle valait minuit, et une offre
 * de recrutement comme une publicité s'arrêtaient au début de leur dernier jour.
 */
final class DernierJourTest extends TestCase
{
	private const MAINTENANT = 1_800_000_000;

	public function test_une_offre_court_jusqu_au_soir_de_son_dernier_jour(): void
	{
		self::assertFalse(Offre::expiree(NULL, self::MAINTENANT));
		self::assertFalse(Offre::expiree('', self::MAINTENANT));
		self::assertFalse(Offre::expiree(date('Y-m-d', self::MAINTENANT + 86400), self::MAINTENANT));
		self::assertFalse(Offre::expiree(date('Y-m-d', self::MAINTENANT), self::MAINTENANT));
		self::assertTrue(Offre::expiree(date('Y-m-d', self::MAINTENANT - 86400), self::MAINTENANT));
	}

	public function test_une_publicite_court_jusqu_au_soir_de_son_dernier_jour(): void
	{
		$jour = static fn (int $decalage): string => date('Y-m-d', self::MAINTENANT + $decalage * 86400).' 00:00:00';

		self::assertTrue(Ads::en_cours([], self::MAINTENANT));
		self::assertTrue(Ads::en_cours(['starts_at' => $jour(0), 'ends_at' => $jour(0)], self::MAINTENANT));
		self::assertFalse(Ads::en_cours(['ends_at' => $jour(-1)], self::MAINTENANT));
		self::assertFalse(Ads::en_cours(['starts_at' => $jour(1)], self::MAINTENANT));
	}

	/** La règle vit à un seul endroit : aucune autre comparaison de la date limite d'une offre. */
	public function test_la_date_limite_ne_se_compare_qu_a_un_endroit(): void
	{
		$fautes = [];

		foreach (['modules/recruits', 'modules/teams', 'widgets/recruits'] as $dossier)
		{
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../'.$dossier, \FilesystemIterator::SKIP_DOTS)) as $fichier)
			{
				if ($fichier instanceof \SplFileInfo && $fichier->getExtension() === 'php' && preg_match('/strtotime\([^)]*date_end/', (string) file_get_contents($fichier->getPathname())))
				{
					$fautes[] = $fichier->getPathname();
				}
			}
		}

		self::assertSame([], $fautes);
	}
}
