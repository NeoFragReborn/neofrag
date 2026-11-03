<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Widgets\Gameserver\Lib;

/**
 * L'adresse d'un serveur de jeu, seulement si elle est publique (audit du 2026-11-02).
 *
 * Le vérificateur acceptait `localhost`, `127.0.0.1`, `169.254.169.254`, toute adresse privée et tout port : pour
 * Source et GoldSource, c'est le site LUI-MÊME qui envoie la requête A2S (UDP), et le widget devenait une sonde du
 * réseau interne. La règle est celle de `nf_resolve_public_ip()` (neofrag/helpers/remote.php) : l'hôte doit résoudre,
 * et TOUTES ses adresses être publiques. Les ports restent libres — un serveur de jeu a le sien —, mais jamais vers
 * une adresse privée.
 *
 * Elle vaut à l'enregistrement (checker) ET avant chaque requête au rendu : un nom peut changer d'adresse après
 * avoir été accepté. La requête A2S part alors vers l'adresse VÉRIFIÉE, pas vers le nom, qu'une seconde résolution
 * pourrait faire pointer ailleurs.
 */
class Adresse
{
	/**
	 * L'adresse IP publique de l'hôte, ou NULL s'il ne mène pas à une adresse publique.
	 *
	 * Minecraft Java : un nom sans adresse propre reste accepté quand son enregistrement SRV (`_minecraft._tcp`)
	 * vise un hôte public — c'est la façon courante de publier un serveur, et c'est `mcsrvstat.us`, pas le site,
	 * qui s'y connecte.
	 */
	public static function publique(string $engine, string $host): ?string
	{
		if ($host === '')
		{
			return NULL;
		}

		if ($ip = nf_resolve_public_ip($host))
		{
			return $ip;
		}

		if ($engine === 'mc-java' && !filter_var($host, FILTER_VALIDATE_IP))
		{
			foreach ((array) @dns_get_record('_minecraft._tcp.'.$host, DNS_SRV) as $srv)
			{
				if (!empty($srv['target']) && ($ip = nf_resolve_public_ip((string) $srv['target'])))
				{
					return $ip;
				}
			}
		}

		return NULL;
	}
}
