<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Forum\Models;

/** Abonnements aux sujets (nf_forum_track, Phase 3) — extrait du modèle Forum. */
trait Forum_Subscriptions
{
	public function is_subscribed($topic_id, $user_id)
	{
		return (bool)$this->db	->select('1')
								->from('nf_forum_track')
								->where('topic_id', (int)$topic_id)
								->where('user_id',  (int)$user_id)
								->where('type',     'topic')
								->row();
	}

	public function subscribe($topic_id, $user_id)
	{
		if ($this->is_subscribed($topic_id, $user_id))
		{
			return FALSE;
		}

		$this->db->insert('nf_forum_track', [
			'topic_id' => (int)$topic_id,
			'user_id'  => (int)$user_id,
			'type'     => 'topic'
		]);

		return TRUE;
	}

	public function unsubscribe($topic_id, $user_id)
	{
		$this->db	->where('topic_id', (int)$topic_id)
					->where('user_id',  (int)$user_id)
					->where('type',     'topic')
					->delete('nf_forum_track');

		return TRUE;
	}

	/** Les abonnements du membre connecté, sans les sujets qu'il ne peut plus lire (sujet déplacé, rôle perdu). */
	public function get_subscriptions($user_id)
	{
		$forums = $this->forums_lisibles() ?: [0];   // d'abord : elle fait ses propres requêtes

		return $this->db->select(	't.topic_id',
									't.title',
									't.forum_id',
									't.last_message_id',
									't.count_messages',
									$this->titre_forum('f').' AS forum_title',
									'tr.created_at as subscribed_at',
									'tr.last_notified_at',
									'um.username as last_username',
									'm.date as last_message_date'
								)
						->from('nf_forum_track tr')
						->join('nf_forum_topics t',   't.topic_id = tr.topic_id')
						->join('nf_forum f',          'f.forum_id = t.forum_id')
						->join('nf_forum_messages m', 'm.message_id = t.last_message_id')
						->join('nf_user um',          'um.id = m.user_id AND um.deleted = "0"')
						->where('tr.user_id', (int)$user_id)
						->where('tr.type',    'topic')
						->where('t.forum_id', $forums)
						->order_by('m.date DESC')
						->get();
	}

	/**
	 * Les abonnés d'un sujet à prévenir : ceux qui peuvent encore le lire. Un sujet déplacé dans une catégorie réservée,
	 * ou un rôle retiré, laissait partir la cloche et le courriel, titre et auteur compris (2026-12-29). Un abonné sans
	 * adresse e-mail (inscrit par Discord) en est aussi : il a la cloche, l'envoi des courriels le saute.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function get_subscribers($topic_id, $exclude_user_id = NULL): array
	{
		$categorie = $this->categorie_du_forum((int) $this->db->select('forum_id')->from('nf_forum_topics')->where('topic_id', (int) $topic_id)->row());

		if ($categorie === NULL)
		{
			return [];
		}

		$this->db	->select('tr.user_id', 'u.username', 'u.email')
					->from('nf_forum_track tr')
					->join('nf_user u', 'u.id = tr.user_id AND u.deleted = "0"')
					->where('tr.topic_id', (int)$topic_id)
					->where('tr.type',     'topic');

		if ($exclude_user_id !== NULL)
		{
			$this->db->where('tr.user_id !=', (int)$exclude_user_id);
		}

		return array_values(array_filter($this->db->get(), fn (array $abonne): bool => $this->membre_peut_lire((int) $abonne['user_id'], $categorie)));
	}

	public function mark_subscribers_notified($topic_id, $user_ids)
	{
		if (empty($user_ids))
		{
			return;
		}

		$this->db	->where('topic_id', (int)$topic_id)
					->where('user_id',  array_map('intval', $user_ids))
					->where('type',     'topic')
					->update('nf_forum_track', 'last_notified_at = CURRENT_TIMESTAMP');
	}

	// ── Administration ────────────────────────────────────────────────────────────
	//
	// Vue d'ensemble et désabonnement d'autorité, réservés au panneau : même sujet que
	// ci-dessus, même table, donc même fichier.

	/** Tous les abonnements : l'écran d'administration les découpe en pages. */
	public function get_all_subscriptions()
	{
		return $this->db->select(	'tr.topic_id',
									'tr.user_id',
									'tr.created_at',
									'tr.last_notified_at',
									'tr.type',
									'u.username',
									'u.email',
									't.title as topic_title',
									't.forum_id',
									$this->titre_forum('f').' AS forum_title'
								)
						->from('nf_forum_track tr')
						->join('nf_user u',         'u.id = tr.user_id')
						->join('nf_forum_topics t', 't.topic_id = tr.topic_id')
						->join('nf_forum f',        'f.forum_id = t.forum_id')
						->order_by('tr.created_at DESC', 'tr.topic_id DESC', 'tr.user_id')
						->get();
	}

	public function admin_unsubscribe($topic_id, $user_id)
	{
		$this->db	->where('topic_id', (int)$topic_id)
					->where('user_id',  (int)$user_id)
					->where('type',     'topic')
					->delete('nf_forum_track');
		return TRUE;
	}
}
