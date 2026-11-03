<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Widgets\Twitch\Lib;

/**
 * Le « Client Secret » Twitch et la clé d'API YouTube, chiffrés au repos et jamais réaffichés (audit du 2026-11-02).
 *
 * Ils dormaient en clair dans `nf_widgets.settings`, et le formulaire les réaffichait dans le `value=` de leur
 * champ : quiconque ouvrait le réglage — ou lisait une sauvegarde de la base — les avait. Ils passent désormais
 * par le chiffrement au repos du cœur (`Crypt::encrypt_secret`, comme le mot de passe SMTP), et le
 * formulaire ne les montre plus : il dit seulement qu'une valeur est enregistrée.
 *
 * Un champ laissé vide GARDE la valeur. Le Live Editor renvoie tous les réglages à chaque enregistrement,
 * et le checker ne reçoit que ce qui a été posté : le formulaire porte donc le numéro du widget enregistré
 * (champ caché `secrets_de`), et le checker relit la valeur chiffrée en base — elle ne passe jamais par le
 * navigateur. Une valeur encore en clair (enregistrée avant ce correctif) reste lue telle quelle, et se
 * réécrit chiffrée au prochain enregistrement du formulaire.
 */
class Secrets
{
	/** Le widget dont ces secrets relèvent : un numéro posté qui désigne un autre widget ne rend rien. */
	public const WIDGET = 'twitch';

	/** Le champ caché du formulaire qui désigne le widget enregistré. */
	public const SOURCE = 'secrets_de';

	/**
	 * Les secrets à enregistrer.
	 *
	 * Une valeur saisie est chiffrée ; un champ vide garde la valeur enregistrée (chiffrée si elle était
	 * encore en clair) ; la case « effacer » (`<clé>_effacer`) la retire.
	 *
	 * @param object               $nf       le contrôleur appelant (pour `crypt` et `db`)
	 * @param array<string, mixed> $settings les réglages postés
	 * @param array<string, string> $saisis  clé => valeur saisie et déjà validée ('' = rien de saisi)
	 * @return array<string, string>
	 */
	public static function a_enregistrer(object $nf, array $settings, array $saisis): array
	{
		$anciens = self::enregistres($nf, $settings[self::SOURCE] ?? NULL);
		$sortie  = [];

		foreach ($saisis as $cle => $valeur)
		{
			if (!empty($settings[$cle.'_effacer'] ?? NULL))
			{
				$sortie[$cle] = '';
			}
			else if ($valeur !== '')
			{
				$sortie[$cle] = (string) $nf->crypt->encrypt_secret($valeur);
			}
			else
			{
				$ancien       = (string) ($anciens[$cle] ?? '');
				$sortie[$cle] = $ancien !== '' && !self::est_chiffre($ancien) ? (string) $nf->crypt->encrypt_secret($ancien) : $ancien;
			}
		}

		return $sortie;
	}

	/** La valeur en clair d'un secret enregistré, pour s'en servir — jamais pour l'afficher. */
	public static function lire(object $nf, mixed $stocke): string
	{
		return trim((string) $nf->crypt->decrypt_secret((string) $stocke));
	}

	/**
	 * Le numéro du widget en cours de réglage, que le formulaire renverra dans son champ caché.
	 *
	 * Le Live Editor ne le poste que pour ouvrir le réglage d'un widget enregistré (`widget_admin`) ; pour un
	 * widget neuf, ou après un changement de type, il n'y a rien à garder et le numéro vaut 0.
	 */
	public static function source(): int
	{
		$id = post('widget_id');

		return is_scalar($id) ? max(0, (int) $id) : 0;
	}

	/** Un secret est enregistré : le formulaire le dit, sans le montrer. */
	public static function present(mixed $stocke): bool
	{
		return trim((string) $stocke) !== '';
	}

	/** Une valeur déjà chiffrée par le cœur (préfixe versionné de `Crypt`). */
	private static function est_chiffre(string $valeur): bool
	{
		return str_starts_with($valeur, \NF\NeoFrag\Libraries\Crypt::AT_REST_PREFIX);
	}

	/**
	 * Les réglages enregistrés du widget désigné, s'il est bien de ce type.
	 *
	 * @return array<string, mixed>
	 */
	private static function enregistres(object $nf, mixed $widget_id): array
	{
		if (!is_scalar($widget_id) || ($widget_id = (int) $widget_id) < 1)
		{
			return [];
		}

		$ligne = $nf->db->select('widget', 'settings')->from('nf_widgets')->where('widget_id', $widget_id)->row();

		if (!is_array($ligne) || ($ligne['widget'] ?? '') !== self::WIDGET)
		{
			return [];
		}

		$settings = @json_decode((string) ($ligne['settings'] ?? ''), TRUE);

		return is_array($settings) ? $settings : [];
	}
}
