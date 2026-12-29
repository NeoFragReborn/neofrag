<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * Rate limiting library — anti-brute-force / anti-spam.
 * Stockage DB pour fonctionner sans Redis/APCu (compat hébergement mutualisé).
 */

namespace NF\NeoFrag\Libraries;

use NF\NeoFrag\Library;

class Rate_Limit extends Library
{
	/**
	 * Vérifie si la clé n'est pas déjà bloquée.
	 *
	 * @param string $key Identifiant unique (ex: "login:user:bob", "login:ip:1.2.3.4")
	 * @return array{allowed: bool, retry_after: int} retry_after en secondes (0 si allowed)
	 */
	public function check($key)
	{
		$row = NeoFrag()->db	->select('attempts', 'UNIX_TIMESTAMP(locked_until) AS locked_until_ts')
								->from('nf_rate_limit')
								->where('rate_key', $key)
								->row(FALSE);

		if (!$row || empty($row['locked_until_ts']))
		{
			return ['allowed' => TRUE, 'retry_after' => 0];
		}

		$retry = (int)$row['locked_until_ts'] - time();

		if ($retry <= 0)
		{
			$this->reset($key);
			return ['allowed' => TRUE, 'retry_after' => 0];
		}

		return ['allowed' => FALSE, 'retry_after' => $retry];
	}

	/**
	 * Enregistre une tentative. Bloque la clé si seuil atteint.
	 *
	 * @param string $key
	 * @param int $maxAttempts Nombre max d'essais avant lockout (défaut 5)
	 * @param int $windowSeconds Fenêtre de comptage en secondes (défaut 60)
	 * @param int $lockoutSeconds Durée de blocage si seuil atteint (défaut 900 = 15 min)
	 * @return array{attempts: int, locked: bool, retry_after: int}
	 */
	public function hit($key, $maxAttempts = 5, $windowSeconds = 60, $lockoutSeconds = 900)
	{
		// UNE instruction compte l'essai, atomiquement : lire puis réécrire laissait des essais simultanés lire le même
		// compte, et passer le seuil autant de fois qu'ils étaient (audit du 2026-11-02). Une clé bloquée garde son compte ;
		// une fenêtre écoulée repart de 1. Les affectations s'appliquent dans l'ordre : `attempts` d'abord, sur les
		// anciennes valeurs de `first_attempt_at` et de `locked_until`, qui ne changent qu'après.
		$cle     = "'".NeoFrag()->db->escape_string((string) $key)."'";
		$fenetre = max(1, (int) $windowSeconds);
		$bloque  = 'locked_until IS NOT NULL AND locked_until > NOW()';
		$ecoulee = 'first_attempt_at IS NULL OR first_attempt_at < DATE_SUB(NOW(), INTERVAL '.$fenetre.' SECOND)';

		NeoFrag()->db->execute('INSERT INTO nf_rate_limit (rate_key, attempts, first_attempt_at, locked_until) VALUES ('.$cle.', 1, NOW(), NULL)
			ON DUPLICATE KEY UPDATE
				attempts         = IF('.$bloque.', attempts, IF('.$ecoulee.', 1, attempts + 1)),
				first_attempt_at = IF('.$bloque.', first_attempt_at, IF('.$ecoulee.', NOW(), first_attempt_at)),
				locked_until     = IF('.$bloque.', locked_until, NULL)');

		$row = NeoFrag()->db	->select('attempts', 'GREATEST(0, IFNULL(UNIX_TIMESTAMP(locked_until), 0) - UNIX_TIMESTAMP()) AS reste')
								->from('nf_rate_limit')
								->where('rate_key', $key)
								->row(FALSE);

		$attempts = (int) ($row['attempts'] ?? 1);

		// Déjà bloquée : l'essai ne compte pas de plus.
		if ((int) ($row['reste'] ?? 0) > 0)
		{
			return ['attempts' => $attempts, 'locked' => TRUE, 'retry_after' => (int) $row['reste']];
		}

		// Le seuil vaut dès la première tentative : un seuil de 1 bloque tout de suite.
		if ($attempts >= (int) $maxAttempts)
		{
			NeoFrag()->db->execute('UPDATE nf_rate_limit SET locked_until = DATE_ADD(NOW(), INTERVAL '.max(1, (int) $lockoutSeconds).' SECOND) WHERE rate_key = '.$cle);

			return ['attempts' => $attempts, 'locked' => TRUE, 'retry_after' => (int) $lockoutSeconds];
		}

		return ['attempts' => $attempts, 'locked' => FALSE, 'retry_after' => 0];
	}

	/**
	 * Reset une clé (succès du login par ex.).
	 */
	public function reset($key)
	{
		NeoFrag()->db	->where('rate_key', $key)
						->delete('nf_rate_limit');
	}

	/**
	 * Cleanup périodique des entrées expirées (à appeler depuis un cron ou random check).
	 */
	public function gc()
	{
		NeoFrag()->db->execute('DELETE FROM nf_rate_limit WHERE locked_until IS NULL OR locked_until < DATE_SUB(NOW(), INTERVAL 1 DAY)');
	}

	/**
	 * L'adresse du client telle que les limites d'essais la comptent : une adresse IPv4 entière, une adresse IPv6
	 * ramenée à son réseau /64 (audit du 2026-10-09). Un abonné IPv6 dispose de tout un /64 — des milliards
	 * d'adresses — : compter chacune à part lui rendait tous ses essais à chaque adresse tirée. Une adresse IPv4
	 * écrite en IPv6 (::ffff:a.b.c.d) compte comme l'adresse IPv4.
	 */
	public static function bloc_ip(?string $ip = NULL): string
	{
		$ip ??= (string) self::client_ip();

		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === FALSE || ($binaire = inet_pton($ip)) === FALSE)
		{
			return $ip;
		}

		if (str_starts_with($binaire, str_repeat("\0", 10)."\xff\xff"))
		{
			return (string) inet_ntop(substr($binaire, 12));
		}

		return inet_ntop(substr($binaire, 0, 8).str_repeat("\0", 8)).'/64';
	}

	/**
	 * Les en-têtes d'où lire l'adresse du visiteur, selon le relais déclaré.
	 *
	 * @return list<string>
	 */
	public static function entetes_du_relais(mixed $relais): array
	{
		$ordinaires = ['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'];

		return is_string($relais) && strtolower($relais) === 'cloudflare' ? ['HTTP_CF_CONNECTING_IP', ...$ordinaires] : $ordinaires;
	}

	/**
	 * Helper pour récupérer l'IP du client (gère proxy/CDN).
	 */
	public static function client_ip()
	{
		// Sécurité : par défaut on ne fait confiance qu'à REMOTE_ADDR. Les en-têtes
		// proxy (X-Forwarded-For, CF-Connecting-IP, X-Real-IP) sont spoofables par le
		// client et permettraient de contourner le rate limiting et la banlist IP.
		// Ne les lire que derrière un proxy de confiance qui les réécrit :
		// define('NEOFRAG_TRUSTED_PROXY', TRUE) dans config/neofrag.php, ou 'cloudflare' derrière Cloudflare : lui seul
		// écrit CF-Connecting-IP, que nginx ou Caddy laissent passer tel que le visiteur l'a envoyé — il changeait
		// d'adresse à chaque requête (2026-12-29).
		if (defined('NEOFRAG_TRUSTED_PROXY') && NEOFRAG_TRUSTED_PROXY)
		{
			foreach (self::entetes_du_relais(NEOFRAG_TRUSTED_PROXY) as $h)
			{
				if (!empty($_SERVER[$h]))
				{
					// X-Forwarded-For : la DERNIÈRE adresse, celle que le relais a ajoutée. La première, le client l'écrit
					// lui-même, et contournait ainsi limites d'essais et bannis (audit du 2026-11-02).
					$liste = explode(',', (string) $_SERVER[$h]);
					$ip    = trim($h === 'HTTP_X_FORWARDED_FOR' ? (string) end($liste) : $liste[0]);

					if (filter_var($ip, FILTER_VALIDATE_IP) !== FALSE)
					{
						return $ip;
					}
				}
			}
		}

		return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
	}
}
