<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * Paiements — page publique (packs), retours success/cancel, et webhook Stripe.
 */

namespace NF\Modules\Payments\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Index extends Controller_Module
{
	public function index()
	{
		$this->js('payments');

		$pay = $this->module('payments');
		$pay = $pay instanceof \NF\Modules\Payments\Payments ? $pay : NULL;

		// Un lot ne se montre que s'il peut se vendre : les points et le VIP demandent la Gamification, pas la cotisation.
		$packs = array_values(array_filter(
			(array) $this->db->select('*')->from('nf_payment_packs')->join_lang('nf_payment_packs_lang pl', 'pack_id', 'nf_payment_packs.id', NULL, 'LEFT')->where('active', 1)->where('units >', 0)->order_by('position', 'id')->get(FALSE),
			fn (array $p): bool => $pay !== NULL && (in_array($p['kind'], \NF\Modules\Payments\Payments::SANS_GAMIFICATION, TRUE) || $pay->gamification() !== NULL)
		));

		return $this->view('index', [
			'packs'    => $packs,
			'enabled'  => $pay !== NULL && $pay->vente_possible(),
			'logged'   => (bool)$this->user(),
			// L'adhésion du membre, s'il en a une en cours : son échéance.
			'adhesion' => $pay !== NULL && $this->user() ? $pay->adhesion_expire((int) $this->user->id) : NULL,
			// Le jeton des actions qui modifient, comme l'achat de la boutique (cf. Ajax::_checkout).
			// csrf: vérifié par modules/payments/controllers/ajax.php
			'jeton'   => $this->user() ? (string) $this->csrf_token() : ''
		]);
	}

	public function _success()
	{
		notify($this->lang('Paiement reçu ! Ton compte sera crédité sous peu.'));
		redirect('payments');
	}

	public function _cancel()
	{
		notify($this->lang('Paiement annulé.'), 'info');
		redirect('payments');
	}

	/**
	 * Webhook Stripe : vérifie la signature, puis crédite une fois. Pas d'auth (appel serveur Stripe).
	 *
	 * 200 : compris, Stripe clôt l'événement. 400 : la signature n'est pas la bonne. 503 : nous n'avons pas pu, Stripe
	 * le représente plus tard — répondre « ok » à un crédit raté le perdait (audit du 2026-12-29).
	 */
	public function _webhook()
	{
		$pay     = $this->module('payments');
		$payload = (string) file_get_contents('php://input');
		$sig     = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');

		if (!$pay instanceof \NF\Modules\Payments\Payments || !$pay->verify_signature($payload, $sig, $pay->secret('pay_stripe_webhook_secret')))
		{
			// Un secret mal recopié arrête tous les crédits : quelques lignes au journal le disent, pas une par requête d'inconnu.
			$essais = $this->rate_limit->hit('stripe-signature', 5, 3600, 3600);

			if ($sig !== '' && !$essais['locked'])
			{
				nf_journaliser_erreur('payments', 'notification Stripe refusée : signature invalide (le secret du webhook est-il le bon ?)');
			}

			$this->_repondre(400, 'invalid signature');
		}

		$event = json_decode($payload, TRUE);
		$type  = is_array($event) ? (string) ($event['type'] ?? '') : '';
		$objet = is_array($event) && is_array($event['data']['object'] ?? NULL) ? $event['data']['object'] : [];

		try
		{
			// Ne se crédite qu'un paiement ENCAISSÉ : une session « completed » d'un moyen à encaissement différé (prélèvement
			// SEPA, virement) arrive avec `payment_status = unpaid`, et le membre gardait son crédit si le prélèvement échouait
			// ensuite. Celle-là se crédite à `async_payment_succeeded`, sous un autre identifiant d'événement (audit du 2026-11-02).
			if (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], TRUE) && ($objet['payment_status'] ?? '') === 'paid')
			{
				$this->_encaisse($pay, (string) ($event['id'] ?? ''), $objet);
			}
			// Rendu en entier seulement : un geste partiel de l'association ne reprend rien.
			else if ($type === 'charge.refunded' && !empty($objet['refunded']))
			{
				$intention = (string) ($objet['payment_intent'] ?? '');
				$metadata  = is_array($objet['metadata'] ?? NULL) ? $objet['metadata'] : [];

				// Jamais crédité ici, mais ouvert par ce site (Stripe recopie sur le paiement ce que la session portait).
				if (!$pay->signaler('payment_intent', $intention, 'refunded') && !($pay->relier_ancien($intention) && $pay->signaler('payment_intent', $intention, 'refunded')) && $intention !== '' && is_string($site = $metadata['site'] ?? NULL) && ($site === $pay->repere_du_site() || $pay->ancien_repere($site)))
				{
					$pay->rendu_avant_credit($intention, (string) ($metadata['kind'] ?? ''), (int) ($metadata['units'] ?? 0));
					// Crédité entre les deux, par la notification du paiement traitée au même instant : la marque est venue trop tard.
					$pay->signaler('payment_intent', $intention, 'refunded');
				}
			}
			else if ($type === 'charge.dispute.created')
			{
				$intention = (string) ($objet['payment_intent'] ?? '');
				$pay->signaler('payment_intent', $intention, 'disputed') || ($pay->relier_ancien($intention) && $pay->signaler('payment_intent', $intention, 'disputed'));
			}
			// L'argent est gardé : contestation gagnée, ou simple demande de la banque restée sans suite.
			else if ($type === 'charge.dispute.closed' && in_array($objet['status'] ?? '', ['won', 'warning_closed'], TRUE))
			{
				$pay->retablir('payment_intent', (string) ($objet['payment_intent'] ?? ''), ['disputed']);
			}
		}
		catch (\Throwable $e)
		{
			nf_journaliser_erreur('payments', 'événement Stripe '.($event['id'] ?? '?').' non enregistré, Stripe le représentera : '.$e->getMessage(), $e->getFile().':'.$e->getLine());
			$this->_repondre(503, 'retry');
		}

		$this->_repondre(200, 'ok');
	}

	/** Une session de paiement encaissée : la nôtre se crédite, celle d'un autre outil du même compte Stripe se laisse. */
	private function _encaisse(\NF\Modules\Payments\Payments $pay, string $evenement, array $session): void
	{
		$metadata = is_array($session['metadata'] ?? NULL) ? $session['metadata'] : [];
		$kind     = (string) ($metadata['kind'] ?? '');
		$site     = (string) ($metadata['site'] ?? '');

		// Un lien de paiement de l'association, ou l'autre site relié au même compte Stripe : il créditait NOTRE membre de même
		// numéro. Une session ouverte avant la 1.2.59 ne porte pas de repère : elle se crédite comme avant.
		$detail = [
			'session_id'     => (string) ($session['id'] ?? ''),
			'payment_intent' => is_string($session['payment_intent'] ?? NULL) ? $session['payment_intent'] : NULL,
			'amount_cents'   => is_int($session['amount_total'] ?? NULL) ? $session['amount_total'] : NULL,
			'currency'       => is_string($session['currency'] ?? NULL) ? $session['currency'] : NULL,
		];
		$ailleurs = $site !== '' && $site !== $pay->repere_du_site();

		// Payé avant que le site ne change d'adresse : l'administration l'attribue (cf. Payments::ancien_repere()).
		if ($ailleurs && in_array($kind, ['points', 'vip', 'adhesion'], TRUE) && $pay->ancien_repere($site))
		{
			$pay->mettre_de_cote($evenement, 'stripe', $kind, (int) ($metadata['units'] ?? 0), 'site', $detail, (int) ($metadata['user_id'] ?? 0));

			return;
		}

		if (!in_array($kind, ['points', 'vip', 'adhesion'], TRUE) || $ailleurs)
		{
			error_log('[payments] paiement '.$evenement.' : il ne vient pas de ce site, rien à créditer');

			return;
		}

		// Gamification absente ou éteinte : rien pour créditer des points ou du VIP. Une réponse d'erreur, et Stripe représente
		// l'événement plus tard ; répondre « ok » l'aurait clos sans crédit. Une cotisation, elle, n'en a pas besoin.
		if (!$pay->gamification() && !in_array($kind, \NF\Modules\Payments\Payments::SANS_GAMIFICATION, TRUE))
		{
			error_log('[payments] paiement '.$evenement.' reçu sans module Gamification actif : non crédité, Stripe le représentera');
			http_response_code(503);
			echo 'gamification unavailable';
			exit;
		}

		$pay->fulfill($evenement, (string) ($session['id'] ?? ''), (int) ($metadata['user_id'] ?? 0), $kind, (int) ($metadata['units'] ?? 0), 'stripe', $detail);
	}

	private function _repondre(int $code, string $texte): never
	{
		http_response_code($code);
		header('Content-Type: text/plain; charset=utf-8');
		echo $texte;
		exit;
	}
}
