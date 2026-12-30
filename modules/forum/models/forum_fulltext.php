<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Forum\Models;

/**
 * Recherche FULLTEXT du forum (MATCH ... AGAINST sur `ft_message` et `ft_title`) et son
 * administration — extrait du modèle Forum.
 *
 * La construction de la requête booléenne vit ici avec la requête elle-même : c'est le même
 * sujet, et les séparer ferait voyager une chaîne à demi échappée entre deux fichiers.
 */
trait Forum_Fulltext
{
	/**
	 * Tous les messages qui répondent, dans l'ordre demandé : leurs numéros seulement, la page n'en lit que les siens
	 * (messages_trouves()). La recherche s'arrêtait à deux cents, et annonçait « 200 résultats » (2026-12-30).
	 *
	 * @return list<int>
	 */
	public function search_fulltext($query, $forum_id = NULL, $author = NULL, $date_from = NULL, $date_to = NULL, $sort = 'relevance')
	{
		$query = trim((string)$query);
		if (mb_strlen($query) < 3)
		{
			return [];
		}

		// Le droit de lecture ET la réserve VIP (Forum::categories_lisibles()).
		$forums = $this->forums_lisibles();

		if ($forum_id)
		{
			$forums = array_intersect($forums, [(int) $forum_id]);
		}

		// MATCH AGAINST en mode boolean (supporte les opérateurs +/-/")
		$boolean = $this->_to_boolean_query($query);

		if (!$forums || $boolean === '')
		{
			return [];
		}

		// Hors de la corbeille, et sans les messages d'un membre sous shadow ban (audit du 2026-10-09).
		$filtres = ['t.forum_id IN ('.implode(', ', $forums).')', 'm.deleted_at IS NULL'];

		if ($sans_masques = $this->moderation->condition_sans_masques('m.user_id'))
		{
			$filtres[] = $sans_masques;
		}

		// Un pseudo inconnu ne trouve rien.
		if ($author)
		{
			$filtres[] = 'm.user_id = '.(int) \NF\Modules\User\User::membre_par_pseudo((string) $author);
		}

		// Une date illisible dans l'adresse ne filtre rien : elle faisait tomber la page.
		if ($date_from && ($depuis = strtotime((string)$date_from)) !== FALSE)
		{
			$filtres[] = 'm.date >= "'.date('Y-m-d H:i:s', $depuis).'"';
		}

		if ($date_to && ($jusque = strtotime((string)$date_to)) !== FALSE)
		{
			// Une date sans heure vaut jusqu'au soir : minuit écartait tout le jour demandé.
			$filtres[] = 'm.date < "'.date('Y-m-d H:i:s', preg_match('/\d:\d/', (string) $date_to) ? $jusque + 1 : (int) strtotime('+1 day', $jusque)).'"';
		}

		// Les messages qui répondent, et ceux des sujets dont le titre répond : chacun part de son index. Réunis par un OU dans une
		// seule requête, aucun des deux ne servait, et chaque recherche relisait tous les messages du forum (audit du 2026-12-29).
		$moitie = fn (string $colonne): string => 'SELECT m.message_id, m.date, MATCH('.$colonne.') AGAINST ('.$this->_quote($boolean).' IN BOOLEAN MODE) AS pertinence'
			.' FROM nf_forum_messages m INNER JOIN nf_forum_topics t ON t.topic_id = m.topic_id'
			.' WHERE MATCH('.$colonne.') AGAINST ('.$this->_quote($boolean).' IN BOOLEAN MODE) AND '.implode(' AND ', $filtres);

		$this->db	->select('x.message_id', 'SUM(x.pertinence) AS relevance')
					->from('('.$moitie('m.message').' UNION ALL '.$moitie('t.title').') x')
					->group_by('x.message_id');

		if ($sort === 'date_desc')
		{
			$this->db->order_by('MAX(x.date) DESC', 'x.message_id DESC');
		}
		else if ($sort === 'date_asc')
		{
			$this->db->order_by('MAX(x.date) ASC', 'x.message_id ASC');
		}
		else
		{
			$this->db->order_by('relevance DESC', 'x.message_id DESC');
		}

		return array_map('intval', array_column($this->db->get(), 'message_id'));
	}

	/**
	 * Les messages d'une page de résultats, dans l'ordre donné. À n'appeler qu'avec ce que rend search_fulltext(), qui a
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

		$messages = $this->db	->select(	'm.message_id',
											'm.message',
											'UNIX_TIMESTAMP(m.date) as date',
											't.topic_id',
											't.title as topic_title',
											't.count_messages',
											'f.forum_id',
											$this->titre_forum('f').' AS forum_title',
											'u.id as user_id',
											'u.username'
										)
								->from('nf_forum_messages m')
								->join('nf_forum_topics   t',  'm.topic_id = t.topic_id')
								->join('nf_forum          f',  't.forum_id = f.forum_id')
								->join('nf_user           u',  'm.user_id = u.id AND u.deleted = "0"')
								->where('m.message_id', $message_ids)
								->get();

		$rang = array_flip($message_ids);
		usort($messages, static fn (array $a, array $b): int => $rang[(int) $a['message_id']] <=> $rang[(int) $b['message_id']]);

		return $messages;
	}

	private function _to_boolean_query($query)
	{
		return \NF\Modules\Forum\Lib\Forum_Search::to_boolean_query((string)$query);
	}

	/** Une chaîne SQL échappée par la base elle-même (jeu de caractères et sql_mode compris). */
	private function _quote($s)
	{
		return "'".$this->db->escape_string((string) $s)."'";
	}

	public function reindex_fulltext()
	{
		// Force reindex via OPTIMIZE TABLE qui rebuild les FT indexes
		$this->db->execute('OPTIMIZE TABLE nf_forum_messages');
		$this->db->execute('OPTIMIZE TABLE nf_forum_topics');
		return TRUE;
	}

	public function get_search_stats()
	{
		$msg_count = $this->db->from('nf_forum_messages')->where('deleted_at IS NULL')->count();
		$topic_count = $this->db->from('nf_forum_topics')->count();

		return [
			'indexed_messages' => $msg_count,
			'indexed_topics'   => $topic_count
		];
	}
}
