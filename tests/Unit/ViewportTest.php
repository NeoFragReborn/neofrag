<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * La page se zoome avec deux doigts, sur tous les thèmes (WCAG 1.4.4). Le gabarit commun l'interdisait
 * (`user-scalable=0, maximum-scale=1`), ce qui évitait un défaut de Safari : sur iPhone, un champ écrit en moins de 16 px
 * fait zoomer la page quand on le touche. C'est le champ qui grandit, désormais (2026-12-30).
 */
final class ViewportTest extends TestCase
{
	private const RACINE = __DIR__.'/../../';

	/** @return iterable<string, string> chemin relatif => source */
	private static function sources(): iterable
	{
		foreach (['neofrag', 'modules', 'themes', 'widgets', 'install'] as $dossier)
		{
			$fichiers = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::RACINE.$dossier, \FilesystemIterator::SKIP_DOTS));

			/** @var \SplFileInfo $fichier */
			foreach ($fichiers as $fichier)
			{
				if ($fichier->getExtension() === 'php')
				{
					yield substr($fichier->getPathname(), strlen(self::RACINE)) => (string) file_get_contents($fichier->getPathname());
				}
			}
		}
	}

	public function test_aucune_page_n_interdit_le_zoom(): void
	{
		$vues = 0;

		foreach (self::sources() as $chemin => $source)
		{
			preg_match_all('/<meta[^>]*name="viewport"[^>]*>/i', $source, $balises);

			foreach ($balises[0] as $balise)
			{
				$vues++;
				self::assertStringContainsString('width=device-width', $balise, $chemin);
				self::assertDoesNotMatchRegularExpression('/user-scalable|maximum-scale/i', $balise, $chemin);
			}
		}

		self::assertGreaterThanOrEqual(4, $vues, 'le gabarit commun, l’installeur, les pages d’erreur');
	}

	public function test_sur_iphone_un_champ_fait_seize_pixels(): void
	{
		$css = (string) file_get_contents(self::RACINE.'css/nf-apres-theme.css');

		self::assertSame(1, preg_match('/@supports \(-webkit-touch-callout: none\) \{(.*?)\n\}/s', $css, $bloc));

		foreach (['input', 'select', 'textarea', '.ts-control'] as $champ)
		{
			self::assertStringContainsString($champ, $bloc[1]);
		}

		self::assertStringContainsString('font-size: 16px', $bloc[1]);
		self::assertStringContainsString('@supports (-webkit-touch-callout:none){input{font-size:16px}}', (string) file_get_contents(self::RACINE.'install/layout.php'), 'l’installeur n’a pas la feuille commune');
	}
}
