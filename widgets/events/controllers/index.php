<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Widgets\Events\Controllers;

use NF\NeoFrag\Loadables\Controllers\Widget as Controller_Widget;

class Index extends Controller_Widget
{
	public function index($settings = [])
	{
		$this->module('events')	->css('fullcalendar.min')
								->js('moment.min')
								->js('fullcalendar.min')
								->js('locale-all')
								->js('events');

		$this->css('events');

		return $this->panel()
					->heading($this->lang('Calendrier'), 'fas fa-calendar-alt')
					->body('<div id="calendar"></div>')
					->footer('<a href="'.url('events').'">'.icon('far fa-arrow-alt-circle-right').' '.$this->lang('Voir tous les événements').'</a>', 'right');
	}

	public function types($settings = [])
	{
		return $this->panel()
					->heading($this->lang('Événements'), 'fas fa-calendar-alt')
					->body($this->view('types', [
						'types' => $this->model()->get_types()
					]), FALSE)
					->footer($this->view('filters'), 'left');
	}

	public function events($settings = [])
	{
		if (isset($settings['type_id']) && $settings['type_id'] != 0)
		{
			// Un type réservé ne se montre pas, pas même son nom, à qui n'a pas le droit de le voir.
			if (!$this->access('events', 'access_events_type', (int) $settings['type_id']))
			{
				return;
			}

			$type = $this->db	->select('t.*', 'tl.title')
								->from('nf_events_types t')
								->join_lang('nf_events_types_lang tl', 'type_id', 't.type_id', NULL, 'LEFT')
								->where('t.type_id', $settings['type_id'])
								->row();

			$label  = $this->label($this->no_translate($type['title']), $type['icon'], $type['color']); // titre saisi en base
			$events = $this->model()->get_events('type', $settings['type_id'], 0, 6);
		}
		else
		{
			$label = $this->label($this->lang('Tous'), '', 'light');
			$events = $this->model()->get_events('', '', 0, 6);
		}

		return $this->panel()
					->heading('<div class="float-end">'.$label.'</div>'.$this->lang('Événements'), 'fas fa-calendar-alt')
					->body($this->view('events', ['events' => array_slice($events, 0, 5)]), FALSE)
					->footer_if(count($events) > 5, '<a href="'.url('events').'">'.icon('far fa-arrow-alt-circle-right').' '.$this->lang('Voir tous les événements').'</a>', 'right');
	}

	public function event($settings = [])
	{
		$this->css('events');

		// Sans réglages — posé par un thème, ou d'une disposition ancienne —, le checker refuse de
		// désigner un élément au hasard : c'est au rendu de s'en tirer (check-widget-contract).
		if (!($event = $this->model()->check_event($settings['event_id'] ?? 0)))
		{
			return;
		}

		$types = $this->model()->get_types();

		if ($types[$event['type_id']]['type'] == 1)
		{
			$icon = 'fas fa-crosshairs';
		}
		else
		{
			$icon = 'far fa-calendar';
		}

		$data = [
			'type'         => $types[$event['type_id']],
			'participants' => $this->module('events')->model('participants')->count_participants($event['event_id'])
		];

		if ($data['type']['type'] == 1 && ($match = $this->module('events')->model('matches')->get_match_info($event['event_id'])))//Matches
		{
			$data['match'] = $match;
		}

		if ($this->access('events', 'access_events_type', $data['type']['type_id']))
		{
			return $this->panel()
					->heading('<a href="'.url('events/'.$event['event_id'].'/'.url_title($event['title'])).'">'.$event['title'].'</a>', $icon)
					->body($this->view('event', array_merge($event, $data)), FALSE);
		}
	}

	public function matches($settings = [])
	{
		// Sans les modules Jeux et Équipes, pas de match : le widget se tait (m17).
		if (!\NF\Modules\Events\Models\Matches::possibles())
		{
			return;
		}

		$this->css('events');

		$matches = $this->_matchs('matches');

		return $this->panel()
					->heading($this->lang('Derniers résultats'), 'fas fa-crosshairs')
					->body($this->view('matches', [
						'matches' => $matches
					]), FALSE)
					->footer_if(!empty($matches), '<a href="'.url('events/matches').'">'.icon('fas fa-crosshairs').' '.$this->lang('Tous nos résultats').'</a>', 'right');
	}

	public function upcoming($settings = [])
	{
		if (!\NF\Modules\Events\Models\Matches::possibles())
		{
			return;
		}

		$this->css('events');

		$matches = $this->_matchs('upcoming');

		return $this->panel()
					->heading($this->lang('Prochains matchs'), 'fas fa-crosshairs')
					->body($this->view('upcoming', [
						'matches' => $matches
					]), FALSE)
					->footer_if(!empty($matches), '<a href="'.url('events/upcoming').'">'.icon('fas fa-crosshairs').' '.$this->lang('Voir les matchs à venir').'</a>', 'right');
	}

	/**
	 * Les cinq premiers matchs d'une liste, avec leur détail : équipe, adversaire, score. Le détail demande cinq requêtes par
	 * match ; il se lisait pour tous, y compris les centaines que le bloc ne montre pas (audit du 2026-12-29).
	 *
	 * @return list<array<string, mixed>>
	 */
	private function _matchs(string $filtre): array
	{
		$matchs = [];

		// Dans l'administration, la liste garde les types réservés : le tri se fait plus bas.
		$events = $this->model()->get_events('filter', $filtre, 0, $this->url->admin ? 0 : 5) ?: [];

		if (($modele = $this->module('events')->model('matches')) instanceof \NF\Modules\Events\Models\Matches)
		{
			$modele->precharger(array_column($events, 'event_id'));
		}

		foreach ($events as $match)
		{
			if (count($matchs) === 5)
			{
				break;
			}

			if ($this->access('events', 'access_events_type', $match['type_id']))
			{
				$matchs[] = ['match' => $this->module('events')->model('matches')->get_match_info($match['event_id'])] + $match;
			}
		}

		return $matchs;
	}
}
