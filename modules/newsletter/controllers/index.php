<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Modules\Newsletter\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Index extends Controller_Module
{
	public function index()
	{
		$this	->title($this->lang('Newsletter'))
				->icon('far fa-envelope')
				->breadcrumb()
				->form()
				->add_rules([
					'email' => [
						'label' => $this->lang('Adresse email'),
						'type'  => 'email',
						'rules' => 'required'
					]
				])
				->add_submit($this->lang('S\'inscrire'), 'fas fa-envelope-open-text');

		if ($this->form()->is_valid($post))
		{
			$this->_inscrire($post['email']);
			redirect('newsletter');
		}

		$body = '<p>'.$this->lang('Inscris-toi à la newsletter pour recevoir les actualités du site directement par email.').'</p>'.$this->form()->display();

		return $this->panel()->title($this->lang('Newsletter'), 'far fa-envelope')->body($body);
	}

	/**
	 * L'inscription envoyée par le widget « Newsletter ».
	 *
	 * Le widget postait `data[email]` sur la page `newsletter`, dont le formulaire lit ses champs sous
	 * son propre jeton (`Form::is_valid()` → `post($token)`) : l'adresse tapée était ignorée, et le
	 * visiteur arrivait devant un champ vide (relevé le 2026-10-04). Il poste désormais ici, avec le
	 * jeton de session que lui donne le module (`Newsletter::jeton_widget()`), et revient à sa page.
	 */
	public function _subscribe()
	{
		$module = $this->module('newsletter');
		$jeton  = post('_');

		if (strtolower((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'post' || !$module instanceof \NF\Modules\Newsletter\Newsletter
			|| !is_string($jeton) || !hash_equals($module->jeton_widget(), $jeton))
		{
			redirect('newsletter');
		}

		$this->_inscrire(post('email'));
		redirect_back('newsletter');
	}

	/** Inscrit l'adresse et dit au visiteur ce qu'il en est — même parcours pour la page et le widget. */
	private function _inscrire($saisie): void
	{
		/** @var \NF\Modules\Newsletter\Models\Newsletter $modele */
		$modele = $this->model('newsletter');

		// Le frein, par adresse IP et par adresse e-mail (Newsletter::FREIN) : sans lui, n'importe qui
		// pouvait faire envoyer par le site des e-mails de confirmation en masse, à des adresses de
		// son choix. Même mécanisme que le livre d'or.
		$frein = new \NF\NeoFrag\Libraries\Rate_Limit($this);
		$cles  = $modele::cles_du_frein(\NF\NeoFrag\Libraries\Rate_Limit::bloc_ip(), $modele::adresse($saisie));

		foreach ($cles as $cle)
		{
			$etat = $frein->check($cle);

			if (!$etat['allowed'])
			{
				notify($this->lang('Trop de demandes d\'inscription récentes. Réessaie dans %d minute(s).', (int) ceil($etat['retry_after'] / 60)), 'danger');
				return;
			}
		}

		foreach ($cles as $type => $cle)
		{
			[$essais, $fenetre, $blocage] = $modele::FREIN[$type];
			$frein->hit($cle, $essais, $fenetre, $blocage);
		}

		$resultat = $modele->inscrire($saisie, $this->user() ? (int) $this->user->id : NULL);

		if ($resultat['statut'] === 'invalide')
		{
			notify($this->lang('Cette adresse e-mail n\'est pas valide.'), 'danger');
			return;
		}

		$parti = $resultat['statut'] !== 'erreur';

		// Une demande déjà en attente reçoit son courriel une nouvelle fois : le premier a pu se perdre.
		if (in_array($resultat['statut'], ['nouveau', 'en_attente'], TRUE))
		{
			// Le lien est ABSOLU : il partait relatif (`/fr/newsletter/confirm/…`), qu'un client de
			// messagerie résout contre son propre domaine — le bouton « Confirmer mon inscription »
			// ne menait nulle part. Même règle que l'inscription des membres (`user.registration`).
			$parti = (bool) $this->email	->template('newsletter.confirmation', [
												'confirm_url' => absolute_url('newsletter/confirm/'.$resultat['jeton'])
											])
											->to($resultat['email'])
											->send();

			// Sans courriel, une demande NOUVELLE ne pourrait jamais être confirmée : elle se retire. Celle qui
			// attendait déjà reste : son premier courriel est peut-être arrivé.
			if (!$parti && $resultat['statut'] === 'nouveau')
			{
				$modele->annuler_inscription($resultat['jeton']);
			}
		}

		if (!$parti)
		{
			notify($this->lang('L\'e-mail de confirmation n\'a pas pu partir. Réessaie un peu plus tard.'), 'danger');
			return;
		}

		// La même réponse pour une adresse nouvelle, en attente ou déjà inscrite : sinon, le formulaire dit à
		// n'importe qui si une adresse est abonnée (cf. le mot de passe oublié).
		notify($this->lang('Si cette adresse n’est pas déjà inscrite, un e-mail de confirmation vient d’y partir : ouvre-le pour valider ton inscription. Regarde aussi dans les indésirables.'));
	}

	public function _confirm($sub)
	{
		$this->title($this->lang('Confirmation newsletter'))->icon('far fa-envelope')->breadcrumb();

		if ($sub['confirmed'])
		{
			$body = '<div class="alert alert-info">'.$this->lang('Email déjà confirmé. Tu es bien inscrit à la newsletter.').'</div>';
		}
		else
		{
			NeoFrag()->db	->where('id', $sub['id'])
							->update('nf_newsletter_subscribers', [
								'confirmed' => 1,
								'confirmed_at' => NeoFrag()->date()->sql()
							]);

			$body = '<div class="alert alert-success">'
				.'<i class="fas fa-check-circle"></i> '.$this->lang('Inscription confirmée ! Tu recevras les prochaines newsletters à <strong>%s</strong>.', nf_texte($sub['email']))
				.'</div>';
		}

		return $this->panel()->title($this->lang('Newsletter'), 'far fa-envelope')->body($body);
	}

	public function _unsubscribe($sub)
	{
		$this->title($this->lang('Désinscription'))->icon('far fa-envelope')->breadcrumb();

		NeoFrag()->db	->where('id', $sub['id'])
						->delete('nf_newsletter_subscribers');

		$body = '<div class="alert alert-success">'
			.'<i class="fas fa-check-circle"></i> '.$this->lang('Tu as bien été désinscrit de la newsletter. <strong>%s</strong> ne recevra plus de newsletters.', nf_texte($sub['email']))
			.'</div>';

		return $this->panel()->title($this->lang('Newsletter'), 'far fa-envelope')->body($body);
	}
}
