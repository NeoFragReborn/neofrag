<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Forum\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;
use NF\NeoFrag\Models\File;

class Index extends Controller_Module
{
	public function index()
	{
		$panels = $this->array;

		foreach ($this->model()->get_categories() as $category)
		{
			$panels->append($this->panel()->body($this->view('index', $category), FALSE));
		}

		if ($panels->empty())
		{
			$panels->append($this	->panel()
									->heading($this->lang('Forum'), 'fas fa-comments')
									->body('<div class="text-center">'.$this->lang('Aucun forum').'</div>')
									->color('info'));
		}

		if ($this->user())
		{
			$actions = $this->panel()
							->body('<a class="btn btn-light" href="'.$this->csrf_url('forum/mark-all-as-read').'" data-bs-toggle="tooltip" title="'.$this->lang('Marquer tous les messages comme étant lus').'">'.icon('far fa-eye').'</a>')
							->style('card-transparent text-end');

			$panels->prepend($actions)->append($actions);
		}

		return $panels;
	}

	public function _forum($forum_id, $title, $category_id, $subforums, $announces, $topics, $prefixe = 0)
	{
		// Un forum existe dans toutes les langues : sous son nom traduit, sinon sous son nom par défaut (Forum::titre_forum()).
		// Chaque langue est annoncée à l'adresse de SON nom (m33) — sur la vitrine, le français n'a pas de ligne de
		// traduction : c'est le nom par défaut, et une page française renvoyée vers l'anglaise aurait menti.
		$defaut      = (string) $this->db->select('title')->from('nf_forum')->where('forum_id', (int) $forum_id)->row();
		$traductions = nf_textes_ecrits('nf_forum_lang', 'forum_id', (int) $forum_id);
		$titres      = [];

		foreach (nf_langues_ordonnees() as $langue)
		{
			$titres[$langue] = $traductions[$langue] ?? $defaut;
		}

		nf_seo_traduit_titres(array_filter($titres, 'strlen'));

		$prefixes = $this->_modele_forum()->prefixes();
		$this	->title($title)
				->_breadcrumb($category_id, $forum_id);

		$panels = $this->array;

		if (!empty($subforums))
		{
			$panels->append($this	->panel()
									->body($this->view('index', [
										'title'  => $this->lang('Sous-catégories'),
										'forums' => $subforums
									]), FALSE));
		}

		// Les filtres portent sur les annonces ET sur les sujets : ils passent au-dessus des deux listes.
		if ($filtres = $this->_filtres_prefixes($prefixes, (int) $prefixe, $forum_id, $title))
		{
			$panels->append($this->panel()->body($filtres, FALSE)->style('card-transparent'));
		}

		if (!empty($announces))
		{
			$panels->append($this	->panel()
									->body($this->view('forum', [
										'title'    => $this->lang('Annonces'),
										'icon'     => 'fas fa-flag',
										'topics'   => $announces,
										'prefixes' => $prefixes
									]), FALSE));
		}

		$panels->append($this	->panel()
								->body($this->view('forum', [
									'title'    => $title,
									'icon'     => 'fas fa-bars',
									'topics'   => $topics,
									'prefixes' => $prefixes
								]), FALSE));

		$gauche = '<a class="btn btn-light" href="'.url(($this->url->back() ?: 'forum')).'">'.$this->lang('Retour').'</a>';
		$droite = '';

		if ($pagination = $this->module->pagination->get_pagination())
		{
			$gauche .= '<div class="forum-outils-pagination">'.$pagination.'</div>';
		}

		if ($this->access('forum', 'category_write', $category_id))
		{
			$droite .= '<a class="btn btn-primary" href="'.url('forum/new/'.$forum_id.'/'.url_title($title)).'">'.$this->lang('Nouveau sujet').'</a>';
		}

		if ($this->user())
		{
			$droite .= '<a class="btn btn-light" href="'.$this->csrf_url('forum/mark-all-as-read/'.$forum_id.'/'.url_title($title)).'" data-bs-toggle="tooltip" title="'.$this->lang('Marquer tous les messages comme étant lus').'">'.icon('far fa-eye').'</a>';
		}

		$actions = $this	->panel()
							->body($this->_outils($gauche, $droite))
							->style('card-transparent');

		$panels->prepend($actions)->append($actions);

		return $panels;
	}

	public function _new($forum_id, $title, $category_id)
	{
		$this	->title($this->lang('Nouveau sujet'))
				->_breadcrumb($category_id, $forum_id)
				->breadcrumb();

		// Une sanction qui ferme le forum — muet ou bannissement du forum, bannissement du site — : le formulaire n'est
		// pas construit, et le membre sait pourquoi. Seul le muet était vérifié, et après l'envoi (2026-10-09).
		if ($bloque = $this->moderation->is_blocked_for((int) $this->user->id, 'forum.message_post'))
		{
			return $this->moderation->panneau($bloque, (string) $this->lang('Nouveau sujet'), 'fas fa-pencil-alt');
		}

		// Sans le droit d'envoyer des fichiers, pas de champ de pièce jointe. Le fichier n'est plus une règle du
		// formulaire : il se lit à part et ne s'enregistre qu'une fois le message accepté (_piece_jointe_envoyee() ;
		// audit du 2026-11-02).
		$fichiers = !$this->moderation->is_blocked_for((int) $this->user->id, 'forum.message_attach');

		$this->form()->add_rules([
					'title' => [
						'rules' => 'required'
					],
					'message' => [
						'type'  => 'editor',
						'rules' => 'required'
					],
					'prefix' => [
						'type'   => 'select',
						'values' => ['' => ''] + array_column($this->_modele_forum()->prefixes(), 'title', 'prefix_id')
					]
				]);

		if ($this->access('forum', 'category_announce', $category_id))
		{
			$this->form()->add_rules([
				'announce' => [
					'type' => 'checkbox'
				]
			]);
		}

		if ($this->form()->is_valid($post))
		{
			$piece = $this->_piece_jointe_envoyee($fichiers);

			if ($refus = $this->moderation->lien_refuse((int) $this->user->id, $post['title'], $post['message']))
			{
				// Le texte reste dans le formulaire, à corriger.
				notify($refus['message'], 'danger');
			}
			else if (isset($piece['erreur']))
			{
				// Une pièce jointe refusée : rien n'est publié, le texte reste à renvoyer (audit du 2026-11-02).
				notify($piece['erreur'], 'danger');
			}
			else if ($this->_modele_forum()->titre_trop_long($post['title']))
			{
				notify($this->lang('Ce titre est trop long : raccourcis-le.'), 'danger');
			}
			else if ($trop = $this->_debit_depasse('sujet'))
			{
				notify($trop, 'danger');
			}
			else if (!$topic_id = $this->model()->add_topic(	$forum_id,
																$post['title'],
																$post['message'],
																!empty($post['announce']) && in_array('on', $post['announce'])))
			{
				notify($this->lang('Rien n\'a été publié : le site n\'a pas pu enregistrer ton message. Ton texte est gardé, réessaie.'), 'danger');
			}
			else
			{
				if ($piece)
				{
					// Le message d'ouverture du sujet porte la pièce jointe.
					$this->_joindre_piece_jointe((int) $this->db->select('message_id')->from('nf_forum_topics')->where('topic_id', (int) $topic_id)->row(), $piece);
				}

				$this->_modele_forum()->set_prefix((int) $topic_id, (int) ($post['prefix'] ?? 0) ?: NULL);

				notify($this->lang('Sujet ajouté'));

				redirect('forum/topic/'.$topic_id.'/'.url_title($post['title']));
			}
		}

		$panels = $this->array;

		if ($errors = $this->form()->get_errors())
		{
			$panels->append($this	->panel()
									->heading($this->lang('Veuillez remplir tous les champs'), 'fas fa-exclamation-triangle')
									->color('danger'));
		}

		$panels->append($this	->panel()
								->heading($this->lang('Nouveau sujet'), 'fas fa-pencil-alt')
								->body($this->view('new', [
									'form_id'     => $this->form()->token(),
									'post'        => $post,
									'forum_id'    => $forum_id,
									'category_id' => $category_id,
									'title'       => $title,
									'prefixes'    => $this->_modele_forum()->prefixes(),
									'fichiers'    => $fichiers
								]), FALSE));

		return $panels;
	}

	public function _topic($topic_id, $title, $forum_id, $forum_title, $category_id, $views, $nb_users, $nb_messages, $is_announce, $is_locked, $topic, $messages, $prefix_id = 0, $solution_id = 0, $topic_user_id = 0)
	{
		// Un sujet n'a pas de langue à lui (seuls les forums ont des titres traduits) : sa canonique est dans
		// la langue première du site.
		nf_seo_sans_langue();

		$prefixes      = $this->_modele_forum()->prefixes();
		$peut_resoudre = ($this->user() && (int) $topic_user_id === (int) $this->user->id) || $this->access('forum', 'category_modify', $category_id);
		$solution      = NULL;

		foreach ($messages as $m)
		{
			if ((int) $m['message_id'] === (int) $solution_id && $m['message'] !== NULL)
			{
				$solution = $m;
			}
		}

		// La solution peut être sur une autre page que celle affichée : on va la chercher.
		if ($solution_id && !$solution)
		{
			$solution = $this->db->select('message_id', 'user_id', 'message')->from('nf_forum_messages')->where('message_id', (int) $solution_id)->where('deleted_at', NULL)->row() ?: NULL;
		}

		$this	->title($title)
				->_breadcrumb($category_id, $forum_id)
				->breadcrumb()
				->js('delete');

		$last_message_read = NULL;

		$is_last_page = $nb_messages <= $this->module->pagination->get_items_per_page() || $this->module->pagination->get_page() == ceil($nb_messages / $this->module->pagination->get_items_per_page());

		if ($this->user())
		{
			$last_message_date = $messages ? end($messages)['date'] : $topic['date'];
			$last_message_read = $this->db->select('UNIX_TIMESTAMP(date)')->from('nf_forum_topics_read')->where('user_id', $this->user->id)->where('topic_id', $topic_id)->row();

			$forum_read = $this->db	->select('MAX(UNIX_TIMESTAMP(date))')
									->from('nf_forum_read')
									->where('user_id', $this->user->id)
									->where('forum_id', [0, $forum_id])
									->row();

			if ($forum_read && $last_message_read)
			{
				$last_message_read = max($last_message_read, $forum_read);
			}
			else if ($forum_read)
			{
				$last_message_read = $forum_read;
			}

			if (empty($last_message_read) || $last_message_read < $last_message_date)
			{
				$this->db	->where('topic_id', $topic_id)
							->where('user_id', $this->user->id)
							->delete('nf_forum_topics_read');

				$this->db->insert('nf_forum_topics_read', [
					'user_id'  => $this->user->id,
					'topic_id' => $topic_id,
					'date'     => date('Y-m-d H:i:s', $last_message_date)
				]);

				if (count_view('forum_topic', $topic_id))
				{
					$this->db	->where('topic_id', $topic_id)
								->update('nf_forum_topics', 'views = views + 1');
				}

				if ($is_last_page)
				{
					$this->model()->get_topics($forum_id);
				}
			}
		}

		$gauche = '<a class="btn btn-light" href="'.url($this->url->back() ?: 'forum/'.$forum_id.'/'.url_title($forum_title)).'">'.$this->lang('Retour').'</a>';
		$droite = '';

		if ($pagination = $this->module->pagination->get_pagination())
		{
			$gauche .= '<div class="forum-outils-pagination">'.$pagination.'</div>';
		}

		if (!$is_locked && $this->access('forum', 'category_write', $category_id))
		{
			$page = '';

			if ($nb_messages > $this->module->pagination->get_items_per_page() && $this->module->pagination->get_page() != ($last_page = ceil($nb_messages / $this->module->pagination->get_items_per_page())))
			{
				$page = url('forum/topic/'.$topic_id.'/'.url_title($title).'/page/'.$last_page);
			}

			$droite .= '<a class="btn btn-primary" href="'.$page.'#reply">'.$this->lang('Répondre').'</a>';
		}

		if (($this->user() && $topic['user_id'] == $this->user->id) || $this->access('forum', 'category_delete', $category_id))
		{
			$droite .= '<a class="btn btn-light delete" href="'.url('forum/message/delete/'.$topic['message_id'].'/'.url_title($title)).'" data-bs-toggle="tooltip" title="'.$this->lang('Supprimer le sujet').'">'.icon('fas fa-times').'</a>';
		}

		if ($this->access('forum', 'category_lock', $category_id))
		{
			if ($is_locked)
			{
				$droite .= '<a class="btn btn-light" href="'.$this->csrf_url('forum/lock/'.$topic_id.'/'.url_title($title)).'" data-bs-toggle="tooltip" title="'.$this->lang('Déverrouiller le sujet').'">'.icon('fas fa-unlock').'</a>';
			}
			else
			{
				$droite .= '<a class="btn btn-light" href="'.$this->csrf_url('forum/lock/'.$topic_id.'/'.url_title($title)).'" data-bs-toggle="tooltip" title="'.$this->lang('Verrouiller le sujet').'">'.icon('fas fa-lock').'</a>';
			}
		}

		if ($this->access('forum', 'category_announce', $category_id))
		{
			if ($is_announce)
			{
				$droite .= '<a class="btn btn-light" href="'.$this->csrf_url('forum/announce/'.$topic_id.'/'.url_title($title)).'" data-bs-toggle="tooltip" title="'.$this->lang('Retirer des annonces').'">'.icon('far fa-flag').'</a>';
			}
			else
			{
				$droite .= '<a class="btn btn-light" href="'.$this->csrf_url('forum/announce/'.$topic_id.'/'.url_title($title)).'" data-bs-toggle="tooltip" title="'.$this->lang('Mettre en annonce').'">'.icon('fas fa-flag').'</a>';
			}
		}

		if ($this->access('forum', 'category_move', $category_id))
		{
			$droite .= '<span class="btn btn-light topic-move" data-bs-toggle="tooltip" data-modal-ajax="'.url('ajax/forum/topic/move/'.$topic_id.'/'.url_title($title)).'" title="'.$this->lang('Déplacer le sujet').'">'.icon('fas fa-reply fa-flip-horizontal').'</span>';
		}

		// Phase 7-bis : Split / Merge (mod avancée)
		if ($this->access('forum', 'category_modify', $category_id))
		{
			$droite .= '<a class="btn btn-light" href="'.url('admin/forum/topic/split/'.$topic_id.'/'.url_title($title)).'" data-bs-toggle="tooltip" title="'.$this->lang('Scinder le sujet').'">'.icon('fas fa-cut').'</a>';
			$droite .= '<a class="btn btn-light" href="'.url('admin/forum/topic/merge/'.$topic_id.'/'.url_title($title)).'" data-bs-toggle="tooltip" title="'.$this->lang('Fusionner avec un autre sujet').'">'.icon('fas fa-compress-arrows-alt').'</a>';
		}

		$panels = $this->array;

		if ($is_locked)
		{
			$panels->append($this	->panel()
									->heading('<a name="reply"></a>'.$this->lang('Le sujet est verrouillé'), 'fas fa-exclamation-triangle')
									->color('danger'));
		}

		$panels->append($this	->panel()
								->body($this->view('topic', array_merge($topic, [
									'category_id'       => $category_id,
									'topic_id'          => $topic_id,
									'title'             => $title,
									'views'             => $views,
									'last_message_read' => $last_message_read,
									'is_subscribed'     => $this->user() ? $this->model()->is_subscribed($topic_id, $this->user->id) : FALSE,
									'prefixe'           => $prefixes[(int) $prefix_id] ?? NULL,
									'solution'          => $solution
								])), FALSE));

		$actions = $this->panel()
						->body($this->_outils($gauche, $droite))
						->style('card-transparent');

		if (!empty($messages))
		{
			$panels->append($actions);

			$panels->append($this	->panel()
									->body($this->view('messages', [
										'category_id'       => $category_id,
										'topic_id'          => $topic_id,
										'title'             => $title,
										'nb_users'          => $nb_users,
										'nb_messages'       => $nb_messages,
										'messages'          => $messages,
										'last_message_read' => $last_message_read,
										'is_locked'         => $is_locked,
										'solution_id'       => (int) $solution_id,
										'peut_resoudre'     => $peut_resoudre,
										'jeton'             => $peut_resoudre ? $this->csrf_token() : ''
									]), FALSE));
		}

		$panels->append($actions);

		if ($is_last_page && $this->access('forum', 'category_write', $category_id) && !$is_locked
			&& ($bloque = $this->moderation->is_blocked_for((int) $this->user->id, 'forum.message_post')))
		{
			// Une sanction qui ferme le forum : à la place du formulaire de réponse, ce qu'elle interdit et jusqu'à quand.
			$panels->append($this->moderation->panneau($bloque, (string) $this->lang('Répondre au sujet'), 'far fa-file-alt'));
		}
		else if ($is_last_page && $this->access('forum', 'category_write', $category_id) && !$is_locked)
		{
			$fichiers = !$this->moderation->is_blocked_for((int) $this->user->id, 'forum.message_attach');

			// La pièce jointe n'est plus une règle du formulaire (cf. _new() ; audit du 2026-11-02).
			$this	->form()
					->add_rules([
						'message' => [
							'type'  => 'editor',
							'rules' => 'required'
						]
					])
					->add_submit($this->lang('Répondre'), 'fas fa-reply');

			$refus = NULL;

			if ($this->form()->is_valid($post))
			{
				$piece = $this->_piece_jointe_envoyee($fichiers);
				$trop  = NULL;

				if ($refus = $this->moderation->lien_refuse((int) $this->user->id, $post['message']))
				{
					// La réponse reste dans le formulaire, à corriger.
					notify($refus['message'], 'danger');
				}
				else if (isset($piece['erreur']) || ($trop = $this->_debit_depasse('reponse')))
				{
					// Pièce jointe refusée ou trop de réponses d'affilée : rien n'est publié, la réponse reste dans le
					// formulaire (audit du 2026-11-02).
					$refus = ['message' => $piece['erreur'] ?? $trop];
					notify($refus['message'], 'danger');
				}
				else if (!$message_id = $this->model()->add_message($topic_id, $post['message'], !empty($_GET['reply_to']) ? (int)$_GET['reply_to'] : NULL))
				{
					$refus = ['message' => $this->lang('Rien n\'a été publié : le site n\'a pas pu enregistrer ton message. Ton texte est gardé, réessaie.')];
					notify($refus['message'], 'danger');
				}
				else
				{
					if ($piece)
					{
						$this->_joindre_piece_jointe((int) $message_id, $piece);
					}

					//notify('success', $this->lang('Réponse ajoutée avec succès'));

					$page = '';

					if (++$nb_messages > $this->module->pagination->get_items_per_page())
					{
						$page = '/page/'.ceil($nb_messages / $this->module->pagination->get_items_per_page());
					}

					redirect('forum/topic/'.$topic_id.'/'.url_title($title).$page.'#'.$message_id);
				}
			}

			if ($errors = $this->form()->get_errors())
			{
				$panels->append($this	->panel()
										->heading('<a name="reply"></a>'.$this->lang('Veuillez remplir un message'), 'fas fa-exclamation-triangle')
										->color('danger')
				);
			}

			$panels->append($this	->panel()
									->heading('<a name="reply"></a>'.$this->lang('Répondre au sujet'), 'far fa-file-alt')
									->body($this->view('new', [
										'form_id'  => $this->form()->token(),
										'post'     => $refus ? $post : NULL,
										'fichiers' => $fichiers
									]), FALSE));
		}

		return $panels;
	}

	/** Une pièce jointe, après les contrôles de son sujet (Checker::_piece_jointe()). */
	public function _piece_jointe($chemin, $nom, $type)
	{
		nf_servir_piece_jointe($chemin, $nom, $type);
	}

	public function _subscribe($topic_id, $title)
	{
		// Les liens de suivi portent le jeton (views/topic.tpl.php, subscriptions.tpl.php ; audit du 2026-10-09).
		$this->check_csrf('forum/topic/'.$topic_id.'/'.url_title($title));

		$this->model()->subscribe($topic_id, $this->user->id);
		notify($this->lang('Tu es maintenant abonné(e) à ce sujet'));
		redirect('forum/topic/'.$topic_id.'/'.url_title($title));
	}

	public function _unsubscribe($topic_id, $title)
	{
		$this->check_csrf('forum/topic/'.$topic_id.'/'.url_title($title));

		$this->model()->unsubscribe($topic_id, $this->user->id);
		notify($this->lang('Tu es désabonné(e) de ce sujet'));
		redirect('forum/topic/'.$topic_id.'/'.url_title($title));
	}

	public function _search()
	{
		$query     = trim((string)($_GET['q']      ?? ''));
		$forum_id  = !empty($_GET['forum'])  ? (int)$_GET['forum']           : NULL;
		$author    = !empty($_GET['author']) ? trim((string)$_GET['author']) : NULL;
		$date_from = !empty($_GET['from'])   ? trim((string)$_GET['from'])   : NULL;
		$date_to   = !empty($_GET['to'])     ? trim((string)$_GET['to'])     : NULL;
		$sort      = in_array($_GET['sort'] ?? '', ['relevance', 'date_desc', 'date_asc']) ? $_GET['sort'] : 'relevance';

		$this	->title($this->lang('Recherche dans le forum'))
				->breadcrumb($this->lang('Forum'), 'forum')
				->breadcrumb($this->lang('Recherche'));

		$results = [];
		$too_short = FALSE;

		if ($query !== '')
		{
			if (strlen($query) < 3)
			{
				$too_short = TRUE;
			}
			else
			{
				$results = $this->model()->search_fulltext($query, $forum_id, $author, $date_from, $date_to, $sort);
			}
		}

		return $this->view('search/forum', [
			'query'     => $query,
			'forum_id'  => $forum_id,
			'author'    => $author,
			'date_from' => $date_from,
			'date_to'   => $date_to,
			'sort'      => $sort,
			'results'   => $results,
			'too_short' => $too_short,
			'forums'    => $this->model()->get_categories_list()
		]);
	}

	public function _subscriptions($subscriptions)
	{
		$this	->title($this->lang('Mes abonnements forum'))
				->breadcrumb($this->lang('Forum'), 'forum')
				->breadcrumb($this->lang('Mes abonnements'));

		// Découpée par pages de 20 (le checker) : les liens des pages suivent la liste.
		// Dans le cadre de l'espace membre (chantier A, étape A1) : le même menu qu'à toutes ses pages.
		$liste = $this->view('subscriptions', ['subscriptions' => $subscriptions]).$this->module->pagination->get_pagination();

		return ($espace = $this->module('user')) instanceof \NF\Modules\User\User ? $espace->espace($liste, 'forum/subscriptions') : $liste;
	}

	/**
	 * La pièce jointe envoyée avec un sujet ou une réponse (`$_FILES['attachment']`), contrôlée AVANT toute publication,
	 * comme la messagerie : NULL quand il n'y en a pas (ou que le membre n'a pas le droit d'en envoyer) ; sinon
	 * `['erreur' => …]`, ou le type lu dans le fichier et sa taille. La chaîne était morte (audit du 2026-11-02) : le
	 * champ était hors du tableau du formulaire, la règle sans dossier aurait rangé le fichier dans `upload/unknow/`, et
	 * le rattachement recevait un numéro au lieu du fichier et sortait aussitôt.
	 *
	 * @return array{erreur: string}|array{mime: string, taille: int}|null
	 */
	private function _piece_jointe_envoyee(bool $fichiers): ?array
	{
		$envoi = $_FILES['attachment'] ?? NULL;

		if (!$fichiers || !is_array($envoi) || !is_string($envoi['name'] ?? NULL) || $envoi['name'] === '' || ($envoi['error'] ?? NULL) === UPLOAD_ERR_NO_FILE)
		{
			return NULL;
		}

		$maximum = (int) $this->model()->get_max_size_bytes();

		if (in_array($envoi['error'] ?? NULL, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], TRUE))
		{
			return ['erreur' => (string) $this->lang('Fichier trop volumineux (%s, max %s)', human_size((int) ($envoi['size'] ?? 0)), human_size($maximum))];
		}

		if (($envoi['error'] ?? NULL) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $envoi['tmp_name']) || !($taille = (int) filesize((string) $envoi['tmp_name'])))
		{
			return ['erreur' => (string) $this->lang('Le fichier n’a pas pu être envoyé.')];
		}

		// La taille du fichier reçu, pas celle qu'annonce le navigateur.
		if (!\NF\Modules\Forum\Lib\Forum_Attachment_Rules::is_within_size($taille, $maximum))
		{
			return ['erreur' => (string) $this->lang('Fichier trop volumineux (%s, max %s)', human_size($taille), human_size($maximum))];
		}

		// Le type lu dans le fichier, ET l'extension de son nom : un script étiqueté « texte » passait (nf_piece_jointe_refusee()).
		$mime = function_exists('finfo_open') && ($finfo = finfo_open(FILEINFO_MIME_TYPE)) ? (string) finfo_file($finfo, (string) $envoi['tmp_name']) : '';

		if ($mime === '' || !\NF\Modules\Forum\Lib\Forum_Attachment_Rules::is_allowed_mime($mime, $this->model()->get_allowed_mimes()) || nf_piece_jointe_refusee($envoi['name']))
		{
			return ['erreur' => (string) $this->lang('Type de fichier non autorisé : %s', $mime !== '' ? $mime : '?')];
		}

		return ['mime' => $mime, 'taille' => $taille];
	}

	/**
	 * Range la pièce jointe contrôlée dans `upload/forum/` — que le serveur web ne sert pas : le site la donne lui-même
	 * à qui peut lire le sujet (forum/piece-jointe, Checker::_piece_jointe()) — et la rattache au message (audit du
	 * 2026-11-02). Sur la démonstration, File::uploaded_file() refuse tout fichier.
	 *
	 * @param array{mime: string, taille: int} $piece
	 */
	private function _joindre_piece_jointe(int $message_id, array $piece): void
	{
		$fichier = $message_id ? File::uploaded_file($_FILES['attachment'], 'forum') : NULL;

		if (!$fichier || empty($fichier->id))
		{
			notify($this->lang('Le fichier n’a pas pu être envoyé.'), 'danger');
			return;
		}

		$this->model()->attach_file($message_id, (int) $fichier->id, $piece['taille'], $piece['mime']);
	}

	/**
	 * La limite de débit des sujets et des réponses, dans l'esprit de la messagerie et des commentaires (audit du
	 * 2026-11-02) : le forum n'en avait aucune. NULL quand l'envoi peut partir — il est alors compté —, sinon le refus.
	 * Sujets : 5 en 10 minutes, puis 10 minutes d'attente ; réponses : 10 par minute, puis 5 minutes.
	 */
	private function _debit_depasse(string $quoi): ?string
	{
		$cle  = 'forum:'.($quoi === 'sujet' ? 'sujet' : 'reponse').':user:'.(int) $this->user->id;
		$etat = $this->rate_limit->check($cle);

		if (!$etat['allowed'])
		{
			return (string) $this->lang('Tu publies trop vite sur le forum. Réessaye dans %d minute(s).', (int) max(1, ceil($etat['retry_after'] / 60)));
		}

		if ($quoi === 'sujet')
		{
			$this->rate_limit->hit($cle, 5, 600, 600);
		}
		else
		{
			$this->rate_limit->hit($cle, 10, 60, 300);
		}

		return NULL;
	}

	public function _topic_announce($topic_id, $title, $is_announce, $is_locked)
	{
		// Comme le verrou : le lien porte le jeton, sans quoi un lien piégé épinglait ou dépinglait un sujet (audit du 2026-10-09).
		$this->check_csrf('forum/topic/'.$topic_id.'/'.url_title($title));

		$this->db	->where('topic_id', $topic_id)
					->update('nf_forum_topics', [
						'status' => (string)($is_announce ? ($is_locked ? -1 : 0) : ($is_locked ? -2 : 1))
					]);
		//notify('success', $this->lang('topic mis en annonce ou pas...'));
		redirect('forum/topic/'.$topic_id.'/'.url_title($title));
	}

	public function _topic_lock($topic_id, $title, $is_announce, $is_locked)
	{
		// Un lien d'action : il porte le jeton de session, sans quoi un lien piégé verrouillait le sujet.
		$this->check_csrf('forum/topic/'.$topic_id.'/'.url_title($title));

		$this->db	->where('topic_id', $topic_id)
					->update('nf_forum_topics', [
						'status' => (string)($is_locked ? ($is_announce ? 1 : 0) : ($is_announce ? -2 : -1))
					]);
		//notify('success', $this->lang('topic verrouillé ou pas...'));
		redirect('forum/topic/'.$topic_id.'/'.url_title($title));
	}

	public function _message_edit($message_id, $topic_id, $title, $is_topic, $message, $category_id, $forum_id, $user_id, $locked)
	{
		$this	->title($this->lang($is_topic ? 'Édition du sujet' : 'Édition du message'))
				->_breadcrumb($category_id, $forum_id)
				->breadcrumb($title, 'forum/topic/'.$topic_id.'/'.url_title($title))
				->breadcrumb();

		if ($bloque = $this->moderation->is_blocked_for((int) $this->user->id, 'forum.message_edit'))
		{
			return $this->moderation->panneau($bloque, (string) $this->lang($is_topic ? 'Édition du sujet' : 'Édition du message'), 'fas fa-pencil-alt');
		}

		$this	->form()
				->add_rules([
					'message' => [
						'type'  => 'editor',
						'rules' => 'required'
					]
				]);

		if ($is_topic)
		{
			$this->form()->add_rules([
				'title' => [
					'rules' => 'required'
				],
				'prefix' => [
					'type'   => 'select',
					'values' => ['' => ''] + array_column($this->_modele_forum()->prefixes(), 'title', 'prefix_id')
				]
			]);
		}

		$refus = NULL;

		if ($this->form()->is_valid($post)
			&& !($refus = $this->_modele_forum()->titre_trop_long($post['title'] ?? '') ? ['message' => $this->lang('Ce titre est trop long : raccourcis-le.')] : NULL)
			&& !($refus = $this->moderation->lien_refuse((int) $this->user->id, $post['title'] ?? NULL, $post['message'])))
		{
			if ($is_topic && $title != $post['title'])
			{
				$this->db	->where('topic_id', $topic_id)
							->update('nf_forum_topics', [
								'title' => $post['title']
							]);
			}

			if ($is_topic)
			{
				$this->_modele_forum()->set_prefix((int) $topic_id, (int) ($post['prefix'] ?? 0) ?: NULL);
			}

			$this->db	->where('message_id', $message_id)
						->update('nf_forum_messages', [
							'message' => $post['message']
						]);

			// Les mentions du texte modifié : seuls les membres NOUVELLEMENT cités sont rendus, donc notifiés (audit du 2026-11-02).
			$mentioned_users = $this->model()->record_mentions($message_id, $this->user->id, $post['message']);

			$this->events->fire('forum.post.edited', [
				'message_id'      => (int)$message_id,
				'topic_id'        => (int)$topic_id,
				'forum_id'        => (int)$forum_id,
				'user_id'         => $this->user->id,
				'old_message'     => $message,
				'new_message'     => $post['message'],
				'is_topic'        => (bool)$is_topic,
				'mentioned_users' => $mentioned_users
			]);

			//notify('success', $this->lang('Message modifié avec succès'));

			redirect('forum/topic/'.$topic_id.'/'.url_title($is_topic ? $post['title'] : $title));
		}
		else if ($refus)
		{
			notify($refus['message'], 'danger');
		}

		$panels = $this->array;

		if ($errors = $this->form()->get_errors())
		{
			$panels->append($this	->panel()
									->heading($this->lang($is_topic ? 'Veuillez remplir tous les champs' : 'Veuillez remplir un message'), 'fas fa-exclamation-triangle')
									->color('danger')
			);
		}

		$panels->append($this	->panel()
								->heading($this->lang($is_topic ? 'Édition du sujet' : 'Édition du message'), 'far fa-file-alt')
								->body($this->view('new', [
									'form_id'  => $this->form()->token(),
									'post'     => $post,
									'topic_id' => $topic_id,
									'is_topic' => $is_topic,
									'title'    => $title,
									'message'  => $message,
									'user_id'  => $user_id,
									'prefixes' => $is_topic ? $this->_modele_forum()->prefixes() : [],
									'prefix'   => $is_topic ? (int) $this->db->select('prefix_id')->from('nf_forum_topics')->where('topic_id', $topic_id)->row() : 0
								]), FALSE));

		return $panels;
	}

	public function _message_delete($message_id, $title, $topic_id, $forum_id, $is_topic)
	{
		$this	->title($this->lang($is_topic ? 'Suppression du topic' : 'Suppression du message'))
				->subtitle($title)
				->form()
				->confirm_deletion($this->lang('Confirmation de suppression'), $is_topic ? $this->lang('Êtes-vous sûr(e) de vouloir supprimer le sujet <b>%s</b> ?', $title) : $this->lang('Êtes-vous sûr(e) de vouloir supprimer ce message ?'));

		if ($this->form()->is_valid())
		{
			$delete = TRUE;
			$is_self_delete = $this->user() && (int)$this->db->select('user_id')->from('nf_forum_messages')->where('message_id', $message_id)->row() === (int)$this->user->id;
			$reason = $is_self_delete ? 'self' : 'moderation';

			// Un message signalé ne s'efface pas par son auteur tant que la modération ne l'a pas examiné : la preuve partait
			// avec lui (Moderation::is_message_locked(), qu'aucun code n'appelait — audit du 2026-10-09).
			if ($is_self_delete && $this->moderation->is_message_locked('forum', (int) $message_id))
			{
				notify($this->lang('Ce message est signalé : il ne peut pas être supprimé tant que la modération ne l’a pas examiné.'), 'warning');
				redirect('forum/topic/'.$topic_id.'/'.url_title($title));
			}

			// Le sujet entier part avec ses réponses, sans corbeille : son auteur ne l'efface donc que s'il n'y a écrit que
			// lui, et pas une fois verrouillé. Il effaçait le fil d'une dispute, réponses signalées comprises (audit du
			// 2026-11-02).
			if ($is_self_delete && $is_topic && !$this->access('forum', 'category_delete', (int) $this->db->select('parent_id')->from('nf_forum')->where('forum_id', $forum_id)->row())
				&& ($this->db->select('COUNT(*)')->from('nf_forum_messages')->where('topic_id', $topic_id)->where('user_id !=', (int) $this->user->id)->row()
					|| in_array((string) $this->db->select('status')->from('nf_forum_topics')->where('topic_id', $topic_id)->row(), ['-2', '-1'], TRUE)))
			{
				notify($this->lang('Ce sujet a des réponses d’autres membres : seule la modération peut le supprimer.'), 'warning');
				redirect('forum/topic/'.$topic_id.'/'.url_title($title));
			}

			if ($is_topic)
			{
				$count_messages = $this->model()->count_messages($topic_id);

				$this->db	->where('topic_id', $topic_id)
							->delete('nf_forum_topics');

				$this->db	->where('forum_id', $forum_id)
							->update('nf_forum', 'count_topics = count_topics - 1');

				$this->db	->where('forum_id', $forum_id)
							->update('nf_forum', 'count_messages = count_messages - '.$count_messages);
			}
			else if ($this->db->select('message_id')->from('nf_forum_messages')->where('topic_id', $topic_id)->order_by('message_id DESC')->row() == $message_id)
			{
				$this->db	->where('message_id', $message_id)
							->delete('nf_forum_messages');

				$this->db	->where('topic_id', $topic_id)
							->update('nf_forum_topics', 'count_messages = count_messages - 1');

				$this->db	->where('forum_id', $forum_id)
							->update('nf_forum', 'count_messages = count_messages - 1');

				if (($last_message_id = $this->db->select('message_id')->from('nf_forum_messages')->where('topic_id', $topic_id)->order_by('message_id DESC')->row()) &&
					 $last_message_id != $this->db->select('message_id')->from('nf_forum_topics')->where('topic_id', $topic_id)->row())
				{
					$this->db	->where('topic_id', $topic_id)
								->update('nf_forum_topics', [
									'last_message_id' => $last_message_id
								]);
				}
			}
			else
			{
				// Soft-delete : message=NULL + audit trail dans deleted_at/by/reason
				$this->db	->where('message_id', $message_id)
							->update('nf_forum_messages', 'message = NULL, deleted_at = CURRENT_TIMESTAMP, deleted_by = '.(int)($this->user() ? $this->user->id : 0).', deleted_reason = "'.$this->db->escape_string($reason).'"');

				$delete = FALSE;
			}

			$this->events->fire('forum.post.deleted', [
				'message_id'   => (int)$message_id,
				'topic_id'     => (int)$topic_id,
				'forum_id'     => (int)$forum_id,
				'is_topic'     => (bool)$is_topic,
				'hard_delete'  => $delete,
				'deleted_by'   => $this->user() ? $this->user->id : NULL,
				'reason'       => $reason
			]);

			if ($delete)
			{
				$last_message_id = $this->model()->get_last_message_id($forum_id);

				$this->db	->where('forum_id', $forum_id)
							->update('nf_forum', [
								'last_message_id' => $last_message_id
							]);
			}

			if ($is_topic)
			{
				redirect('forum/'.$forum_id.'/'.url_title($this->db()->select($this->_modele_forum()->titre_forum('f'))->from('nf_forum f')->where('f.forum_id', $forum_id)->row()));
			}
			else
			{
				$nb_messages = $this->db()->from('nf_forum_messages')->where('topic_id', $topic_id)->count() - 1;

				$page = '';

				if ($nb_messages > $this->config->forum_messages_per_page)
				{
					$page = '/page/'.ceil($nb_messages / $this->config->forum_messages_per_page);
				}

				$last_message_id = $this->db()	->select('message_id')
												->from('nf_forum_messages')
												->where('topic_id',     $topic_id)
												->where('message_id <', $message_id)
												->order_by('message_id DESC')
												->row();

				redirect('forum/topic/'.$topic_id.'/'.url_title($title).$page.'#'.$last_message_id);
			}

			return 'OK';
		}

		return $this->form()->display();
	}

	public function mark_all_as_read()
	{
		$this->check_csrf('forum');

		$this->model()->mark_all_as_read();
		//notify('success', $this->lang('Tous les messages sont désormais considéré comme étant lus'));
		redirect('forum');
	}

	public function _mark_all_as_read($forum_id, $title)
	{
		$this->check_csrf('forum/'.$forum_id.'/'.url_title($title));

		foreach (array_merge([$forum_id], $this->db->select('forum_id')->from('nf_forum')->where('parent_id', $forum_id)->where('is_subforum', TRUE)->get()) as $id)
		{
			$this->model()->mark_all_as_read($id);
		}

		//notify('success', $this->lang('Tous les messages du forum <b>%s</b> sont désormais considéré comme étant lus', $title));
		redirect('forum/'.$forum_id.'/'.url_title($title));
	}

	private function _breadcrumb($category_id, $forum_id)
	{
		if ($category = $this->db->select($this->_modele_forum()->titre_categorie('c'))->from('nf_forum_categories c')->where('c.category_id', $category_id)->row())
		{
			$this->breadcrumb($category, 'forum');
		}

		if (list($title, $parent_forum_id) = array_values($this->db->select($this->_modele_forum()->titre_forum('f'), 'IF(f.is_subforum = "1", f.parent_id, 0)')->from('nf_forum f')->where('f.forum_id', $forum_id)->row()))
		{
			if ($parent_forum_id && $parent_forum = $this->db->select($this->_modele_forum()->titre_forum('f'))->from('nf_forum f')->where('f.forum_id', $parent_forum_id)->row())
			{
				$this->breadcrumb($parent_forum, 'forum/'.$parent_forum_id.'/'.url_title($parent_forum));
			}

			$this->breadcrumb($title, 'forum/'.$forum_id.'/'.url_title($title));
		}

		return $this;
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

	/** Marque, ou retire, la réponse qui résout le sujet. */
	public function _solution($message)
	{
		$adresse = 'forum/topic/'.$message['topic_id'].'/'.url_title($message['title']);

		$this->check_csrf($adresse);

		$actuelle = (int) $this->db->select('solution_message_id')->from('nf_forum_topics')->where('topic_id', $message['topic_id'])->row();
		$nouvelle = $actuelle === (int) $message['message_id'] ? NULL : (int) $message['message_id'];

		if ($this->_modele_forum()->set_solution((int) $message['topic_id'], $nouvelle))
		{
			notify($nouvelle ? $this->lang('Réponse marquée comme solution.') : $this->lang('Solution retirée.'));
		}

		redirect($adresse.'#'.(int) $message['message_id']);
	}

	/** Les pastilles de préfixes au-dessus des listes d'un forum : « Tous », puis chaque préfixe. */
	private function _filtres_prefixes(array $prefixes, int $actif, $forum_id, $title): string
	{
		if (!$prefixes)
		{
			return '';
		}

		$adresse = url('forum/'.$forum_id.'/'.url_title($title));
		$html    = '<nav class="forum-filtres" aria-label="'.$this->lang('Préfixes').'"><a class="'.(!$actif ? 'actif' : '').'" href="'.$adresse.'">'.$this->lang('Tous').'</a>';

		foreach ($prefixes as $p)
		{
			$html .= '<a class="'.($actif === $p['prefix_id'] ? 'actif' : '').'" href="'.$adresse.'?prefixe='.$p['prefix_id'].'">'.nf_texte($p['title']).'</a>';
		}

		return $html.'</nav>';
	}

	/**
	 * La barre d'un forum ou d'un sujet : Retour et la pagination à gauche ; à droite, Répondre (ou Nouveau sujet) et les
	 * outils de modération, le PREMIER écrit au bout, comme les boutons flottants qu'elle remplace. Deux groupes souples
	 * avec un écart dans les deux sens (css/forum.css) : les flottants passaient à la ligne sans écart, deux rangs collés
	 * au téléphone (vu sur la démo, 2026-10-06).
	 */
	private function _outils(string $gauche, string $droite): string
	{
		return '<div class="forum-outils"><div class="forum-outils-gauche">'.$gauche.'</div>'
			.($droite !== '' ? '<div class="forum-outils-droite">'.$droite.'</div>' : '').'</div>';
	}

}
