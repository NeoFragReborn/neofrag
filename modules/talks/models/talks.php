<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 *
 * Module Talks — model unifié (Phase 2 refonte 2026-05-04)
 * Supporte 3 types de conversations : public, group, direct.
 */

namespace NF\Modules\Talks\Models;

use NF\NeoFrag\Erreur_SQL;
use NF\NeoFrag\Loadables\Model;

class Talks extends Model
{
	// =================================================================
	// Legacy methods (widget chatbox compat)
	// =================================================================

	public function get_messages($talks_id, $message_id = 0, $limit = FALSE)
	{
		$this->db	->select('m.message_id', 'm.talk_id', 'u.id as user_id', 'm.message', 'm.date', 'u.username', 'up.avatar', 'up.sex')
					->from('nf_talks_messages m')
					->join('nf_user         u',  'u.id = m.user_id AND u.deleted = "0"')
					->join('nf_user_profile up', 'u.id = up.id');

		if ($message_id && !$limit)
		{
			$this->db->where('message_id >=', $message_id);
		}
		else if ($message_id && $limit)
		{
			$this->db	->where('message_id <', $message_id)
						->limit(10);
		}
		else
		{
			$this->db->limit(10);
		}

		return $this->db	->where('talk_id', $talks_id)
							->where('m.deleted_at', NULL)
							->order_by('m.message_id DESC')
							->get();
	}

	public function get_talks()
	{
		// Privacy : la liste admin ne doit jamais exposer les conversations privées (direct/group).
		// Seuls les salons publics sont visibles/éditables depuis le panel admin.
		// Les conversations privées sont auto-configurées (permissions implicites = participants only)
		// et n'apparaissent ici qu'en cas de signalement, via un futur module signalement unifié.
		//
		// Le nom d'un salon PUBLIC se traduit (m32, 2026-10-15) : `nf_talks_lang` porte ses traductions, et
		// `nf_talks.name` reste le texte des conversations des membres (et du salon, en secours). Toute lecture prend
		// donc COALESCE(traduction, base).
		return $this->db->select('t.talk_id', 'COALESCE(tl.name, t.name) AS name', 't.audience')
						->from('nf_talks t')
						->join_lang('nf_talks_lang tl', 'talk_id', 't.talk_id', NULL, 'LEFT')
						->where('t.deleted_at', NULL)
						->where('t.type', 'public')
						->order_by('name')
						->get();
	}

	public function check_talk($talk_id, $title)
	{
		$talk = $this->db	->select('t.talk_id', 'COALESCE(tl.name, t.name) AS name', 't.type', 't.creator_id', 'COALESCE(tl.description, t.description) AS description')
							->from('nf_talks t')
							->join_lang('nf_talks_lang tl', 'talk_id', 't.talk_id', NULL, 'LEFT')
							->where('t.talk_id', (int)$talk_id)
							->where('t.deleted_at', NULL)
							->row();

		if ($talk && $title == \url_title($talk['name']))
		{
			return $talk;
		}
		return FALSE;
	}

	/**
	 * Fait ces écritures ensemble, ou aucune, et rend ce qu'elles rendent.
	 *
	 * @throws Erreur_SQL quand la base en refuse une : rien n'est alors écrit
	 */
	private function _ensemble(callable $ecritures): mixed
	{
		$this->db->transaction();

		try
		{
			$rendu = $ecritures();
			$this->db->commit();

			return $rendu;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();

			// Les droits du salon annulé ont été relus en chemin.
			if (!$this->db->transactions())
			{
				$this->access->reload();
			}

			throw $e;
		}
	}

	/** Un nom que la base accepte (150 caractères) : celui d'une conversation ouverte par le site porte un titre, qui peut être long. */
	public static function nom_admis(string $nom): string
	{
		// Coupé au milieu d'un caractère codé (« &amp; »), il en montrerait un bout.
		return mb_strlen($nom = trim($nom)) <= 150 ? $nom : (string) preg_replace('/&#?\w*$/', '', mb_substr($nom, 0, 150));
	}

	public function add_talk($title, $description = '')
	{
		return $this->_ensemble(function() use ($title, $description){
			$talk_id = $this->db->insert('nf_talks', [
				'name'        => $title,
				'type'        => 'public',
				'description' => (string) $description
			]);
			$this->ecrire_texte((int) $talk_id, (string) $title, (string) $description);
			$this->access->init('talks', 'talk', $talk_id);
			return $talk_id;
		});
	}

	public function edit_talk($talk_id, $title, $description = NULL)
	{
		$base = ['name' => $title];

		if ($description !== NULL)
		{
			$base['description'] = (string) $description;
		}

		// Seul un salon PUBLIC a des traductions : une conversation de membres garde un seul nom, pour tous.
		$public = $this->db->select('type')->from('nf_talks')->where('talk_id', (int)$talk_id)->row() === 'public';

		// Le nom commun d'un salon public est son secours : il suit le français. Écrit dans chaque langue, un salon
		// renommé en italien prenait l'italien pour secours (recette, 2026-10-16).
		$this->_ensemble(function() use ($talk_id, $title, $description, $base, $public){
			if (!$public || (string) $this->config->lang->info()->name === 'fr')
			{
				$this->db	->where('talk_id', (int)$talk_id)
							->update('nf_talks', $base);
			}

			if ($public)
			{
				$this->ecrire_texte((int) $talk_id, (string) $title, $description === NULL ? NULL : (string) $description);
			}
		});
	}

	/** Le nom et la description d'un salon public TELS QU'ILS SONT ÉCRITS dans une langue, vides sinon. */
	public function texte_dans(int $talk_id, string $langue): array
	{
		$ecrit = $this->db	->select('name', 'description')
							->from('nf_talks_lang')
							->where('talk_id', $talk_id)
							->where('lang', $langue)
							->row();

		return [
			'name'        => is_array($ecrit) ? (string) ($ecrit['name'] ?? '') : '',
			'description' => is_array($ecrit) ? (string) ($ecrit['description'] ?? '') : ''
		];
	}

	/** `ecrire_lang` CRÉE la ligne quand elle manque (leçon de m30) ; une description NULL n'est pas touchée. */
	private function ecrire_texte(int $talk_id, string $nom, ?string $description): void
	{
		$langue = (string) $this->config->lang->info()->name;

		if ($description === NULL)
		{
			$description = $this->texte_dans($talk_id, $langue)['description'];
		}

		$this->db->ecrire_lang('nf_talks_lang', ['talk_id' => $talk_id, 'lang' => $langue], ['name' => $nom, 'description' => $description]);
	}

	public function delete_talk($talk_id)
	{
		// Soft-delete au lieu de hard
		$this->db	->where('talk_id', (int)$talk_id)
					->update('nf_talks', 'deleted_at = CURRENT_TIMESTAMP');
		// L'ACL legacy reste mais ignorée (filtrée via deleted_at)
	}

	// =================================================================
	// Phase 2 — Unified conversations
	// =================================================================

	public function get_unread_count($user_id = NULL)
	{
		// Retourne le nombre TOTAL de messages non lus pour cet user, tous talks privés (direct+group) confondus.
		// Utilisé par le widget Espace membre, le sidebar et les badges.
		if (!$user_id)
		{
			return 0;
		}

		// Les messages d'un membre sous shadow ban ne comptent pas : on lisait « 1 non lu » sans rien à lire (2026-10-09).
		$masques = ($condition = $this->moderation->condition_sans_masques('m.user_id')) ? ' AND '.$condition : '';

		$row = $this->db->select('SUM(unread) AS total')
						->from('('
							.'SELECT (SELECT COUNT(*) FROM nf_talks_messages m WHERE m.talk_id = t.talk_id AND m.deleted_at IS NULL AND m.user_id != '.(int)$user_id.$masques.' AND (p.last_read_at IS NULL OR m.date > p.last_read_at)) AS unread '
							.'FROM nf_talks t '
							.'JOIN nf_talks_participants p ON p.talk_id = t.talk_id '
							.'WHERE p.user_id = '.(int)$user_id.' '
							.'AND p.archived_at IS NULL '
							.'AND p.deleted_at IS NULL '
							.'AND t.deleted_at IS NULL '
							.'AND t.type IN ("direct", "group") '
							// Rien d'écrit depuis sa dernière lecture : rien à compter. Le dernier message se lit au bout de l'index ; compter
							// relisait tous les messages de toutes ses conversations, deux fois par page (audit du 2026-12-29).
							.'AND (p.last_read_at IS NULL OR (SELECT d.date FROM nf_talks_messages d WHERE d.talk_id = t.talk_id ORDER BY d.date DESC LIMIT 1) > p.last_read_at)'
						.') sub')
						->row(FALSE);

		return is_array($row) ? (int)($row['total'] ?? 0) : (int)$row;
	}

	/** `$comptes` à FALSE : sans le nombre de participants, pour un widget qui ne le montre pas. */
	public function get_my_conversations($user_id, bool $comptes = TRUE)
	{
		$masques = ($condition = $this->moderation->condition_sans_masques('m.user_id')) ? ' AND '.$condition : '';

		// Retourne les talks (group, direct, public) où je suis participant ni archivé ni supprimé, et que je peux encore lire.
		$conversations = $this->db->select(
								't.talk_id', 'COALESCE(tl.name, t.name) AS name', 't.type', 't.audience', 'COALESCE(tl.description, t.description) AS description', 't.creator_id',
								't.created_at', 't.updated_at',
								'p.role', 'p.last_read_at', 'p.notify_email',
								'(SELECT COUNT(*) FROM nf_talks_messages m WHERE m.talk_id = t.talk_id AND m.deleted_at IS NULL'.$masques.' AND (p.last_read_at IS NULL OR m.date > p.last_read_at)) as unread_count',
								($comptes ? '(SELECT COUNT(*) FROM nf_talks_participants p2 WHERE p2.talk_id = t.talk_id AND p2.archived_at IS NULL AND p2.deleted_at IS NULL)' : '0').' as participants_count',
								'(SELECT m.date FROM nf_talks_messages m WHERE m.talk_id = t.talk_id AND m.deleted_at IS NULL ORDER BY m.date DESC LIMIT 1) as last_message_date'
							)
						->from('nf_talks t')
						->join_lang('nf_talks_lang tl', 'talk_id', 't.talk_id', NULL, 'LEFT')
						->join('nf_talks_participants p', 'p.talk_id = t.talk_id')
						->where('p.user_id', (int)$user_id)
						->where('p.archived_at', NULL)
						->where('p.deleted_at', NULL)
						->where('t.deleted_at', NULL)
						->order_by('last_message_date DESC, t.updated_at DESC')
						->get();

		return array_values(array_filter($conversations, fn (array $talk): bool => $this->ouverte_a($talk, (int) $user_id)));
	}

	public function get_archived_conversations($user_id)
	{
		// Conversations archivées par l'user (volontairement masquées de la liste principale).
		// Exclut les supprimées (deleted_at NOT NULL) qui ont leur propre cycle (rétention 14j).
		$conversations = $this->db->select(
								't.talk_id', 'COALESCE(tl.name, t.name) AS name', 't.type', 't.audience', 'COALESCE(tl.description, t.description) AS description', 'p.archived_at',
								'(SELECT COUNT(*) FROM nf_talks_messages m WHERE m.talk_id = t.talk_id AND m.deleted_at IS NULL) as messages_count',
								'(SELECT COUNT(*) FROM nf_talks_participants p2 WHERE p2.talk_id = t.talk_id AND p2.archived_at IS NULL AND p2.deleted_at IS NULL) as participants_count',
								'(SELECT m.date FROM nf_talks_messages m WHERE m.talk_id = t.talk_id AND m.deleted_at IS NULL ORDER BY m.date DESC LIMIT 1) as last_message_date'
							)
						->from('nf_talks t')
						->join_lang('nf_talks_lang tl', 'talk_id', 't.talk_id', NULL, 'LEFT')
						->join('nf_talks_participants p', 'p.talk_id = t.talk_id')
						->where('p.user_id', (int)$user_id)
						->where('p.archived_at !=', NULL)
						->where('p.deleted_at', NULL)
						->where('t.deleted_at', NULL)
						->order_by('p.archived_at DESC')
						->get();

		return array_values(array_filter($conversations, fn (array $talk): bool => $this->ouverte_a($talk, (int) $user_id)));
	}

	/** `$comptes` à FALSE : sans le nombre de participants ni de messages, pour un widget qui ne les montre pas. */
	public function get_public_channels($user_id = NULL, $is_admin = FALSE, bool $comptes = TRUE)
	{
		// Tous les talks publics ouverts à l'audience 'all' + ceux 'staff' si user est admin.
		// IMPORTANT : tout doit être en un seul select() — un 2ème appel écrase le 1er dans le builder NeoFrag.
		$selects = [
			't.talk_id', 'COALESCE(tl.name, t.name) AS name', 'COALESCE(tl.description, t.description) AS description', 't.creator_id', 't.created_at', 't.audience'
		];

		if ($comptes)
		{
			$selects[] = '(SELECT COUNT(*) FROM nf_talks_participants p2 WHERE p2.talk_id = t.talk_id AND p2.archived_at IS NULL AND p2.deleted_at IS NULL) as participants_count';
			$selects[] = '(SELECT COUNT(*) FROM nf_talks_messages m WHERE m.talk_id = t.talk_id AND m.deleted_at IS NULL) as messages_count';
		}

		if ($user_id)
		{
			$selects[] = '(SELECT 1 FROM nf_talks_participants p WHERE p.talk_id = t.talk_id AND p.user_id = '.(int)$user_id.' AND p.deleted_at IS NULL) as is_joined';
		}

		$this->db->select(...$selects)
				->from('nf_talks t')
				->join_lang('nf_talks_lang tl', 'talk_id', 't.talk_id', NULL, 'LEFT')
				->where('t.type', 'public')
				->where('t.deleted_at', NULL);

		if (!$is_admin)
		{
			$this->db->where('t.audience', 'all');
		}

		// Et seulement ceux que celui qui regarde a le droit de lire (droit « Lire » du salon).
		return array_values(array_filter($this->db->order_by('name')->get(), fn (array $talk): bool => !$user_id || $this->ouverte_a(['type' => 'public'] + $talk, (int) $user_id)));
	}

	/**
	 * Une conversation est-elle ouverte à ce membre, par son audience et ses droits ? Le salon de l'équipe est aux
	 * administrateurs ; un autre salon public, à qui a le droit « Lire » sur lui ; une conversation privée ne dépend que de
	 * la participation, que l'appelant vérifie. La règle UNIQUE de la page, des listes, de la recherche et des avis : la
	 * recherche rendait encore le salon de l'équipe à un ancien administrateur (2026-12-29).
	 *
	 * @param array<string, mixed> $talk  `talk_id`, `type` et `audience`
	 */
	public function ouverte_a(array $talk, int $user_id, ?bool $is_admin = NULL): bool
	{
		if ($user_id <= 0)
		{
			return FALSE;
		}

		$moi      = $this->user() && $user_id === (int) $this->user->id;
		$is_admin ??= $moi
			? (bool) $this->access->effective_admin()
			: (string) ($this->db->select('admin')->from('nf_user')->where('id', $user_id)->row() ?: '') === '1';

		if (($talk['audience'] ?? 'all') === 'staff')
		{
			return $is_admin;
		}

		return ($talk['type'] ?? '') !== 'public' || $is_admin || $this->access->can('talks.read', (int) $talk['talk_id'], $moi ? NULL : $user_id);
	}

	/** Celui qui regarde peut-il écrire dans cette conversation ? Dans un salon public, il faut le droit « Écrire ». */
	public function peut_ecrire(array $talk): bool
	{
		return ($talk['type'] ?? '') !== 'public' || $this->access->can('talks.write', (int) $talk['talk_id']);
	}

	/**
	 * Celui qui regarde peut-il supprimer ce message ? Le sien ; ou, dans une conversation qu'il peut lire, avec le droit
	 * « Supprimer un message » du salon ou « Modérer toutes conversations ».
	 *
	 * @param array<string, mixed> $talk
	 */
	public function peut_supprimer(array $talk, int $auteur_id): bool
	{
		return $this->user() && ($auteur_id === (int) $this->user->id
			|| $this->access->can('talks.admin_moderate')
			|| (($talk['type'] ?? '') === 'public' && $this->access->can('talks.delete', (int) $talk['talk_id'])));
	}

	/**
	 * Un message supprimé : son texte et ses pièces jointes s'effacent, sa place reste dans le fil (« Message supprimé »).
	 * Une pièce retenue par un signalement en cours reste, pour la modération (delete_attachment()). FALSE si la base a
	 * refusé : le message reste entier.
	 */
	public function supprimer_message(int $message_id, int $par): bool
	{
		try
		{
			$this->_ensemble(function() use ($message_id, $par){
				foreach ($this->db->select('attachment_id')->from('nf_talks_attachments')->where('message_id', $message_id)->get() as $piece)
				{
					$this->delete_attachment((int) $piece);
				}

				$this->db	->where('message_id', $message_id)
							->update('nf_talks_messages', ['message' => '', 'deleted_at' => date('Y-m-d H:i:s'), 'deleted_by' => $par]);
			});
		}
		catch (Erreur_SQL $e)
		{
			return FALSE;
		}

		return TRUE;
	}

	public function get_conversation($talk_id)
	{
		return $this->db->select('t.talk_id', 'COALESCE(tl.name, t.name) AS name', 't.type', 't.audience', 't.creator_id', 'COALESCE(tl.description, t.description) AS description', 't.created_at', 't.updated_at')
						->from('nf_talks t')
						->join_lang('nf_talks_lang tl', 'talk_id', 't.talk_id', NULL, 'LEFT')
						->where('t.talk_id', (int)$talk_id)
						->where('t.deleted_at', NULL)
						->row();
	}

	public function user_can_access($talk_id, $user_id, $is_admin = FALSE)
	{
		$talk = $this->get_conversation($talk_id);
		if (!$talk)
		{
			return FALSE;
		}

		// Le salon de l'équipe aux administrateurs, un salon public à qui a le droit de le lire.
		if (!$this->ouverte_a($talk, (int) $user_id, (bool) $is_admin))
		{
			return FALSE;
		}

		if ($talk['type'] === 'public')
		{
			return $talk;
		}

		// Group / direct : doit être participant ni archivé ni supprimé
		// (un user qui a soft-delete pour lui-même perd l'accès jusqu'à restauration dans 14j)
		$is_participant = $this->db	->select('1')
									->from('nf_talks_participants')
									->where('talk_id', (int)$talk_id)
									->where('user_id', (int)$user_id)
									->where('archived_at', NULL)
									->where('deleted_at', NULL)
									->row();

		return $is_participant ? $talk : FALSE;
	}

	/** Combien get_participants() en rendrait. */
	public function count_participants(int $talk_id): int
	{
		return (int) $this->db	->from('nf_talks_participants p')
								->where('p.talk_id', $talk_id)
								->where('p.archived_at', NULL)
								->count();
	}

	/** `$nombre` : pas plus, les administrateurs de la conversation d'abord, les comptes supprimés en dernier ; 0, tous. */
	public function get_participants($talk_id, $include_archived = FALSE, int $nombre = 0)
	{
		if ($nombre)
		{
			$this->db->limit($nombre);
		}

		$this->db	->select('p.user_id', 'p.role', 'p.joined_at', 'p.last_read_at', 'p.archived_at',
							'u.username', 'up.avatar', 'up.sex')
					->from('nf_talks_participants p')
					->join('nf_user u',          'u.id = p.user_id AND u.deleted = "0"')
					->join('nf_user_profile up', 'up.id = p.user_id')
					->where('p.talk_id', (int)$talk_id)
					->order_by('p.role DESC', 'u.username IS NULL', 'u.username', 'p.user_id');

		if (!$include_archived)
		{
			$this->db->where('p.archived_at', NULL);
		}

		return $this->db->get();
	}

	/**
	 * Ouvre une conversation avec ses participants, et rend son numéro.
	 *
	 * @throws Erreur_SQL quand la base refuse : aucune conversation n'est créée
	 */
	public function create_conversation($creator_id, $type, $name, $description = '', $participant_ids = [])
	{
		if (!in_array($type, ['public', 'group', 'direct'], TRUE))
		{
			$type = 'group';
		}

		$name    = self::nom_admis((string) $name);
		$talk_id = $this->_ensemble(function() use ($creator_id, $type, $name, $description, $participant_ids){
			$talk_id = $this->db->insert('nf_talks', [
				'name'        => $name,
				'type'        => $type,
				'creator_id'  => (int)$creator_id,
				'description' => trim((string)$description)
			]);

			// Le créateur est admin participant
			$this->db->insert('nf_talks_participants', [
				'talk_id' => $talk_id,
				'user_id' => (int)$creator_id,
				'role'    => 'admin'
			]);

			// Ajouter les participants invités
			$participant_ids = array_filter(array_unique(array_map('intval', (array)$participant_ids)), function($id) use ($creator_id){
				return $id > 0 && $id !== (int)$creator_id;
			});

			foreach ($participant_ids as $uid)
			{
				$this->db->insert('nf_talks_participants', [
					'talk_id' => $talk_id,
					'user_id' => $uid,
					'role'    => 'member'
				]);
			}

			// Un salon PUBLIC a son texte dans la langue de son créateur (m32) ; une conversation de membres, non. Et ses
			// droits (lire, écrire, supprimer un message) : une conversation privée n'en a pas, seule la participation
			// l'ouvre. Le type s'appelait « talks », qui n'existe pas : rien n'était posé (2026-12-29).
			if ($type === 'public')
			{
				$this->ecrire_texte((int) $talk_id, $name, trim((string)$description));
				$this->access->init('talks', 'talk', $talk_id);
			}

			return $talk_id;
		});

		$this->events->fire('talks.conversation.created', [
			'talk_id'    => $talk_id,
			'type'       => $type,
			'creator_id' => (int)$creator_id,
			'name'       => $name
		]);

		return $talk_id;
	}

	/**
	 * Inscrit un membre, ou le fait revenir : qui avait archivé la conversation, ou l'avait supprimée pour lui, garde sa
	 * ligne, et une seconde ne peut pas s'écrire. « Rejoindre » ne faisait alors rien (2026-12-29). FALSE si la base a
	 * refusé.
	 */
	public function add_participant($talk_id, $user_id, $role = 'member')
	{
		if ($this->db->from('nf_talks_participants')->where('talk_id', (int)$talk_id)->where('user_id', (int)$user_id)->empty())
		{
			return $this->db->insert('nf_talks_participants', [
				'talk_id' => (int)$talk_id,
				'user_id' => (int)$user_id,
				'role'    => $role
			]) !== NULL;
		}

		return $this->db->where('talk_id', (int)$talk_id)
						->where('user_id', (int)$user_id)
						->update('nf_talks_participants', ['archived_at' => NULL, 'deleted_at' => NULL]) !== NULL;
	}

	public function remove_participant($talk_id, $user_id)
	{
		$this->db	->where('talk_id', (int)$talk_id)
					->where('user_id', (int)$user_id)
					->delete('nf_talks_participants');
		return TRUE;
	}

	public function archive_for_user($talk_id, $user_id)
	{
		$this->db	->where('talk_id', (int)$talk_id)
					->where('user_id', (int)$user_id)
					->update('nf_talks_participants', 'archived_at = CURRENT_TIMESTAMP');
		return TRUE;
	}

	public function unarchive_for_user($talk_id, $user_id)
	{
		$this->db	->where('talk_id', (int)$talk_id)
					->where('user_id', (int)$user_id)
					->update('nf_talks_participants', 'archived_at = NULL');
		return TRUE;
	}

	public function delete_for_user($talk_id, $user_id)
	{
		// Soft-delete user-side : la conversation reste intacte pour les autres participants.
		// Conservée 14j pour modération unilatérale (autre participant peut signaler).
		// L'user peut "restaurer" dans cette fenêtre via _restore.
		$this->db	->where('talk_id', (int)$talk_id)
					->where('user_id', (int)$user_id)
					->update('nf_talks_participants', 'deleted_at = CURRENT_TIMESTAMP, archived_at = NULL');
		return TRUE;
	}

	public function restore_for_user($talk_id, $user_id)
	{
		$this->db	->where('talk_id', (int)$talk_id)
					->where('user_id', (int)$user_id)
					->update('nf_talks_participants', 'deleted_at = NULL');
		return TRUE;
	}

	public function get_recently_deleted_conversations($user_id, $retention_days = 14)
	{
		// Conversations soft-supprimées par l'user dans les $retention_days derniers jours.
		// Affichées dans /talks/trash pour permettre la restauration unilatérale.
		// Au-delà de la rétention, un cron (futur, task #27) hard-delete le participant.
		// Cutoff calculé côté PHP pour éviter les soucis d'expression SQL brute dans where()
		$cutoff = date('Y-m-d H:i:s', strtotime('-'.(int)$retention_days.' days'));

		$conversations = $this->db->select(
								't.talk_id', 'COALESCE(tl.name, t.name) AS name', 't.type', 't.audience', 'COALESCE(tl.description, t.description) AS description', 'p.deleted_at',
								'(SELECT COUNT(*) FROM nf_talks_messages m WHERE m.talk_id = t.talk_id AND m.deleted_at IS NULL) as messages_count',
								'TIMESTAMPDIFF(DAY, p.deleted_at, NOW()) as days_since_delete'
							)
						->from('nf_talks t')
						->join_lang('nf_talks_lang tl', 'talk_id', 't.talk_id', NULL, 'LEFT')
						->join('nf_talks_participants p', 'p.talk_id = t.talk_id')
						->where('p.user_id', (int)$user_id)
						->where('p.deleted_at !=', NULL)
						->where('p.deleted_at >', $cutoff)
						->where('t.deleted_at', NULL)
						->order_by('p.deleted_at DESC')
						->get();

		return array_values(array_filter($conversations, fn (array $talk): bool => $this->ouverte_a($talk, (int) $user_id)));
	}

	public function is_participant($talk_id, $user_id)
	{
		$row = $this->db	->select('role', 'deleted_at')
							->from('nf_talks_participants')
							->where('talk_id', (int)$talk_id)
							->where('user_id', (int)$user_id)
							->row();
		if (!$row || !is_array($row))
		{
			return FALSE;
		}

		// Archivée, elle reste la sienne ; supprimée pour lui, il n'en est plus.
		return empty($row['deleted_at']) ? $row['role'] : FALSE;
	}

	/** @return int|false  le numéro du message, FALSE s'il est vide ou si la base l'a refusé : personne n'est alors prévenu */
	public function send_message($talk_id, $user_id, $content, $parent_id = NULL)
	{
		$content = trim((string)$content);
		if ($content === '')
		{
			return FALSE;
		}

		// Sécurité : on stocke en clair, sanitization à l'affichage via bbcode + htmlspecialchars
		$message_id = $this->db->insert('nf_talks_messages', [
			'talk_id'   => (int)$talk_id,
			'user_id'   => $user_id ? (int)$user_id : NULL,
			'message'   => $content,
			'parent_id' => $parent_id ? (int)$parent_id : NULL
		]);

		// Refusé, il était annoncé quand même : la cloche et un courriel pour un message qui n'existe pas (audit du 2026-12-29).
		if (!$message_id)
		{
			return FALSE;
		}

		// Update updated_at du talk pour ranking
		$this->db	->where('talk_id', (int)$talk_id)
					->update('nf_talks', 'updated_at = CURRENT_TIMESTAMP');

		// Auto-mark sender as read
		if ($user_id)
		{
			$this->db	->where('talk_id', (int)$talk_id)
						->where('user_id', (int)$user_id)
						->update('nf_talks_participants', 'last_read_at = CURRENT_TIMESTAMP');
		}

		$this->events->fire('talks.message.created', [
			'message_id' => $message_id,
			'talk_id'    => (int)$talk_id,
			'user_id'    => $user_id ? (int)$user_id : NULL,
			'message'    => $content,
			'is_system'  => $user_id === NULL
		]);

		return $message_id;
	}

	public function mark_read($talk_id, $user_id)
	{
		$this->db	->where('talk_id', (int)$talk_id)
					->where('user_id', (int)$user_id)
					->update('nf_talks_participants', 'last_read_at = CURRENT_TIMESTAMP');
		return TRUE;
	}

	// =================================================================
	// Search FT (Phase T4)
	// =================================================================

	/**
	 * Tous les messages qui répondent, du plus au moins pertinent : leurs numéros seulement, la page n'en lit que les siens
	 * (messages_trouves()). La recherche s'arrêtait à cent, et annonçait « 100 résultats » (2026-12-29).
	 *
	 * @return list<int>
	 */
	public function search_messages($query, $user_id, $talk_id = NULL): array
	{
		$boolean = self::requete_booleenne((string)$query);
		if ($boolean === '')
		{
			return [];
		}

		// Les conversations de ma liste, et elles seules : ni archivées, ni supprimées pour moi, ni fermées depuis.
		if (!($accessible = array_map('intval', array_column($this->get_my_conversations($user_id), 'talk_id'))))
		{
			return [];
		}

		$this->db->select('m.message_id', 'MATCH(m.message) AGAINST ('.$this->_quote($boolean).' IN BOOLEAN MODE) as relevance')
				 ->from('nf_talks_messages m')
				 ->join('nf_talks t', 't.talk_id = m.talk_id')
				 ->where('m.talk_id', $accessible)
				 ->where('m.deleted_at', NULL)
				 // Ni une conversation supprimée, que sa page ne montre plus (audit du 2026-11-02).
				 ->where('t.deleted_at', NULL)
				 ->where('MATCH(m.message) AGAINST ('.$this->_quote($boolean).' IN BOOLEAN MODE) > 0');

		// Ni les messages d'un auteur sous shadow ban, que la conversation cache aux autres (audit du 2026-11-02).
		if ($sans_masques = $this->moderation->condition_sans_masques('m.user_id'))
		{
			$this->db->where($sans_masques);
		}

		if ($talk_id)
		{
			$this->db->where('m.talk_id', (int)$talk_id);
		}

		return array_map('intval', array_column($this->db->order_by('relevance DESC, m.message_id DESC')->get(), 'message_id'));
	}

	/**
	 * Les messages d'une page de résultats, dans l'ordre donné. À n'appeler qu'avec ce que rend search_messages(), qui a
	 * vérifié les droits.
	 *
	 * @param list<int> $message_ids
	 * @return list<array<string, mixed>>
	 */
	public function messages_trouves(array $message_ids): array
	{
		if (!$message_ids)
		{
			return [];
		}

		$messages = $this->db->select(	'm.message_id', 'm.talk_id', 'm.user_id',
										'm.message', 'UNIX_TIMESTAMP(m.date) as date',
										'COALESCE(tl.name, t.name) AS talk_name', 't.type',
										'u.username'
									)
							 ->from('nf_talks_messages m')
							 ->join('nf_talks t', 't.talk_id = m.talk_id')
							 ->join_lang('nf_talks_lang tl', 'talk_id', 't.talk_id', NULL, 'LEFT')
							 ->join('nf_user u',  'u.id = m.user_id', 'LEFT')
							 ->where('m.message_id', $message_ids)
							 ->get();

		$rang = array_flip($message_ids);
		usort($messages, static fn (array $a, array $b): int => $rang[(int)$a['message_id']] <=> $rang[(int)$b['message_id']]);

		return $messages;
	}

	/** La saisie en requête `IN BOOLEAN MODE` : la même que Forum_Search::to_boolean_query(), qui en dit les règles. */
	public static function requete_booleenne(string $query): string
	{
		$out = [];

		foreach (preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tok)
		{
			// Seuls restent lettres, chiffres et « _ » : ni guillemet ni antislash n'arrive dans la requête (audit du 2026-10-09).
			$mots  = preg_split('/[^\p{L}\p{N}_]+/u', $tok, -1, PREG_SPLIT_NO_EMPTY) ?: [];
			$longs = array_values(array_filter($mots, static fn (string $mot): bool => mb_strlen($mot) >= 3));

			if ($tok[0] === '-')
			{
				// « -aujourd'hui » écarte ce qui porte les DEUX morceaux, pas l'un ou l'autre.
				$mots  = $longs ?: $mots;
				$out[] = count($mots) > 1 ? '-(+'.implode(' +', $mots).')' : ($mots ? '-'.$mots[0] : '');
			}
			else if (strlen($tok) > 1 && $tok[0] === '"' && substr($tok, -1) === '"')
			{
				$out[] = $longs ? '+'.implode(' +', $longs) : '';
			}
			else
			{
				$out[] = implode(' ', array_map(static fn (string $mot): string => '+'.$mot.'*', $longs));
			}
		}

		return implode(' ', array_filter($out, 'strlen'));
	}

	/** Une chaîne SQL échappée par la base elle-même : doubler l'apostrophe laissait « \' » refermer la chaîne. */
	private function _quote($s)
	{
		return "'".$this->db->escape_string((string) $s)."'";
	}

	// =================================================================
	// Attachments (Phase T3)
	// =================================================================

	public function attach_file($message_id, $file_id, $size, $mime)
	{
		return $this->db->insert('nf_talks_attachments', [
			'message_id' => (int)$message_id,
			'file_id'    => (int)$file_id,
			'file_size'  => (int)$size,
			'mime_type'  => (string)$mime
		]);
	}

	public function get_attachments($message_id)
	{
		return $this->db->select('a.attachment_id', 'a.file_id', 'a.file_size', 'a.mime_type', 'f.name', 'f.path')
						->from('nf_talks_attachments a')
						->join('nf_file f', 'f.id = a.file_id')
						->where('a.message_id', (int)$message_id)
						->get();
	}

	public function get_attachments_for_messages($message_ids)
	{
		if (empty($message_ids))
		{
			return [];
		}

		$ids_csv = implode(',', array_map('intval', $message_ids));
		$rows = $this->db	->select('a.attachment_id', 'a.message_id', 'a.file_id', 'a.file_size', 'a.mime_type', 'f.name', 'f.path')
							->from('nf_talks_attachments a')
							->join('nf_file f', 'f.id = a.file_id')
							->where('a.message_id IN ('.$ids_csv.')')
							->get();

		// Group par message_id pour usage view
		$result = [];
		foreach ($rows as $r)
		{
			$result[(int)$r['message_id']][] = $r;
		}
		return $result;
	}

	public function get_allowed_mimes()
	{
		$default = 'image/jpeg,image/png,image/gif,image/webp,application/pdf,text/plain,application/zip';
		$value = isset($this->config->talks_attachments_mimes) && $this->config->talks_attachments_mimes
				? $this->config->talks_attachments_mimes
				: $default;
		return array_filter(array_map('trim', explode(',', $value)));
	}

	public function get_max_size_bytes()
	{
		$kb = isset($this->config->talks_attachments_size_max_kb)
				? (int)$this->config->talks_attachments_size_max_kb
				: 5120; // 5 MB default
		return $kb * 1024;
	}

	/** @throws Erreur_SQL quand la base refuse : la pièce et son fichier restent */
	public function delete_attachment($attachment_id)
	{
		// Lock anti-delete : si l'attachment est référencé par un report pending/reviewed,
		// on bloque la suppression. Copie défensive déjà prise mais on garde aussi l'original.
		if (isset($this->moderation) && ($locked_by = $this->moderation->is_attachment_locked('talks', (int)$attachment_id)))
		{
			return ['locked_by_report' => (int)$locked_by];
		}

		$attachment = $this->db	->select('file_id')
								->from('nf_talks_attachments')
								->where('attachment_id', (int)$attachment_id)
								->row();
		if (!$attachment)
		{
			return FALSE;
		}

		$this->_ensemble(function() use ($attachment_id, $attachment){
			$this->db	->where('attachment_id', (int)$attachment_id)
						->delete('nf_talks_attachments');

			if ($file = $this->model2('file', $attachment))
			{
				$file->delete();
			}
		});

		return TRUE;
	}

	public function get_paginated_messages($talk_id, $limit = 30, $before_id = 0)
	{
		$this->db	->select(	'm.message_id', 'm.talk_id', 'm.parent_id', 'm.user_id', 'm.message',
								'UNIX_TIMESTAMP(m.date) as date', 'm.edited_at', 'm.deleted_at',
								'u.username', 'up.avatar', 'up.sex')
					->from('nf_talks_messages m')
					->join('nf_user u',          'u.id = m.user_id', 'LEFT')
					->join('nf_user_profile up', 'up.id = m.user_id', 'LEFT')
					->where('m.talk_id', (int)$talk_id)
					->order_by('m.message_id DESC')
					->limit((int)$limit);

		if ($before_id)
		{
			$this->db->where('m.message_id <', (int)$before_id);
		}

		// Les messages d'un membre sous shadow ban ne se montrent qu'à lui et aux modérateurs (audit du 2026-10-09).
		if ($sans_masques = $this->moderation->condition_sans_masques('m.user_id'))
		{
			$this->db->where($sans_masques);
		}

		return array_reverse($this->db->get()); // chronologique pour l'affichage
	}
}
