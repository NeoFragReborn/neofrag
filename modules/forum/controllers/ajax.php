<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Forum\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Ajax extends Controller_Module
{
	public function _mentions_autocomplete()
	{
		header('Content-Type: application/json; charset=utf-8');
		$q = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
		$users = $this->model()->search_users_for_autocomplete($q, 8);
		echo json_encode(array_map(function($u){
			return ['id' => (int)$u['id'], 'username' => nf_texte_brut($u['username'])];
		}, $users));
		exit;
	}

	public function _topic_move($topic_id, $forum_id)
	{
		// Seuls les forums des catégories où ce modérateur peut déplacer (droit `category_move`) : la liste montrait — et
		// l'action acceptait — tous les forums qu'il pouvait lire (audit du 2026-11-02). Le formulaire n'accepte que les
		// valeurs de cette liste (`data()`), et la vérification ci-dessous le redit.
		$forums = [];
		$arbre  = array_filter($this->model()->get_forums_tree(), fn ($category_id) => $this->access('forum', 'category_move', $category_id), ARRAY_FILTER_USE_KEY);

		foreach ($arbre as $category_id => $category)
		{
			foreach ($category['forums'] as $f_id => $forum)
			{
				$forums = array_merge($forums, [$f_id], array_keys($forum['subforums']));
			}
		}

		return $this->modal($this->lang('Choisissez un forum pour déplacer'))
					->body($this->view('move', [
						'topic_id'   => $topic_id,
						'current'    => $forum_id,
						'categories' => $arbre
					]))
					->callback($this->form2()
									->rule($this->form_radio('forum_id')
												->data(array_flip($forums))
												->check(function($post) use ($forum_id, $forums){
													if ($forum_id == $post['forum_id'])
													{
														return $this->lang('Veuillez choisir un forum différent');
													}

													if (!in_array((int) $post['forum_id'], array_map('intval', $forums), TRUE))
													{
														return $this->lang('Veuillez choisir un forum différent');
													}
												})
									)
									->success(function($post) use ($topic_id, $forum_id){
										$modele = $this->model('forum');

										if (!$modele instanceof \NF\Modules\Forum\Models\Forum || !$modele->move_topic((int) $topic_id, (int) $forum_id, (int) $post['forum_id']))
										{
											notify($this->lang('Rien n’a été enregistré : la base de données a refusé l’écriture.'), 'danger');
										}

										refresh();
									})
					)
					->cancel()
					->submit($this->lang('Déplacer'));
	}
}
