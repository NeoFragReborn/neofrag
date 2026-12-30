<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * Module Paiements (Stripe) — recharge de points, packs VIP et cotisations en argent réel.
 *
 * Les COTISATIONS (m16, 2026-10-16) : un lot du type `adhesion` rend « adhérent » pour une durée — le statut VIP à
 * durée, généralisé : même échéance prolongée, même idempotence. Un adhérent reçoit le rôle du site
 * « Adhérent » (que l'administration peut ouvrir à ce qu'elle veut : une section du forum, des pages) et fait partie
 * du groupe « Adhérents » (son badge, son rôle sur Discord). La tâche planifiée le prévient avant l'échéance, et lui
 * retire le rôle à l'échéance. Un administrateur enregistre aussi une cotisation payée autrement (espèces, chèque).
 * Les cotisations ne demandent PAS la Gamification : seuls les points et le VIP en ont besoin.
 *
 * SÉCURITÉ : inerte tant que les clés ne sont pas configurées. Le webhook vérifie
 * la signature Stripe (HMAC-SHA256 horodaté, anti-rejeu) et l'idempotence
 * (event_id unique) avant de créditer. À relire en revue sécu + tester avec de
 * vraies clés (mode test) avant toute mise en production.
 */

namespace NF\Modules\Payments;

use NF\NeoFrag\Addons\Module;

class Payments extends Module
{
	const SIGNATURE_TOLERANCE = 300; // secondes

	protected function __info()
	{
		return [
			'title'       => $this->lang('Paiements'),
			'description' => $this->lang('Packs de points ou de jours VIP (module Gamification) payés via Stripe Checkout, crédités après confirmation signée de Stripe, une seule fois par paiement.'),
			'icon'        => 'fas fa-credit-card',
			'link'        => 'https://neofrag-reborn.xyz',
			'author'      => 'NeoFrag Reborn',
			'license'     => 'LGPLv3 <https://www.gnu.org/licenses/lgpl-3.0.html>',
			// Decouplage du paquet : cf. tools/check-addon-declarations.php.
			'core'        => FALSE,
			'presets'     => ['association'],
			// Les points et le VIP qu'il vend vivent dans Gamification : sans elle, ces lots-là ne se vendent
			// pas (`vente_possible()`), et un paiement reçu pour eux n'est pas marqué traité. Les cotisations,
			// elles, n'en ont pas besoin : une association n'a pas à installer des points pour encaisser.
			'requires'    => [],
			'version'     => '1.0',
			'admin'       => TRUE,
			'depends'     => ['neofrag' => '1.0.0'],
			'routes'      => [
				''                  => 'index',
				'success'           => '_success',
				'cancel'            => '_cancel',
				'webhook'           => '_webhook',
				'ajax/checkout/{id}'=> '_checkout',
				'admin'             => 'index',
				'admin/packs/new'   => '_pack_new',
				'admin/packs/edit/{id}'   => '_pack_edit',
				'admin/packs/delete/{id}' => '_pack_delete',
				'admin/adhesions/add'     => '_adhesion_add',
				'admin/adhesions/end/{id}' => '_adhesion_end',
				'admin/review/assign/{id}'   => '_review_assign',
				'admin/review/withdraw/{id}' => '_review_withdraw',
				'admin/review/close/{id}'    => '_review_close',
			]
		];
	}

	/**
	 * Stripe est-il configuré et activé ? (NB : PAS is_enabled — réservé au routage des addons).
	 *
	 * Avec ses DEUX secrets, lisibles : sans celui du webhook, le site encaissait et refusait ensuite la confirmation de
	 * Stripe — le membre payait et ne recevait rien (audit du 2026-12-29).
	 */
	public function is_configured()
	{
		return $this->config->pay_stripe_enabled && $this->secret('pay_stripe_secret') !== '' && $this->secret('pay_stripe_webhook_secret') !== '';
	}

	/** Un secret de Stripe, déchiffré ; vide s'il n'est pas posé, ou plus lisible (la clé du site a changé). */
	public function secret(string $reglage): string
	{
		$valeur = (string) $this->config->{$reglage};

		return $valeur === '' ? '' : (string) $this->crypt->decrypt_secret($valeur);
	}

	/**
	 * Le module qui crédite : points et VIP vivent dans Gamification. NULL s'il est absent ou éteint.
	 *
	 * `requires` le fait installer avec ce module, mais n'empêche ni un site plus ancien de tourner
	 * sans lui, ni qu'on le désactive ensuite. Avant ce contrôle, `fulfill()` enregistrait le paiement
	 * comme traité puis ne créditait rien : l'argent était encaissé, le membre ne recevait rien.
	 */
	public function gamification()
	{
		$gam = \NF\NeoFrag\Addons\Module::__load(\NeoFrag(), ['gamification']);

		return ($gam && $gam->is_enabled()) ? $gam : NULL;
	}

	/** Les types de lot qui ne demandent que Stripe : la cotisation. Les autres créditent la Gamification. */
	const SANS_GAMIFICATION = ['adhesion'];

	/** Avant l'échéance d'une adhésion, combien de jours plus tôt le membre est prévenu. */
	const RAPPEL_JOURS = 7;

	/**
	 * Peut-on vendre ? Stripe prêt ET de quoi créditer l'achat : la Gamification pour les points et le VIP, rien de
	 * plus pour une cotisation. Sans type : peut-on vendre quelque chose ?
	 */
	public function vente_possible($kind = NULL)
	{
		if (!$this->is_configured())
		{
			return FALSE;
		}

		return in_array($kind, self::SANS_GAMIFICATION, TRUE) || $this->gamification() !== NULL
			|| ($kind === NULL && !$this->db->from('nf_payment_packs')->where('active', 1)->where('kind', self::SANS_GAMIFICATION)->empty());
	}

	/** Packs achetables actifs. */
	public function packs()
	{
		return $this->db->select('*')->from('nf_payment_packs')->join_lang('nf_payment_packs_lang pl', 'pack_id', 'nf_payment_packs.id', NULL, 'LEFT')->where('active', 1)->where('units >', 0)->order_by('position', 'id')->get(FALSE);
	}

	public function pack($id)
	{
		return $this->db->select('*')->from('nf_payment_packs')->join_lang('nf_payment_packs_lang pl', 'pack_id', 'nf_payment_packs.id', NULL, 'LEFT')->where('id', (int)$id)->where('active', 1)->row(FALSE);
	}

	private function abs_url($path)
	{
		// site_origin() : les URLs de retour Stripe ne doivent pas dériver d'un Host forgeable.
		return site_origin().$this->url->base.$path;
	}

	/** L'adresse que Stripe appelle : SANS langue, elle reste juste quand le site en change ou en retire une. */
	public function adresse_webhook(): string
	{
		return $this->abs_url('payments/webhook');
	}

	/**
	 * Le repère de ce site dans un paiement Stripe. Un compte relié à deux sites envoie chaque paiement aux deux : le membre
	 * n° 12 de l'un était crédité sur l'autre (audit du 2026-12-29). Sans protocole ni « www. », qui changent d'une page à
	 * l'autre du même site.
	 */
	public function repere_du_site(): string
	{
		return mb_substr((string) preg_replace('#^https?://(?:www\.)?#', '', strtolower($this->abs_url(''))), 0, 500);
	}

	/**
	 * Ce repère a-t-il été le nôtre ? Un prélèvement met plusieurs jours : le site peut avoir changé de domaine entre
	 * l'achat et l'argent. Une COPIE du site a la même liste, et rien ne la distingue d'un déménagement — un tel paiement
	 * s'attribue donc à la main, il ne se crédite pas seul.
	 */
	public function ancien_repere(string $repere): bool
	{
		return in_array($repere, $this->_reperes(), TRUE);
	}

	/** @return list<string> les adresses sous lesquelles ce site a vendu, la dernière en tête */
	private function _reperes(): array
	{
		$liste = json_decode((string) $this->config->pay_site_reperes, TRUE);

		return is_array($liste) ? array_values(array_filter($liste, is_string(...))) : [];
	}

	/** Sous ce prix, Stripe refuse la vente (0,50 € ; ses autres devises ont un plancher voisin). */
	const PRIX_MINIMUM = 50;

	/** Crée une session Stripe Checkout (API directe). @return string|null URL de paiement */
	public function create_checkout_session($pack, $user_id)
	{
		// Un lot à zéro point ou zéro jour se vendait : payé, il n'y avait rien à créditer.
		if (!$pack || (int) $pack['units'] <= 0 || (int) $pack['price_cents'] < self::PRIX_MINIMUM || !$this->vente_possible($pack['kind']))
		{
			return NULL;
		}

		$params = [
			'mode'                => 'payment',
			'success_url'         => $this->abs_url('payments/success'),
			'cancel_url'          => $this->abs_url('payments/cancel'),
			'client_reference_id' => (string)(int)$user_id,
			'metadata'            => [
				'user_id' => (string)(int)$user_id,
				'kind'    => $pack['kind'],
				'units'   => (string)(int)$pack['units'],
				'site'    => $this->repere_du_site(),
			],
			'line_items'          => [[
				'quantity'   => 1,
				'price_data' => [
					'currency'     => $pack['currency'] ?: 'eur',
					'unit_amount'  => (int)$pack['price_cents'],
					'product_data' => ['name' => (string) $pack['label'] !== '' ? $pack['label'] : (string) $this->config->nf_name],
				],
			]],
		];

		// Recopié par Stripe sur le paiement lui-même : un remboursement dit ainsi de quel site il vient.
		$params['payment_intent_data'] = ['metadata' => $params['metadata']];

		if (($connus = $this->_reperes()) === [] || $connus[0] !== $params['metadata']['site'])
		{
			$this->config('pay_site_reperes', (string) json_encode(array_slice(array_values(array_unique([$params['metadata']['site'], ...$connus])), 0, 5)));
		}

		// Une épreuve remplace l'adresse par l'environnement, comme pour les services de dons ; un site jamais.
		$api = getenv('NF_STRIPE_API');
		$ch  = curl_init((is_string($api) && $api !== '' ? rtrim($api, '/') : 'https://api.stripe.com').'/v1/checkout/sessions');
		curl_setopt_array($ch, [
			CURLOPT_POST           => TRUE,
			CURLOPT_POSTFIELDS     => http_build_query($params),
			CURLOPT_RETURNTRANSFER => TRUE,
			CURLOPT_TIMEOUT        => 20,
			CURLOPT_HTTPHEADER     => ['Authorization: Bearer '.$this->secret('pay_stripe_secret')],
		]);

		$resp = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

		$data = is_string($resp) ? json_decode($resp, TRUE) : NULL;

		if ($code !== 200 || !is_array($data) || !is_string($data['url'] ?? NULL))
		{
			// Clé révoquée, prix refusé, réseau : les ventes s'arrêtaient sans que rien ne dise pourquoi. Jamais la clé, ni ce
			// que nous avons envoyé.
			$erreur = is_array($data) && is_array($data['error'] ?? NULL) ? $data['error'] : [];
			nf_journaliser_erreur('payments', 'Stripe n\'a pas ouvert le paiement (HTTP '.$code.') : '
				.mb_substr(trim(implode(' ', array_filter([(string) ($erreur['type'] ?? ''), (string) ($erreur['code'] ?? ''), (string) ($erreur['message'] ?? ''), curl_error($ch)]))), 0, 300));

			return NULL;
		}

		return $data['url'];
	}

	/**
	 * Un paiement crédité avant la 1.2.59 ne dit pas son `payment_intent`, seul nom que Stripe donne à un remboursement ou à
	 * une contestation : ils passaient sans laisser de trace. La session de paiement, elle, est notée ; Stripe dit laquelle.
	 *
	 * @return bool il est relié, par cet appel ou par une autre notification du même paiement
	 * @throws \RuntimeException Stripe ne répond pas, ou la base refuse : qu'il représente sa notification
	 */
	public function relier_ancien(string $intention): bool
	{
		$relie = fn (): bool => !$this->db->from('nf_payments')->where('payment_intent', $intention)->empty();

		if ($intention === '' || $this->db->from('nf_payments')->where('source', 'stripe')->where('payment_intent', NULL)->where('session_id <>', '')->empty())
		{
			return $intention !== '' && $relie();
		}

		$api = getenv('NF_STRIPE_API');
		$ch  = curl_init((is_string($api) && $api !== '' ? rtrim($api, '/') : 'https://api.stripe.com').'/v1/checkout/sessions?limit=1&payment_intent='.rawurlencode($intention));
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => TRUE,
			CURLOPT_TIMEOUT        => 20,
			CURLOPT_HTTPHEADER     => ['Authorization: Bearer '.$this->secret('pay_stripe_secret')],
		]);

		$resp = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$data = is_string($resp) ? json_decode($resp, TRUE) : NULL;

		if ($code === 0 || $code === 429 || $code >= 500)
		{
			throw new \RuntimeException('Stripe ne dit pas quelle session a ouvert ce paiement (HTTP '.$code.').');
		}

		if ($code !== 200)
		{
			nf_journaliser_erreur('payments', 'paiement '.$intention.' rendu ou contesté : Stripe refuse de dire sa session (HTTP '.$code.'), à vérifier à la main');

			return FALSE;
		}

		$session = is_array($data) && is_string($data['data'][0]['id'] ?? NULL) ? $data['data'][0]['id'] : '';

		if ($session !== '' && $this->db->where('session_id', $session)->where('payment_intent', NULL)->update('nf_payments', ['payment_intent' => $intention]) === NULL)
		{
			throw new \RuntimeException('la base a refusé de relier le paiement '.$intention.' à sa session.');
		}

		return $relie();
	}

	/** Vérifie la signature Stripe d'un webhook (HMAC-SHA256 horodaté + anti-rejeu). */
	public function verify_signature($payload, $header, $secret)
	{
		if (empty($secret) || empty($header))
		{
			return FALSE;
		}

		// Plusieurs `v1` pendant que Stripe remplace un secret, une par secret encore valable : une seule bonne suffit. La
		// dernière seule était lue, et les paiements étaient refusés le temps du remplacement (audit du 2026-12-29).
		$t  = NULL;
		$v1 = [];
		foreach (explode(',', $header) as $kv)
		{
			$p = explode('=', $kv, 2);
			if (count($p) === 2)
			{
				if ($p[0] === 't')  $t  = $p[1];
				if ($p[0] === 'v1') $v1[] = $p[1];
			}
		}

		if (!$t || !$v1 || abs(time() - (int)$t) > self::SIGNATURE_TOLERANCE)
		{
			return FALSE;
		}

		$attendue = hash_hmac('sha256', $t.'.'.$payload, $secret);

		return array_filter($v1, static fn (string $recue): bool => hash_equals($attendue, $recue)) !== [];
	}

	/**
	 * Crédite un paiement encaissé, UNE fois : la ligne de `nf_payments` et le crédit se valident ensemble ou pas du tout.
	 *
	 * Avant (audit du 2026-12-29), le paiement était marqué traité puis crédité, sans lien entre les deux : deux
	 * notifications arrivées ensemble créditaient deux fois, et un crédit refusé par la base était perdu pour de bon.
	 *
	 * TRUE : crédité. FALSE : rien à faire (déjà traité, étranger au site, ou mis de côté pour l'administration) — le
	 * service peut clore. Une exception : la base a refusé ; que le service représente sa notification.
	 *
	 * @param array{payment_intent?: string|null, amount_cents?: int|null, currency?: string|null} $detail
	 * @throws \Throwable
	 */
	public function fulfill($event_id, $session_id, $user_id, $kind, $units, string $source = 'stripe', array $detail = [])
	{
		$user_id = (int)$user_id;
		$units   = (int)$units;

		if (!$event_id || !in_array($kind, ['points', 'vip', 'adhesion'], TRUE))
		{
			return FALSE;
		}

		// Rien pour créditer : le paiement n'est PAS marqué traité. Le webhook répond alors une erreur
		// (cf. Index::_webhook), et Stripe représente l'événement plus tard — une fois Gamification
		// rétablie, le crédit part. Marqué traité ici, il était perdu pour de bon.
		$gam = $this->gamification();

		if (!$gam && !in_array($kind, self::SANS_GAMIFICATION, TRUE))
		{
			return FALSE;
		}

		// Payé, mais rien ni personne à créditer (compte effacé depuis, lot vide) : redemander n'y changerait rien. Il est
		// mis de côté, et l'administration l'attribue.
		if ($units <= 0 || !$this->_membre($user_id))
		{
			$this->mettre_de_cote((string) $event_id, $source, (string) $kind, max(0, $units), $units <= 0 ? 'units' : 'member', ['session_id' => (string) $session_id] + $detail);

			return FALSE;
		}

		// Le rôle se crée AVANT la transaction : deux premières adhésions à la fois se gêneraient dedans.
		$role = $kind === 'adhesion' ? $this->role_adherent() : 0;

		$this->db->transaction();

		try
		{
			// Le membre, retenu en premier : deux notifications du même paiement passent l'une après l'autre, et la seconde lit
			// ce que la première a écrit.
			$this->db->select('id')->from('nf_user')->where('id', $user_id)->for_update()->row();

			if (!$this->db->from('nf_payments')->where('event_id', $event_id)->empty())
			{
				$this->db->commit();

				return FALSE;
			}

			// Rendu avant d'avoir été crédité (un 503 entre-temps) : l'événement représenté dit toujours « payé ».
			if ($this->_deja_rendu($detail))
			{
				$this->db->commit();

				return FALSE;
			}

			$periode = $kind === 'adhesion' ? $this->_periode($user_id, $units) : [];
			$this->db->insert('nf_payments', $this->_ligne((string) $event_id, $source, (string) $kind, $units, ['session_id' => (string) $session_id] + $detail) + ['user_id' => $user_id] + $periode);
			$this->_crediter($user_id, (string) $kind, $units, $source, $role);
			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			$this->access->invalidate_cache();

			throw $e;
		}

		$this->_apres_credit($user_id, (string) $kind);

		return TRUE;
	}

	/** La marque d'un paiement rendu avant d'avoir été crédité, suivie de son `payment_intent`. */
	private const RENDU_AVANT = 'rendu:';

	/** Ce paiement a-t-il été remboursé avant que le site n'ait pu le créditer ? (cf. rendu_avant_credit()) */
	private function _deja_rendu(array $detail): bool
	{
		return ($detail['payment_intent'] ?? NULL) && !$this->db->from('nf_payments')->where('event_id', self::RENDU_AVANT.$detail['payment_intent'])->empty();
	}

	/**
	 * L'heure écrite, comptée sans fuseau : la base ajoute des jours de calendrier, et PHP des paquets de 86 400 secondes. Au
	 * changement d'heure, la période d'un paiement finissait une heure après le début de la suivante.
	 */
	private static function _seconde(string $date): int
	{
		return (int) strtotime($date.' UTC');
	}

	/**
	 * La période que ces jours vont couvrir, le membre étant retenu : c'est elle, et elle seule, qu'un remboursement reprend.
	 *
	 * @return array{covers_from: string, covers_until: string}
	 */
	private function _periode(int $user_id, int $jours): array
	{
		$echeance = (string) ($this->db->select('expires_at')->from('nf_adhesions')->where('user_id', $user_id)->row() ?: '');
		$debut    = max(self::_seconde(date('Y-m-d H:i:s')), $echeance !== '' ? self::_seconde($echeance) : 0);

		return ['covers_from' => gmdate('Y-m-d H:i:s', $debut), 'covers_until' => gmdate('Y-m-d H:i:s', $debut + $jours * 86400)];
	}

	/** Le compte qui reçoit existe-t-il encore ? */
	private function _membre(int $user_id): bool
	{
		return $user_id > 0 && !$this->db->from('nf_user')->where('id', $user_id)->where('deleted', '0')->empty();
	}

	/** @return array<string, mixed> Ce qu'un paiement écrit dans `nf_payments`, hors du membre. */
	private function _ligne(string $event_id, string $source, string $kind, int $units, array $detail): array
	{
		return [
			'event_id'       => mb_substr($event_id, 0, 255),
			'source'         => mb_substr($source, 0, 20),
			'session_id'     => mb_substr((string) ($detail['session_id'] ?? ''), 0, 255),
			'payment_intent' => ($detail['payment_intent'] ?? NULL) ? mb_substr((string) $detail['payment_intent'], 0, 255) : NULL,
			'amount_cents'   => isset($detail['amount_cents']) ? (int) $detail['amount_cents'] : NULL,
			'currency'       => ($detail['currency'] ?? NULL) ? mb_substr(strtolower((string) $detail['currency']), 0, 3) : NULL,
			'kind'           => $kind,
			'units'          => $units,
			'status'         => 'completed',
		];
	}

	/** Le crédit lui-même, dans la transaction de l'appelant. */
	private function _crediter(int $user_id, string $kind, int $units, string $source, int $role): void
	{
		if ($kind === 'adhesion')
		{
			$this->_prolonger($user_id, $units, $source, $role);
		}
		else if (!($gam = $this->gamification()))
		{
			throw new \RuntimeException('Le module Gamification manque : rien ne crédite ce paiement.');
		}
		else if ($kind === 'points')
		{
			$gam->add_points($user_id, $units, $source, $source === 'stripe' ? $this->lang('Recharge Stripe') : '');
		}
		else
		{
			$gam->grant_vip($user_id, $units, $source);
		}
	}

	/** Une fois le crédit validé : les droits du membre se relisent, et le bot Discord met ses rôles à jour. */
	private function _apres_credit(int $user_id, string $kind): void
	{
		if ($kind === 'adhesion')
		{
			$this->access->invalidate_cache();
			$this->_groupes_changes([$user_id]);
		}
	}

	/* ------------------------------------------------------------ Ce que l'administration doit regarder */

	/**
	 * Un paiement encaissé que le site ne sait pas créditer seul : gardé, une fois, et l'administration est prévenue. Il ne
	 * laissait aucune trace — le membre avait payé, et personne ne le savait (audit du 2026-12-29).
	 *
	 * @param string $motif `member` (à qui ?), `units` (combien ?) ou `site` (payé sous une ancienne adresse du site) ;
	 *                      `won` (une contestation gagnée après coup) se pose dans retablir()
	 */
	public function mettre_de_cote(string $event_id, string $source, string $kind, int $units, string $motif, array $detail = [], int $user_id = 0): void
	{
		if ($event_id === '' || !$this->db->from('nf_payments')->where('event_id', $event_id)->empty() || $this->_deja_rendu($detail))
		{
			return;
		}

		// Reçu deux fois au même instant : la clé unique refuse le second, et c'est ce qu'on veut.
		if ($this->db->insert('nf_payments', ['status' => 'to_review', 'reason' => $motif, 'user_id' => $user_id > 0 && $this->_membre($user_id) ? $user_id : NULL] + $this->_ligne($event_id, $source, $kind, $units, $detail)))
		{
			$this->_prevenir_administration($this->lang('Un paiement encaissé attend d\'être attribué.'));
		}
		else if ($this->db->from('nf_payments')->where('event_id', $event_id)->empty())
		{
			throw new \NF\NeoFrag\Erreur_SQL('Un paiement à attribuer n\'a pas pu être gardé.');
		}
	}

	/**
	 * Un paiement déjà reçu que l'on rend (`refunded`) ou que le payeur conteste (`disputed`). Rien n'est repris sans
	 * l'administration : des points peuvent avoir été dépensés, une adhésion porter d'autres paiements. Un paiement dont
	 * les jours ont déjà été retirés change d'état sans revenir dans la liste : contesté puis remboursé, il perdait ses
	 * jours deux fois. Un paiement mis de côté n'a jamais rien donné : il n'y a rien à lui retirer.
	 *
	 * @return bool ce paiement est connu
	 * @throws \NF\NeoFrag\Erreur_SQL la base a refusé : que le service représente sa notification
	 */
	public function signaler(string $colonne, string $valeur, string $statut): bool
	{
		if ($valeur === '' || !in_array($colonne, ['payment_intent', 'event_id'], TRUE) || !in_array($statut, ['refunded', 'disputed'], TRUE))
		{
			return FALSE;
		}

		// En transaction, une lecture ou une écriture refusée lève : hors d'elle, elle se lisait « rien à signaler ».
		$this->db->transaction();

		try
		{
			$paiement = $this->db->select('id', 'status', 'withdrawn_at')->from('nf_payments')->where($colonne, $valeur)->for_update()->row();
			$change   = $paiement && in_array($paiement['status'], $statut === 'refunded' ? ['completed', 'to_review', 'partial', 'disputed'] : ['completed', 'to_review', 'partial'], TRUE);

			$jamais   = $change && $paiement['status'] === 'to_review';
			$a_voir   = $change && ($jamais ? $statut === 'disputed' : $paiement['withdrawn_at'] === NULL);

			if ($change)
			{
				$maintenant = date('Y-m-d H:i:s');
				$this->db->where('id', (int) $paiement['id'])->update('nf_payments', ['status' => $statut]
					+ ($jamais ? ['withdrawn_at' => $maintenant] : [])
					+ ($a_voir ? ['treated_at' => NULL] : ($jamais ? ['treated_at' => $maintenant] : [])));
			}

			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();

			throw $e;
		}

		if ($a_voir)
		{
			$this->_prevenir_administration($statut === 'refunded' ? $this->lang('Un paiement a été remboursé : son crédit est à vérifier.') : $this->lang('Un paiement est contesté par le payeur : son crédit est à vérifier.'));
		}

		return (bool) $paiement;
	}

	/** L'état d'un paiement connu, NULL sinon. */
	public function etat(string $event_id): ?string
	{
		$etat = $event_id === '' ? NULL : $this->db->select('status')->from('nf_payments')->where('event_id', $event_id)->row();

		return $etat ? (string) $etat : NULL;
	}

	/**
	 * Une échéance rendue ou contestée d'une adhésion payée en plusieurs fois (`partial`). Le reste a été payé : rien ne se
	 * reprend sans l'administration, qui la trouve dans « Paiements à vérifier ». Elle ne le lisait qu'au journal technique
	 * (audit du 2026-12-29). `$centimes` est ce qui est rendu en tout : classé, le paiement ne revient que si cela grandit.
	 *
	 * @throws \NF\NeoFrag\Erreur_SQL la base a refusé : que le service représente sa notification
	 */
	public function signaler_echeance(string $event_id, int $centimes): void
	{
		if ($event_id === '' || $centimes <= 0)
		{
			return;
		}

		$a_voir = FALSE;
		$this->db->transaction();

		try
		{
			$p = $this->db->select('id', 'status', 'withdrawn_at', 'refunded_cents')->from('nf_payments')->where('event_id', $event_id)->for_update()->row();

			if ($p)
			{
				$tout_rendu = in_array($p['status'], ['refunded', 'disputed'], TRUE);
				$grandit    = $centimes > (int) $p['refunded_cents'];

				// Tout était rendu et ses jours retirés ; une échéance a été payée depuis : ils sont à rendre, comme après une
				// contestation gagnée.
				if ($tout_rendu && $p['withdrawn_at'] !== NULL)
				{
					$this->retablir('event_id', $event_id);
				}

				$a_voir = $grandit && in_array($p['status'], ['completed', 'partial'], TRUE) && $p['withdrawn_at'] === NULL;

				$this->db->where('id', (int) $p['id'])->update('nf_payments', ['refunded_cents' => $centimes]
					+ ($a_voir ? ['status' => 'partial', 'treated_at' => NULL] : [])
					// Déjà vu quand tout était rendu : l'administration ne le revoit pas parce qu'il en revient une partie.
					+ ($tout_rendu && $p['withdrawn_at'] === NULL ? ['status' => 'partial'] : []));
			}

			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();

			throw $e;
		}

		if ($a_voir)
		{
			$this->_prevenir_administration($this->lang('Une échéance d\'adhésion a été remboursée ou contestée : elle est à vérifier.'));
		}
	}

	/**
	 * Une contestation gagnée : l'argent est gardé. Le paiement redevient ce qu'il était ; si ses jours avaient été retirés,
	 * l'administration les rend, par la même carte — le nombre proposé est celui qui avait été ôté.
	 *
	 * @param string $colonne `event_id` ou `payment_intent`
	 * @param list<string> $etats l'état d'où il revient : un paiement remboursé chez Stripe le reste, contestation gagnée ou non
	 * @throws \NF\NeoFrag\Erreur_SQL
	 */
	public function retablir(string $colonne, string $valeur, array $etats = ['refunded', 'disputed']): void
	{
		if ($valeur === '' || !in_array($colonne, ['payment_intent', 'event_id'], TRUE))
		{
			return;
		}

		$a_rendre = FALSE;
		$this->db->transaction();

		try
		{
			$p = $this->db->select('id', 'withdrawn_at', 'covers_from', 'covers_until')->from('nf_payments')->where($colonne, $valeur)->where('status', $etats)->for_update()->row();

			if ($p)
			{
				$retires  = $p['withdrawn_at'] !== NULL && $p['covers_until'] !== NULL ? (int) ceil((self::_seconde((string) $p['covers_until']) - self::_seconde((string) $p['covers_from'])) / 86400) : 0;
				$credite  = $p['covers_until'] !== NULL || $p['withdrawn_at'] === NULL;
				$a_rendre = !$credite || $retires > 0;

				$this->db->where('id', (int) $p['id'])->update('nf_payments', ['refunded_cents' => 0] + ($a_rendre
					? ['status' => 'to_review', 'treated_at' => NULL, 'withdrawn_at' => NULL, 'covers_from' => NULL, 'covers_until' => NULL] + ($retires > 0 ? ['reason' => 'won', 'units' => $retires] : [])
					: ['status' => 'completed', 'treated_at' => date('Y-m-d H:i:s')]));
			}

			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();

			throw $e;
		}

		if ($a_rendre)
		{
			$this->_prevenir_administration($this->lang('Un paiement encaissé attend d\'être attribué.'));
		}
	}

	/**
	 * Rendu alors qu'il n'a jamais été crédité : sa marque reste, pour que l'événement que Stripe représente encore ne
	 * crédite pas un paiement remboursé.
	 *
	 * @throws \NF\NeoFrag\Erreur_SQL
	 */
	public function rendu_avant_credit(string $payment_intent, string $kind, int $units): void
	{
		$event_id = self::RENDU_AVANT.$payment_intent;
		$connu    = fn (): bool => !$this->db->from('nf_payments')->where('event_id', $event_id)->empty();

		if (!$connu()
			&& !$this->db->insert('nf_payments', ['status' => 'refunded', 'treated_at' => date('Y-m-d H:i:s')] + $this->_ligne($event_id, 'stripe', $kind, max(0, $units), []))
			&& !$connu())
		{
			throw new \NF\NeoFrag\Erreur_SQL('Un remboursement n\'a pas pu être noté.');
		}
	}

	/** @return list<array<string, mixed>> Les paiements à attribuer, rendus ou contestés, que l'administration n'a pas classés. */
	public function a_verifier(): array
	{
		return array_values((array) $this->db	->select('p.id', 'p.event_id', 'p.source', 'p.kind', 'p.units', 'p.amount_cents', 'p.currency', 'p.refunded_cents', 'p.status', 'p.reason', 'p.withdrawn_at', 'p.created_at', 'u.username')
												->from('nf_payments p')
												->join('nf_user u', 'u.id = p.user_id', 'LEFT')
												->where('p.status <>', 'completed')
												->where('p.treated_at', NULL)
												->order_by('p.id DESC')
												->get(FALSE));
	}

	/** Donne à un membre un paiement resté sans destinataire. FALSE : déjà attribué, ou rien à créditer. */
	public function attribuer(int $id, int $user_id, int $units): bool
	{
		$kind = (string) ($this->db->select('kind')->from('nf_payments')->where('id', $id)->where('status', 'to_review')->where('treated_at', NULL)->row() ?: '');

		if ($kind === '' || $units <= 0 || !$this->_membre($user_id) || (!in_array($kind, self::SANS_GAMIFICATION, TRUE) && !$this->gamification()))
		{
			return FALSE;
		}

		$role = $kind === 'adhesion' ? $this->role_adherent() : 0;
		$this->db->transaction();

		try
		{
			$this->db->select('id')->from('nf_user')->where('id', $user_id)->for_update()->row();

			// Deux clics, ou deux administrateurs : le premier seul change le statut, et crédite. La période se lit d'abord.
			$periode = $kind === 'adhesion' ? $this->_periode($user_id, $units) : [];
			$pris    = (bool) $this->db->where('id', $id)->where('status', 'to_review')->where('treated_at', NULL)
									->update('nf_payments', ['status' => 'completed', 'user_id' => $user_id, 'units' => $units, 'treated_at' => date('Y-m-d H:i:s')] + $periode);

			if ($pris)
			{
				$this->_crediter($user_id, $kind, $units, (string) ($this->db->select('source')->from('nf_payments')->where('id', $id)->row() ?: ''), $role);
			}

			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			$this->access->invalidate_cache();

			throw $e;
		}

		if ($pris)
		{
			$this->_apres_credit($user_id, $kind);
		}

		return $pris;
	}

	/**
	 * Reprend les jours d'adhésion d'un paiement rendu : ce qui RESTE de la période qu'il couvrait, et rien d'autre. Un
	 * paiement de l'an dernier contesté aujourd'hui retirait ses jours à celui de cette année (relecture du 2026-12-29).
	 * Les périodes payées ensuite avancent d'autant ; le rôle ne part que si l'échéance est passée.
	 *
	 * @return int|null les secondes retirées, NULL si ce paiement n'est pas à reprendre
	 */
	public function reprendre_adhesion(int $id): ?int
	{
		$user_id = (int) $this->db->select('user_id')->from('nf_payments')->where('id', $id)->where('kind', 'adhesion')->where('status', ['refunded', 'disputed', 'partial'])->where('withdrawn_at', NULL)->row();

		if (!$user_id)
		{
			return NULL;
		}

		$role    = $this->role_adherent();
		$retrait = NULL;
		$this->db->transaction();

		try
		{
			$this->db->select('id')->from('nf_user')->where('id', $user_id)->for_update()->row();
			$paiement = $this->db->select('id', 'covers_from', 'covers_until')->from('nf_payments')->where('id', $id)->where('withdrawn_at', NULL)->for_update()->row();

			if ($paiement)
			{
				$maintenant = date('Y-m-d H:i:s');
				$fin        = self::_seconde((string) $paiement['covers_until']);
				$echeance   = self::_seconde((string) ($this->db->select('expires_at')->from('nf_adhesions')->where('user_id', $user_id)->row() ?: '1970-01-01'));
				$retrait    = $paiement['covers_until'] === NULL ? 0 : max(0, min($fin, $echeance) - max(self::_seconde($maintenant), self::_seconde((string) $paiement['covers_from'])));

				// La ligne garde ce qui a été ôté : une contestation gagnée plus tard le rend (cf. retablir()).
				$this->db->where('id', $id)->update('nf_payments', ['treated_at' => $maintenant, 'withdrawn_at' => $maintenant]
					+ ($paiement['covers_until'] === NULL ? [] : ['covers_from' => gmdate('Y-m-d H:i:s', $fin - $retrait)]));

				if ($retrait > 0)
				{
					$this->db->where('user_id', $user_id)->update('nf_adhesions', 'expires_at = expires_at - INTERVAL '.$retrait.' SECOND');
					$this->db	->where('user_id', $user_id)->where('covers_from >=', gmdate('Y-m-d H:i:s', $fin))
								->update('nf_payments', 'covers_from = covers_from - INTERVAL '.$retrait.' SECOND, covers_until = covers_until - INTERVAL '.$retrait.' SECOND');
				}

				$this->_retirer_role_echu($user_id, $role);
			}

			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			$this->access->invalidate_cache();

			throw $e;
		}

		$this->_apres_credit($user_id, 'adhesion');

		return $retrait;
	}

	/** L'administration a vu ce paiement, et n'en fait rien de plus ici. */
	public function classer(int $id): void
	{
		$this->db->where('id', $id)->where('status <>', 'completed')->where('treated_at', NULL)->update('nf_payments', ['treated_at' => date('Y-m-d H:i:s')]);
	}

	/** couplage(notifications): facultatif — sans le module, la carte de l'administration suffit. */
	private function _prevenir_administration(string|\Stringable $texte): void
	{
		$notifications = \NF\NeoFrag\Addons\Module::__load(\NeoFrag(), ['notifications']);

		if ($notifications instanceof \NF\Modules\Notifications\Notifications)
		{
			foreach ((array) $this->db->select('id')->from('nf_user')->where('admin', '1')->where('deleted', '0')->get() as $admin)
			{
				$notifications->push((int) $admin, 'payments_review', (string) $texte, 'admin/payments');
			}
		}
	}

	/* ------------------------------------------------------------ Cotisations */

	/**
	 * Rend un membre adhérent pour N jours, ou prolonge son adhésion, et lui donne le rôle « Adhérent ». Les deux, ou rien :
	 * un membre à jour de sa cotisation sans son rôle ne lisait pas les pages réservées.
	 */
	public function accorder_adhesion($user_id, $days, $source = '')
	{
		$user_id = (int)$user_id;
		$days    = (int)$days;

		if (!$user_id || $days <= 0)
		{
			return;
		}

		$role = $this->role_adherent();
		$this->db->transaction();

		try
		{
			$this->db->select('id')->from('nf_user')->where('id', $user_id)->for_update()->row();
			$this->_prolonger($user_id, $days, (string) $source, $role);
			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();

			throw $e;
		}

		$this->_apres_credit($user_id, 'adhesion');
	}

	/**
	 * Depuis l'échéance si l'adhésion court encore, depuis maintenant sinon — en une requête, comme le VIP (deux paiements
	 * simultanés ne s'écrasent pas). Le rappel de la prochaine échéance est réarmé.
	 */
	private function _prolonger(int $user_id, int $days, string $source, int $role): void
	{
		$maintenant = date('Y-m-d H:i:s');
		$echeance   = gmdate('Y-m-d H:i:s', self::_seconde($maintenant) + $days * 86400);
		$origine    = $this->db->escape_string(mb_substr($source, 0, 50));

		$this->db->execute('INSERT INTO nf_adhesions (user_id, expires_at, source) VALUES ('.$user_id.', \''.$echeance.'\', \''.$origine.'\')'
			.' ON DUPLICATE KEY UPDATE expires_at = IF(expires_at > \''.$maintenant.'\', expires_at + INTERVAL '.$days.' DAY, \''.$echeance.'\'), source = \''.$origine.'\', reminded_at = NULL');

		$this->db->execute('INSERT IGNORE INTO nf_users_roles (user_id, role_id) VALUES ('.$user_id.', '.$role.')');
	}

	/** Le rôle « Adhérent » part si l'échéance est passée, jugée dans la même requête. @return bool il est parti */
	private function _retirer_role_echu(int $user_id, int $role): bool
	{
		return (bool) $this->db	->where('r.user_id', $user_id)
								->where('r.role_id', $role)
								->where('a.expires_at <=', date('Y-m-d H:i:s'))
								->delete('r', 'nf_users_roles r INNER JOIN nf_adhesions a ON a.user_id = r.user_id');
	}

	/** Met fin à une adhésion tout de suite (une erreur de saisie, un remboursement). */
	public function mettre_fin_adhesion($user_id)
	{
		$user_id = (int)$user_id;
		// Lu AVANT la chaîne qui suit : la requête du rôle, lancée au milieu d'un `where()` en cours, en héritait.
		$role    = $this->role_adherent();

		$this->db->transaction();

		try
		{
			$this->db->select('id')->from('nf_user')->where('id', $user_id)->for_update()->row();
			$fin = date('Y-m-d H:i:s', time() - 1);
			$this->db->where('user_id', $user_id)->update('nf_adhesions', ['expires_at' => $fin]);
			// Ce que ces paiements couvraient s'arrête là : remboursé plus tard, l'un d'eux reprendrait sinon les jours du suivant.
			// Un paiement déjà repris garde le nombre de jours ôtés, à rendre si la contestation est gagnée.
			$this->db->where('user_id', $user_id)->where('withdrawn_at', NULL)->where('covers_until >', $fin)->update('nf_payments', ['covers_until' => $fin]);
			$this->db->where('user_id', $user_id)->where('role_id', $role)->delete('nf_users_roles');
			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();

			throw $e;
		}

		$this->_apres_credit($user_id, 'adhesion');
	}

	/** L'échéance de l'adhésion d'un membre si elle court, sinon NULL. */
	public function adhesion_expire($user_id)
	{
		$exp = (int)$user_id ? $this->db->select('expires_at')->from('nf_adhesions')->where('user_id', (int)$user_id)->row() : NULL;

		return ($exp && strtotime((string)$exp) > time()) ? (string)$exp : NULL;
	}

	/** @return list<array<string, mixed>> Les adhésions en cours, de la plus proche de son échéance à la plus lointaine. */
	public function adherents()
	{
		return array_values((array) $this->db	->select('a.user_id', 'a.expires_at', 'a.source', 'u.username')
												->from('nf_adhesions a')
												->join('nf_user u', 'u.id = a.user_id AND u.deleted = "0"', 'INNER')
												->where('a.expires_at >', date('Y-m-d H:i:s'))
												->order_by('a.expires_at')
												->get());
	}

	/**
	 * La tâche planifiée : un rappel à qui arrive à moins de RAPPEL_JOURS jours de son échéance (une fois par
	 * échéance), et le rôle retiré à qui l'a passée.
	 *
	 * couplage(notifications): facultatif — `Module::__load` rend NULL sans le module, et le rappel ne part pas.
	 *
	 * @return array{rappels: int, fins: int}
	 */
	public function echeances()
	{
		$maintenant = date('Y-m-d H:i:s');
		$rappels    = 0;
		$fins       = [];
		$notifications = \NF\NeoFrag\Addons\Module::__load(\NeoFrag(), ['notifications']);

		foreach ((array) $this->db	->select('user_id', 'expires_at')
									->from('nf_adhesions')
									->where('expires_at >', $maintenant)
									->where('expires_at <=', date('Y-m-d H:i:s', time() + self::RAPPEL_JOURS * 86400))
									->where('reminded_at', NULL)
									->get() as $a)
		{
			// Le rappel se RÉSERVE avant de partir : deux passages à la fois l'envoyaient deux fois, et une adhésion prolongée
			// entre-temps perdait celui de sa nouvelle échéance.
			if (!$this->db->where('user_id', (int)$a['user_id'])->where('reminded_at', NULL)->where('expires_at', $a['expires_at'])->update('nf_adhesions', ['reminded_at' => $maintenant]))
			{
				continue;
			}

			if ($notifications instanceof \NF\Modules\Notifications\Notifications)
			{
				$notifications->push((int)$a['user_id'], 'payments_adhesion_reminder', (string)$this->lang('Votre adhésion prend fin le %s : pensez à la renouveler.', nf_date($a['expires_at'])), 'payments');
			}

			$rappels++;
		}

		$role = (int)$this->db->select('role_id')->from('nf_roles')->where('name', 'adherent')->row();

		if ($role)
		{
			foreach ((array) $this->db	->select('a.user_id')
										->from('nf_adhesions a')
										->join('nf_users_roles r', 'r.user_id = a.user_id AND r.role_id = '.$role, 'INNER')
										->where('a.expires_at <=', $maintenant)
										->get() as $user_id)
			{
				// L'échéance se rejuge au retrait : un membre qui renouvelait à cet instant gardait son adhésion et perdait son rôle.
				if ($this->_retirer_role_echu((int)$user_id, $role))
				{
					$fins[] = (int)$user_id;
				}
			}
		}

		if ($fins)
		{
			$this->access->invalidate_cache();
			$this->_groupes_changes($fins);
		}

		return ['rappels' => $rappels, 'fins' => count($fins)];
	}

	/**
	 * Le rôle du site « Adhérent », créé à la première adhésion. L'administration l'ouvre à ce qu'elle veut — une
	 * section du forum, des pages — comme n'importe quel rôle ; le module le donne et le retire seul.
	 */
	public function role_adherent()
	{
		$id = $this->db->select('role_id')->from('nf_roles')->where('name', 'adherent')->row();

		if ($id)
		{
			return (int)$id;
		}

		// Deux premiers adhérents au même instant : la seconde demande attend la première, puis lit le rôle qu'elle a créé. La
		// ligne qui les fait attendre se retient par son numéro : par son nom, la base retenait aussi la place où « adherent »
		// s'insère, juste avant « member », et chacune attendait l'autre.
		$membre = (int) $this->db->select('role_id')->from('nf_roles')->where('name', 'member')->row();
		$this->db->transaction();

		try
		{
			$this->db->select('role_id')->from('nf_roles')->where('role_id', $membre)->for_update()->row();

			$id = (int) $this->db->select('role_id')->from('nf_roles')->where('name', 'adherent')->row() ?: (int) $this->db->insert('nf_roles', [
				'name'        => 'adherent',
				'title'       => (string)$this->lang('Adhérent'),
				'description' => (string)$this->lang('Posé par le module Paiements : il suit les cotisations en cours, ne le donnez pas à la main.'),
				'color'       => 'success',
				'icon'        => 'fas fa-id-card',
				'order'       => 150,
			]);
			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();

			throw $e;
		}

		$this->access->reload();

		return $id;
	}

	/**
	 * Le groupe « Adhérents » (clé `payments-1`) : les adhésions en cours — son badge, et sa correspondance avec un rôle
	 * sur Discord. L'identifiant d'un groupe de module est un NOMBRE : l'écran d'édition des groupes ne reconnaît que
	 * `<module>-<n>` (un identifiant en lettres y répondait 404, relevé par check-liens).
	 */
	public function groups()
	{
		if (!$this->db->table_exists('nf_adhesions'))
		{
			return [];
		}

		return [1 => [
			'name'  => 'adherents',
			'title' => (string)$this->lang('Adhérents'),
			'icon'  => 'fas fa-id-card',
			'color' => 'success',
			'users' => array_map('intval', array_column((array)$this->db()	->select('a.user_id')
																				->from('nf_adhesions a')
																				->join('nf_user u', 'u.id = a.user_id AND u.deleted = "0"', 'INNER')
																				->where('a.expires_at >', date('Y-m-d H:i:s'))
																				->get(FALSE), 'user_id')),
		]];
	}

	/** Les notifications que ce module envoie, pour les préférences de chaque membre. */
	public function types_de_notification(): array
	{
		return [
			['type' => 'payments_adhesion_reminder', 'titre' => (string)$this->lang('Mon adhésion arrive à échéance'), 'email' => FALSE, 'ordre' => 85],
			...($this->user->admin ? [['type' => 'payments_review', 'titre' => (string)$this->lang('Un paiement est à vérifier'), 'email' => FALSE, 'ordre' => 86]] : []),
		];
	}

	/** À la désinstallation, le rôle « Adhérent » part avec le module : il n'aurait plus personne pour le tenir. */
	public function uninstall($remove = TRUE)
	{
		if ($remove && !nf_demo())
		{
			$this->db->where('name', 'adherent')->delete('nf_roles');
		}

		return parent::uninstall($remove);
	}

	/** Les groupes de ces membres ont changé : le bot Discord met leurs rôles à jour. */
	private function _groupes_changes(array $user_ids)
	{
		// couplage(api): facultatif — sans le module api, `Module::__load` rend NULL et rien n'est inscrit.
		if (($api = \NF\NeoFrag\Addons\Module::__load(\NeoFrag(), ['api'])) instanceof \NF\Modules\Api\Api)
		{
			foreach ($user_ids as $user_id)
			{
				$api->consigner('user.groups.changed', ['user_id' => (int)$user_id]);
			}
		}
	}
}
