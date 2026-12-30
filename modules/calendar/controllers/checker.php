<?php
declare(strict_types=1);
namespace NF\Modules\Calendar\Controllers;
use NF\NeoFrag\Loadables\Controllers\Module_Checker;

class Checker extends Module_Checker
{
	public function index()
	{
		$events = NeoFrag()->db	->select('e.*', 'u.username', 'u.id AS user_id')
								->from('nf_calendar_events e')
								->join('nf_user u', 'e.user_id = u.id', 'LEFT')
								->where('e.published', '1')
								->where('e.start_at >=', date('Y-m-d 00:00:00'))
								->order_by('e.start_at ASC')
								->get();
		return [$events];
	}

	public function _past($page = '')
	{
		$events = $this->db()	->select('e.*', 'u.username', 'u.id AS user_id')
								->from('nf_calendar_events e')
								->join('nf_user u', 'e.user_id = u.id', 'LEFT')
								->where('e.published', '1')
								->where('e.start_at <', date('Y-m-d 00:00:00'))
								->order_by('e.start_at DESC', 'e.id DESC');

		// Par pages : seuls les cinquante derniers se lisaient, sans le dire.
		return [$this->module->pagination->fix_items_per_page(25)->get_requete($events, $page)];
	}

	public function _event($event_id, $title)
	{
		$e = NeoFrag()->db	->select('e.*', 'u.username', 'u.id AS user_id')
							->from('nf_calendar_events e')
							->join('nf_user u', 'e.user_id = u.id', 'LEFT')
							->where('e.id', $event_id)
							->where('e.published', '1')
							->row();

		if ($e)
		{
			// Le titre de l'adresse n'est pas le bon : 301 vers la bonne (elle répondait 200 à n'importe lequel).
			nf_bon_titre((string) $title, (string) $e['title'], 'calendar/'.(int) $event_id);
		}

		return $e ? [$e] : NULL;
	}

	public function _ical()
	{
		return [];
	}
}
