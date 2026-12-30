<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Modules\Donations\Models;

use NF\NeoFrag\Loadables\Model;

class Donations extends Model
{
	/* ---------- CAMPAIGNS ---------- */

	// Le titre et la description d'une campagne se traduisent (m32, 2026-10-15) : les lectures servent la meilleure
	// traduction (la langue demandée, sinon le français, sinon la première écrite), l'écran d'édition la langue où
	// l'on travaille (`texte_dans`).
	public function get_campaigns($status = NULL)
	{
		$this->db->from('nf_donations_campaigns')->join_lang('nf_donations_campaigns_lang dl', 'campaign_id', 'nf_donations_campaigns.id', NULL, 'LEFT')->order_by('status ASC', 'created_at DESC');
		if ($status) $this->db->where('status', $status);
		return $this->db->get();
	}

	public function get_campaign($id_or_name)
	{
		$row = $this->db->from('nf_donations_campaigns')->join_lang('nf_donations_campaigns_lang dl', 'campaign_id', 'nf_donations_campaigns.id', NULL, 'LEFT');
		if (is_numeric($id_or_name))
		{
			$row->where('id', (int)$id_or_name);
		}
		else
		{
			$row->where('name', $id_or_name);
		}
		return $row->row();
	}

	public function get_active_campaigns()
	{
		return $this->db->from('nf_donations_campaigns')->join_lang('nf_donations_campaigns_lang dl', 'campaign_id', 'nf_donations_campaigns.id', NULL, 'LEFT')->where('status', 'active')->order_by('created_at DESC')->get();
	}

	/*
	 * Le titre et la description TELS QU'ILS SONT ÉCRITS dans une langue — vides si rien n'y est encore écrit : on
	 * traduit une campagne en changeant la langue de l'administration, sans repli.
	 */
	public function texte_dans(int $id, string $langue): array
	{
		$ecrit = $this->db	->select('title', 'description')
							->from('nf_donations_campaigns_lang')
							->where('campaign_id', $id)
							->where('lang', $langue)
							->row();

		return [
			'title'       => is_array($ecrit) ? (string) ($ecrit['title'] ?? '') : '',
			'description' => is_array($ecrit) ? (string) ($ecrit['description'] ?? '') : ''
		];
	}

	/*
	 * Le titre et la description vont dans la langue donnée ; le reste (le nom technique, l'objectif, les dates…)
	 * est commun à toutes les langues.
	 */
	public function save_campaign($data, $id = NULL, string $langue = 'fr')
	{
		$texte = array_intersect_key($data, ['title' => '', 'description' => '']);
		$data  = array_diff_key($data, $texte);

		if ($id)
		{
			$this->db->where('id', (int)$id)->update('nf_donations_campaigns', $data);
		}
		else
		{
			$id = (int)$this->db->insert('nf_donations_campaigns', $data);
		}

		if ($texte)
		{
			// `ecrire_lang` CRÉE la ligne quand elle manque (leçon de m30).
			$this->db->ecrire_lang('nf_donations_campaigns_lang', ['campaign_id' => (int)$id, 'lang' => $langue], [
				'title'       => (string) ($texte['title'] ?? ''),
				'description' => (string) ($texte['description'] ?? '')
			]);
		}

		return (int)$id;
	}

	public function delete_campaign($id)
	{
		$this->db->where('id', (int)$id)->delete('nf_donations_campaigns');

		// Ses dons partent avec elle : reliée ensuite à une autre campagne, TipeeeStream y réimporterait les cinquante derniers.
		if ((int) $this->config->nf_donations_tipeeestream_campaign === (int) $id)
		{
			$this->config('nf_donations_tipeeestream_since', time(), 'int');
		}
	}

	/** Une adresse de campagne libre : le nom demandé, ou le même suivi d'un numéro. Prise, la campagne ne s'enregistrait pas. */
	public function nom_libre(string $nom, int $id = 0): string
	{
		$essai = $nom = mb_substr($nom, 0, 100);

		for ($n = 2; !$this->db->from('nf_donations_campaigns')->where('name', $essai)->where('id <>', $id)->empty(); $n++)
		{
			$essai = mb_substr($nom, 0, 100 - strlen('-'.$n)).'-'.$n;
		}

		return $essai;
	}

	/* ---------- DONATIONS ---------- */

	/** Ce qu'il reste d'un don une fois ôté ce qui en a été rendu. */
	const NET = 'GREATEST(0, amount - refunded_amount)';

	/** Les dons d'une campagne, du plus récent au plus ancien, avec ce qu'il en reste : `net`. `$nombre` : pas plus ; 0, tous. */
	public function get_donations($campaign_id, $only_public = FALSE, $only_completed = TRUE, int $nombre = 0)
	{
		$q = $this->db	->select('*', self::NET.' AS net')
						->from('nf_donations')
						->where('campaign_id', (int)$campaign_id)
						->order_by('created_at DESC', 'id DESC');
		if ($nombre) $q->limit($nombre);
		if ($only_public) $q->where('is_public', TRUE);
		$q->where($only_completed ? 'status' : 'status <>', $only_completed ? 'completed' : 'deleted');
		return $q->get();
	}

	public function get_donation($id)
	{
		return $this->db->from('nf_donations')->where('id', (int)$id)->where('status <>', 'deleted')->row();
	}

	/**
	 * Ce qu'une campagne a reçu. `total` ne compte que SA devise : additionnés sans la regarder, 5 000 yens (30 €) valaient
	 * 5 000 € et remplissaient la barre (audit du 2026-12-29). Le site n'a pas de taux de change : les autres devises se
	 * disent à côté (`autres`). `count` compte tous les dons.
	 *
	 * @return array{total: float, count: int, autres: array<string, float>}
	 */
	public function get_total($campaign_id, ?string $devise = NULL): array
	{
		$devise = strtoupper($devise ?? (string) ($this->db->select('currency')->from('nf_donations_campaigns')->where('id', (int)$campaign_id)->row() ?: 'EUR'));
		$total  = ['total' => 0.0, 'count' => 0, 'autres' => []];

		foreach ((array) $this->db	->select('currency', 'SUM('.self::NET.') AS total', 'COUNT(*) AS count')
									->from('nf_donations')
									->where('campaign_id', (int)$campaign_id)
									->where('status', 'completed')
									->group_by('currency')
									->get(FALSE) as $ligne)
		{
			$total['count'] += (int) $ligne['count'];

			if (strtoupper((string) $ligne['currency']) === $devise)
			{
				$total['total'] += (float) $ligne['total'];
			}
			else
			{
				$total['autres'][strtoupper((string) $ligne['currency'])] = (float) $ligne['total'];
			}
		}

		return $total;
	}

	/** Une campagne avec ce qu'elle a reçu : `raised`, `count`, `percentage`, et `autres`, les dons en d'autres devises, écrits. */
	public function avec_total(array $c): array
	{
		$totaux = $this->get_total($c['id'], (string) $c['currency']);

		$c['raised']     = $totaux['total'];
		$c['count']      = $totaux['count'];
		$c['percentage'] = $c['goal_amount'] > 0 ? min(100, round($c['raised'] / $c['goal_amount'] * 100, 1)) : 0;
		$c['autres']     = implode(' + ', array_map(static fn (string $devise, float $somme): string => self::montant($somme, $devise), array_keys($totaux['autres']), $totaux['autres']));

		return $c;
	}

	/** Un montant tel qu'on le lit. `$court` : sans centimes quand il n'y en a pas — le widget arrondissait 2,50 € à 3 €. */
	public static function montant(float|string $somme, string $devise, bool $court = FALSE): string
	{
		$somme = round((float) $somme, 2);

		return number_format($somme, $court && fmod($somme, 1.0) === 0.0 ? 0 : 2, ',', ' ').' '.$devise;
	}

	/**
	 * L'adresse du bouton PayPal d'une campagne, ou NULL sans compte réglé. Une seule pour la page et le widget : celui-ci
	 * en avait sa copie, sans l'adresse de notification, et ses dons encaissés ne s'enregistraient pas (2026-12-29).
	 */
	public function adresse_paypal(array $c): ?string
	{
		// Le bouton hébergé passe d'abord. Il ne porte pas de notification : elle se règle dans le compte PayPal.
		if (!empty($c['paypal_button_id']))
		{
			return 'https://www.paypal.com/donate?hosted_button_id='.urlencode((string) $c['paypal_button_id']);
		}

		$email = $c['paypal_email'] ?: $this->config->nf_donations_paypal_email;

		if (!$email)
		{
			return NULL;
		}

		// L'enregistrement automatique (m16) : PayPal prévient le site, en nommant la campagne (`custom`).
		$automatique = $this->config->nf_donations_paypal_ipn ? ['custom' => (string) (int) $c['id'], 'notify_url' => self::adresse_webhook('paypal')] : [];

		return 'https://www.paypal.com/donate?'.http_build_query([
			'business'      => $email,
			'item_name'     => $c['title'].' — '.$this->config->nf_name,
			'currency_code' => $c['currency'] ?: 'EUR',
			'no_recurring'  => '0',
			'no_shipping'   => '1',
			'cmd'           => '_donations'
		] + $automatique);
	}

	/** L'adresse que le service appelle : SANS langue, elle reste juste quand le site en change ou en retire une. */
	public static function adresse_webhook(string $service): string
	{
		return site_origin().\NeoFrag()->url->base.'donations/webhook/'.$service;
	}

	public function get_top_donors($campaign_id, $limit = 5)
	{
		$devise = (string) ($this->db->select('currency')->from('nf_donations_campaigns')->where('id', (int)$campaign_id)->row() ?: 'EUR');

		return $this->db	->select('donor_name', 'SUM('.self::NET.') AS total', 'COUNT(*) AS count', 'MAX(created_at) AS last_at')
							->from('nf_donations')
							->where('campaign_id', (int)$campaign_id)
							->where('status', 'completed')
							->where('is_public', TRUE)
							->where('is_anonymous', FALSE)
							->where('currency', $devise)
							->group_by('donor_name')
							->order_by('total DESC')
							->limit($limit)
							->get();
	}

	public function save_donation($data, $id = NULL)
	{
		if ($id)
		{
			$this->db->where('id', (int)$id)->update('nf_donations', $data);
			return (int)$id;
		}
		return (int)$this->db->insert('nf_donations', $data);
	}

	/**
	 * Un don saisi à la main s'efface. Un don venu d'un service garde son seul identifiant : effacé, le service le
	 * renvoyait et il revenait dans la barre. Rien n'y désigne plus le donateur.
	 */
	public function delete_donation($id)
	{
		$don = $this->db->select('source', 'external_id', 'paypal_txn_id')->from('nf_donations')->where('id', (int)$id)->row();

		if ($don && ($don['external_id'] !== NULL || $don['paypal_txn_id'] !== NULL))
		{
			$this->db->where('id', (int)$id)->update('nf_donations', ['status' => 'deleted', 'donor_name' => '', 'message' => NULL, 'user_id' => NULL, 'amount' => 0, 'refunded_amount' => 0, 'is_public' => 0]);
		}
		else
		{
			$this->db->where('id', (int)$id)->delete('nf_donations');
		}
	}

	/* ------------------------------------------------- Les services reliés (m16, 2026-10-16) */

	/** Les adresses des services. Une épreuve les remplace par l'environnement (NF_DONS_API_*) : un site jamais. */
	public function adresse_service(string $service): string
	{
		$epreuve = getenv('NF_DONS_API_'.strtoupper($service));

		if (is_string($epreuve) && $epreuve !== '')
		{
			return rtrim($epreuve, '/');
		}

		return match ($service)
		{
			'helloasso'    => $this->config->nf_donations_helloasso_sandbox ? 'https://api.helloasso-sandbox.com' : 'https://api.helloasso.com',
			'paypal'       => $this->config->nf_donations_paypal_sandbox ? 'https://ipnpb.sandbox.paypal.com/cgi-bin/webscr' : 'https://ipnpb.paypal.com/cgi-bin/webscr',
			'tipeeestream' => 'https://api.tipeeestream.com',
			default        => '',
		};
	}

	/** Un réglage secret, déchiffré ; vide s'il n'est pas posé. */
	public function secret(string $reglage): string
	{
		$valeur = (string) $this->config->{$reglage};

		return $valeur === '' ? '' : (string) $this->crypt->decrypt_secret($valeur);
	}

	/**
	 * Un site déjà relié garde une semaine de recul : HelloAsso représente quelques jours une notification qui n'a pas
	 * abouti, et une commande passée juste avant la mise à jour serait refusée. Déjà enregistrée, elle ne se compte pas
	 * deux fois.
	 */
	const RECUL_HELLOASSO = 604800;

	/** Depuis quand HelloAsso est relié. Sans date (une migration pas encore jouée), depuis une semaine. */
	public function helloasso_depuis(): int
	{
		if (!($depuis = (int) $this->config->nf_donations_helloasso_since))
		{
			$this->config('nf_donations_helloasso_since', $depuis = time() - self::RECUL_HELLOASSO, 'int');
		}

		return $depuis;
	}

	/** La campagne qu'un service alimente, si elle existe encore. */
	public function campagne_du_service(string $service): int
	{
		$id = (int) $this->config->{'nf_donations_'.$service.'_campaign'};

		return $id && $this->get_campaign($id) ? $id : 0;
	}

	/**
	 * Enregistre un don venu d'un service, UNE fois : la clé unique (source, external_id) arrête une notification
	 * reçue deux fois, même en même temps. Le donateur est relié à son compte si son adresse est celle d'un membre.
	 * Rend VRAI si le don est nouveau, FAUX s'il est déjà connu ou n'est pas à enregistrer.
	 *
	 * @throws \NF\NeoFrag\Erreur_SQL la base a refusé : que le service renvoie sa notification
	 */
	public function enregistrer_externe(string $source, int $campagne, array $don): bool
	{
		if (!in_array($source, \NF\Modules\Donations\Lib\Fournisseurs::SERVICES, TRUE) || !$campagne || ($don['amount'] ?? 0) <= 0 || ($don['external_id'] ?? '') === '')
		{
			return FALSE;
		}

		if ($this->deja_enregistre($source, $don['external_id']))
		{
			return FALSE;
		}

		// Au-delà de ce que la colonne garde : la base refuserait à chaque fois, et le service insisterait pour rien.
		if ($don['amount'] >= 100000000)
		{
			nf_journaliser_erreur('donations', 'don '.$source.' '.$don['external_id'].' : montant hors limites, non enregistré');

			return FALSE;
		}

		$membre = $don['email'] !== '' ? $this->db->select('id')->from('nf_user')->where('email', $don['email'])->where('deleted', '0')->row() : NULL;

		// Rendu avant d'être enregistré : l'avis de PayPal a pu arriver le premier, et une commande HelloAsso se relire après coup.
		$rendu = self::rendu_borne((float) $don['amount'], $source === 'paypal' ? $this->_rendu_au_registre(mb_substr($don['external_id'], 0, 50)) : (float) ($don['rendu_montant'] ?? 0));

		$enregistre = $this->db->insert('nf_donations', [
			'campaign_id'     => $campagne,
			'user_id'         => $membre ? (int) $membre : NULL,
			'donor_name'      => $don['donor_name'],
			'amount'          => $don['amount'],
			'refunded_amount' => $rendu['montant'],
			'currency'        => $don['currency'],
			'message'         => $don['message'] !== '' ? $don['message'] : NULL,
			'is_anonymous'    => 0,
			'is_public'       => $don['is_public'] ? 1 : 0,
			'source'          => $source,
			'external_id'     => $don['external_id'],
			'paypal_txn_id'   => $source === 'paypal' ? mb_substr($don['external_id'], 0, 50) : NULL,
			'status'          => $rendu['tout'] ? 'refunded' : 'completed',
			'provider_refund' => $rendu['tout'] ? 1 : 0,
		]);

		// Hors transaction, un refus rend NULL et ne lève rien : le don se disait enregistré, le service recevait « ok », et
		// l'argent n'apparaissait jamais (audit du 2026-12-29). Enregistré entre-temps par la même notification, tout va bien.
		if (!$enregistre && !$this->deja_enregistre($source, $don['external_id']))
		{
			throw new \NF\NeoFrag\Erreur_SQL('Le don '.$source.' '.$don['external_id'].' n\'a pas pu être enregistré.');
		}

		// Un avis de remboursement traité au même instant n'a pas trouvé le don, et le don n'a pas vu l'avis : le registre se
		// relit une fois le don écrit.
		if ($enregistre && $source === 'paypal')
		{
			$numero = mb_substr($don['external_id'], 0, 50);

			$this->_ou_rien(function() use ($numero, $rendu): void {
				$ecrit = $this->_don_a_rendre('paypal', $numero);

				if ($ecrit && ($total = $this->_rendu_au_registre($numero)) > 0 && self::rendu_borne((float) $ecrit['amount'], $total)['montant'] !== $rendu['montant'])
				{
					$this->_poser_rendu($ecrit, $total);
				}
			});
		}

		return (bool) $enregistre;
	}

	/** Ce paiement est-il déjà là, même supprimé depuis ? Un don PayPal d'avant m16 ne porte que son numéro de transaction. */
	public function deja_enregistre(string $source, string $external_id): bool
	{
		return !$this->db->from('nf_donations')->where('source', $source)->where('external_id', $external_id)->empty()
			|| ($source === 'paypal' && !$this->db->from('nf_donations')->where('paypal_txn_id', $external_id)->empty());
	}

	/** Un avis de PayPal qui ne dit pas son montant rend tout : plus que n'importe quel don, et borné au sien. */
	const TOUT = 99999999.99;

	/**
	 * PayPal : un remboursement, ou une contestation gagnée, annoncé par une notification confirmée. Chaque avis se garde au
	 * registre par son numéro et le don compte pour ce qui en reste ; tout rendu, il ne compte plus.
	 *
	 * @param array{origine: string, numero: string, montant: float, rendu: bool} $avis Fournisseurs::paypal_rendu()
	 * @throws \NF\NeoFrag\Erreur_SQL la base a refusé : que le service renvoie sa notification
	 */
	public function rendu_paypal(array $avis): void
	{
		$this->_ou_rien(function() use ($avis): void {
			// Le don d'abord, et verrouillé : deux avis au même instant s'attendent, et le second voit le premier au registre.
			$don = $this->_don_a_rendre('paypal', $avis['origine']);

			if (!$this->db->from('nf_donations_refunds')->where('source', 'paypal')->where('external_id', $avis['numero'])->empty())
			{
				return;
			}

			$montant = $avis['montant'] > 0 ? min(self::TOUT, $avis['montant']) : NULL;

			$this->db->insert('nf_donations_refunds', [
				'source'      => 'paypal',
				'external_id' => $avis['numero'],
				'origin_id'   => $avis['origine'],
				'amount'      => $avis['rendu'] ? $montant ?? self::TOUT : -($montant ?? min(self::TOUT, max(0, $this->_rendu_au_registre($avis['origine'])))),
			]);

			if ($don)
			{
				$this->_poser_rendu($don, $this->_rendu_au_registre($avis['origine']));
			}
			else
			{
				$this->_rendu_sans_don('paypal', $avis['origine'], $avis['rendu']);
			}
		});
	}

	/**
	 * HelloAsso : ce que la commande relue dit rendu, en tout. NULL : la commande entière. Une échéance contestée puis gardée
	 * se retire d'elle-même : le montant se POSE, il ne s'ajoute pas.
	 *
	 * @throws \NF\NeoFrag\Erreur_SQL la base a refusé : que le service renvoie sa notification
	 */
	public function rendu_helloasso(string $numero, ?float $montant): void
	{
		$this->_ou_rien(function() use ($numero, $montant): void {
			if ($don = $this->_don_a_rendre('helloasso', $numero))
			{
				$this->_poser_rendu($don, $montant ?? self::TOUT);
			}
			else
			{
				$this->_rendu_sans_don('helloasso', $numero, TRUE);
			}
		});
	}

	/** Une commande HelloAsso dont le don a déjà rendu quelque chose : la notification suivante peut dire qu'il recompte. */
	public function helloasso_a_rendu(string $numero): bool
	{
		return !$this->db->from('nf_donations')->where('source', 'helloasso')->where('external_id', $numero)->where('status <>', 'deleted')->where('refunded_amount >', 0)->empty();
	}

	/**
	 * En transaction, une lecture ou une écriture refusée lève, et le service représente : hors d'elle, le refus se lisait
	 * « don inconnu », et le don rendu comptait encore.
	 */
	private function _ou_rien(\Closure $geste): void
	{
		$this->db->transaction();

		try
		{
			$geste();
			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();

			throw $e;
		}
	}

	/** @return array<string, mixed>|null */
	private function _don_a_rendre(string $source, string $numero): ?array
	{
		return $this->db->select('id', 'amount', 'status', 'provider_refund')->from('nf_donations')->where($source === 'paypal' ? 'paypal_txn_id' : 'external_id', $numero)->where('source', $source)->for_update()->row() ?: NULL;
	}

	/** Ce que PayPal a rendu d'un paiement, avis après avis, moins ce qu'il a finalement laissé. */
	private function _rendu_au_registre(string $origine): float
	{
		return (float) $this->db->select('COALESCE(SUM(amount), 0)')->from('nf_donations_refunds')->where('source', 'paypal')->where('origin_id', $origine)->row();
	}

	/** PayPal prévient de tout ce que rend le compte, dons ou non : au cas où ce don n'aurait pas pu s'enregistrer. */
	private function _rendu_sans_don(string $source, string $numero, bool $rendu): void
	{
		nf_journaliser_erreur('donations', 'paiement '.$source.' '.$numero.' '.($rendu ? 'remboursé' : 'finalement conservé').' : aucun don du site ne porte ce numéro');
	}

	/** @param array<string, mixed> $don */
	private function _poser_rendu(array $don, float $montant): void
	{
		if ($don['status'] === 'deleted')
		{
			return;
		}

		$rendu = self::rendu_borne((float) $don['amount'], $montant);
		$etat  = match (TRUE) {
			$rendu['tout'] && $don['status'] === 'completed'                            => ['status' => 'refunded', 'provider_refund' => 1],
			// L'association l'a mis elle-même à « Remboursé » : ce n'est pas au service de le rétablir.
			!$rendu['tout'] && $don['status'] === 'refunded' && $don['provider_refund'] => ['status' => 'completed', 'provider_refund' => 0],
			default                                                                     => [],
		};

		$this->db->where('id', (int) $don['id'])->update('nf_donations', ['refunded_amount' => $rendu['montant']] + $etat);
	}

	/**
	 * Ce qui est rendu d'un don : jamais moins que rien, jamais plus que lui. `tout` : il n'en reste pas un centime.
	 *
	 * @return array{montant: float, tout: bool}
	 */
	public static function rendu_borne(float $don, float $rendu): array
	{
		$montant = round(max(0.0, min($don, $rendu)), 2);

		return ['montant' => $montant, 'tout' => $montant > 0 && $montant >= $don - 0.005];
	}

	/**
	 * HelloAsso : la commande relue par l'API, avec les identifiants de l'association (client credentials, OAuth2).
	 * NULL si le service ne répond pas — la notification sera refaite ; FALSE si la commande n'existe pas pour ce
	 * compte : elle ne vient pas de l'association.
	 *
	 * @return array<string, mixed>|false|null
	 */
	public function helloasso_commande(string $numero): array|false|null
	{
		$base  = $this->adresse_service('helloasso');
		$jeton = $this->_http('POST', $base.'/oauth2/token', [], http_build_query([
			'grant_type'    => 'client_credentials',
			'client_id'     => (string) $this->config->nf_donations_helloasso_client_id,
			'client_secret' => $this->secret('nf_donations_helloasso_secret'),
		]), 'application/x-www-form-urlencoded');

		if ($jeton === NULL || $jeton['code'] !== 200 || !is_string($acces = $jeton['json']['access_token'] ?? NULL))
		{
			return NULL;
		}

		$commande = $this->_http('GET', $base.'/v5/orders/'.rawurlencode($numero), ['Authorization: Bearer '.$acces]);

		if ($commande === NULL || $commande['code'] >= 500)
		{
			return NULL;
		}

		return $commande['code'] === 200 && is_array($commande['json']) ? $commande['json'] : FALSE;
	}

	/** PayPal : la notification renvoyée telle quelle à PayPal, qui répond VERIFIED ou INVALID. NULL s'il ne répond pas. */
	public function paypal_confirme(string $brut): ?bool
	{
		$reponse = $this->_http('POST', $this->adresse_service('paypal'), ['User-Agent: NeoFrag-Reborn-IPN'], 'cmd=_notify-validate&'.$brut, 'application/x-www-form-urlencoded');

		if ($reponse === NULL || $reponse['code'] !== 200)
		{
			return NULL;
		}

		return trim($reponse['brut']) === 'VERIFIED';
	}

	/**
	 * TipeeeStream : relève les dons reçus depuis que le service est relié (la tâche planifiée). Rend le nombre de
	 * dons nouveaux, ou NULL si le service n'a pas répondu.
	 */
	public function relever_tipeeestream(): ?int
	{
		$cle      = $this->secret('nf_donations_tipeeestream_key');
		$campagne = $this->campagne_du_service('tipeeestream');

		if ($cle === '' || !$campagne)
		{
			return 0;
		}

		$reponse = $this->_http('GET', $this->adresse_service('tipeeestream').'/v1.0/events.json?'.http_build_query(['apiKey' => $cle, 'type' => ['donation'], 'limit' => 50]));

		if ($reponse === NULL || $reponse['code'] !== 200 || !is_array($reponse['json']))
		{
			return NULL;
		}

		$nouveaux = 0;

		foreach (\NF\Modules\Donations\Lib\Fournisseurs::tipeeestream($reponse['json'], (int) $this->config->nf_donations_tipeeestream_since) as $don)
		{
			// Un don refusé n'arrête ni les suivants, ni le reste de la tâche planifiée : le prochain passage le reprend.
			try
			{
				$nouveaux += (int) $this->enregistrer_externe('tipeeestream', $campagne, $don);
			}
			catch (\NF\NeoFrag\Erreur_SQL $e)
			{
				nf_journaliser_erreur('donations', $e->getMessage());
			}
		}

		return $nouveaux;
	}

	/** @return array{code: int, brut: string, json: mixed}|null NULL si le service est injoignable */
	private function _http(string $methode, string $adresse, array $entetes = [], ?string $corps = NULL, string $type = 'application/json'): ?array
	{
		if (!preg_match('#^https?://#', $adresse))
		{
			return NULL;
		}

		$c = curl_init($adresse);

		if ($corps !== NULL)
		{
			$entetes[] = 'Content-Type: '.$type;
			curl_setopt($c, CURLOPT_POSTFIELDS, $corps);
		}

		curl_setopt_array($c, [
			CURLOPT_CUSTOMREQUEST  => $methode,
			CURLOPT_RETURNTRANSFER => TRUE,
			CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $entetes),
			CURLOPT_TIMEOUT        => 15,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
		]);

		$brut = curl_exec($c);

		if (!is_string($brut))
		{
			return NULL;
		}

		return ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'brut' => $brut, 'json' => json_decode($brut, TRUE)];
	}
}
