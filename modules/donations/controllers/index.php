<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Modules\Donations\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Index extends Controller_Module
{
	public function index()
	{
		$this	->title($this->lang('Dons'))
				->icon('fas fa-hand-holding-heart')
				->css('donations');

		$campaigns = $this->_modele()->get_active_campaigns();

		// Si exactement 1 campagne, on redirige vers son URL canonique
		// (et non un appel direct à _campaign qui exigerait segments[1]).
		if (count($campaigns) === 1 && !empty($campaigns[0]['name']))
		{
			redirect('donations/'.url_title($campaigns[0]['name']));
		}

		// Aucune campagne : une page vide, que les moteurs n'indexent pas (et que le plan du site tait).
		if (!$campaigns)
		{
			$this->output->data->set('module', 'robots', 'noindex, follow');
		}

		return $this->view('index', [
			'campaigns' => array_map(fn (array $c): array => $this->_modele()->avec_total($c), $campaigns)
		]);
	}

	public function _campaign()
	{
		// Route returns the campaign columns as args; just take the slug from URL segments.
		$name = $this->url->segments[1] ?? '';
		$campaign = $this->_modele()->get_campaign($name);

		if (!$campaign)
		{
			$this->error(404);
			return;
		}

		// Annoncée dans les langues où elle est écrite ; son adresse est son nom court, la même partout (m33).
		nf_seo_traduit_contenu('nf_donations_campaigns_lang', 'campaign_id', (int) $campaign['id'], 'title', FALSE);

		$this	->title($campaign['title'])
				->icon('fas fa-hand-holding-heart')
				->css('donations');
		$this->breadcrumb($this->lang('Dons'), 'donations');
		$this->breadcrumb($campaign['title']);

		$campaign  = $this->_modele()->avec_total($campaign);
		$donations = $this->_modele()->get_donations($campaign['id'], TRUE);

		return $this->view('campaign', [
			'c'         => $campaign,
			'donations' => $donations,
			'donate_url'=> $this->_modele()->adresse_paypal($campaign)
		]);
	}

	/**
	 * Les notifications des services de dons (m16, 2026-10-16) : …/donations/webhook/{kofi|helloasso|paypal}. Sans
	 * session : le service appelle de lui-même. Chacune se VÉRIFIE avant qu'un don ne s'enregistre — le jeton de Ko-fi,
	 * la commande relue par l'API d'HelloAsso, la notification confirmée par PayPal —, et un don ne s'enregistre
	 * qu'une fois. Une réponse 503 dit au service de réessayer plus tard (le nôtre n'a pas pu vérifier, ou enregistrer) ;
	 * une 403, que la notification n'est pas la nôtre ; une 429, qu'il en arrive trop pour rien.
	 */
	public function _webhook($service)
	{
		$modele  = $this->_modele();
		$service = (string) $service;
		$code    = 404;

		if ($modele instanceof \NF\Modules\Donations\Models\Donations && in_array($service, ['kofi', 'helloasso', 'paypal'], TRUE))
		{
			// Vérifier une notification appelle HelloAsso ou PayPal : un inconnu faisait travailler le site, et ces services en son
			// nom, autant qu'il voulait (audit du 2026-12-29). Ne compte que ce qui n'a rien donné ; le blocage est court, un vrai
			// service peut partager l'adresse d'un relais mal déclaré.
			$cle  = 'don-webhook:'.$service.':'.\NF\NeoFrag\Libraries\Rate_Limit::bloc_ip();
			$code = 429;

			if ($this->rate_limit->check($cle)['allowed'])
			{
				$brut = (string) file_get_contents('php://input', FALSE, NULL, 0, 65537);

				try
				{
					$utile = FALSE;
					$code  = strlen($brut) > 65536 ? 413 : match ($service)
					{
						'kofi'      => $this->_kofi($modele, $utile),
						'helloasso' => $this->_helloasso($modele, $brut, $utile),
						'paypal'    => $this->_paypal($modele, $brut, $utile),
					};
				}
				catch (\Throwable $e)
				{
					nf_journaliser_erreur('donations', 'notification '.$service.' non enregistrée, le service la renverra : '.$e->getMessage(), $e->getFile().':'.$e->getLine());
					$code  = 503;
					$utile = TRUE;
				}

				if (!$utile && $code !== 404)
				{
					$this->rate_limit->hit($cle, 30, 60, 120);
				}
			}
		}

		http_response_code($code);
		header('Content-Type: text/plain; charset=utf-8');
		echo $code === 200 ? 'ok' : 'refused';
		exit;
	}

	/** Un paiement vérifié qui n'a pas trouvé sa place : il ne laissait aucune trace. Jamais le nom ni l'adresse du payeur. */
	private function _sans_destination(string $service, array $don, string $pourquoi): void
	{
		nf_journaliser_erreur('donations', 'paiement '.$service.' '.$don['external_id'].' ('.$don['amount'].' '.$don['currency'].') reçu et non enregistré : '.$pourquoi);
	}

	private function _kofi(\NF\Modules\Donations\Models\Donations $modele, bool &$utile): int
	{
		$don = \NF\Modules\Donations\Lib\Fournisseurs::kofi($_POST, $modele->secret('nf_donations_kofi_token'));

		if ($don === FALSE)
		{
			return 403;
		}

		if ($don !== NULL)
		{
			if ($campagne = $modele->campagne_du_service('kofi'))
			{
				$utile = $modele->enregistrer_externe('kofi', $campagne, $don);
			}
			else
			{
				$this->_sans_destination('kofi', $don, 'aucune campagne n\'est reliée à Ko-fi');
			}
		}

		return 200;
	}

	/**
	 * HelloAsso : un don va à la campagne choisie ; une adhésion rend le payeur adhérent (module Paiements) si son
	 * adresse est celle d'un membre — une seule fois par commande, comme un paiement en ligne. Sinon l'administration
	 * l'attribue. Un paiement rendu ou contesté se relit de même, et le don ne compte plus.
	 *
	 * couplage(payments): facultatif — `module('payments')` rend NULL sans le module, et l'adhésion n'est pas accordée.
	 */
	private function _helloasso(\NF\Modules\Donations\Models\Donations $modele, string $brut, bool &$utile): int
	{
		if ((string) $this->config->nf_donations_helloasso_client_id === '' || (string) $this->config->nf_donations_helloasso_secret === '')
		{
			return 404;
		}

		$notification = json_decode($brut, TRUE);
		$notification = is_array($notification) ? $notification : [];
		$numero       = \NF\Modules\Donations\Lib\Fournisseurs::helloasso_numero($notification);

		if ($numero === NULL)
		{
			return 200; // un autre événement (un formulaire publié, un paiement seul) : rien à enregistrer
		}

		$paiements = $this->module('payments');
		$paiements = $paiements instanceof \NF\Modules\Payments\Payments ? $paiements : NULL;
		$evenement = 'helloasso:'.$numero;

		// Une contestation gagnée se réannonce comme un paiement reçu : le don, qui ne comptait plus, compte de nouveau.
		// Pas celui que l'association a mis elle-même à « Remboursé » : l'échéance suivante le faisait recompter.
		$etait_rendu = !$this->db->from('nf_donations')->where('source', 'helloasso')->where('external_id', $numero)->where('status', 'refunded')->where('provider_refund', TRUE)->empty()
			|| ($paiements !== NULL && !$this->db->from('nf_payments')->where('event_id', $evenement)->where('status', ['refunded', 'disputed'])->empty());
		$connue      = $modele->deja_enregistre('helloasso', $numero) || ($paiements !== NULL && !$this->db->from('nf_payments')->where('event_id', $evenement)->empty());

		// Déjà connue : inutile de redemander la commande à HelloAsso.
		if ($connue && !$etait_rendu && !\NF\Modules\Donations\Lib\Fournisseurs::helloasso_rendu($notification))
		{
			return 200;
		}

		$commande = $modele->helloasso_commande($numero);

		if ($commande === NULL)
		{
			return 503;
		}

		if ($commande === FALSE)
		{
			return 403;
		}

		$don = \NF\Modules\Donations\Lib\Fournisseurs::helloasso($commande);

		if ($don === NULL || $don['external_id'] !== $numero)
		{
			return 200;
		}

		if ($don['rendu'])
		{
			$don['type'] === 'don' ? $modele->marquer_rendu('helloasso', $numero) : $paiements?->signaler('event_id', $evenement, $don['conteste'] ? 'disputed' : 'refunded');

			return 200;
		}

		// Une échéance sur plusieurs : le reste est gardé, et le montant se corrige à la main, comme pour PayPal. Aussi quand la
		// commande, tout entière rendue jusque-là, se remet à compter : son montant revient entier.
		if ($connue && $don['en_partie'])
		{
			nf_journaliser_erreur('donations', 'commande helloasso '.$numero.' remboursée ou contestée en partie : ce qu\'elle a donné est à corriger dans l\'administration');
		}

		if ($etait_rendu)
		{
			$don['type'] === 'don' ? $modele->marquer_rendu('helloasso', $numero, FALSE) : $paiements?->retablir('event_id', $evenement);

			return 200;
		}

		if ($connue)
		{
			return 200;
		}

		// La notification n'est pas signée : qui connaît le numéro de sa vieille commande se faisait offrir une année d'adhésion
		// (audit du 2026-12-29). Seules comptent les commandes passées depuis que le service est relié.
		if ($don['date'] === 0 || $don['date'] < $modele->helloasso_depuis())
		{
			$this->_sans_destination('helloasso', $don, $don['date'] === 0 ? 'la commande ne dit pas sa date' : 'elle date d\'avant la liaison avec HelloAsso');

			return 200;
		}

		if ($don['type'] === 'don')
		{
			if ($campagne = $modele->campagne_du_service('helloasso'))
			{
				$utile = $modele->enregistrer_externe('helloasso', $campagne, $don);
			}
			else
			{
				$this->_sans_destination('helloasso', $don, 'aucune campagne n\'est reliée à HelloAsso');
			}
		}
		// Une durée réglée à 0 est un choix : pas d'adhésion sur le site.
		else if (($jours = (int) $this->config->nf_donations_helloasso_days) > 0)
		{
			$detail = ['amount_cents' => (int) round($don['amount'] * 100), 'currency' => $don['currency']];
			$membre = $don['email'] !== '' ? $this->db->select('id')->from('nf_user')->where('email', $don['email'])->where('deleted', '0')->row() : NULL;
			$utile  = $paiements !== NULL;

			if ($paiements === NULL)
			{
				$this->_sans_destination('helloasso', $don, 'une adhésion demande le module Paiements');
			}
			else if ($membre)
			{
				$paiements->fulfill($evenement, '', (int) $membre, 'adhesion', $jours, 'helloasso', $detail);
			}
			else
			{
				$paiements->mettre_de_cote($evenement, 'helloasso', 'adhesion', $jours, 'member', $detail);
			}
		}

		return 200;
	}

	private function _paypal(\NF\Modules\Donations\Models\Donations $modele, string $brut, bool &$utile): int
	{
		if (!$this->config->nf_donations_paypal_ipn)
		{
			return 404;
		}

		parse_str($brut, $champs);

		// Une notification de paiement porte toujours ces deux champs : sans eux, PayPal n'est pas dérangé.
		if (!is_string($champs['txn_id'] ?? NULL) || !is_string($champs['payment_status'] ?? NULL))
		{
			return 200;
		}

		if ($champs['payment_status'] === 'Completed' && $modele->deja_enregistre('paypal', $champs['txn_id']))
		{
			return 200;
		}

		$confirme = $modele->paypal_confirme($brut);

		if ($confirme === NULL)
		{
			return 503;
		}

		if (!$confirme)
		{
			return 403;
		}

		if ($rendu = \NF\Modules\Donations\Lib\Fournisseurs::paypal_rendu($champs))
		{
			$modele->marquer_rendu('paypal', $rendu['origine'], $rendu['rendu'], $rendu['rendu'] ? $rendu['montant'] : NULL);

			return 200;
		}

		$don = \NF\Modules\Donations\Lib\Fournisseurs::paypal($champs);

		if ($don === NULL)
		{
			return 200;
		}

		// La campagne que le bouton a nommée, si l'argent est bien allé à SON adresse ; sinon celle dont c'est l'adresse. Une
		// campagne sans adresse n'en reconnaît aucune.
		$est_la_sienne = fn (array $c): bool => ($adresse = mb_strtolower(trim((string) ($c['paypal_email'] ?: $this->config->nf_donations_paypal_email)))) !== '' && in_array($adresse, $don['destinataires'], TRUE);
		$campagne      = $don['campagne'] ? $modele->get_campaign($don['campagne']) : NULL;

		if (!$campagne || !$est_la_sienne($campagne))
		{
			$campagne = NULL;

			foreach ($modele->get_campaigns('active') as $c)
			{
				if ($est_la_sienne($c))
				{
					$campagne = $c;
					break;
				}
			}
		}

		if ($campagne)
		{
			$utile = $modele->enregistrer_externe('paypal', (int) $campagne['id'], $don);
		}
		else
		{
			$this->_sans_destination('paypal', $don, 'aucune campagne ne porte l\'adresse PayPal qui l\'a reçu');
		}

		return 200;
	}

	private function _modele(): \NF\Modules\Donations\Models\Donations
	{
		$modele = $this->model('donations');

		return $modele instanceof \NF\Modules\Donations\Models\Donations ? $modele : throw new \RuntimeException('Le modèle du module Dons est introuvable.');
	}
}
