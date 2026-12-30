<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\User\Models\User;

use NF\NeoFrag\Erreur_SQL;

class Update extends \NF\NeoFrag\Actions\Update
{
	protected $_ajax = FALSE;

	protected function check($user)
	{
		return !$user->deleted;
	}

	protected function action($user)
	{
		$form_groups = $this
			->form()
			->add_rules([
				'groups' => [
					'type'   => 'checkbox',
					'values' => array_filter($this->groups(), function($group){
						return !$group['auto'] || $group['auto'] == 'neofrag' || $group['users'] !== NULL;
					}),
					'rules'  => 'required'
				]
			])
			->save();

		if ($form_groups->is_valid($post))
		{
			$groupes = $this->groups();
			$choisis = array_filter($post['groups'], fn ($group_id) => !$groupes[$group_id]['auto']);

			// Tout, ou rien : une coupure après l'effacement laissait le membre sans groupes, et l'unique administrateur du
			// site sans ses droits (audit du 2026-12-29).
			$this->db->transaction();

			try
			{
				$this->db	->where('user_id', $user->id)
							->delete('nf_users_groups');

				// Un booléen, jamais 1 : la colonne est enum('0','1'), et l'entier 1 en désigne le PREMIER élément, « 0 ».
				$this->db	->where('id', $user->id)
							->update('nf_user', [
								'admin' => in_array('admins', $post['groups'])
							]);

				foreach ($choisis as $group_id)
				{
					$this->db->insert('nf_users_groups', [
						'user_id'  => $user->id,
						'group_id' => $group_id
					]);
				}

				// Le fil d'événements de l'API : un programme — le bot Discord — met à jour les
				// rôles de ce membre. Les groupes eux-mêmes se relisent par l'API.
				// couplage(api): facultatif — sans le module api, `Module::__load` rend NULL et rien n'est inscrit.
				if (($api = \NF\NeoFrag\Addons\Module::__load(\NeoFrag(), ['api'])) instanceof \NF\Modules\Api\Api)
				{
					$api->consigner('user.groups.changed', ['user_id' => (int) $user->id]);
				}

				$this->db->commit();
				$fait = TRUE;
			}
			catch (Erreur_SQL $e)
			{
				$this->db->rollback();
				$fait = FALSE;
			}
			catch (\Throwable $e)
			{
				$this->db->rollback();

				throw $e;
			}

			if (!$fait)
			{
				notify($this->lang('Cela n’a pas fonctionné. Réessaie dans un instant.'), 'danger');
				redirect('admin/user/user/update/'.$user->url());
			}

			$this->events->fire('user.groups.changed', ['user_id' => (int) $user->id]);

			notify($this->lang('Groupes du membre édités'));

			redirect_back('admin/user');
		}

		$this->module()	->title($this->lang('Édition du membre'))
						->subtitle($user->username)
						->css('groups')
						->js('groups');

		return $this->row()
					->append(
						$this	->col()
								->size('col-12 col-lg-7')
								->append(
									$this	->form2('username email new_password', $user)
											->success(function($user, $form){
												// Le mot de passe ferme les sessions du membre : avec lui, ou pas du tout.
												$this->db->transaction();

												try
												{
													if ($user->password_new)
													{
														$user->set_password($user->password_new);
													}

													$user->update();
													$this->db->commit();
												}
												catch (Erreur_SQL $e)
												{
													$this->db->rollback();
													$form->error($this->lang('Cela n’a pas fonctionné. Réessaie dans un instant.'));

													return;
												}
												catch (\Throwable $e)
												{
													$this->db->rollback();

													throw $e;
												}

												notify($this->lang('Membre modifié'));
												redirect('admin/user/user/update/'.$user->url());
											})
											->panel()
											->title('Membre')
								)
								->append(
									$this	->form2('profile', $user->profile())
											->panel()
											->title($this->lang('Profil'), 'fas fa-pencil-alt')
								)
								->append(
									$this	->form2('profile_socials', $user->profile())
											->panel()
											->title($this->lang('Liens'), 'fas fa-globe')
								)
					)
					->append(
						$this	->col()
								->size('col-12 col-lg-5')
								->append(
									$this	->panel()
											->heading($this->lang('Groupes').'<a href="'.\url('admin/access/user-permissions/'.$user->id.'/'.\url_title($user->username)).'" class="float-end btn btn-sm btn-outline-info" data-bs-toggle="tooltip" title="'.$this->lang('Voir permissions effectives').'">'.\icon('fas fa-key').' '.$this->lang('Permissions').'</a>', 'fas fa-users')
											->body($this->view('admin/groups', [
												'user_id' => $user->id,
												'form_id' => $form_groups->token()
											]))
								)
								->append(
									$this	->form2('avatar', $user->profile())
											->panel()
											->title($this->lang('Avatar'), 'fas fa-user-circle')
								)
								->append(
									$this	->form2('cover', $user->profile())
											->panel()
											->title($this->lang('Photo de couverture'), 'far fa-image')
								)
								->append(
									$this	->table2('session', $user->sessions(), $this->lang('Aucune session active'))
											->panel()
											->title($this->lang('Sessions actives'), 'fas fa-globe')
								)
					);
	}
}
