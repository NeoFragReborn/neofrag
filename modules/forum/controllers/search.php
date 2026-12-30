<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Forum\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Search extends Controller_Module
{
	public function index($result, $keywords)
	{
		$result['message'] = highlight($result['message'], $keywords);
		return $this->view('search/index', $result);
	}

	public function detail($result, $keywords)
	{
		$result['message'] = highlight($result['message'], $keywords, 1024);
		return $this->view('search/index', $result);
	}

	public function search()
	{
		// Le forum peut réserver sa recherche aux membres : celle du site ne la rend pas aux visiteurs.
		if (!empty($this->config->forum_search_members_only) && !$this->user())
		{
			return [];
		}

		// Le droit de lecture ET la réserve VIP (Forum::categories_lisibles()) : le droit seul laissait lire le VIP.
		$modele     = $this->model('forum');
		$categories = $modele instanceof \NF\Modules\Forum\Models\Forum ? $modele->categories_lisibles() : [];

		$this->db	->select('t.topic_id', 't.title as topic_title', 'm.message_id', 'm.message', 'm.date', 'u.id as user_id', 'u.username', 't.forum_id', 'f.title', 't.count_messages')
					->from('nf_forum_messages m')
					->join('nf_forum_topics   t',  'm.topic_id = t.topic_id')
					->join('nf_forum          f',  't.forum_id = f.forum_id')
					->join('nf_forum          f2', 'f.parent_id = f2.forum_id AND f.is_subforum = "1"')
					->join('nf_user           u',  'm.user_id = u.id AND u.deleted = "0"')
					->where('IFNULL(f2.parent_id, f.parent_id)', $categories)
					->where('m.deleted_at', NULL)
					->order_by('m.date DESC', 'm.message_id DESC');

		// Ni les messages d'un membre sous shadow ban (audit du 2026-10-09).
		if ($sans_masques = $this->moderation->condition_sans_masques('m.user_id'))
		{
			$this->db->where($sans_masques);
		}

		return ['t.title', "IFNULL(m.message, '')"];
	}

	/** Suggestion typeahead (titre + lien) à partir d'une ligne de résultat. */
	public function suggest($result)
	{
		return [
			'title' => $result['topic_title'],
			'url'   => url(\NF\Modules\Forum\Lib\Forum_Adresse::message((int) $result['topic_id'], (string) $result['topic_title'], (int) $result['message_id']))
		];
	}
}
