<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\News\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Search extends Controller_Module
{
	public function index($result, $keywords)
	{
		$result['introduction'] = highlight($result['introduction']."\r\r".$result['content'], $keywords);
		return $this->view('search/index', $result);
	}

	public function detail($result, $keywords)
	{
		$result['introduction'] = highlight($result['introduction']."\r\r".$result['content'], $keywords, 1024);
		return $this->view('search/index', $result);
	}

	public function search()
	{
		$this->db	->select('n.news_id', 'n.date', 'nl.title', 'nl.introduction', 'nl.content', 'u.id as user_id', 'u.username', 'c.category_id', 'cl.title as category')
					->from('nf_news n')
					->join('nf_news_lang nl',            'n.news_id     = nl.news_id')
					->join('nf_news_categories c',       'n.category_id = c.category_id')
					->join_lang('nf_news_categories_lang cl', 'category_id', 'c.category_id')
					->join('nf_user u',                  'n.user_id     = u.id AND u.deleted = "0"')
					->where('nl.lang', $this->config->lang->info()->name)
					->where('n.published', TRUE)
					->where('n.deleted_at', NULL)
					->where('n.date <=', date('Y-m-d H:i:s'))
					->order_by('n.date DESC', 'n.news_id DESC');

		return ['nl.title', 'nl.introduction', 'nl.content'];
	}

	/** Suggestion typeahead (titre + lien) à partir d'une ligne de résultat. */
	public function suggest($result)
	{
		return [
			'title' => $result['title'],
			'url'   => url('news/'.$result['news_id'].'/'.url_title($result['title']))
		];
	}
}
