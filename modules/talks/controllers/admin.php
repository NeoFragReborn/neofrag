<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Talks\Controllers;

use NF\NeoFrag\Erreur_SQL;
use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Admin extends Controller_Module
{
	public function index($talks)
	{
		$this	->table()
				->add_columns([
					[
						'title'   => $this->lang('Discussion'),
						'content' => function($data){
							return $data['name'];
						},
						'sort'    => function($data){
							return $data['name'];
						},
						'search'  => function($data){
							return $data['name'];
						}
					],
					[
						'content' => [
							function($data){
								// Le salon de l'équipe est aux administrateurs, quels que soient les droits ; et rien dans l'administration
								// n'en recréerait un, s'il était supprimé.
								return $data['audience'] === 'staff' ? '' : $this->button_access($data['talk_id'], 'talk');
							},
							function($data){
								return $this->button_update('admin/talks/'.$data['talk_id'].'/'.url_title($data['name']));
							},
							function($data){
								return $data['audience'] === 'staff' ? '' : $this->button_delete('admin/talks/delete/'.$data['talk_id'].'/'.url_title($data['name']));
							}
						],
						'size'    => TRUE
					]
				])
				->data($talks)
				->no_data($this->lang('Il n\'y a pas encore de discussion'));

		$actions = '<a class="btn btn-sm btn-primary" href="'.url('admin/talks/add').'">'.icon('fas fa-plus').' '.$this->lang('Créer').'</a>';

		// Les pièces jointes orphelines (ligne 0.36), montrées puis effacées sur demande — seulement celles qui le sont
		// encore. Elles viennent de conversations privées : leur nom d'origine n'est pas montré.
		if (!empty($_POST['purger_orphelins']) && is_array($_POST['purger_orphelins']))
		{
			notify($this->lang('%d fichier(s) orphelin(s) effacé(s).', nf_effacer_orphelins('talks', 'nf_talks_attachments', array_map('strval', $_POST['purger_orphelins']))));
			refresh();
		}

		$orphelins = nf_fichiers_orphelins('talks', 'nf_talks_attachments');

		return $this->admin_card('far fa-comment', $this->lang('Liste des discussions'), $this->table()->display(), '', $actions)
			.($orphelins ? $this->admin_card('fas fa-paperclip', $this->lang('Pièces jointes orphelines'), $this->view('admin/orphelins', ['orphelins' => $orphelins])) : '');
		// Note privacy : seuls les salons publics sont listés ici. Les conversations privées
		// (direct/group) sont volontairement masquées du panel admin. Un message se signale par la
		// modération (Modération → Signalements) ; l'ancienne page qui lisait le journal d'audit est
		// retirée (2026-10-09).
	}


	public function add()
	{
		$this	->subtitle($this->lang('Ajouter une discussion'))
				->form()
				->add_rules('talks')
				->add_submit($this->lang('Ajouter'), 'fas fa-plus')
				->add_back('admin/talks');

		if ($this->form()->is_valid($post) && $this->_enregistre(fn () => $this->model()->add_talk($post['title'], $post['description'] ?? '')))
		{
			notify($this->lang('Discussion ajoutée avec succès'));

			redirect_back('admin/talks');
		}

		return $this->admin_card('far fa-comment', $this->lang('Ajouter une discussion'), $this->form()->display());
	}

	public function _edit($talk_id, $title)
	{
		// L'en-tête montre le nom LU ; le formulaire, le texte TEL QU'IL EST ÉCRIT dans la langue de l'administration
		// (vide si rien n'y est écrit) : on traduit un salon en changeant de langue (m32, 2026-10-15).
		$ecrit = $this->model()->texte_dans((int) $talk_id, (string) $this->config->lang->info()->name);

		$this	->subtitle($title)
				->form()
				->add_rules('talks', [
					'title'       => $ecrit['name'],
					'description' => $ecrit['description']
				])
				->add_submit($this->lang('Enregistrer'))
				->add_back('admin/talks');

		if ($this->form()->is_valid($post) && $this->_enregistre(fn () => $this->model()->edit_talk($talk_id, $post['title'], $post['description'] ?? '')))
		{
			notify($this->lang('Discussion éditée avec succès'));

			redirect_back('admin/talks');
		}

		return $this->admin_card('far fa-comment', $this->lang('Édition de la discussion').' — '.$title, $this->form()->display());
	}

	/** Une réussite ne s'annonce qu'une fois écrite : la base qui refuse rend le formulaire, la saisie gardée. */
	private function _enregistre(callable $ecriture): bool
	{
		try
		{
			$ecriture();
		}
		catch (Erreur_SQL $e)
		{
			notify($this->lang('Rien n’a été enregistré : la base de données a refusé l’écriture.'), 'danger');

			return FALSE;
		}

		return TRUE;
	}

	public function _admin_delete($talk_id, $title)
	{
		$this	->title($this->lang('Suppression d\'une discussion'))
				->subtitle($title)
				->form()
				->confirm_deletion($this->lang('Confirmation de suppression'), $this->lang('Êtes-vous sûr(e) de vouloir supprimer la discussion <b>%s</b> ?', $title));

		if ($this->form()->is_valid())
		{
			$this->model()->delete_talk($talk_id);

			return 'OK';
		}

		return $this->form()->display();
	}
}
