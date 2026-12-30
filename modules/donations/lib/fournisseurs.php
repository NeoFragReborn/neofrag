<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 *
 * Les services de dons reliés au site (m16, 2026-10-16) : ce que chacun envoie, lu et vérifié SANS réseau.
 * Les appels (jeton HelloAsso, confirmation PayPal, relevé TipeeeStream) vivent dans le modèle ; ici, seulement
 * des fonctions pures, que tests/Unit/DonsReliesTest.php éprouve sur les exemples des documentations.
 *
 * Chaque lecture rend un don NORMALISÉ — `external_id` (l'identifiant chez le service : un paiement ne s'enregistre
 * qu'une fois, même si la notification arrive deux fois), `donor_name`, `email`, `amount`, `currency`, `message`,
 * `is_public` — ou NULL pour ce qui n'est pas un don à enregistrer.
 */

namespace NF\Modules\Donations\Lib;

class Fournisseurs
{
	/** Les services, et ce que chacun permet. */
	const SERVICES = ['kofi', 'helloasso', 'tipeeestream', 'paypal'];

	/**
	 * Ko-fi : un formulaire dont le champ `data` porte du JSON, et son `verification_token` — le jeton de la page
	 * « API » de Ko-fi, que seul le site connaît. Les dons et les paiements d'abonnement s'enregistrent ; une commande
	 * de boutique ou une commande d'art ne sont pas des dons.
	 *
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>|false|null FALSE : le jeton n'est pas le bon (ou le service n'est pas relié)
	 */
	public static function kofi(array $post, string $jeton): array|false|null
	{
		$data = is_string($post['data'] ?? NULL) ? json_decode($post['data'], TRUE) : NULL;

		if (!is_array($data) || $jeton === '' || !is_string($data['verification_token'] ?? NULL) || !hash_equals($jeton, $data['verification_token']))
		{
			return FALSE;
		}

		if (!in_array($data['type'] ?? '', ['Donation', 'Subscription'], TRUE) || ($id = (string) ($data['kofi_transaction_id'] ?? '')) === '')
		{
			return NULL;
		}

		return self::don($id, (string) ($data['from_name'] ?? ''), (string) ($data['email'] ?? ''), $data['amount'] ?? 0, (string) ($data['currency'] ?? 'EUR'), (string) ($data['message'] ?? ''), !empty($data['is_public']));
	}

	/**
	 * HelloAsso : la notification ne dit que le numéro de la commande — elle n'est pas signée. Ce qui fait foi, c'est
	 * la commande relue par l'API avec les identifiants de l'association (Modele::helloasso_commande()). Ceci lit
	 * cette commande relue : un don, ou une adhésion, payés — ou rendus.
	 *
	 * @param array<string, mixed> $commande
	 * @return array<string, mixed>|null avec `type` (`don` ou `adhesion`), `rendu` (tout a été remboursé ou contesté),
	 *                                   `rendu_montant` (ce que font les échéances rendues), `conteste` et `date`
	 *                                   (celle de la commande, 0 si elle manque)
	 */
	public static function helloasso(array $commande): ?array
	{
		$id    = (string) ($commande['id'] ?? '');
		$type  = ['Donation' => 'don', 'Membership' => 'adhesion'][$commande['formType'] ?? ''] ?? NULL;
		$dans  = static fn (array $etats): array => array_filter((array) ($commande['payments'] ?? []), static fn ($p): bool => is_array($p) && in_array($p['state'] ?? '', $etats, TRUE));
		$somme = static fn (array $paiements): int => array_sum(array_map(static fn (array $p): int => (int) ($p['amount'] ?? 0), $paiements));
		$payes = $dans(['Authorized', 'Registered']);
		// Rendue : de l'argent est revenu, et l'association n'en garde rien. Une échéance encore à venir ne change rien ; payée,
		// elle s'annonce comme un paiement reçu, et la commande compte de nouveau.
		$rendu = !$payes && ($payes = $dans(self::HELLOASSO_RENDU));

		if ($id === '' || $type === NULL || !$payes)
		{
			return NULL;
		}

		$payeur = (array) ($commande['payer'] ?? []);
		$nom    = trim((string) ($payeur['firstName'] ?? '').' '.(string) ($payeur['lastName'] ?? ''));
		$centimes = (int) ($commande['amount']['total'] ?? $somme($payes));

		$quand = strtotime((string) ($commande['date'] ?? $commande['meta']['createdAt'] ?? ''));

		return ['type' => $type, 'rendu' => $rendu, 'rendu_montant' => round($somme($dans(self::HELLOASSO_RENDU)) / 100, 2), 'conteste' => (bool) $dans(['Contested']), 'date' => $quand ?: 0] + self::don($id, $nom, (string) ($payeur['email'] ?? ''), $centimes / 100, 'EUR', '', FALSE);
	}

	/** Les états d'un paiement HelloAsso que l'association a rendu, ou que la banque a repris. */
	const HELLOASSO_RENDU = ['Refunded', 'Contested'];

	/**
	 * Le numéro de commande qu'une notification HelloAsso annonce : une commande, ou un de ses paiements — reçu (la commande
	 * avait pu être annoncée avant que l'argent n'arrive), rendu ou contesté. Le numéro du paiement n'est pas celui de la
	 * commande.
	 */
	public static function helloasso_numero(array $notification): ?string
	{
		$data = is_array($notification['data'] ?? NULL) ? $notification['data'] : [];
		$id   = match ($notification['eventType'] ?? '') {
			'Order'   => $data['id'] ?? NULL,
			'Payment' => in_array($data['state'] ?? '', ['Authorized', 'Registered', ...self::HELLOASSO_RENDU], TRUE) && is_array($data['order'] ?? NULL) ? ($data['order']['id'] ?? NULL) : NULL,
			default   => NULL,
		};

		return is_int($id) || (is_string($id) && ctype_digit($id)) ? (string) $id : NULL;
	}

	/** La notification annonce-t-elle un paiement rendu ? Elle n'est pas signée : la commande relue tranchera. */
	public static function helloasso_rendu(array $notification): bool
	{
		return ($notification['eventType'] ?? '') === 'Payment' && in_array($notification['data']['state'] ?? '', self::HELLOASSO_RENDU, TRUE);
	}

	/**
	 * TipeeeStream : le relevé des événements par l'API, avec la clé du compte. Seuls les dons, et seulement ceux
	 * reçus depuis `$depuis` : relier le service ne réimporte pas tout l'historique.
	 *
	 * @param array<string, mixed> $reponse
	 * @return list<array<string, mixed>>
	 */
	public static function tipeeestream(array $reponse, int $depuis): array
	{
		$dons = [];

		foreach ((array) ($reponse['datas']['items'] ?? $reponse['items'] ?? []) as $e)
		{
			if (!is_array($e) || ($e['type'] ?? '') !== 'donation' || !isset($e['id']))
			{
				continue;
			}

			$quand = strtotime((string) ($e['created_at'] ?? ''));

			if ($quand === FALSE || $quand < $depuis)
			{
				continue;
			}

			$p      = (array) ($e['parameters'] ?? []);
			$dons[] = self::don((string) $e['id'], (string) ($p['username'] ?? ''), '', $p['amount'] ?? 0, (string) ($p['currency'] ?? 'EUR'), (string) ($p['message'] ?? ''), TRUE);
		}

		return array_values(array_filter($dons, static fn (array $d): bool => $d['amount'] > 0));
	}

	/**
	 * PayPal (IPN) : une fois la notification CONFIRMÉE par PayPal (Modele::paypal_confirme()), un paiement terminé
	 * vers l'adresse de la campagne. `custom` porte le numéro de la campagne, que le bouton du site y pose.
	 *
	 * PayPal donne DEUX adresses : la principale du compte (`receiver_email`) et celle qui a reçu l'argent (`business`). Une
	 * campagne qui porte une adresse secondaire ne se reconnaissait pas, et le don encaissé n'apparaissait jamais.
	 *
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>|null avec `campagne`, `destinataire` et `destinataires`
	 */
	public static function paypal(array $post): ?array
	{
		$post = self::en_utf8($post);

		if (($post['payment_status'] ?? '') !== 'Completed' || ($id = $post['txn_id'] ?? '') === '')
		{
			return NULL;
		}

		$adresses = array_values(array_unique(array_filter(array_map(static fn (string $a): string => mb_strtolower(trim($a)), [$post['receiver_email'] ?? '', $post['business'] ?? '']), static fn (string $a): bool => $a !== '')));

		$nom = trim((string) ($post['first_name'] ?? '').' '.(string) ($post['last_name'] ?? ''));

		return ['campagne' => ctype_digit($post['custom'] ?? '') ? (int) $post['custom'] : 0, 'destinataire' => $adresses[0] ?? '', 'destinataires' => $adresses]
			+ self::don($id, $nom, (string) ($post['payer_email'] ?? ''), $post['mc_gross'] ?? 0, (string) ($post['mc_currency'] ?? 'EUR'), (string) ($post['memo'] ?? ''), FALSE);
	}

	/**
	 * PayPal : un paiement rendu (`Refunded`), repris par la banque (`Reversed`), ou finalement laissé
	 * (`Canceled_Reversal`). Il porte le numéro du paiement d'origine, et le sien (`numero`) : plusieurs remboursements
	 * d'un même don s'ajoutent, le même avis reçu deux fois ne compte qu'une.
	 *
	 * @param array<string, mixed> $post
	 * @return array{origine: string, numero: string, montant: float, rendu: bool}|null `montant` : 0 quand l'avis ne le dit pas
	 */
	public static function paypal_rendu(array $post): ?array
	{
		$etat = $post['payment_status'] ?? '';
		$id   = $post['parent_txn_id'] ?? '';

		if (!in_array($etat, ['Refunded', 'Reversed', 'Canceled_Reversal'], TRUE) || !is_string($id) || $id === '')
		{
			return NULL;
		}

		$numero = is_string($post['txn_id'] ?? NULL) && $post['txn_id'] !== '' ? $post['txn_id'] : $id.':'.$etat;

		return ['origine' => mb_substr($id, 0, 50), 'numero' => mb_substr($numero, 0, 100), 'montant' => round(abs((float) (is_scalar($post['mc_gross'] ?? 0) ? $post['mc_gross'] ?? 0 : 0)), 2), 'rendu' => $etat !== 'Canceled_Reversal'];
	}

	/**
	 * Les champs d'une notification PayPal en UTF-8. Le service annonce son encodage (`charset`), souvent windows-1252 : lu
	 * tel quel, « Élodie François » s'enregistrait « ?lodie Fran?ois ». Un champ qui n'est pas un texte est écarté.
	 *
	 * @param array<string, mixed> $post
	 * @return array<string, string>
	 */
	public static function en_utf8(array $post): array
	{
		$post     = array_filter($post, is_string(...));
		$encodage = ['windows-1252' => 'Windows-1252', 'iso-8859-1' => 'Windows-1252', 'iso-8859-15' => 'ISO-8859-15', 'windows-1251' => 'Windows-1251', 'gb2312' => 'GB18030', 'big5' => 'BIG-5', 'shift_jis' => 'SJIS-win'][strtolower($post['charset'] ?? '')] ?? NULL;

		return array_map(static fn (string $v): string => mb_check_encoding($v, 'UTF-8') ? $v : (string) mb_convert_encoding($v, 'UTF-8', $encodage ?? 'Windows-1252'), $post);
	}

	/** @return array<string, mixed> */
	private static function don(string $id, string $nom, string $email, mixed $montant, string $devise, string $message, bool $public): array
	{
		return [
			'external_id' => mb_substr($id, 0, 100),
			'donor_name'  => mb_substr(trim($nom) !== '' ? trim($nom) : 'Anonyme', 0, 100),
			'email'       => filter_var(trim($email), FILTER_VALIDATE_EMAIL) ? mb_strtolower(trim($email)) : '',
			'amount'      => round(max(0, (float) str_replace(',', '.', (string) $montant)), 2),
			'currency'    => preg_match('/^[A-Za-z]{3}$/', $devise) ? strtoupper($devise) : 'EUR',
			'message'     => mb_substr(trim($message), 0, 2000),
			'is_public'   => $public,
		];
	}
}
