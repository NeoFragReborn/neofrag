<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * Paiements — admin : réglages Stripe (clés) + catalogue des packs.
 */

namespace NF\Modules\Payments\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Admin extends Controller_Module
{
	public function index()
	{
		$this->subtitle($this->lang('Stripe'))->icon('fas fa-credit-card');

		$pay     = $this->module('payments');
		$pay     = $pay instanceof \NF\Modules\Payments\Payments ? $pay : NULL;
		$adresse = $pay !== NULL ? $pay->adresse_webhook() : '';

		$form = $this->form()
			->add_rules([
				'enabled' => [
					'type'    => 'checkbox',
					'checked' => ['on' => $this->config->pay_stripe_enabled],
					'values'  => ['on' => $this->lang('Activer les paiements Stripe')]
				],
				'public' => ['label' => $this->lang('Clé publique (publishable)'), 'value' => $this->config->pay_stripe_public],
				// Les deux secrets ne se relisent plus (audit du 2026-10-09) : ils s'affichaient en clair dans la page, à qui
				// regardait l'écran ou le code de la page. Enregistrés chiffrés, comme le mot de passe SMTP ; vide = gardé.
				'secret' => [
					'label'       => $this->lang('Clé secrète'),
					'type'        => 'password',
					'value'       => '',
					'description' => $this->config->pay_stripe_secret ? $this->lang('Une clé est enregistrée, chiffrée. Laissez vide pour la garder.') : '',
				],
				'webhook_secret' => [
					'label'       => $this->lang('Secret de signature du webhook'),
					'type'        => 'password',
					'value'       => '',
					'description' => $this->lang('Dans Stripe, crée un webhook sur <code>%s</code> pour les événements <code>checkout.session.completed</code>, <code>checkout.session.async_payment_succeeded</code>, <code>charge.refunded</code>, <code>charge.dispute.created</code> et <code>charge.dispute.closed</code>, et colle ici son secret de signature.', $adresse)
						.($this->config->pay_stripe_webhook_secret ? ' '.$this->lang('Une clé est enregistrée, chiffrée. Laissez vide pour la garder.') : ''),
				],
			])
			->add_submit($this->lang('Enregistrer'))
			->save();

		if ($form->is_valid($post))
		{
			$this	->config('pay_stripe_enabled',        in_array('on', (array)$post['enabled']), 'bool')
					->config('pay_stripe_public',         $post['public']);

			// Un secret ne se réécrit que s'il est saisi (le formulaire rend NULL pour un champ vide).
			foreach (['secret' => 'pay_stripe_secret', 'webhook_secret' => 'pay_stripe_webhook_secret'] as $champ => $reglage)
			{
				if (trim((string) ($post[$champ] ?? '')) !== '')
				{
					$this->config($reglage, $this->crypt->encrypt_secret(trim((string) $post[$champ])));
				}
			}

			notify($this->lang('Réglages Stripe enregistrés'));
			redirect('admin/payments');
		}

		$packs = $this->db->select('*')->from('nf_payment_packs')->join_lang('nf_payment_packs_lang pl', 'pack_id', 'nf_payment_packs.id', NULL, 'LEFT')->order_by('position', 'id')->get(FALSE);

		$rows = '';
		foreach ($packs as $p)
		{
			$rows .= '<tr>'
				.'<td>'.nf_texte($p['label']).'</td>'
				.'<td>'.match ($p['kind']) { 'vip' => $this->lang('VIP (%d j)', (int)$p['units']), 'adhesion' => $this->lang('Adhésion (%d j)', (int)$p['units']), default => $this->lang('%d points', (int)$p['units']) }.'</td>'
				.'<td class="text-end">'.number_format((int)$p['price_cents'] / 100, 2).' '.strtoupper($p['currency']).'</td>'
				.'<td class="text-center">'.(!empty($p['active']) ? '<span class="badge text-bg-success">'.$this->lang('Actif').'</span>' : '<span class="badge text-bg-secondary">'.$this->lang('Inactif').'</span>').'</td>'
				.'<td class="text-end">'
					.'<a class="btn btn-sm btn-outline-secondary" href="'.url('admin/payments/packs/edit/'.(int)$p['id']).'"><i class="fas fa-pen"></i></a> '
					.'<a class="btn btn-sm btn-outline-danger" href="'.$this->csrf_url('admin/payments/packs/delete/'.(int)$p['id']).'" data-confirm="'.nf_texte($this->lang('Supprimer ce pack ?')).'"><i class="far fa-trash-alt"></i></a>'
				.'</td>'
				.'</tr>';
		}

		$packs_body = $packs
			? '<div class="table-responsive"><table class="table table-hover"><thead><tr><th>'.$this->lang('Pack').'</th><th>'.$this->lang('Contenu').'</th><th class="text-end">'.$this->lang('Prix').'</th><th class="text-center">'.$this->lang('Statut').'</th><th></th></tr></thead><tbody>'.$rows.'</tbody></table></div>'
			: $this->admin_empty('fas fa-box', $this->lang('Aucun pack.'));

		// Sans Gamification, rien ne crédite des points ni du VIP : ces lots-là ne se vendent pas (Payments::vente_possible),
		// et l'administrateur doit savoir pourquoi la page publique ne les montre pas. Les cotisations, elles, se vendent.
		$alerte = $pay !== NULL && !$pay->gamification()
			? '<div class="alert alert-warning">'.icon('fas fa-exclamation-triangle').' '.$this->lang('Les points et le VIP vendus ici sont crédités par le module Gamification, absent ou désactivé : ces lots restent fermés tant qu\'il n\'est pas installé et activé. Les cotisations, elles, se vendent sans lui.').'</div>'
			: '';

		// Allumé sans un de ses deux secrets, rien ne se vend : le dire ici, la page publique ne montre que « Indisponible ».
		if ($pay !== NULL && $this->config->pay_stripe_enabled && !$pay->is_configured())
		{
			$alerte .= '<div class="alert alert-warning">'.icon('fas fa-exclamation-triangle').' '.$this->lang('Les ventes sont fermées : il faut la clé secrète ET le secret de signature du webhook. Sans le second, un membre paierait sans rien recevoir.').'</div>';
		}

		return $alerte
			.($pay !== NULL ? $this->_a_verifier($pay) : '')
			.$this->admin_card('fas fa-credit-card', $this->lang('Réglages Stripe'), $form->display())
			.$this->admin_card('fas fa-box', $this->lang('Packs'), $packs_body, '', $this->admin_create('admin/payments/packs/new', $this->lang('Nouveau pack')))
			.($pay !== NULL ? $this->_adherents($pay) : '');
	}

	/** D'où vient un paiement ou une adhésion, écrit pour le trésorier. */
	private function _origine(string $source): string
	{
		return match ($source) { 'stripe' => 'Stripe', 'helloasso' => 'HelloAsso', 'admin' => (string) $this->lang('Enregistrée à la main'), default => $source };
	}

	/**
	 * Les paiements que le site n'a pas su créditer seul, et ceux que l'on a rendus ou que le payeur conteste. La carte
	 * n'est là que s'il y en a.
	 */
	private function _a_verifier(\NF\Modules\Payments\Payments $pay): string
	{
		if (!($liste = $pay->a_verifier()))
		{
			return '';
		}

		$jeton = $this->csrf_token();
		$corps = '';

		foreach ($liste as $p)
		{
			$id      = (int) $p['id'];
			$contenu = match ($p['kind']) { 'vip' => $this->lang('VIP (%d j)', (int) $p['units']), 'adhesion' => $this->lang('Adhésion (%d j)', (int) $p['units']), default => $this->lang('%d points', (int) $p['units']) };
			$raison  = match (TRUE) {
				$p['status'] === 'refunded' => $this->lang('Remboursé'),
				$p['status'] === 'disputed' => $this->lang('Contesté par le payeur'),
				$p['status'] === 'partial'  => $this->lang('Une échéance a été remboursée ou contestée'),
				$p['reason'] === 'units'    => $this->lang('Payé, mais le lot ne contenait rien'),
				$p['reason'] === 'won'      => $this->lang('Contestation gagnée : les jours retirés sont à rendre'),
				$p['reason'] === 'site'     => $this->lang('Payé sous une ancienne adresse du site'),
				default                     => $this->lang('Payé, mais aucun membre ne correspond'),
			};
			$geste = '';

			if ($p['status'] === 'to_review')
			{
				$geste = '<form method="post" action="'.url('admin/payments/review/assign/'.$id).'" class="d-flex flex-wrap gap-1 justify-content-end">'
					.'<input type="hidden" name="_" value="'.$jeton.'">'
					.'<input type="text" name="username" class="form-control form-control-sm w-auto" size="14" maxlength="100" value="'.nf_texte($p['username'] ?? '').'" required aria-label="'.nf_texte($this->lang('Pseudo du membre')).'" placeholder="'.nf_texte($this->lang('Pseudo du membre')).'">'
					.'<input type="number" name="units" class="form-control form-control-sm w-auto" min="1" max="1000000" value="'.max(1, (int) $p['units']).'" required aria-label="'.nf_texte($this->lang('Quantité')).'">'
					.'<button type="submit" class="btn btn-sm btn-primary">'.$this->lang('Créditer').'</button></form>';
			}
			else if ($p['kind'] === 'adhesion' && $p['username'] && $p['withdrawn_at'] === NULL)
			{
				$geste = '<a class="btn btn-sm btn-outline-danger" href="'.$this->csrf_url('admin/payments/review/withdraw/'.$id).'" data-confirm="'.nf_texte($this->lang('Retirer de son adhésion ce qui reste de ces jours ?')).'">'.$this->lang('Retirer les jours').'</a>';
			}

			$corps .= '<tr>'
				.'<td>'.nf_date($p['created_at']).'<br><small class="text-muted">'.nf_texte($this->_origine((string) $p['source'])).' <code>'.nf_texte($p['event_id']).'</code></small></td>'
				.'<td>'.$raison.($p['username'] ? '<br><small class="text-muted">'.nf_texte($p['username']).'</small>' : '').'</td>'
				.'<td>'.$contenu.($p['amount_cents'] !== NULL ? '<br><small class="text-muted">'.number_format((int) $p['amount_cents'] / 100, 2).' '.nf_texte(strtoupper((string) $p['currency'])).'</small>' : '')
					.($p['status'] === 'partial' && (int) $p['refunded_cents'] > 0 ? '<br><small class="text-danger">'.$this->lang('dont %s remboursés', number_format((int) $p['refunded_cents'] / 100, 2).' '.nf_texte(strtoupper((string) $p['currency']))).'</small>' : '').'</td>'
				.'<td class="text-end">'.$geste.' <a class="btn btn-sm btn-outline-secondary mt-1" href="'.$this->csrf_url('admin/payments/review/close/'.$id).'">'.$this->lang('Classer').'</a></td>'
				.'</tr>';
		}

		return $this->admin_card('fas fa-exclamation-circle', $this->lang('Paiements à vérifier'),
			'<p class="text-muted">'.$this->lang('Le site a été prévenu de ces paiements et ne peut pas les régler seul. « Classer » les retire de cette liste sans rien changer.').'</p>'
			.'<div class="table-responsive"><table class="table table-hover"><thead><tr><th>'.$this->lang('Reçu le').'</th><th>'.$this->lang('Raison').'</th><th>'.$this->lang('Contenu').'</th><th></th></tr></thead><tbody>'.$corps.'</tbody></table></div>',
			(string) count($liste));
	}

	public function _review_assign($id)
	{
		$this->exiger_post();
		$this->check_csrf('admin/payments');

		$pay    = $this->module('payments');
		$membre = \NF\Modules\User\User::membre_par_pseudo((string) ($_POST['username'] ?? ''));
		$units  = (int) ($_POST['units'] ?? 0);

		if (!$membre)
		{
			notify($this->lang('Aucun membre ne porte ce pseudo.'), 'danger');
		}
		else if ($pay instanceof \NF\Modules\Payments\Payments && $units <= 1000000 && $pay->attribuer((int) $id, (int) $membre, $units))
		{
			notify($this->lang('Paiement crédité.'));
		}
		else
		{
			notify($this->lang('Ce paiement ne peut pas être crédité : déjà attribué, ou le module Gamification manque.'), 'danger');
		}

		redirect('admin/payments');
	}

	public function _review_withdraw($id)
	{
		$this->check_csrf('admin/payments');

		$retrait = ($pay = $this->module('payments')) instanceof \NF\Modules\Payments\Payments ? $pay->reprendre_adhesion((int) $id) : NULL;

		if ($retrait !== NULL)
		{
			notify($retrait > 0 ? $this->lang('Jours retirés de l\'adhésion.') : $this->lang('La période payée est déjà écoulée : aucun jour à retirer.'));
		}

		redirect('admin/payments');
	}

	public function _review_close($id)
	{
		$this->check_csrf('admin/payments');

		if (($pay = $this->module('payments')) instanceof \NF\Modules\Payments\Payments)
		{
			$pay->classer((int) $id);
			notify($this->lang('Paiement classé.'));
		}

		redirect('admin/payments');
	}

	/**
	 * Les adhérents : les adhésions en cours, et une cotisation payée autrement qu'en ligne (espèces, chèque,
	 * virement) à enregistrer — elle prolonge l'adhésion comme un paiement en ligne.
	 */
	private function _adherents(\NF\Modules\Payments\Payments $pay): string
	{
		$jeton = $this->csrf_token();
		$liste = $pay->adherents();

		$corps = $liste
			? '<div class="table-responsive"><table class="table table-hover"><thead><tr><th>'.$this->lang('Membre').'</th><th>'.$this->lang('Jusqu\'au').'</th><th>'.$this->lang('Origine').'</th><th></th></tr></thead><tbody>'
				.implode('', array_map(fn (array $a): string => '<tr>'
					.'<td>'.nf_texte($a['username']).'</td>'
					.'<td>'.nf_date($a['expires_at']).'</td>'
					.'<td><span class="badge text-bg-secondary">'.nf_texte($this->_origine((string) $a['source'])).'</span></td>'
					.'<td class="text-end"><a class="btn btn-sm btn-outline-danger" href="'.$this->csrf_url('admin/payments/adhesions/end/'.(int)$a['user_id']).'" data-confirm="'.nf_texte($this->lang('Mettre fin à cette adhésion maintenant ?')).'" title="'.nf_texte($this->lang('Mettre fin à l\'adhésion')).'"><i class="fas fa-user-slash"></i></a></td>'
					.'</tr>', $liste))
				.'</tbody></table></div>'
			: $this->admin_empty('fas fa-id-card', $this->lang('Aucun adhérent pour le moment.'), $this->lang('Un lot « Adhésion » vendu en ligne, ou une cotisation enregistrée ci-dessous, rend un membre adhérent pour une durée. Le rôle « Adhérent » lui ouvre ce que tu lui ouvres.'));

		$formulaire = '<form method="post" action="'.url('admin/payments/adhesions/add').'" class="row g-2 align-items-end mt-2">'
			.'<input type="hidden" name="_" value="'.$jeton.'">'
			.'<div class="col-12 col-md-5"><label class="form-label">'.$this->lang('Pseudo du membre').'</label><input type="text" name="username" class="form-control form-control-sm" required maxlength="100"></div>'
			.'<div class="col-6 col-md-3"><label class="form-label">'.$this->lang('Durée (jours)').'</label><input type="number" name="days" class="form-control form-control-sm" min="1" max="3660" value="365" required></div>'
			.'<div class="col-6 col-md-4"><button type="submit" class="btn btn-sm btn-primary w-100"><i class="fas fa-plus"></i> '.$this->lang('Enregistrer une cotisation').'</button></div>'
			.'</form>';

		return $this->admin_card('fas fa-id-card', $this->lang('Adhérents'), $corps.$formulaire, $this->lang('%d adhérent|%d adhérents', count($liste), count($liste)));
	}

	public function _adhesion_add()
	{
		$this->exiger_post();
		$this->check_csrf('admin/payments');

		$pay  = $this->module('payments');
		$jours = (int) ($_POST['days'] ?? 0);
		$membre = \NF\Modules\User\User::membre_par_pseudo((string) ($_POST['username'] ?? ''));

		if ($pay instanceof \NF\Modules\Payments\Payments && $membre && $jours >= 1 && $jours <= 3660)
		{
			$pay->accorder_adhesion((int) $membre, $jours, 'admin');
			notify($this->lang('Cotisation enregistrée.'));
		}
		else
		{
			notify($membre ? $this->lang('Une durée entre 1 et 3 660 jours.') : $this->lang('Aucun membre ne porte ce pseudo.'), 'danger');
		}

		redirect('admin/payments');
	}

	public function _adhesion_end($id)
	{
		$this->check_csrf('admin/payments');

		if (($pay = $this->module('payments')) instanceof \NF\Modules\Payments\Payments)
		{
			$pay->mettre_fin_adhesion((int) $id);
			notify($this->lang('Adhésion terminée.'));
		}

		redirect('admin/payments');
	}

	public function _pack_new()
	{
		return $this->_pack_form(NULL);
	}

	public function _pack_edit($id)
	{
		return $this->_pack_form((int)$id);
	}

	private function _pack_form($id)
	{
		$pack = $id ? $this->db->select('*')->from('nf_payment_packs')->where('id', $id)->row(FALSE) : NULL;

		if ($id && !$pack)
		{
			$this->error(404);
			return;
		}

		$langue = (string) $this->config->lang->info()->name;

		if ($pack)
		{
			// Le libellé TEL QU'IL EST ÉCRIT dans la langue de l'administration, vide si rien n'y est encore écrit
			// (m32, 2026-10-15) : on traduit un pack en changeant de langue.
			$libelle       = $this->db->select('label')->from('nf_payment_packs_lang')->where('pack_id', $id)->where('lang', $langue)->row();
			$pack['label'] = is_string($libelle) ? $libelle : '';
		}

		$this->subtitle($id ? $this->lang('Modifier le pack') : $this->lang('Nouveau pack'))->icon('fas fa-box');
		$this->breadcrumb($this->lang('Paiements'), 'admin/payments');

		$form = $this->form()
			->add_rules([
				'label'       => ['label' => $this->lang('Libellé'),  'value' => $pack['label'] ?? '',        'rules' => 'required',
				                  'description' => $this->lang('Écrit pour %s. Change la langue de l\'administration pour traduire ce pack ; les autres langues gardent leur texte.', $this->config->lang->info()->title)],
				'kind'        => ['label' => $this->lang('Type'),     'value' => $pack['kind'] ?? 'points',   'type'  => 'select', 'values' => ['points' => $this->lang('Points'), 'vip' => $this->lang('VIP (jours)'), 'adhesion' => $this->lang('Adhésion (jours)')]],
				'units'       => ['label' => $this->lang('Quantité (points, ou jours de VIP ou d\'adhésion)'), 'value' => $pack['units'] ?? 1, 'type' => 'number', 'rules' => 'required', 'size' => 'col-3'],
				'price_cents' => ['label' => $this->lang('Prix (centimes)'), 'value' => $pack['price_cents'] ?? 500, 'type' => 'number', 'rules' => 'required', 'size' => 'col-3', 'description' => $this->lang('Ex. 499 = 4,99')],
				'currency'    => ['label' => $this->lang('Devise'),   'value' => $pack['currency'] ?? 'eur',  'type'  => 'select', 'values' => ['eur' => 'EUR', 'usd' => 'USD', 'gbp' => 'GBP', 'cad' => 'CAD', 'chf' => 'CHF'], 'size' => 'col-3'],
				'position'    => ['label' => $this->lang('Position'), 'value' => $pack['position'] ?? 0,      'type'  => 'number', 'size' => 'col-3'],
				'active'      => ['type' => 'checkbox', 'checked' => ['on' => $pack === NULL ? TRUE : !empty($pack['active'])], 'values' => ['on' => $this->lang('Actif')]],
			])
			->add_submit($this->lang('Enregistrer'))
			->save();

		$minimum = \NF\Modules\Payments\Payments::PRIX_MINIMUM;
		$valide  = $form->is_valid($post);

		if ($valide && (int) $post['units'] < 1)
		{
			$form->error($this->lang('Au moins 1 : un lot vide se paierait sans rien donner.'), 'units');
		}
		else if ($valide && (int) $post['price_cents'] < $minimum)
		{
			$form->error($this->lang('Au moins %d centimes : Stripe refuse un prix plus bas.', $minimum), 'price_cents');
		}
		else if ($valide)
		{
			$data = [
				'kind'        => in_array($post['kind'], ['vip', 'adhesion'], TRUE) ? $post['kind'] : 'points',
				'units'       => (int)$post['units'],
				'price_cents' => (int)$post['price_cents'],
				'currency'    => strtolower($post['currency']),
				'position'    => (int)$post['position'],
				'active'      => in_array('on', (array)$post['active']) ? 1 : 0,
			];

			if ($id)
			{
				$this->db->where('id', $id)->update('nf_payment_packs', $data);
			}
			else
			{
				$id = (int) $this->db->insert('nf_payment_packs', $data);
			}

			// `ecrire_lang` CRÉE la ligne quand elle manque (leçon de m30).
			$this->db->ecrire_lang('nf_payment_packs_lang', ['pack_id' => $id, 'lang' => $langue], ['label' => $post['label']]);

			notify($this->lang($id ? 'Pack modifié' : 'Pack créé'));
			redirect('admin/payments');
		}

		return $this->admin_card('fas fa-box', $id ? $this->lang('Modifier le pack') : $this->lang('Nouveau pack'), $form->display());
	}

	public function _pack_delete($id)
	{
		$this->check_csrf('admin/payments');

		$this->db->where('id', (int)$id)->delete('nf_payment_packs');
		notify($this->lang('Pack supprimé'));
		redirect('admin/payments');
	}
}
