<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Forum\Controllers;

use NF\NeoFrag\Erreur_SQL;
use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Admin extends Controller_Module
{
	/** Ce que le dossier des pièces jointes du forum contient d'autre : l'image des catégories. */
	private const AUTRES_FICHIERS = ['nf_forum_categories' => 'image_id'];

	public function index()
	{
		$this	->subtitle($this->lang('Liste des forums'))
				->css('forum')
				->js('sortable.lib.min')
				->js('forum');

		$categories = $this->model()->get_categories();

		/**
		 * Les sept actions tenaient dans une barre maison posée dans le contenu, peintes en quatre
		 * couleurs (vert, blanc, bleu, orange) sans règle : la couleur ne disait rien de l'action,
		 * seulement qu'elle avait été choisie au coup par coup.
		 *
		 * Elles sont désormais réparties sur les DEUX composants partagés du projet, selon leur
		 * nature — et non selon la place qu'il restait :
		 *
		 *   - ce pour quoi on vient sur la page (créer un forum, une catégorie) va dans la barre
		 *     d'outils de la page, comme sur tous les autres écrans d'administration ;
		 *   - les outils de la section (pièces jointes, abonnements, mentions, recherche,
		 *     corbeille) vont dans `admin_action_bar()`, au-dessus de la liste qu'ils concernent.
		 *
		 * Les sept ensemble dans la barre du haut poussaient le fil d'Ariane hors de l'écran et
		 * tronquaient le bouton « Voir le site » : c'est vérifié à l'écran, pas supposé.
		 *
		 * Une seule action principale en `primary`, tout le reste en `secondary`. La corbeille est
		 * une navigation, pas une suppression : elle n'a rien à faire en couleur d'alerte.
		 */
		$this->add_action($this->button($this->lang('Ajouter un forum'), 'fas fa-plus', 'primary')->url('admin/forum/add'));
		$this->add_action($this->button($this->lang('Ajouter une catégorie'), 'fas fa-folder-plus', 'secondary')->url('admin/forum/categories/add'));

		$outils = $this->admin_action_bar([
			$this->button($this->lang('Préfixes'),       'fas fa-tags',      'secondary')->url('admin/forum/prefixes'),
			$this->button($this->lang('Pièces jointes'), 'fas fa-paperclip', 'secondary')->url('admin/forum/attachments'),
			$this->button($this->lang('Abonnements'),    'fas fa-bell',      'secondary')->url('admin/forum/subscriptions'),
			$this->button($this->lang('Mentions'),       'fas fa-at',        'secondary')->url('admin/forum/mentions'),
			$this->button($this->lang('Recherche'),      'fas fa-search',    'secondary')->url('admin/forum/search-config'),
			$this->button($this->lang('Corbeille'),      'fas fa-trash-alt', 'secondary')->url('admin/forum/trash')
		]);

		if (empty($categories))
		{
			return $outils.$this->admin_card(
				'fas fa-comments',
				$this->lang('Forum'),
				$this->admin_empty(
					'far fa-comments',
					$this->lang('Aucune catégorie de forum.'),
					$this->lang('Crée une catégorie depuis la barre d\'outils pour commencer.')
				)
			);
		}

		// Les adresses des deux points d'entrée du glisser-déposer sont portées par le conteneur : le script
		// (js/forum.js) les lit en data-*, ce qui le libère de tout PHP interpolé et le rend éprouvable.
		$html = $outils.'<div id="forums-list" class="forum-admin" data-url-categories="'.url('admin/ajax/forum/categories/move').'" data-url-forums="'.url('admin/ajax/forum/move').'">';
		foreach ($categories as $category)
		{
			$html .= '<div class="card forum-admin-card">'.$this->view('admin', $category).'</div>';
		}
		$html .= '</div>';

		return $html;
	}

	public function add()
	{
		$this	->subtitle($this->lang('Ajouter un forum'))
				->form()
				->add_rules('forum', [
					'categories' => $this->model()->get_categories_list()
				])
				->add_submit($this->lang('Ajouter'), 'fas fa-plus')
				->add_back('admin/forum');

		if ($this->form()->is_valid($post) && $this->_ensemble(function() use ($post){
			$forum_id = $this->model()->add_forum(	$post['title'],
													$post['category'],
													$post['description'],
													$post['url']);

			$this->_modele_forum()->enregistrer_traductions('forum', (int) $forum_id, $this->_traductions($post));
			$this->db->where('forum_id', (int) $forum_id)->update('nf_forum', ['icon' => (string) ($post['icon'] ?? '')]);
		}))
		{
			notify($this->lang('Forum ajouté avec succès'));

			redirect_back('admin/forum');
		}

		return $this->admin_card('fas fa-comments', $this->lang('Ajouter un forum'), $this->form()->display());
	}

	public function _edit($forum_id, $title, $description, $parent_id, $is_subforum, $url)
	{
		$this	->title($this->lang('Édition du forum'))
				->subtitle($title)
				->form()
				->add_rules('forum', [
					'title'        => $title,
					'description'  => $description,
					'category_id'  => ($is_subforum ? 'f' : '').$parent_id,
					'categories'   => $this->model()->get_categories_list($forum_id),
					'url'          => $url,
					'icon'         => (string) ($this->db->select('icon')->from('nf_forum')->where('forum_id', (int) $forum_id)->row() ?: ''),
					'traductions'  => $this->_modele_forum()->traductions('forum', (int) $forum_id)
				])
				->add_submit($this->lang('Enregistrer'))
				->add_back('admin/forum');

		if ($this->form()->is_valid($post) && $this->_ensemble(function() use ($post, $forum_id, $url){
			$is_subforum = FALSE;
			$parent_id   = $this->model()->get_parent_id($post['category'], $is_subforum);

			$this->db	->where('forum_id', $forum_id)
						->update('nf_forum', [
							'title'       => $post['title'],
							'parent_id'   => $parent_id,
							'is_subforum' => $is_subforum,
							'description' => $post['description'],
							'icon'        => (string) ($post['icon'] ?? '')
						]);

			$this->_modele_forum()->enregistrer_traductions('forum', (int) $forum_id, $this->_traductions($post));

			if ($post['url'])
			{
				if ($url)
				{
					$this->db	->where('forum_id', $forum_id)
								->update('nf_forum_url', [
									'url' => $post['url']
								]);
				}
				else
				{
					$this->db->insert('nf_forum_url', [
						'forum_id' => $forum_id,
						'url'      => $post['url']
					]);
				}
			}
			else if ($url)
			{
				$this->db	->where('forum_id', $forum_id)
							->delete('nf_forum_url');
			}
		}))
		{
			notify($this->lang('Forum édité avec succès'));

			redirect_back('admin/forum');
		}

		return $this->admin_card('fas fa-comments', $this->lang('Édition du forum').' — '.$title, $this->form()->display());
	}

	public function delete($forum_id, $title)
	{
		$this	->title($this->lang('Suppression forum'))
				->subtitle($title)
				->form()
				->confirm_deletion($this->lang('Confirmation de suppression'), $this->lang('Êtes-vous sûr(e) de vouloir supprimer le forum <b>%s</b> ?<br />Tous les messages seront aussi supprimés.', $title));

		if ($this->form()->is_valid())
		{
			$this->_ensemble(fn () => $this->_modele_forum()->delete_forum($forum_id));

			return 'OK';
		}

		return $this->form()->display();
	}

	/** Les traductions saisies dans le formulaire : `title_en`, `description_en`… → ['en' => [...]]. */
	private function _traductions(array $post): array
	{
		$saisies = [];

		foreach ($post as $cle => $valeur)
		{
			if (preg_match('/^(title|description)_([a-z]{2})$/', (string) $cle, $m))
			{
				$saisies[$m[2]][$m[1]] = (string) $valeur;
			}
		}

		return $saisies;
	}

	public function _categories_add()
	{
		$this	->subtitle($this->lang('Ajouter une catégorie'))
				->form()
				->add_rules('categories')
				->add_back('admin/forum')
				->add_submit($this->lang('Ajouter'), 'fas fa-plus');

		if ($this->form()->is_valid($post) && $this->_ensemble(function() use ($post){
			$category_id = $this->model()->add_category($post['title'], $post['image'], in_array('on', (array)$post['vip_only']));

			$this->_modele_forum()->enregistrer_traductions('category', (int) $category_id, $this->_traductions($post));
		}))
		{
			notify($this->lang('Catégorie ajoutée avec succès'));

			redirect_back('admin/forum');
		}

		return $this->admin_card('fas fa-folder-plus', $this->lang('Ajouter une catégorie'), $this->form()->display());
	}

	public function _categories_edit($category_id, $title)
	{
		$cat = $this->db->select('image_id', 'vip_only')->from('nf_forum_categories')->where('category_id', $category_id)->row(FALSE);

		$this	->title($this->lang('Édition de la catégorie'))
				->subtitle($title)
				->form()
				->add_rules('categories', [
					'title'    => $title,
					'image_id'    => $cat['image_id'],
					'vip_only'    => $cat['vip_only'],
					'traductions' => $this->_modele_forum()->traductions('category', (int) $category_id)
				])
				->add_submit($this->lang('Enregistrer'))
				->add_back('admin/forum');

		if ($this->form()->is_valid($post) && $this->_ensemble(function() use ($post, $category_id){
			$this->model()->edit_category($category_id, $post['title'], $post['image'], in_array('on', (array)$post['vip_only']));

			$this->_modele_forum()->enregistrer_traductions('category', (int) $category_id, $this->_traductions($post));
		}))
		{
			notify($this->lang('Catégorie éditée avec succès'));

			redirect_back('admin/forum');
		}

		return $this->admin_card('fas fa-folder-open', $this->lang('Édition de la catégorie').' — '.$title, $this->form()->display());
	}

	public function _categories_delete($category_id, $title)
	{
		$this	->title($this->lang('Suppression catégorie'))
				->subtitle($title)
				->form()
				->confirm_deletion($this->lang('Confirmation de suppression'), $this->lang('Êtes-vous sûr(e) de vouloir supprimer la catégorie <b>%s</b> ?<br />Toutes les forums et messages associés à cette catégorie seront aussi supprimés.', $title));

		if ($this->form()->is_valid())
		{
			$this->_ensemble(fn () => $this->_modele_forum()->delete_category($category_id));

			return 'OK';
		}

		return $this->form()->display();
	}

	// =================================================================
	// Phase 7-bis — Mod avancée
	// =================================================================

	public function _admin_topic_split($topic_id, $title, $forum_id, $category_id)
	{
		$this	->title($this->lang('Scinder le sujet'))
				->subtitle($title);

		$messages = $this->model()->get_messages($topic_id, $forum_id);

		// Récupérer les usernames pour affichage
		$user_ids = array_unique(array_map(function($m){ return (int)$m['user_id']; }, $messages));
		$users    = [];
		if (!empty($user_ids))
		{
			foreach ($this->db->select('id', 'username')->from('nf_user')->where('id', $user_ids)->get() as $u)
			{
				$users[(int)$u['id']] = $u['username'];
			}
		}

		// 1er message = starter, on l'exclut du split
		$starter_id = (int)$messages[0]['message_id'];

		$this	->form()
				->add_rules([
					'new_title' => [
						'rules' => 'required',
						'value' => $this->lang('Re: %s', $title)
					]
				]);

		$selected = isset($_POST['split_messages']) && is_array($_POST['split_messages']) ? array_map('intval', $_POST['split_messages']) : [];

		if ($this->form()->is_valid($post))
		{
			if (empty($selected))
			{
				notify($this->lang('Sélectionne au moins 1 message à déplacer'), 'danger');
			}
			else if ($this->_modele_forum()->titre_trop_long($post['new_title']))
			{
				notify($this->lang('Ce titre est trop long : raccourcis-le.'), 'danger');
			}
			else
			{
				$new_topic_id = $this->model()->split_topic($topic_id, $selected, $post['new_title']);

				if ($new_topic_id)
				{
					notify($this->lang('Sujet scindé : %d messages déplacés vers le nouveau sujet', $this->_modele_forum()->count_messages($new_topic_id) + 1));
					redirect('forum/topic/'.$new_topic_id.'/'.url_title($post['new_title']));
				}
				else
				{
					notify($this->lang('Erreur lors du split'), 'danger');
				}
			}
		}

		return $this->admin_back('forum/topic/'.$topic_id.'/'.url_title($title), $this->lang('Retour au sujet'))
			.$this->admin_card('fas fa-cut', $this->lang('Scinder le sujet en deux').' — '.$title, $this->view('admin/split', [
				'form_id'    => $this->form()->token(),
				'topic_id'   => $topic_id,
				'title'      => $title,
				'starter_id' => $starter_id,
				'messages'   => $messages,
				'users'      => $users,
				'new_title'  => $post['new_title'] ?? $this->lang('Re: %s', $title),
				'selected'   => $selected
			]));
	}

	public function _admin_topic_merge($topic_id, $title, $forum_id, $category_id)
	{
		$this	->title($this->lang('Fusionner le sujet'))
				->subtitle($title);

		// Liste des autres topics (du même forum) pour le dropdown
		$other_topics = $this->db	->select('topic_id', 'title', 'count_messages')
									->from('nf_forum_topics')
									->where('forum_id', (int)$forum_id)
									->where('topic_id !=', (int)$topic_id)
									->order_by('title')
									->get();

		$this	->form()
				->add_rules([
					'target_topic_id' => [
						'rules' => 'required'
					]
				]);

		if ($this->form()->is_valid($post))
		{
			$target_id = (int)$post['target_topic_id'];

			// La cible doit être un sujet que ce modérateur peut modérer — droit `category_modify` sur SA catégorie, qu'il
			// peut lire (réserve VIP comprise) : le numéro posté visait n'importe quel sujet du site (audit du 2026-11-02).
			$cible_forum = (int) $this->db->select('forum_id')->from('nf_forum_topics')->where('topic_id', $target_id)->row();
			$categorie   = $cible_forum ? $this->model()->categorie_du_forum($cible_forum) : NULL;

			if (!$categorie || !$this->access('forum', 'category_modify', $categorie['category_id']) || !in_array($categorie['category_id'], $this->model()->categories_lisibles(), TRUE))
			{
				notify($this->lang('Erreur lors de la fusion'), 'danger');
			}
			else if ($this->model()->merge_topics($topic_id, $target_id))
			{
				$target = $this->db->select('title')->from('nf_forum_topics')->where('topic_id', $target_id)->row();
				$target_title = is_array($target) ? (string) ($target['title'] ?? '') : (string) $target;
				notify($this->lang('Sujet fusionné avec succès'));
				redirect('forum/topic/'.$target_id.'/'.url_title($target_title));
			}
			else
			{
				notify($this->lang('Erreur lors de la fusion'), 'danger');
			}
		}

		return $this->admin_back('forum/topic/'.$topic_id.'/'.url_title($title), $this->lang('Retour au sujet'))
			.$this->admin_card('fas fa-compress-arrows-alt', $this->lang('Fusionner avec un autre sujet').' — '.$title, $this->view('admin/merge', [
				'form_id'      => $this->form()->token(),
				'topic_id'     => $topic_id,
				'title'        => $title,
				'forum_id'     => $forum_id,
				'other_topics' => $other_topics
			]));
	}

	public function _admin_subscriptions($subs)
	{
		$this->title($this->lang('Abonnements forum'));

		if (!empty($_POST['unsub']) && is_array($_POST['unsub']))
		{
			$count = 0;
			foreach ($_POST['unsub'] as $key)
			{
				if (preg_match('/^(\d+)_(\d+)$/', $key, $m))
				{
					if ($this->model()->admin_unsubscribe((int)$m[1], (int)$m[2]))
					{
						$count++;
					}
				}
			}
			notify($this->lang('%d abonnement(s) supprimé(s)', $count));
			refresh();
		}

		return $this->admin_card('fas fa-bell', $this->lang('Abonnements forum'), $this->view('admin/subscriptions', ['subs' => $subs]))
			.(string)$this->module->pagination->get_pagination();
	}

	public function _admin_mentions($mentions, $filters)
	{
		$this->title($this->lang('Mentions @user'));

		// Bulk actions
		if (!empty($_POST['mark_read']) && is_array($_POST['mark_read']))
		{
			$n = $this->model()->mark_mentions_read($_POST['mark_read']);
			notify($this->lang('%d mention(s) marquée(s) comme lue(s)', $n));
			refresh();
		}

		if (!empty($_POST['delete']) && is_array($_POST['delete']))
		{
			$n = $this->model()->delete_mentions($_POST['delete']);
			notify($this->lang('%d mention(s) supprimée(s)', $n));
			refresh();
		}

		return $this->admin_card('fas fa-at', $this->lang('Mentions @user'), $this->view('admin/mentions', [
				'mentions' => $mentions,
				'filters'  => $filters
			]))
			.(string)$this->module->pagination->get_pagination();
	}

	public function _admin_search_config()
	{
		$this->title($this->lang('Configuration recherche'));

		if (!empty($_POST['reindex']))
		{
			$this->model()->reindex_fulltext();
			notify($this->lang('Index full-text reconstruits'));
			refresh();
		}

		$stats = $this->model()->get_search_stats();

		return $this->admin_card('fas fa-search', $this->lang('Configuration recherche'), $this->view('admin/search_config', [
				'stats'     => $stats,
				'compteurs' => $this->admin_stats([
					['label' => $this->lang('Messages indexés'), 'value' => number_format((int) $stats['indexed_messages'], 0, ',', ' '), 'icon' => 'far fa-comment'],
					['label' => $this->lang('Sujets indexés'),   'value' => number_format((int) $stats['indexed_topics'],   0, ',', ' '), 'icon' => 'far fa-comments'],
				]),
			]));
	}

	public function _admin_attachments($attachments)
	{
		$this	->title($this->lang('Pièces jointes du forum'))
				->subtitle($this->lang('Toutes les pièces jointes uploadées'));

		// Action delete attachment(s)
		if (!empty($_POST['delete_attachment']) && is_array($_POST['delete_attachment']))
		{
			$count   = 0;
			$refuses = 0;
			$locked  = [];
			foreach (array_map('intval', $_POST['delete_attachment']) as $aid)
			{
				$result = $this->model()->delete_attachment($aid);
				if (is_array($result) && isset($result['locked_by_report']))
				{
					$locked[] = ['aid' => $aid, 'report' => (int)$result['locked_by_report']];
				}
				else if ($result)
				{
					$count++;
				}
				else
				{
					$refuses++;
				}
			}
			if ($count > 0) notify($this->lang('%d pièce(s) jointe(s) supprimée(s)', $count));
			if ($refuses > 0) notify($this->lang('%d pièce(s) jointe(s) n’ont pas pu être supprimées.', $refuses), 'danger');
			foreach ($locked as $l)
			{
				notify($this->lang('PJ #%d non supprimée : signalement #%d en cours. Tranche le report d\'abord.', $l['aid'], $l['report']), 'warning');
			}
			refresh();
		}

		// Les fichiers orphelins, montrés puis effacés sur demande : seulement ceux qui le sont encore (ligne 0.36).
		if (!empty($_POST['purger_orphelins']) && is_array($_POST['purger_orphelins']))
		{
			notify($this->lang('%d fichier(s) orphelin(s) effacé(s).', nf_effacer_orphelins('forum', 'nf_forum_attachments', array_map('strval', $_POST['purger_orphelins']), self::AUTRES_FICHIERS)));
			refresh();
		}

		$stats   = $this->model()->get_attachments_stats();
		$orphans = nf_fichiers_orphelins('forum', 'nf_forum_attachments', self::AUTRES_FICHIERS);

		return $this->admin_card('fas fa-paperclip', $this->lang('Pièces jointes du forum'), $this->view('admin/attachments', [
				'attachments' => $attachments,
				'stats'       => $stats,
				'orphans'     => $orphans
			]))
			.(string)$this->module->pagination->get_pagination();
	}

	public function _admin_trash($trashed)
	{
		$this	->title($this->lang('Corbeille du forum'))
				->subtitle($this->lang('Messages supprimés (soft-delete)'));

		// Action : restore
		if (!empty($_POST['restore']) && is_array($_POST['restore']))
		{
			$faits = count(array_filter($choisis = array_unique(array_map('intval', $_POST['restore'])), fn (int $mid): bool => $this->_modele_forum()->restore_message($mid)));

			if ($faits) notify($this->lang('%d message(s) restauré(s)', $faits));
			$this->_dire_les_refus(count($choisis) - $faits);
			refresh();
		}

		// Action : purge (hard delete)
		if (!empty($_POST['purge']) && is_array($_POST['purge']))
		{
			$faits = count(array_filter($choisis = array_unique(array_map('intval', $_POST['purge'])), fn (int $mid): bool => $this->_modele_forum()->hard_delete_message($mid)));

			if ($faits) notify($this->lang('%d message(s) supprimé(s) définitivement', $faits), 'warning');
			$this->_dire_les_refus(count($choisis) - $faits);
			refresh();
		}

		return $this->admin_card('fas fa-trash-alt', $this->lang('Corbeille du forum'), $this->view('admin/trash', ['trashed' => $trashed]))
			.(string)$this->module->pagination->get_pagination();
	}

	/** Les messages de la corbeille qui n'ont pas suivi : annoncés restaurés ou supprimés, ils y étaient encore. */
	private function _dire_les_refus(int $combien): void
	{
		if ($combien > 0)
		{
			notify($this->lang('%d message(s) n’ont pas changé : ils ne sont plus dans la corbeille, ils ouvrent un sujet, ou la base de données a refusé l’écriture.', $combien), 'danger');
		}
	}

	/** Les préfixes de sujet (2026-10-01). */
	public function _prefixes()
	{
		$this	->title($this->lang('Préfixes'))
				->icon('fas fa-tags')
				->add_action($this->button($this->lang('Ajouter un préfixe'), 'fas fa-plus', 'primary')->url('admin/forum/prefixes/add'));

		$prefixes = $this->_modele_forum()->prefixes();

		if (!$prefixes)
		{
			return $this->admin_back('admin/forum').$this->admin_card('fas fa-tags', $this->lang('Préfixes'), $this->admin_empty('fas fa-tags', $this->lang('Aucun préfixe.'), $this->lang('Un préfixe classe un sujet : « Question », « Tutoriel », « Important »… Le membre le choisit en ouvrant son sujet, et la liste d’un forum se filtre dessus.')));
		}

		$lignes = '';

		foreach ($prefixes as $p)
		{
			$lignes .= '<tr><td>'.\NF\Modules\Forum\Models\Forum::pastille_prefixe($p).'</td><td>'.(int) $p['order'].'</td><td class="text-end">'
				.'<a class="btn btn-sm btn-outline-secondary" href="'.url('admin/forum/prefixes/'.$p['prefix_id'].'/'.url_title($p['title'])).'" title="'.$this->lang('Éditer').'">'.icon('fas fa-edit').'</a> '
				.'<a class="btn btn-sm btn-outline-danger" href="'.$this->csrf_url('admin/forum/prefixes/delete/'.$p['prefix_id'].'/'.url_title($p['title'])).'" title="'.$this->lang('Supprimer').'">'.icon('far fa-trash-alt').'</a>'
				.'</td></tr>';
		}

		return $this->admin_back('admin/forum').$this->admin_card('fas fa-tags', $this->lang('Préfixes'),
			'<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>'.$this->lang('Préfixe').'</th><th>'.$this->lang('Ordre').'</th><th></th></tr></thead><tbody>'.$lignes.'</tbody></table></div>');
	}

	public function _prefixes_add()
	{
		return $this->_formulaire_prefixe(NULL);
	}

	public function _prefixes_edit($prefix)
	{
		return $this->_formulaire_prefixe($prefix);
	}

	public function _prefixes_delete($prefix)
	{
		$this->check_csrf('admin/forum/prefixes');

		if ($this->_ensemble(fn () => $this->_modele_forum()->delete_prefix((int) $prefix['prefix_id'])))
		{
			notify($this->lang('Préfixe supprimé.'));
		}

		redirect('admin/forum/prefixes');
	}

	private function _formulaire_prefixe(?array $prefix)
	{
		$this	->title($prefix ? $this->lang('Édition du préfixe') : $this->lang('Ajouter un préfixe'))
				->icon('fas fa-tags')
				->form()
				->add_rules('prefix', $prefix ? [
					'title'       => $prefix['title'],
					'color'       => $prefix['color'],
					'order'       => $prefix['order'],
					'traductions' => $this->_modele_forum()->traductions('prefix', (int) $prefix['prefix_id'])
				] : [])
				->add_submit($prefix ? $this->lang('Éditer') : $this->lang('Ajouter'))
				->add_back('admin/forum/prefixes');

		if ($this->form()->is_valid($post) && $this->_ensemble(function() use ($post, $prefix){
			$couleurs = ['primary', 'success', 'warning', 'danger', 'info', 'secondary', 'dark'];
			$couleur  = in_array($post['color'] ?? '', $couleurs, TRUE) ? (string) $post['color'] : 'secondary';

			if ($prefix)
			{
				$this->_modele_forum()->edit_prefix((int) $prefix['prefix_id'], (string) $post['title'], $couleur, (int) ($post['order'] ?? 0));
				$id = (int) $prefix['prefix_id'];
			}
			else
			{
				$id = $this->_modele_forum()->add_prefix((string) $post['title'], $couleur, (int) ($post['order'] ?? 0));
			}

			$this->_modele_forum()->enregistrer_traductions('prefix', $id, $this->_traductions($post));
		}))
		{
			notify($prefix ? $this->lang('Préfixe modifié.') : $this->lang('Préfixe ajouté.'));
			redirect('admin/forum/prefixes');
		}

		return $this->admin_card('fas fa-tags', $prefix ? $this->lang('Édition du préfixe') : $this->lang('Ajouter un préfixe'), $this->form()->display());
	}

	/** Le modèle du forum, typé : pour l'analyse statique, `$this->model()` rend un modèle générique. */
	private function _modele_forum(): \NF\Modules\Forum\Models\Forum
	{
		$modele = $this->model('forum');

		if (!$modele instanceof \NF\Modules\Forum\Models\Forum)
		{
			throw new \LogicException('modèle du forum introuvable');
		}

		return $modele;
	}
}
