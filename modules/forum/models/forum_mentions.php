<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Forum\Models;

/**
 * Mentions @user (nf_forum_mentions, Phase 4) — extrait du modèle Forum.
 * NB : render_mentions vit dans le module class (forum.php) pour être accessible
 * depuis les vues via $this->output->module()->render_mentions(...).
 */
trait Forum_Mentions
{
	/** Le plus de membres qu'un message peut citer et faire notifier (audit du 2026-11-02). */
	const MENTIONS_MAX = 10;

	public function parse_mentions($content)
	{
		// Capture @username ou @"User Name" (avec espaces si guillemets)
		// On accepte : lettres (accents compris), chiffres, _, -, et tout le reste entre guillemets. L'éditeur code les accents
		// (« Zo&eacute; ») : décodés d'abord.
		$mentions = [];

		if (preg_match_all('/(?:^|[\s\(\[\>])@(?:"([^"]+)"|([\p{L}\p{N}_\-]+))/u', nf_texte_brut($content), $matches, PREG_SET_ORDER))
		{
			foreach ($matches as $match)
			{
				$username = !empty($match[1]) ? $match[1] : $match[2];
				$mentions[$username] = TRUE;
			}
		}

		return array_keys($mentions);
	}

	/**
	 * Enregistre les @mentions d'un message, à sa création comme à son édition, et rend les membres à NOTIFIER
	 * (courriel, cloche). Bornes posées par l'audit du 2026-11-02 — un message citant cent pseudos envoyait cent
	 * courriels, chaque édition renotifiait tout le monde, et un membre cité recevait le titre d'un sujet qu'il ne
	 * pouvait pas lire :
	 *   - au plus MENTIONS_MAX membres par message ;
	 *   - seulement ceux qui peuvent lire la catégorie du sujet (droit `category_read` et réserve VIP) ;
	 *   - à l'édition, seulement les membres NOUVELLEMENT cités : les mentions déjà là gardent leur ligne (et leur
	 *     « lue »), celles retirées du texte s'effacent ;
	 *   - rien d'un auteur sous shadow ban : sa mention ne se diffuse pas, pas même dans la liste des mentions reçues.
	 *
	 * @return list<array{id: int|string, username: string, email: string}>
	 */
	public function record_mentions($message_id, $mentioner_user_id, $content)
	{
		$deja = array_map('intval', (array) $this->db	->select('mentioned_user_id')
														->from('nf_forum_mentions')
														->where('message_id', (int) $message_id)
														->get());

		$usernames = $this->moderation->est_masque((int) $mentioner_user_id) ? [] : array_slice($this->parse_mentions($content), 0, self::MENTIONS_MAX);
		$users     = [];

		$cites     = array_filter(array_map(static fn ($pseudo): int => \NF\Modules\User\User::membre_par_pseudo((string) $pseudo), $usernames));

		if ($cites && ($categorie = $this->_categorie_du_message((int) $message_id)))
		{
			foreach ((array) $this->db	->select('id', 'username', 'email')
										->from('nf_user')
										->where('id', array_values($cites))
										->where('deleted', '0')
										->where('id !=', nf_compte_masque())
										->where('id !=', (int)$mentioner_user_id)
										->get() as $user)
			{
				if (count($users) < self::MENTIONS_MAX && $this->membre_peut_lire((int) $user['id'], $categorie))
				{
					$users[(int) $user['id']] = $user;
				}
			}
		}

		// Les mentions retirées du texte (cas edit), ou d'un auteur masqué : effacées.
		if ($retirees = array_diff($deja, array_keys($users)))
		{
			$this->db	->where('message_id', (int)$message_id)
						->where('mentioned_user_id', array_values($retirees))
						->delete('nf_forum_mentions');
		}

		$mentioned = [];

		foreach ($users as $id => $user)
		{
			if (in_array($id, $deja, TRUE))
			{
				continue; // déjà cité avant l'édition : ni nouvelle ligne, ni nouvelle notification
			}

			$this->db->insert('nf_forum_mentions', [
				'message_id'        => (int)$message_id,
				'mentioned_user_id' => $id,
				'mentioner_user_id' => (int)$mentioner_user_id
			]);

			$mentioned[] = $user;
		}

		return $mentioned;
	}

	/**
	 * La catégorie (et sa réserve VIP) du sujet qui porte ce message, via son forum (Forum::categorie_du_forum()).
	 *
	 * @return array{category_id: int, vip_only: bool}|null
	 */
	private function _categorie_du_message(int $message_id): ?array
	{
		$forum_id = (int) $this->db	->select('t.forum_id')
									->from('nf_forum_messages m')
									->join('nf_forum_topics t', 't.topic_id = m.topic_id', 'INNER')
									->where('m.message_id', $message_id)
									->row();

		return $forum_id ? $this->categorie_du_forum($forum_id) : NULL;
	}

	public function get_unread_mentions($user_id)
	{
		$requete = $this->db->select(	'mn.mention_id',
									'mn.message_id',
									'mn.created_at',
									'm.topic_id',
									't.title as topic_title',
									'um.username as mentioner_username'
								)
						->from('nf_forum_mentions mn')
						->join('nf_forum_messages m', 'm.message_id = mn.message_id')
						->join('nf_forum_topics t',   't.topic_id = m.topic_id')
						->join('nf_user um',          'um.id = mn.mentioner_user_id')
						->where('mn.mentioned_user_id', (int)$user_id)
						->where('mn.read_at', NULL);

		// Ni la mention d'un auteur passé sous shadow ban depuis (audit du 2026-11-02).
		if ($sans_masques = $this->moderation->condition_sans_masques('mn.mentioner_user_id'))
		{
			$requete->where($sans_masques);
		}

		return $requete->order_by('mn.created_at DESC')->get();
	}

	public function mark_mention_read($mention_id, $user_id)
	{
		$this->db	->where('mention_id', (int)$mention_id)
					->where('mentioned_user_id', (int)$user_id)
					->update('nf_forum_mentions', 'read_at = CURRENT_TIMESTAMP');
	}

	public function mark_all_mentions_read($user_id)
	{
		$this->db	->where('mentioned_user_id', (int)$user_id)
					->where('read_at', NULL)
					->update('nf_forum_mentions', 'read_at = CURRENT_TIMESTAMP');
	}

	// ── Administration ────────────────────────────────────────────────────────────
	//
	// Vue d'ensemble, marquage, suppression, et l'autocomplétion qui alimente la saisie
	// d'une mention. Même sujet que ci-dessus, donc même fichier.

	public function get_all_mentions($limit = 500, array $filters = [])
	{
		$q = $this->db	->select(	'mn.mention_id',
									'mn.message_id',
									'mn.mentioned_user_id',
									'mn.mentioner_user_id',
									'mn.created_at',
									'mn.read_at',
									'um.username as mentioned_username',
									'umr.username as mentioner_username',
									'm.topic_id',
									't.title as topic_title'
								)
						->from('nf_forum_mentions mn')
						->join('nf_user um',           'um.id = mn.mentioned_user_id')
						->join('nf_user umr',          'umr.id = mn.mentioner_user_id')
						->join('nf_forum_messages m',  'm.message_id = mn.message_id')
						->join('nf_forum_topics t',    't.topic_id = m.topic_id');

		if (!empty($filters['status']) && in_array($filters['status'], ['read', 'unread'], TRUE))
		{
			$q->where($filters['status'] === 'read' ? 'mn.read_at IS NOT NULL' : 'mn.read_at IS NULL');
		}

		if (!empty($filters['user']))
		{
			$user = trim((string)$filters['user']);
			$q->where('um.username LIKE', $user.'%', 'OR', 'umr.username LIKE', $user.'%');
		}

		return $q	->order_by('mn.created_at DESC')
					->limit((int)$limit)
					->get();
	}

	public function mark_mentions_read(array $mention_ids)
	{
		$ids = array_filter(array_map('intval', $mention_ids));
		if (empty($ids))
		{
			return 0;
		}
		return (int)$this->db	->where('mention_id', $ids)
								->where('read_at', NULL)
								->update('nf_forum_mentions', ['read_at' => date('Y-m-d H:i:s')]);
	}

	public function delete_mentions(array $mention_ids)
	{
		$ids = array_filter(array_map('intval', $mention_ids));
		if (empty($ids))
		{
			return 0;
		}
		return (int)$this->db	->where('mention_id', $ids)
								->delete('nf_forum_mentions');
	}

	public function search_users_for_autocomplete($prefix, $limit = 10)
	{
		$prefix = trim((string)$prefix);
		if (strlen($prefix) < 1)
		{
			return [];
		}

		// Un pseudo accentué est rangé codé, ou ses accents tels quels.
		$ecritures = nf_ecritures($prefix);

		return $this->db->select('id', 'username')
						->from('nf_user')
						->where('username LIKE', $ecritures[0].'%', 'OR', 'username LIKE', end($ecritures).'%')
						->where('deleted', '0')
						->where('id !=', nf_compte_masque())
						->order_by('username')
						->limit((int)$limit)
						->get();
	}
}
