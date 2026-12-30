<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Modules\Recruits\Lib;

/**
 * Jusqu'à quand une offre de recrutement court. La règle était recopiée à dix endroits, et comparait un JOUR (`date_end` n'a
 * pas d'heure) à l'instant présent : l'offre se fermait à minuit, au début de son dernier jour (2026-12-30).
 *
 * Classe PURE, sans dépendance au service locator.
 */
class Offre
{
	/** L'offre court jusqu'à la fin du jour de `date_end`. Sans date, elle est permanente. */
	public static function expiree(?string $date_end, ?int $maintenant = NULL): bool
	{
		return (string) $date_end !== '' && substr((string) $date_end, 0, 10) < date('Y-m-d', $maintenant ?? time());
	}

	/**
	 * Une offre qu'on ne peut plus pourvoir : close, complète, ou passée sa date limite.
	 *
	 * @param array<string, mixed> $recruit
	 */
	public static function indisponible(array $recruit, ?int $maintenant = NULL): bool
	{
		return !empty($recruit['closed'])
			|| (int) $recruit['candidacies_accepted'] >= (int) $recruit['size']
			|| self::expiree((string) ($recruit['date_end'] ?? ''), $maintenant);
	}
}
