<?php
declare(strict_types=1);

namespace NF\Modules\Tools\Lib;

/**
 * Les sources Sass que le site compile : celles de ses addons, et rien d'autre.
 *
 * Une source passe par PHP avant d'être compilée (les couleurs réglées dans l'administration, cf.
 * modules/settings/css/sass/maintenance.scss) : compiler un fichier, c'est donc l'EXÉCUTER. La recherche partait de la
 * racine du site, `upload/` compris : un `.scss` joint à un message, sur le forum ou en privé, aurait été exécuté à la
 * compilation suivante (audit du 2026-12-29). Elle ne lit plus que les dossiers du code, où aucun envoi n'écrit.
 *
 * Règle pure, sans service locator : testable seule (tests/Unit/SourcesSassTest.php).
 */
final class Sources_Sass
{
	/** Les dossiers du code. Ni `upload/`, ni `cache/`, ni `backups/`, ni aucun dossier où le site écrit. */
	public const RACINES = ['addons', 'modules', 'neofrag', 'overrides', 'themes', 'widgets'];

	/**
	 * @return list<string> les chemins relatifs à `$base`, dans l'ordre alphabétique
	 */
	public static function chercher(string $base = '.'): array
	{
		$sources = [];

		foreach (self::RACINES as $racine)
		{
			if (is_dir($base.'/'.$racine))
			{
				self::parcourir($base, $racine, $sources);
			}
		}

		sort($sources);

		return $sources;
	}

	/** Un chemin relatif à la racine du site désigne-t-il une source à compiler, ou un fragment qu'elle importe ? */
	public static function est_une_source(string $chemin): bool
	{
		return !str_contains($chemin, '..')
			&& preg_match('#^(?:'.implode('|', self::RACINES).')/.+\.scss$#', $chemin) === 1;
	}

	/** @param list<string> $sources */
	private static function parcourir(string $base, string $dossier, array &$sources): void
	{
		foreach (scandir($base.'/'.$dossier) ?: [] as $entree)
		{
			$chemin = $dossier.'/'.$entree;

			// Un lien symbolique mènerait hors du code, vers les envois par exemple.
			if ($entree === '.' || $entree === '..' || is_link($base.'/'.$chemin))
			{
				continue;
			}

			if (is_dir($base.'/'.$chemin))
			{
				self::parcourir($base, $chemin, $sources);
			}
			else if (self::est_une_source($chemin))
			{
				$sources[] = $chemin;
			}
		}
	}
}
