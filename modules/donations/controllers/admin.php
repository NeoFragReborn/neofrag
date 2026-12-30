<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Modules\Donations\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Admin extends Controller_Module
{
	public function index()
	{
		$this	->subtitle($this->lang('Campagnes'))
				->icon('fas fa-hand-holding-heart')
				->css('donations');


		$campaigns = array_map(fn (array $c): array => $this->_modele()->avec_total($c), $this->_modele()->get_campaigns());

		// Enveloppe partagee : meme carte, meme en-tete, meme etat vide que les 34 autres ecrans
		// d'administration. La vue ne rend plus que le tableau.
		$corps = $this->view('admin/index', [
			'campaigns' => $campaigns,
			'csrf'      => $this->csrf_token(),
			'vide'      => $this->admin_empty('fas fa-bullseye', $this->lang('Aucune campagne.'), $this->lang('Créez-en une pour commencer.')),
		]);

		return $this->admin_card('fas fa-bullseye', $this->lang('Campagnes de dons'), $corps,
			$campaigns ? count($campaigns).' '.$this->lang(count($campaigns) > 1 ? 'campagnes' : 'campagne') : '',
			$this->admin_create('admin/donations/new', $this->lang('Nouvelle campagne')))
			.$this->_services($campaigns);
	}

	/**
	 * Les services reliés (m16, 2026-10-16) : un don fait sur Ko-fi, HelloAsso, TipeeeStream ou par le bouton PayPal
	 * s'enregistre de lui-même dans la campagne choisie. Les clés se rangent chiffrées et ne se relisent pas : un champ
	 * vide garde celle qui est enregistrée.
	 */
	private function _services(array $campagnes): string
	{
		$choix  = [0 => $this->lang('Aucune — le service n’est pas relié')];

		foreach ($campagnes as $c)
		{
			$choix[(int) $c['id']] = $c['title'] ?: $c['name'];
		}

		$garde  = fn (string $reglage): string => $this->config->{$reglage} ? ' '.$this->lang('Une clé est enregistrée, chiffrée. Laissez vide pour la garder.') : '';
		// Les libellés arrivent traduits (`lang()` rend un objet qui s'écrit en texte) : les fermetures ne les typent pas.
		$secret = fn ($libelle, string $reglage, $aide): array => ['label' => $libelle, 'type' => 'password', 'value' => '', 'description' => $aide.$garde($reglage)];
		$coche  = fn (string $reglage, $libelle): array => ['type' => 'checkbox', 'checked' => ['on' => (bool) $this->config->{$reglage}], 'values' => ['on' => $libelle]];

		$form = $this->form()
			->add_rules([
				'kofi_token'          => $secret($this->lang('Ko-fi — jeton de vérification'), 'nf_donations_kofi_token', $this->lang('Sur Ko-fi : Plus → API → Webhooks. Adresse du webhook : %s ; le jeton est affiché sous « Advanced ».', '<code>'.$this->_modele()->adresse_webhook('kofi').'</code>')),
				'kofi_campaign'       => ['label' => $this->lang('Ko-fi — campagne'), 'type' => 'select', 'values' => $choix, 'value' => (int) $this->config->nf_donations_kofi_campaign],
				'helloasso_client_id' => ['label' => $this->lang('HelloAsso — identifiant du client'), 'value' => (string) $this->config->nf_donations_helloasso_client_id, 'description' => $this->lang('Dans l’espace de l’association : Mon compte → Intégrations et API. Adresse de notification à y donner : %s.', '<code>'.$this->_modele()->adresse_webhook('helloasso').'</code>')],
				'helloasso_secret'    => $secret($this->lang('HelloAsso — secret du client'), 'nf_donations_helloasso_secret', ''),
				'helloasso_sandbox'   => $coche('nf_donations_helloasso_sandbox', $this->lang('HelloAsso — bac à sable (essais)')),
				'helloasso_campaign'  => ['label' => $this->lang('HelloAsso — campagne des dons'), 'type' => 'select', 'values' => $choix, 'value' => (int) $this->config->nf_donations_helloasso_campaign],
				'helloasso_days'      => ['label' => $this->lang('HelloAsso — durée d’une adhésion (jours)'), 'type' => 'number', 'value' => (int) $this->config->nf_donations_helloasso_days, 'description' => $this->lang('Une adhésion payée sur HelloAsso rend adhérent sur le site le membre qui a la même adresse (module Paiements). 0 : pas d’adhésion.')],
				'tipeeestream_key'    => $secret($this->lang('TipeeeStream — clé d’API'), 'nf_donations_tipeeestream_key', $this->lang('Sur TipeeeStream : Paramètres → API. Les dons sont relevés par la tâche planifiée, à partir du jour où la clé est enregistrée.')),
				'tipeeestream_campaign' => ['label' => $this->lang('TipeeeStream — campagne'), 'type' => 'select', 'values' => $choix, 'value' => (int) $this->config->nf_donations_tipeeestream_campaign],
				'paypal_ipn'          => $coche('nf_donations_paypal_ipn', $this->lang('PayPal — enregistrer les dons d’eux-mêmes (notification instantanée)')),
				'paypal_sandbox'      => $coche('nf_donations_paypal_sandbox', $this->lang('PayPal — bac à sable (essais)')),
			])
			->add_submit($this->lang('Enregistrer'))
			->save();

		if ($form->is_valid($post))
		{
			foreach (['kofi_token' => 'nf_donations_kofi_token', 'helloasso_secret' => 'nf_donations_helloasso_secret', 'tipeeestream_key' => 'nf_donations_tipeeestream_key'] as $champ => $reglage)
			{
				if (trim((string) ($post[$champ] ?? '')) !== '')
				{
					// Relier TipeeeStream ne réimporte pas son historique : les dons comptent à partir d'aujourd'hui.
					if ($reglage === 'nf_donations_tipeeestream_key' && !$this->config->nf_donations_tipeeestream_key)
					{
						$this->config('nf_donations_tipeeestream_since', time(), 'int');
					}

					// HelloAsso de même : une commande passée avant la liaison n'accorde rien.
					if ($reglage === 'nf_donations_helloasso_secret' && !$this->config->nf_donations_helloasso_secret)
					{
						$this->config('nf_donations_helloasso_since', time(), 'int');
					}

					$this->config($reglage, $this->crypt->encrypt_secret(trim((string) $post[$champ])));
				}
			}

			// Une autre association, ou de nouveaux identifiants : ses commandes récentes comptent, pas son historique.
			$client = mb_substr(trim((string) ($post['helloasso_client_id'] ?? '')), 0, 100);

			if ($client !== '' && ($ancien = (string) $this->config->nf_donations_helloasso_client_id) !== '' && $client !== $ancien)
			{
				$this->config('nf_donations_helloasso_since', time() - \NF\Modules\Donations\Models\Donations::RECUL_HELLOASSO, 'int');
			}

			foreach (['kofi_campaign', 'helloasso_campaign', 'tipeeestream_campaign', 'helloasso_days'] as $champ)
			{
				$this->config('nf_donations_'.$champ, max(0, (int) ($post[$champ] ?? 0)), 'int');
			}

			$this	->config('nf_donations_helloasso_client_id', $client)
					->config('nf_donations_helloasso_sandbox', in_array('on', (array) ($post['helloasso_sandbox'] ?? []), TRUE), 'bool')
					->config('nf_donations_paypal_ipn', in_array('on', (array) ($post['paypal_ipn'] ?? []), TRUE), 'bool')
					->config('nf_donations_paypal_sandbox', in_array('on', (array) ($post['paypal_sandbox'] ?? []), TRUE), 'bool');

			notify($this->lang('Services reliés enregistrés'));
			redirect('admin/donations');
		}

		return $this->admin_card('fas fa-plug', $this->lang('Services reliés'), '<p class="text-muted">'.$this->lang('Un don fait sur l’un de ces services s’enregistre de lui-même dans la campagne choisie, une seule fois. Les donateurs n’y apparaissent pas publiquement, sauf ceux de Ko-fi et de TipeeeStream qui l’ont voulu ; le total, lui, compte tous les dons de la devise de la campagne, et dit les autres à côté.').'</p>'.$form->display());
	}

	public function _new()
	{
		return $this->_edit_form(NULL);
	}

	public function _edit($id)
	{
		return $this->_edit_form((int)$id);
	}

	private function _edit_form($id)
	{
		$campaign = $id ? $this->_modele()->get_campaign($id) : NULL;
		if ($id && !$campaign) { $this->error(404); return; }

		$langue = (string) $this->config->lang->info()->name;

		if ($campaign)
		{
			// Le texte TEL QU'IL EST ÉCRIT dans la langue de l'administration (vide si rien n'y est encore écrit).
			$campaign = array_merge($campaign, $this->_modele()->texte_dans((int)$campaign['id'], $langue));
		}

		$this	->subtitle($id ? $this->lang('Modifier la campagne') : $this->lang('Nouvelle campagne'))
				->icon('fas fa-bullseye')
				->css('donations');
		$this->breadcrumb($this->lang('Campagnes'), 'admin/donations');

		$form = $this->form()
			->add_rules([
				'name' => [
					'label' => $this->lang('Identifiant URL (slug)'),
					'value' => $campaign['name'] ?? '',
					'rules' => 'required',
					'description' => $this->lang('Visible dans l\'URL : /donations/<strong>identifiant</strong>. Lettres, chiffres, tirets uniquement.')
				],
				'title' => [
					'label' => $this->lang('Titre'),
					'value' => $campaign['title'] ?? '',
					'rules' => 'required',
					'description' => $this->lang('Écrit pour %s. Change la langue de l\'administration pour traduire cette campagne ; les autres langues gardent leur texte.', $this->config->lang->info()->title)
				],
				'description' => [
					'label' => $this->lang('Description'),
					'value' => $campaign['description'] ?? '',
					'type'  => 'textarea',
					'description' => $this->lang('Markdown ou HTML autorisé.')
				],
				'goal_amount' => [
					'label' => $this->lang('Objectif (montant)'),
					'value' => $campaign['goal_amount'] ?? '',
					'type'  => 'number',
					'step'  => '0.01',
					'rules' => 'required',
					'size'  => 'col-3'
				],
				'currency' => [
					'label' => $this->lang('Devise'),
					'value' => $campaign['currency'] ?? 'EUR',
					'type'  => 'select',
					'values'=> ['EUR' => 'EUR (€)', 'USD' => 'USD ($)', 'GBP' => 'GBP (£)', 'CAD' => 'CAD ($)', 'CHF' => 'CHF'],
					'size'  => 'col-3'
				],
				'paypal_email' => [
					'label' => $this->lang('Email PayPal'),
					'value' => $campaign['paypal_email'] ?? '',
					'type'  => 'email',
					'description' => $this->lang('L\'adresse PayPal qui recevra les dons. Si vide et bouton hosted absent, le bouton est désactivé.')
				],
				'paypal_button_id' => [
					'label' => $this->lang('Bouton PayPal hébergé (Hosted Button ID)'),
					'value' => $campaign['paypal_button_id'] ?? '',
					'description' => $this->lang('Optionnel. Si vous avez créé un bouton "Faire un don" sur PayPal Business, son ID est dans l\'URL : <code>hosted_button_id=<strong>XXXXXX</strong></code>. Prend la priorité sur l\'email.').' '.$this->lang('Pour que ses dons s\'enregistrent d\'eux-mêmes, règle dans PayPal l\'adresse de notification (IPN) %s, et remplis aussi l\'e-mail PayPal ci-dessus.', '<code>'.$this->_modele()->adresse_webhook('paypal').'</code>')
				],
				'deadline' => [
					'label' => $this->lang('Échéance (optionnel)'),
					'value' => $campaign['deadline'] ?? '',
					'type'  => 'date',
					'size'  => 'col-4'
				],
				'status' => [
					'label' => $this->lang('Statut'),
					'value' => $campaign['status'] ?? 'active',
					'type'  => 'select',
					'values'=> ['active' => $this->lang('Active'), 'paused' => $this->lang('En pause'), 'archived' => $this->lang('Archivée')],
					'size'  => 'col-3'
				]
			])
			->add_submit($this->lang('Enregistrer'))
			->save();

		if ($form->is_valid($post))
		{
			$post['name'] = preg_replace('/[^a-z0-9-]/', '-', strtolower($post['name']));
			$post['name'] = trim(preg_replace('/-+/', '-', $post['name']), '-');
			if ($post['name'] === '') $post['name'] = 'campagne-'.time();
			$post['name'] = $this->_modele()->nom_libre($post['name'], (int) $id);

			if (!$post['deadline']) $post['deadline'] = NULL;

			if ($this->_ensemble(fn () => $this->_modele()->save_campaign($post, $id, $langue)))
			{
				notify($this->lang($id ? 'Campagne modifiée' : 'Campagne créée'));
				redirect('admin/donations');
			}
		}

		return $this->admin_card('fas fa-pen',
			$id ? $this->lang('Modifier la campagne') : $this->lang('Nouvelle campagne'),
			$form->display());
	}

	public function _delete($id)
	{
		$this->check_csrf('admin/donations');

		$campaign = $this->_modele()->get_campaign((int)$id);
		if (!$campaign) { $this->error(404); return; }

		$this->_modele()->delete_campaign((int)$id);
		notify($this->lang('Campagne supprimée'));
		redirect('admin/donations');
	}

	public function _donations($id)
	{
		$campaign = $this->_modele()->get_campaign((int)$id);
		if (!$campaign) { $this->error(404); return; }

		$this	->subtitle($this->lang('Dons — %s', $campaign['title']))
				->icon('fas fa-list')
				->css('donations');
		$this->breadcrumb($this->lang('Campagnes'), 'admin/donations');
		$this->breadcrumb($campaign['title']);


		$donations = $this->_modele()->get_donations((int)$id, FALSE, FALSE);
		$campaign  = $this->_modele()->avec_total($campaign);

		$corps = $this->view('admin/donations', [
			'campaign'  => $campaign,
			'donations' => $donations,
			'csrf'      => $this->csrf_token(),
			'vide'      => $this->admin_empty('fas fa-list', $this->lang('Aucun don pour le moment.')),
		]);

		return $this->admin_card('fas fa-list', $campaign['title'], $corps,
			(int) $campaign['count'].' '.$this->lang($campaign['count'] > 1 ? 'dons' : 'don')
			.' · '.nf_texte($this->_modele()->montant($campaign['raised'], $campaign['currency']).($campaign['autres'] !== '' ? ' + '.$campaign['autres'] : '')),
			$this->admin_create('admin/donations/'.$id.'/donation/add', $this->lang('Ajouter un don')));
	}

	public function _donation_add($id)
	{
		return $this->_donation_form((int)$id, NULL);
	}

	public function _donation_edit($id)
	{
		$donation = $this->_modele()->get_donation((int)$id);
		if (!$donation) { $this->error(404); return; }
		return $this->_donation_form((int)$donation['campaign_id'], (int)$id);
	}

	private function _donation_form($campaign_id, $donation_id)
	{
		$campaign = $this->_modele()->get_campaign($campaign_id);
		if (!$campaign) { $this->error(404); return; }

		$donation = $donation_id ? $this->_modele()->get_donation($donation_id) : NULL;

		// La devise du don y est toujours : absente de la liste, un don de 5 000 yens s'enregistrait en 5 000 euros.
		$devises = array_unique(array_filter([$donation['currency'] ?? '', $campaign['currency'], 'EUR', 'USD', 'GBP', 'CAD', 'CHF']));

		$this	->subtitle($donation_id ? $this->lang('Modifier le don') : $this->lang('Ajouter un don'))
				->icon('fas fa-edit');
		$this->breadcrumb($this->lang('Campagnes'), 'admin/donations');
		$this->breadcrumb($campaign['title'], 'admin/donations/'.$campaign['id'].'/donations');

		// PayPal et HelloAsso disent eux-mêmes ce qu'ils ont rendu. Ko-fi et TipeeeStream n'en disent rien, et d'un don saisi à la
		// main, personne : l'association l'écrit ici.
		$rendu_ici     = $donation && !in_array($donation['source'], ['paypal', 'helloasso'], TRUE);
		$rendu_service = $donation && !$rendu_ici && $donation['status'] === 'completed' ? (float) $donation['refunded_amount'] : 0.0;

		$form = $this->form()
			->add_rules([
				'donor_name' => [
					'label' => $this->lang('Nom du donateur'),
					'value' => $donation['donor_name'] ?? '',
					'rules' => 'required'
				],
				'amount' => [
					'label' => $this->lang('Montant'),
					'value' => $donation['amount'] ?? '',
					'type'  => 'number',
					'step'  => '0.01',
					'rules' => 'required',
					'size'  => 'col-3'
				] + ($rendu_service > 0 ? ['description' => $this->lang('%s déjà remboursés par le service : le site les déduit lui-même. Garde ici le montant du don d\'origine.', number_format($rendu_service, 2).' '.nf_texte($donation['currency']))] : []),
				'currency' => [
					'label' => $this->lang('Devise'),
					'value' => $donation['currency'] ?? $campaign['currency'],
					'type'  => 'select',
					'values'=> array_combine($devises, $devises),
					'size'  => 'col-3'
				]
			] + ($rendu_ici ? [
				'refunded_amount' => [
					'label' => $this->lang('Montant remboursé'),
					'value' => $donation['refunded_amount'],
					'type'  => 'number',
					'step'  => '0.01',
					'size'  => 'col-3'
				]
			] : []) + [
				'message' => [
					'label' => $this->lang('Message'),
					'value' => $donation['message'] ?? '',
					'type'  => 'textarea'
				],
				'is_anonymous' => [
					'type'    => 'checkbox',
					'checked' => ['on' => !empty($donation['is_anonymous'])],
					'values'  => ['on' => $this->lang('Don anonyme (le nom n\'est pas affiché publiquement)')]
				],
				'is_public' => [
					'type'    => 'checkbox',
					'checked' => ['on' => $donation === NULL ? TRUE : !empty($donation['is_public'])],
					'values'  => ['on' => $this->lang('Afficher dans la liste publique')]
				],
				'status' => [
					'label' => $this->lang('Statut'),
					'value' => $donation['status'] ?? 'completed',
					'type'  => 'select',
					'values'=> ['pending' => $this->lang('En attente'), 'completed' => $this->lang('Validé'), 'refunded' => $this->lang('Remboursé')]
				]
			])
			->add_submit($this->lang('Enregistrer'))
			->save();

		$valide = $form->is_valid($post);

		if ($valide && ((float) $post['amount'] <= 0 || (float) $post['amount'] >= 100000000))
		{
			$form->error($this->lang('Un montant au-dessus de zéro.'), 'amount');
		}
		else if ($valide && $rendu_ici && ((float) $post['refunded_amount'] < 0 || (float) $post['refunded_amount'] > (float) $post['amount']))
		{
			$form->error($this->lang('Un montant remboursé entre zéro et le montant du don.'), 'refunded_amount');
		}
		else if ($valide && $rendu_service > 0 && $post['status'] === 'completed' && (float) $post['amount'] <= $rendu_service)
		{
			// Baissé jusqu'à ce qui a été rendu, le remboursement se déduisait deux fois et le don valait zéro.
			$form->error($this->lang('Le remboursement est déjà déduit : garde le montant du don d\'origine.'), 'amount');
		}
		else if ($valide)
		{
			$data = [
				'campaign_id'  => $campaign_id,
				'donor_name'   => $post['donor_name'],
				'amount'       => (float)$post['amount'],
				'currency'     => $post['currency'],
				'message'      => $post['message'],
				'is_anonymous' => in_array('on', (array)$post['is_anonymous']) ? 1 : 0,
				'is_public'    => in_array('on', (array)$post['is_public']) ? 1 : 0,
				'status'       => $post['status']
			];

			if ($donation)
			{
				$rendu = $this->_modele()->rendu_borne($data['amount'], (float) ($rendu_ici ? $post['refunded_amount'] : $donation['refunded_amount']));

				if ($rendu_ici)
				{
					$data['refunded_amount'] = $rendu['montant'];
				}

				if ($data['status'] === 'completed' && $rendu['tout'])
				{
					// Remis à « Validé », il compte de nouveau en entier ; tout rendu à l'instant, il est remboursé.
					if ($donation['status'] === 'refunded')
					{
						$data['refunded_amount'] = 0;
					}
					else if ($rendu_ici)
					{
						$data['status'] = 'refunded';
					}
				}
			}

			// Un don relevé chez un service le reste : corrigé, il se disait saisi à la main, le service ne le reconnaissait plus
			// et l'enregistrait une seconde fois (audit du 2026-12-29).
			if (!$donation_id)
			{
				$data['source'] = 'manual';
			}
			// Changé ici, l'état est celui de l'association : le service ne reviendra pas dessus.
			else if ($donation['status'] !== $data['status'])
			{
				$data['provider_refund'] = 0;
			}

			if ($this->_ensemble(fn () => $this->_modele()->save_donation($data, $donation_id)))
			{
				notify($this->lang($donation_id ? 'Don modifié' : 'Don ajouté'));
				redirect('admin/donations/'.$campaign_id.'/donations');
			}
		}

		return $this->admin_back('admin/donations/'.$campaign_id.'/donations', $this->lang('Donations')).$this->admin_card('fas fa-edit', $donation_id ? $this->lang('Modifier le don') : $this->lang('Ajouter un don'), $form->display());
	}

	public function _donation_delete($id)
	{
		$this->check_csrf('admin/donations');

		$donation = $this->_modele()->get_donation((int)$id);
		if (!$donation) { $this->error(404); return; }
		$cid = $donation['campaign_id'];
		$this->_modele()->delete_donation((int)$id);
		notify($this->lang('Don supprimé'));
		redirect('admin/donations/'.$cid.'/donations');
	}

	private function _modele(): \NF\Modules\Donations\Models\Donations
	{
		$modele = $this->model('donations');

		return $modele instanceof \NF\Modules\Donations\Models\Donations ? $modele : throw new \RuntimeException('Le modèle du module Dons est introuvable.');
	}
}
