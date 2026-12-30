<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Forum\Models;

use NF\NeoFrag\Erreur_SQL;

/** Modération avancée (split / merge / trash, Phase 7-bis) — extrait du modèle Forum. */
trait Forum_Moderation
{
	/**
	 * Retient des sujets et leurs forums jusqu'à la fin de la transaction : à faire avant toute autre requête, et toujours
	 * les forums d'abord. Deux réponses simultanées au même sujet s'attendaient l'une l'autre, et la base en annulait une
	 * (audit du 2026-12-29).
	 *
	 * @param array<int, int> $sujets  le forum de chaque sujet
	 * @param int ...$forums           d'autres forums à retenir : celui où va le sujet
	 * @return bool  FALSE si l'un des sujets a été supprimé ou déplacé entre-temps
	 */
	private function _retenir(array $sujets, int ...$forums): bool
	{
		$this->db	->select('forum_id')
					->from('nf_forum')
					->where('forum_id', array_values(array_unique([...array_values($sujets), ...$forums])))
					->order_by('forum_id')
					->for_update()
					->get();

		$retenus = $this->db->select('topic_id', 'forum_id')
							->from('nf_forum_topics')
							->where('topic_id', array_keys($sujets))
							->order_by('topic_id')
							->for_update()
							->get();

		return array_map('intval', array_column($retenus, 'forum_id', 'topic_id')) == $sujets;
	}

	/**
	 * Un forum gagne ou perd des sujets et des réponses, et retrouve son dernier message. Jamais sous zéro : la base refuse
	 * un compteur négatif, et un compteur décalé interdirait toute suppression dans ce forum.
	 */
	private function _recompter_forum(int $forum_id, int $sujets, int $reponses): void
	{
		$dernier = (int) $this->get_last_message_id($forum_id);

		$this->db	->where('forum_id', $forum_id)
					->update('nf_forum', sprintf('count_topics = GREATEST(CAST(count_topics AS SIGNED) + (%d), 0), count_messages = GREATEST(CAST(count_messages AS SIGNED) + (%d), 0), last_message_id = %s', $sujets, $reponses, $dernier ?: 'NULL'));
	}

	/** Un titre que la base refuserait : 255 caractères, dans la forme ENREGISTRÉE, où « & » en compte cinq. */
	public function titre_trop_long(string $titre): bool
	{
		return mb_strlen($titre) > 255;
	}

	public function split_topic($source_topic_id, array $message_ids, $new_title)
	{
		$message_ids = array_filter(array_map('intval', $message_ids));
		if (empty($message_ids))
		{
			return FALSE;
		}

		$source = $this->db	->select('forum_id', 'message_id as starter_id')
							->from('nf_forum_topics')
							->where('topic_id', (int)$source_topic_id)
							->row();
		if (!$source)
		{
			return FALSE;
		}

		// Seuls les messages du sujet scindé : les numéros postés désignaient n'importe quel message du forum, qu'un
		// modérateur d'une catégorie arrachait ainsi d'un sujet qu'il ne pouvait pas modérer (audit du 2026-11-02).
		// Sécurité : on ne permet pas de split le starter (il deviendrait orphelin de topic)
		$choisis = $this->db->select('message_id', 'deleted_at')
							->from('nf_forum_messages')
							->where('topic_id', (int)$source_topic_id)
							->where('message_id', array_values($message_ids))
							->where('message_id !=', (int)$source['starter_id'])
							->order_by('message_id')
							->get();

		// Le nouveau sujet s'ouvre sur le plus ancien message ENCORE LÀ : ouvert sur une réponse supprimée, il partait tout
		// entier, réponses vivantes comprises, quand elle quittait la corbeille. Les réponses supprimées d'avant restent
		// dans l'ancien sujet : la page montre en tête le plus ancien message.
		$vivants = array_filter((array) $choisis, static fn (array $m): bool => $m['deleted_at'] === NULL);

		if (!$vivants)
		{
			return FALSE;
		}

		$new_starter_id = (int) reset($vivants)['message_id'];
		$message_ids    = array_values(array_filter(array_map('intval', array_column($choisis, 'message_id')), static fn (int $id): bool => $id >= $new_starter_id));

		$this->db->transaction();

		try
		{
			if (!$this->_retenir([(int)$source_topic_id => (int)$source['forum_id']]))
			{
				$this->db->rollback();
				return FALSE;
			}

			// Le titre est obligatoire en base : écrit après coup, il faisait refuser la création, et la scission échouait
			// en gonflant le compteur de sujets (audit du 2026-12-29).
			$new_topic_id = (int) $this->db->ignore_foreign_keys()->insert('nf_forum_topics', [
				'forum_id'   => (int)$source['forum_id'],
				'message_id' => $new_starter_id,
				'title'      => (string)$new_title,
				'status'     => '0'
			]);

			// Déplace les messages sélectionnés vers le nouveau topic
			$ids_csv = implode(',', $message_ids);
			$this->db	->where('message_id IN ('.$ids_csv.')')
						->update('nf_forum_messages', ['topic_id' => $new_topic_id]);

			// Le sujet d'origine d'abord : `last_message_id` est unique, le nouveau reprend le sien.
			$this->_recompter_sujet((int)$source_topic_id);
			$this->_recompter_sujet($new_topic_id);

			// Un sujet de plus, et une réponse de moins : le premier message déplacé devient l'ouverture du nouveau sujet.
			$this->_recompter_forum((int)$source['forum_id'], 1, -1);

			$this->db->commit();
		}
		catch (Erreur_SQL $e)
		{
			$this->db->rollback();
			return FALSE;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		$this->events->fire('forum.topic.split', [
			'source_topic_id' => (int)$source_topic_id,
			'new_topic_id'    => (int)$new_topic_id,
			'message_ids'     => $message_ids,
			'forum_id'        => (int)$source['forum_id']
		]);

		return $new_topic_id;
	}

	/** Le nombre de réponses et le dernier message d'un sujet, relus dans ses messages. */
	private function _recompter_sujet(int $topic_id): void
	{
		$reponses = $this->count_messages($topic_id);
		$dernier  = $this->db->select('message_id')->from('nf_forum_messages')->where('topic_id', $topic_id)->order_by('message_id DESC')->row();

		$this->db	->where('topic_id', $topic_id)
					->update('nf_forum_topics', [
						'count_messages'  => max(0, $reponses),
						'last_message_id' => $dernier ?: NULL
					]);
	}

	public function merge_topics($source_topic_id, $target_topic_id)
	{
		if ((int)$source_topic_id === (int)$target_topic_id)
		{
			return FALSE;
		}

		$source = $this->db	->select('topic_id', 'forum_id')
							->from('nf_forum_topics')
							->where('topic_id', (int)$source_topic_id)
							->row();
		$target = $this->db	->select('topic_id', 'forum_id')
							->from('nf_forum_topics')
							->where('topic_id', (int)$target_topic_id)
							->row();

		if (!$source || !$target)
		{
			return FALSE;
		}

		$this->db->transaction();

		try
		{
			if (!$this->_retenir([(int)$source_topic_id => (int)$source['forum_id'], (int)$target_topic_id => (int)$target['forum_id']]))
			{
				$this->db->rollback();
				return FALSE;
			}

			// Déplacer tous les messages du source vers le target
			$deplaces = (int) $this->db	->where('topic_id', (int)$source_topic_id)
										->update('nf_forum_messages', ['topic_id' => (int)$target_topic_id]);

			// Supprimer le source topic (mais garder ses messages déjà déplacés)
			// On set message_id et last_message_id NULL avant pour éviter FK violation
			$this->db	->where('topic_id', (int)$source_topic_id)
						->update('nf_forum_topics', ['message_id' => NULL, 'last_message_id' => NULL]);
			$this->db	->where('topic_id', (int)$source_topic_id)
						->delete('nf_forum_topics');

			$this->_recompter_sujet((int)$target_topic_id);

			// La page montre en tête le plus ancien message : c'est lui qui ouvre le sujet, sinon « Supprimer » sur une simple
			// réponse, l'ancienne ouverture, emportait le sujet entier.
			if ($ouverture = $this->db->select('message_id')->from('nf_forum_messages')->where('topic_id', (int)$target_topic_id)->where('deleted_at', NULL)->order_by('message_id')->row())
			{
				$this->db	->where('topic_id', (int)$target_topic_id)
							->update('nf_forum_topics', ['message_id' => (int)$ouverture]);
			}

			// Le forum d'origine perd un sujet et ses réponses ; celui de la cible gagne tous les messages, l'ouverture du
			// sujet fusionné devenant une réponse. Le même forum gagne donc une réponse (audit du 2026-12-29).
			$this->_recompter_forum((int)$source['forum_id'], -1, 1 - $deplaces);
			$this->_recompter_forum((int)$target['forum_id'], 0, $deplaces);

			$this->db->commit();
		}
		catch (Erreur_SQL $e)
		{
			$this->db->rollback();
			return FALSE;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		$this->events->fire('forum.topics.merged', [
			'source_topic_id' => (int)$source_topic_id,
			'target_topic_id' => (int)$target_topic_id,
			'forum_id'        => (int)$target['forum_id']
		]);

		return TRUE;
	}

	/** Range un sujet dans un autre forum. FALSE si le sujet n'y est plus, ou si la base a refusé : rien n'a bougé. */
	public function move_topic(int $topic_id, int $de, int $vers): bool
	{
		$this->db->transaction();

		try
		{
			if (!$this->_retenir([$topic_id => $de], $vers))
			{
				$this->db->rollback();
				return FALSE;
			}

			$reponses = max(0, $this->count_messages($topic_id));

			$this->db	->where('topic_id', $topic_id)
						->update('nf_forum_topics', ['forum_id' => $vers]);

			$this->_recompter_forum($de, -1, -$reponses);
			$this->_recompter_forum($vers, 1, $reponses);

			$this->db->commit();
		}
		catch (Erreur_SQL $e)
		{
			$this->db->rollback();
			return FALSE;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		return TRUE;
	}

	/** Supprime un sujet et toutes ses réponses, sans corbeille. FALSE si rien n'a été supprimé. */
	public function delete_topic(int $topic_id, int $forum_id): bool
	{
		$this->db->transaction();

		try
		{
			if (!$this->_retenir([$topic_id => $forum_id]))
			{
				$this->db->rollback();
				return FALSE;
			}

			$reponses = max(0, $this->count_messages($topic_id));

			$this->db	->where('topic_id', $topic_id)
						->delete('nf_forum_topics');

			$this->_recompter_forum($forum_id, -1, -$reponses);

			$this->db->commit();
		}
		catch (Erreur_SQL $e)
		{
			$this->db->rollback();
			return FALSE;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		return TRUE;
	}

	/**
	 * Supprime une réponse. La dernière du sujet disparaît ; une autre part à la corbeille et garde sa place dans le fil
	 * (« Message supprimé »).
	 *
	 * @return bool|null  TRUE si elle a disparu, FALSE si elle garde sa place, NULL si rien n'a été supprimé
	 */
	public function delete_reply(int $message_id, int $topic_id, int $forum_id, int $par, string $motif): ?bool
	{
		$this->db->transaction();

		try
		{
			if (!$this->_retenir([$topic_id => $forum_id]))
			{
				$this->db->rollback();
				return NULL;
			}

			$derniere = (int) $this->db->select('message_id')->from('nf_forum_messages')->where('topic_id', $topic_id)->order_by('message_id DESC')->row() === $message_id;

			if ($derniere)
			{
				$this->db	->where('message_id', $message_id)
							->delete('nf_forum_messages');

				$this->_recompter_sujet($topic_id);
				$this->_recompter_forum($forum_id, 0, -1);
			}
			else
			{
				$this->db	->where('message_id', $message_id)
							->update('nf_forum_messages', [
								'message'        => NULL,
								'deleted_at'     => date('Y-m-d H:i:s'),
								'deleted_by'     => $par,
								'deleted_reason' => $motif
							]);
			}

			$this->db->commit();
		}
		catch (Erreur_SQL $e)
		{
			$this->db->rollback();
			return NULL;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		return $derniere;
	}

	/** Toute la corbeille : l'écran la découpe en pages. Une coupe aux 200 premiers rendait la suite inatteignable. */
	public function get_trashed_messages()
	{
		return $this->db->select(	'm.message_id',
									'm.topic_id',
									'm.user_id',
									'm.deleted_at',
									'm.deleted_by',
									'm.deleted_reason',
									't.title as topic_title',
									't.forum_id',
									$this->titre_forum('f').' AS forum_title',
									'u.username',
									'ud.username as deleter_username'
								)
						->from('nf_forum_messages m')
						->join('nf_forum_topics t', 't.topic_id = m.topic_id')
						->join('nf_forum f',        'f.forum_id = t.forum_id')
						->join('nf_user u',         'u.id = m.user_id')
						->join('nf_user ud',        'ud.id = m.deleted_by')
						->where('m.deleted_at IS NOT NULL')
						->order_by('m.deleted_at DESC', 'm.message_id DESC')
						->get();
	}

	public function restore_message($message_id)
	{
		$msg = $this->db	->select('topic_id', 'message_id')
							->from('nf_forum_messages')
							->where('message_id', (int)$message_id)
							->where('deleted_at IS NOT NULL')
							->row();

		if (!$msg)
		{
			return FALSE;
		}

		// On ne restaure pas le message text (NULL) car on l'a perdu au soft-delete legacy
		// Mais on enlève les flags deleted_*
		return $this->db->where('message_id', (int)$message_id)
						->update('nf_forum_messages', 'deleted_at = NULL, deleted_by = NULL, deleted_reason = NULL') !== NULL;
	}

	/** Efface un message pour de bon. FALSE s'il n'existe plus, s'il ouvre un sujet, ou si la base a refusé. */
	public function hard_delete_message($message_id)
	{
		$message = $this->db->select('m.topic_id', 't.forum_id')
							->from('nf_forum_messages m')
							->join('nf_forum_topics t', 't.topic_id = m.topic_id')
							->where('m.message_id', (int)$message_id)
							->row();

		if (!$message)
		{
			return FALSE;
		}

		$this->db->transaction();

		try
		{
			// Le message qui ouvre un sujet emporterait avec lui toutes ses réponses (clés étrangères en cascade).
			if (!$this->_retenir([(int)$message['topic_id'] => (int)$message['forum_id']])
				|| $this->db->select('topic_id')->from('nf_forum_topics')->where('message_id', (int)$message_id)->row()
				|| !$this->db->where('message_id', (int)$message_id)->where('topic_id', (int)$message['topic_id'])->delete('nf_forum_messages'))
			{
				$this->db->rollback();
				return FALSE;
			}

			// Le forum aussi : seul le sujet perdait sa réponse, et le compteur du forum restait trop haut (2026-12-29).
			$this->_recompter_sujet((int)$message['topic_id']);
			$this->_recompter_forum((int)$message['forum_id'], 0, -1);

			$this->db->commit();
		}
		catch (Erreur_SQL $e)
		{
			$this->db->rollback();
			return FALSE;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		return TRUE;
	}
}
