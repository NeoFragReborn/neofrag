<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 *
 * Controller user-side du module talks (Phase 2 unifié).
 */

namespace NF\Modules\Talks\Controllers;

use NF\NeoFrag\Erreur_SQL;
use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;
use NF\NeoFrag\Models\File;
use NF\Modules\Talks\Security;

require_once __DIR__ . '/../security.php';

class Index extends Controller_Module
{
	public function index()
	{
		// Filtre : private (DM + group) | public | all (default)
		$filter = (string)($_GET['type'] ?? 'all');
		if (!in_array($filter, ['all', 'private', 'public'], TRUE))
		{
			$filter = 'all';
		}

		$titles = [
			'all'     => $this->lang('Toutes mes discussions'),
			'private' => $this->lang('Messagerie privée'),
			'public'  => $this->lang('Salons publics')
		];
		$icons = [
			'all'     => 'far fa-comments',
			'private' => 'far fa-envelope',
			'public'  => 'fas fa-hashtag'
		];

		$this	->title($titles[$filter])
				->icon($icons[$filter]);

		$user_id  = $this->user->id;
		$is_admin = (bool)$this->access->effective_admin();

		$all_conversations = $this->_talks()->get_my_conversations($user_id);
		$publics_all       = $this->_talks()->get_public_channels($user_id, $is_admin);

		// Filtre des "private" = direct + group
		$private = array_values(array_filter($all_conversations, function($c){
			return in_array($c['type'], ['direct', 'group'], TRUE);
		}));

		// "public" filter = uniquement les salons publics rejoints
		$publics_joined = array_values(array_filter($all_conversations, function($c){
			return $c['type'] === 'public';
		}));

		// Décide ce qu'on montre selon le filtre
		switch ($filter)
		{
			case 'private':
				$conversations = $private;
				$publics       = []; // on cache la liste publics dans la vue private
				break;

			case 'public':
				$conversations = $publics_joined;
				$publics       = $publics_all;
				break;

			default: // all
				$conversations = $all_conversations;
				$publics       = $publics_all;
		}

		if ($this->access('talks', 'create_conversation'))
		{
			$this->add_action(
				$this->button($this->lang('Nouvelle conversation'), 'fas fa-plus', 'primary')
					->url('talks/new'.($filter === 'private' ? '?type=direct' : ''))
			);
		}

		return $this->view('user/index', [
			'conversations' => $conversations,
			'publics'       => $publics,
			'user_id'       => $user_id,
			'filter'        => $filter,
			'counts'        => [
				'private' => count($private),
				'public'  => count($publics_joined),
				'all'     => count($all_conversations)
			]
		]);
	}

	public function _new()
	{
		$this	->title($this->lang('Nouvelle conversation'))
				->breadcrumb($this->lang('Mes conversations'), 'talks');

		if ($bloque = $this->moderation->is_blocked_for((int) $this->user->id, 'talks.create_conversation'))
		{
			return $this->moderation->panneau($bloque, (string) $this->lang('Nouvelle conversation'), 'fas fa-plus');
		}

		// Pré-remplir destinataire si user passé en query (?user=alice)
		$prefill_user = !empty($_GET['user']) ? trim((string)$_GET['user']) : '';
		$prefill_type = !empty($_GET['type']) && in_array($_GET['type'], ['direct', 'group', 'public'], TRUE)
					? $_GET['type']
					: 'group';

		$prefill_user_id = NULL;
		if ($prefill_user)
		{
			$prefill_user_id = \NF\Modules\User\User::membre_par_pseudo($prefill_user);
		}

		// Liste des users disponibles pour invitation
		$users = $this->db	->select('id', 'username')
							->from('nf_user')
							->where('id !=', (int)$this->user->id)
							->where('id !=', nf_compte_masque())
							->where('deleted', '0')
							->order_by('username')
							->get();

		$user_options = [];
		foreach ($users as $u)
		{
			$user_options[(int)$u['id']] = $u['username'];
		}

		$default_name = $prefill_user
				? $this->lang('Discussion avec %s', $prefill_user)
				: '';

		// La base refuse un texte plus long que sa colonne, mesuré comme il s'enregistre : « & » y compte cinq caractères.
		$au_plus = fn (int $maximum): \Closure => fn ($valeur) => mb_strlen((string) $valeur) <= $maximum ? TRUE : $this->lang('Ce texte est trop long : il faut le raccourcir.');

		$form = $this->form()
			->add_rules([
				'name' => [
					'label' => $this->lang('Nom de la conversation'),
					'value' => $default_name,
					'rules' => 'required',
					'check' => $au_plus(150),
					'description' => $this->lang('Visible par tous les participants. Ex : "Strats Inferno", "Coordination match Alpha"...')
				],
				'type' => [
					'label'  => $this->lang('Type'),
					'type'   => 'select',
					'value'  => $prefill_type,
					'values' => [
						'direct' => $this->lang('Direct (1-1, message privé)'),
						'group'  => $this->lang('Groupe privé (sur invitation, plusieurs personnes)'),
						'public' => $this->lang('Salon public (visible et accessible à tous les membres connectés)')
					]
				],
				'description' => [
					'label' => $this->lang('Description (optionnel)'),
					'type'  => 'textarea',
					'check' => $au_plus(500)
				],
				'participants' => [
					'label'    => $this->lang('Inviter des membres (optionnel pour public)'),
					'type'     => 'select',
					'multiple' => TRUE,
					'values'   => $user_options,
					'value'    => $prefill_user_id ? [$prefill_user_id] : []
				]
			])
			->add_submit($this->lang('Créer'), 'fas fa-plus')
			->save();

		$refus = NULL;

		if ($form->is_valid($post) && !($refus = $this->moderation->lien_refuse((int) $this->user->id, $post['name'], $post['description'])))
		{
			$participants = isset($post['participants']) ? (array)$post['participants'] : [];

			try
			{
				$talk_id = $this->_talks()->create_conversation(
					$this->user->id,
					$post['type'],
					$post['name'],
					$post['description'],
					$participants
				);
			}
			catch (Erreur_SQL $e)
			{
				$talk_id = NULL;
			}

			if ($talk_id)
			{
				notify($this->lang('Conversation créée !'));
				redirect('talks/'.$talk_id.'/'.\url_title($post['name']));
			}

			notify($this->lang('Rien n’a été enregistré : la base de données a refusé l’écriture.'), 'danger');
		}
		else if ($refus)
		{
			notify($refus['message'], 'danger');
		}

		return $this->panel()
					->heading($this->lang('Nouvelle conversation'), 'fas fa-plus')
					->body($form->display());
	}

	/** Pourquoi cette pièce jointe ne part pas, NULL si elle peut partir. @param array<string, mixed> $piece une entrée de $_FILES */
	private function _piece_refusee(array $piece): ?string
	{
		if (nf_demo())
		{
			return (string) NeoFrag()->lang('Envoi de fichiers désactivé sur le site de démonstration.');
		}

		if (!empty($piece['error']))
		{
			return (string) NeoFrag()->lang('Erreur de transfert');
		}

		$validation = Security::validate_file($piece['tmp_name'], $this->_talks()->get_allowed_mimes(), $this->_talks()->get_max_size_bytes());

		if ($validation !== TRUE)
		{
			return (string) $validation;
		}

		// Le type lu dans le fichier, ET son extension : un script étiqueté « texte » passait (nf_piece_jointe_refusee()).
		return nf_piece_jointe_refusee((string) $piece['name']) ? (string) $this->lang('extension refusée') : NULL;
	}

	public function _view($talk_id, $title, $page = '')
	{
		$talk = $this->_talks()->user_can_access($talk_id, $this->user->id, (bool)$this->access->effective_admin());
		if (!$talk)
		{
			$this->error->unauthorized();
			return;
		}

		// Si user pas encore participant et talk public → join auto
		if ($talk['type'] === 'public' && !$this->_talks()->is_participant($talk_id, $this->user->id))
		{
			$this->_talks()->add_participant($talk_id, $this->user->id, 'member');
		}

		$this	->title($talk['name'])
				->icon($talk['type'] === 'public' ? 'fas fa-hashtag' : ($talk['type'] === 'group' ? 'fas fa-users' : 'fas fa-user'))
				->breadcrumb($this->lang('Mes conversations'), 'talks');

		// Action submit message + upload optionnel
		$brouillon = '';

		if (!empty($_POST['talk_message']) || !empty($_FILES['talk_attachment']['name']))
		{
			// Le formulaire porte le jeton de session : seul le filtre Sec-Fetch-Site/Origin du cœur protégeait l'envoi
			// (audit du 2026-11-02).
			$this->check_csrf('talks/'.$talk_id.'/'.\url_title($title));

			// Les sanctions, avant tout enregistrement : muet ou bannissement de la messagerie, bannissement du site, envoi
			// de fichiers, liens. Seuls le muet et l'envoi de fichiers étaient vérifiés (2026-10-09).
			$uid    = (int) $this->user->id;

			if (!$this->_talks()->peut_ecrire($talk))
			{
				notify($this->lang('Tu ne peux pas écrire dans ce salon.'), 'danger');
				redirect('talks/'.$talk_id.'/'.\url_title($title));
			}

			$bloque = $this->moderation->is_blocked_for($uid, 'talks.write')
				?: (!empty($_FILES['talk_attachment']['name']) ? $this->moderation->is_blocked_for($uid, 'talks.attach') : NULL)
				?: $this->moderation->lien_refuse($uid, (string) ($_POST['talk_message'] ?? ''));

			if ($bloque)
			{
				notify($bloque['message'], 'danger');
				redirect('talks/'.$talk_id.'/'.\url_title($title));
			}

			// Rate-limit anti-spam : max 10 messages / 60s par user, lockout 5 min si dépassé
			$rl_key = 'talks:msg:user:'.(int)$this->user->id;
			$rl_check = $this->rate_limit->check($rl_key);
			if (!$rl_check['allowed'])
			{
				notify($this->lang('Trop de messages envoyés. Réessaye dans %d secondes.', $rl_check['retry_after']), 'danger');
				redirect('talks/'.$talk_id.'/'.\url_title($title));
			}
			$this->rate_limit->hit($rl_key, 10, 60, 300);

			$message = Security::sanitize_message_text($_POST['talk_message'] ?? '');
			$message_id = NULL;

			// La pièce jointe se juge AVANT l'envoi : refusée après, elle laissait un message « [Pièce jointe] » sans rien dedans,
			// et un fichier trop lourd pour PHP disparaissait sans un mot (audit du 2026-12-29).
			$piece   = $_FILES['talk_attachment'] ?? [];
			$rejet   = empty($piece['name']) ? NULL : $this->_piece_refusee($piece);
			$fichier = NULL;

			// Gardé AVANT le message : le contraire prévenait les autres membres d'un message aussitôt retiré.
			if (!empty($piece['name']) && $rejet === NULL && !(($fichier = File::uploaded_file($piece, 'talks')) instanceof File))
			{
				$rejet = NeoFrag()->lang('Erreur de transfert');
			}

			if ($rejet !== NULL)
			{
				notify($this->lang('Pièce jointe rejetée : %s', $rejet), 'danger');
			}

			$fichier = $rejet === NULL ? $fichier : NULL;

			if ($message === '' && $fichier)
			{
				$message = '[' . $this->lang('Pièce jointe') . ']';
			}

			if ($message !== '' && mb_strlen($message) <= 2000)
			{
				$message_id = $this->_talks()->send_message($talk_id, $this->user->id, $message);
			}

			// Sans message, ou refusé par la base, le fichier ne reste pas.
			if ($fichier && (!$message_id || $this->_talks()->attach_file($message_id, $fichier->id, (int) filesize($fichier->path), Security::detect_real_mime($fichier->path) ?: 'application/octet-stream') === NULL))
			{
				$fichier->delete();

				if ($message_id)
				{
					notify($this->lang('Pièce jointe rejetée : %s', NeoFrag()->lang('Erreur de transfert')), 'danger');
				}
			}

			if ($message_id || $message === '')
			{
				redirect('talks/'.$talk_id.'/'.\url_title($title).'#bottom');
			}

			// Rien n'est parti : la page se rend avec le texte, à raccourcir ou à renvoyer. Il disparaissait sans un mot.
			$brouillon = (string) ($_POST['talk_message'] ?? '');
			notify($this->lang('Erreur lors de l\'envoi du message.').(mb_strlen($message) > 2000 ? ' '.$this->lang('Max 2000 caractères.') : ''), 'danger');
		}

		// Mark as read
		$this->_talks()->mark_read($talk_id, $this->user->id);

		$messages     = $this->_talks()->get_paginated_messages($talk_id, 50);
		// Ouvrir un salon public y inscrit : sa page montrait tous les membres du site, un par un (audit du 2026-12-29).
		$participants = $this->_talks()->get_participants($talk_id, FALSE, $talk['type'] === 'public' ? 30 : 0);
		$autres       = $talk['type'] === 'public' ? max(0, $this->_talks()->count_participants((int) $talk_id) - count($participants)) : 0;

		// Récupérer attachments groupés par message_id
		$msg_ids = array_map(function($m){ return (int)$m['message_id']; }, $messages);
		$attachments_map = $this->_talks()->get_attachments_for_messages($msg_ids);

		// Les messages que celui qui regarde peut supprimer ; un message du système, seulement s'il modère.
		$supprimables = [];

		foreach ($messages as $m)
		{
			$supprimables[(int) $m['message_id']] = empty($m['deleted_at']) && $this->_talks()->peut_supprimer($talk, (int) $m['user_id']);
		}

		// Actions footer
		$actions = [];
		if ($talk['type'] !== 'direct' && ($talk['creator_id'] == $this->user->id || $this->access('talks', 'admin_moderate')))
		{
			$actions[] = '<a href="'.url('talks/'.$talk_id.'/'.\url_title($title).'/invite').'" class="btn btn-sm btn-outline-primary">'.\icon('fas fa-user-plus').' '.$this->lang('Inviter').'</a>';
		}
		// "Quitter" = sortir du groupe/salon (hard, perd l'accès) — uniquement pour group/public
		if (in_array($talk['type'], ['group', 'public'], TRUE))
		{
			$actions[] = '<a href="'.$this->csrf_url('talks/'.$talk_id.'/'.\url_title($title).'/leave').'" class="btn btn-sm btn-outline-warning" data-confirm="'.nf_texte($this->lang('Quitter cette conversation ? Tu ne pourras plus la voir ni y répondre.')).'" data-confirm-style="warning">'.\icon('fas fa-sign-out-alt').' '.$this->lang('Quitter').'</a>';
		}
		// "Archiver" = soft hide, retrouvable dans /talks/archives, ne quitte pas
		$actions[] = '<a href="'.$this->csrf_url('talks/'.$talk_id.'/'.\url_title($title).'/archive').'" class="btn btn-sm btn-outline-secondary">'.\icon('fas fa-archive').' '.$this->lang('Archiver').'</a>';
		// "Supprimer pour moi" = soft-delete user-side, conservé 14j dans /talks/trash, restaurable
		$actions[] = '<a href="'.$this->csrf_url('talks/'.$talk_id.'/'.\url_title($title).'/delete').'" class="btn btn-sm btn-outline-danger" data-confirm="'.nf_texte($this->lang('Supprimer cette conversation pour toi ? Elle reste accessible aux autres participants. Tu peux la restaurer pendant 14 jours depuis la corbeille.')).'">'.\icon('far fa-trash-alt').' '.$this->lang('Supprimer').'</a>';

		return $this->view('user/view', [
			'talk'            => $talk,
			'talk_id'         => $talk_id,
			'title'           => $title,
			'brouillon'       => $brouillon,
			'messages'        => $messages,
			'attachments_map' => $attachments_map,
			'supprimables'    => $supprimables,
			'participants'    => $participants,
			'autres'          => $autres,
			'peut_ecrire'     => $this->_talks()->peut_ecrire($talk),
			'user_id'         => $this->user->id,
			'actions'         => $actions,
			'allowed_mimes'   => $this->_talks()->get_allowed_mimes(),
			'max_size_bytes'  => $this->_talks()->get_max_size_bytes(),
			'csrf'            => $this->csrf_token()
		]);
	}

	public function _invite($talk_id, $title)
	{
		// Le même droit de lecture que la page de la conversation (ligne ~189) : sans `effective_admin()`,
		// un administrateur voyait une conversation réservée à l'équipe, son bouton, puis un refus (403,
		// trouvé par check-liens le 2026-09-22).
		$talk = $this->_talks()->user_can_access($talk_id, $this->user->id, (bool)$this->access->effective_admin());
		// Jamais dans un tête-à-tête : l'invité lisait tout l'historique privé de l'autre (audit du 2026-11-02).
		if (!$talk || $talk['type'] === 'direct' || ($talk['creator_id'] != $this->user->id && !$this->access('talks', 'admin_moderate')))
		{
			$this->error->unauthorized();
			return;
		}

		$this	->title($this->lang('Inviter dans : %s', $talk['name']))
				->breadcrumb($this->lang('Mes conversations'), 'talks')
				->breadcrumb($talk['name'], 'talks/'.$talk_id.'/'.\url_title($title));

		// Inviter, c'est écrire dans la messagerie : muet ou banni de la messagerie (ou du site), l'avis à la place.
		if ($bloque = $this->moderation->is_blocked_for((int) $this->user->id, 'talks.write'))
		{
			return $this->moderation->panneau($bloque, (string) $this->lang('Inviter dans : %s', $talk['name']), 'fas fa-user-plus');
		}

		// Users non-participants
		$existing_ids = array_map(function($p){ return (int)$p['user_id']; }, $this->_talks()->get_participants($talk_id, TRUE));
		// Sans le compte masqué de la démonstration, comme la liste d'une nouvelle conversation (audit du 2026-11-02).
		$users = $this->db	->select('id', 'username')
							->from('nf_user')
							->where('deleted', '0')
							->where('id !=', nf_compte_masque());
		if (!empty($existing_ids))
		{
			$users->where('id NOT IN ('.implode(',', $existing_ids).')');
		}
		$users = $users->order_by('username')->get();

		$user_options = [];
		foreach ($users as $u)
		{
			$user_options[(int)$u['id']] = $u['username'];
		}

		$form = $this->form()
			->add_rules([
				'invitees' => [
					'label'    => $this->lang('Membres à inviter'),
					'type'     => 'select',
					'multiple' => TRUE,
					'values'   => $user_options,
					'rules'    => 'required'
				]
			])
			->add_submit($this->lang('Inviter'), 'fas fa-user-plus')
			->save();

		if ($form->is_valid($post))
		{
			$count = 0;
			foreach ((array)$post['invitees'] as $uid)
			{
				if ($this->_talks()->add_participant($talk_id, (int)$uid))
				{
					$count++;
				}
			}
			notify($this->lang('%d membre(s) invité(s)', $count));
			redirect('talks/'.$talk_id.'/'.\url_title($title));
		}

		return $this->panel()
					->heading($this->lang('Inviter des membres'), 'fas fa-user-plus')
					->body($form->display());
	}

	/** Une pièce jointe, à qui peut lire sa conversation (Checker::_piece_jointe()). */
	public function _piece_jointe($chemin, $nom, $type)
	{
		nf_servir_piece_jointe($chemin, $nom, $type);
	}

	public function _leave($talk_id, $title)
	{
		// Quitter, archiver, supprimer, désarchiver, restaurer : des liens qui portent le jeton (audit du 2026-10-09).
		$this->check_csrf('talks');

		$talk = $this->_talks()->get_conversation($talk_id);
		if (!$talk)
		{
			$this->error->unauthorized();
			return;
		}

		$this->_talks()->remove_participant($talk_id, $this->user->id);
		notify($this->lang('Tu as quitté la conversation'));
		redirect('talks');
	}

	public function _archive($talk_id, $title)
	{
		$this->check_csrf('talks');

		$talk = $this->_talks()->get_conversation($talk_id);
		if (!$talk)
		{
			$this->error->unauthorized();
			return;
		}

		$this->_talks()->archive_for_user($talk_id, $this->user->id);
		notify($this->lang('Conversation archivée'));
		redirect('talks');
	}

	public function _unarchive($talk_id, $title)
	{
		$this->check_csrf('talks/archives');

		$this->_talks()->unarchive_for_user($talk_id, $this->user->id);
		notify($this->lang('Conversation désarchivée'));
		redirect('talks/'.$talk_id.'/'.\url_title($title));
	}

	public function _delete($talk_id, $title)
	{
		$this->check_csrf('talks');

		// Soft-delete user-side : la conversation reste pour les autres participants,
		// conservée 14j pour modération unilatérale, restaurable depuis /talks/trash.
		$is_participant = $this->db	->select('1')
									->from('nf_talks_participants')
									->where('talk_id', (int)$talk_id)
									->where('user_id', (int)$this->user->id)
									->row();
		if (!$is_participant)
		{
			$this->error->unauthorized();
			return;
		}

		$this->_talks()->delete_for_user($talk_id, $this->user->id);
		notify($this->lang('Conversation supprimée. Tu peux la restaurer pendant 14 jours depuis la corbeille.'));
		redirect('talks');
	}

	public function _restore($talk_id, $title)
	{
		$this->check_csrf('talks/trash');

		// Restauration depuis la corbeille (soft-delete annulé) — accessible même si deleted_at NOT NULL.
		$is_participant = $this->db	->select('deleted_at')
									->from('nf_talks_participants')
									->where('talk_id', (int)$talk_id)
									->where('user_id', (int)$this->user->id)
									->row();
		if (!$is_participant)
		{
			$this->error->unauthorized();
			return;
		}

		$this->_talks()->restore_for_user($talk_id, $this->user->id);
		notify($this->lang('Conversation restaurée'));
		redirect('talks/'.$talk_id.'/'.\url_title($title));
	}

	public function _archives()
	{
		// Espace dédié archives (équivalent de l'ancien onglet "Archives" du module MP).
		$conversations = $this->_talks()->get_archived_conversations($this->user->id);

		$this	->title($this->lang('Conversations archivées'))
				->icon('fas fa-archive')
				->breadcrumb($this->lang('Mes conversations'), 'talks')
				->breadcrumb($this->lang('Archives'));

		$this->add_action(
			$this->button($this->lang('Mes conversations'), 'far fa-comments', 'secondary')->url('talks')
		);
		$this->add_action(
			$this->button($this->lang('Corbeille'), 'far fa-trash-alt', 'secondary')->url('talks/trash')
		);

		return $this->view('user/archives', [
			'conversations' => $conversations,
			'user_id'       => $this->user->id
		]);
	}

	public function _staff_chat_send()
	{
		// Endpoint POST dédié pour la chatbox staff du dashboard admin.
		// Évite la redirection vers /talks/{id}/{slug} après envoi : on send_message + redirect /admin.
		if (!$this->access->effective_admin())
		{
			redirect('admin');
		}

		// Le jeton de session, comme l'envoi depuis la page de la conversation (audit du 2026-11-02).
		$this->check_csrf('admin');

		$message = isset($_POST['talk_message']) ? trim((string)$_POST['talk_message']) : '';
		if ($message === '')
		{
			redirect('admin');
		}

		// Récupère le talk staff (audience='staff')
		$staff_talk = $this->db	->select('talk_id')
								->from('nf_talks')
								->where('type', 'public')
								->where('audience', 'staff')
								->where('deleted_at', NULL)
								->order_by('talk_id')
								->row(FALSE);
		// row(FALSE) : une colonne seule rendait sa valeur, `is_array()` répondait non, et le message
		// partait toujours sur « Aucun salon staff configuré » (relevé le 2026-10-03).
		if (!is_array($staff_talk) || empty($staff_talk['talk_id']))
		{
			notify($this->lang('Aucun salon staff configuré.'), 'danger');
			redirect('admin');
		}

		// Auto-join si pas déjà participant
		if (!$this->_talks()->is_participant((int)$staff_talk['talk_id'], (int)$this->user->id))
		{
			$this->_talks()->add_participant((int)$staff_talk['talk_id'], (int)$this->user->id, 'admin');
		}

		if (!$this->_talks()->send_message((int)$staff_talk['talk_id'], (int)$this->user->id, $message))
		{
			notify($this->lang('Erreur lors de l\'envoi du message.'), 'danger');
		}

		redirect('admin');
	}

	public function _trash()
	{
		// Corbeille : conversations soft-deleted dans les 14 derniers jours, restaurables.
		$conversations = $this->_talks()->get_recently_deleted_conversations($this->user->id, 14);

		$this	->title($this->lang('Corbeille'))
				->icon('far fa-trash-alt')
				->breadcrumb($this->lang('Mes conversations'), 'talks')
				->breadcrumb($this->lang('Corbeille'));

		$this->add_action(
			$this->button($this->lang('Mes conversations'), 'far fa-comments', 'secondary')->url('talks')
		);
		$this->add_action(
			$this->button($this->lang('Archives'), 'fas fa-archive', 'secondary')->url('talks/archives')
		);

		return $this->view('user/trash', [
			'conversations'  => $conversations,
			'user_id'        => $this->user->id,
			'retention_days' => 14
		]);
	}

	/** Les résultats de la page demandée, et leur total (le checker). */
	public function _search($query, $talk_id, $results, $total)
	{
		$this	->title($this->lang('Recherche dans les conversations'))
				->breadcrumb($this->lang('Mes conversations'), 'talks')
				->breadcrumb($this->lang('Recherche'));

		// Liste de mes conversations pour le filtre
		$my_convs = $this->_talks()->get_my_conversations($this->user->id);

		return $this->view('user/search', [
			'query'     => $query,
			'talk_id'   => $talk_id,
			'results'   => $results,
			'total'     => $total,
			// Les mots cherchés, coupés comme la recherche les coupe : « l'équipe » marque « équipe ».
			'mots'      => array_filter(preg_split('/[^\p{L}\p{N}_]+/u', $query) ?: [], static fn (string $mot): bool => mb_strlen($mot) >= 3),
			'too_short' => $query !== '' && mb_strlen($query) < 3,
			'my_convs'  => $my_convs
		]).$this->module->pagination->get_pagination();
	}

	/** Le modèle de la messagerie. */
	private function _talks(): \NF\Modules\Talks\Models\Talks
	{
		$modele = $this->model('talks');

		return $modele instanceof \NF\Modules\Talks\Models\Talks ? $modele : throw new \LogicException('modules/talks/models/talks.php');
	}
}
