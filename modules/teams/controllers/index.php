<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 *
 * couplage(recruits): la fiche d'une equipe affiche ses recrutements ouverts, mais
 * _check_team_recruits() sort AVANT toute requete si le module n'est pas la
 * (`module('recruits')` + `table_exists`). Le controle etait a l'origine place APRES la requete,
 * ce qui ne protegeait rien : corrige le 2026-09-15.
 *
 * couplage(events): les matchs joués par l'équipe ; sans le module, _evenements() rend NULL et rien ne se montre.
 */

namespace NF\Modules\Teams\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Index extends Controller_Module
{
	public function index()
	{
		$panels = $this->array;
		$teams  = $this->model()->get_teams();
		$joues  = $this->config->teams_display_matches ? $this->_evenements()?->resultats_par_equipe(array_map('intval', array_column($teams, 'team_id'))) : NULL;

		foreach ($teams as $team)
		{
			$recrute = $this->_team_recruits_link($team['team_id']);

			$panel = $this	->panel()
							->body($this->view('index', [
								'team_id'    => $team['team_id'],
								'name'       => $team['name'],
								'title'      => $team['title'],
								'icon_id'    => $team['icon_id'],
								'game_icon'  => $team['game_icon'],
								'game_title' => $team['game_title'],
								'image_id'   => $team['image_id'],
								'players'    => $this->model()->get_players($team['team_id']),
								'matchs'     => $joues[$team['team_id']] ?? 0
							]), FALSE)
							->footer_if($recrute, '<div class="text-center">'.$recrute.'</div>');

			$panels->append($panel);
		}

		if ($panels->empty())
		{
			$panels->append($this	->panel()
									->heading($this->lang('Équipe'), 'fas fa-headset')
									->body('<div class="text-center">'.$this->lang('Aucune équipe n\'a été créée pour le moment').'</div>')
									->color('info'));
		}

		return $panels;
	}

	public function _team($team_id, $name, $title, $image_id, $icon_id, $description, $game_id, $game, $game_icon)
	{
		$this	->title($title)
				->breadcrumb($title);

		$recrute = $this->_team_recruits_link($team_id);
		$joues   = $this->config->teams_display_matches ? (int) $this->_evenements()?->count_events('resultats', (int) $team_id) : 0;
		$matches = '';

		if ($joues)
		{
			$matches = $this->table()
							->add_columns([
								[
									'title'   => $this->lang('Date'),
									'content' => function($data){
										return timetostr($this->lang('d/m/Y'), $data['date']);
									},
									'size'    => TRUE,
									'class'   => 'align-middle'
								],
								[
									'content' => function($data){
										if ($data['match']['opponent']['image_id'])
										{
											return '<img src="'.NeoFrag()->model2('file', $data['match']['opponent']['image_id'])->path().'" style="max-height: 35px; max-width: 50px;" alt="" />';
										}
										else
										{
											return '';
										}
									},
									'class'   => 'col-1 text-center align-middle'
								],
								[
									'title'   => $this->lang('Adversaire'),
									'content' => function($data){
										$opponent = $data['match']['opponent'];
										$drapeau  = $opponent['country'] ? '<img src="'.url('images/flags/'.$opponent['country'].'.png').'" data-bs-toggle="tooltip" title="'.country_name($opponent['country']).'" style="margin-right: 8px;" alt="" />' : '';

										return $drapeau.$opponent['title'];
									},
									'class'   => 'align-middle'
								],
								[
									'title'   => $this->lang('Événement'),
									'content' => function($data){
										return '<a href="'.url('events/'.$data['event_id'].'/'.url_title($data['title'])).'">'.$data['title'].'</a>';
									},
									'class'   => 'align-middle'
								],
								[
									'title'   => '<div class="text-center">'.$this->lang('Score').'</div>',
									'content' => function($data){
										return $this->module('events')->model('matches')->display_scores($data['match']['scores'], $color).'<span class="'.$color.'">'.$data['match']['scores'][0].':'.$data['match']['scores'][1].'</span>';
									},
									'class'   => 'text-center align-middle'
								]
							])
							->data($this->_derniers_resultats((int) $team_id))
							->no_data($this->lang('Aucun match disputé...'))
							->display();
		}

		return $this->array()
					->append(
						$this	->panel()
								->body($this->view('team', [
									'team_id'     => $team_id,
									'name'        => $name,
									'title'       => $title,
									'icon_id'     => $icon_id,
									'image_id'    => $image_id,
									'game'        => $game,
									'description' => bbcode($description),
									'players'     => $this->model()->get_players($team_id),
									'matchs'      => $joues
								]), FALSE)
								->footer_if($recrute, '<div class="text-center">'.$recrute.'</div>')
					)
					->append_if($joues > 0, function() use ($joues, $matches, $team_id, $name){
						return $this->panel()
									->heading($this->lang('Derniers résultats'), 'fas fa-crosshairs')
									->body($matches)
									->footer_if($joues > 10, '<a href="'.url('events/team/'.$team_id.'/'.url_title($name)).'">'.icon('far fa-arrow-alt-circle-right').' '.$this->lang('Voir tous les matchs de cette équipe').'</a>', 'right');
					})
					->append($this->panel_back('teams'));
	}

	/** Sans le module Événements, pas de matchs. */
	private function _evenements(): ?\NF\Modules\Events\Models\Events
	{
		$modele = ($module = $this->module('events')) ? $module->model() : NULL;

		return $modele instanceof \NF\Modules\Events\Models\Events ? $modele : NULL;
	}

	/**
	 * Les dix derniers matchs joués par l'équipe, avec leur détail : il demandait cinq requêtes par match, et se lisait pour tous,
	 * sur la page de chaque équipe comme dans leur liste, qui n'en montre que le nombre (audit du 2026-12-29).
	 *
	 * @return list<array<string, mixed>>
	 */
	private function _derniers_resultats(int $team_id): array
	{
		$matchs = [];

		$events = (array) $this->_evenements()?->get_events('resultats', $team_id, 0, 10);

		if ($events && ($modele = $this->module('events')->model('matches')) instanceof \NF\Modules\Events\Models\Matches)
		{
			$modele->precharger(array_column($events, 'event_id'));
		}

		foreach ($events as $event)
		{
			$matchs[] = ['match' => $this->module('events')->model('matches')->get_match_info($event['event_id'])] + $event;
		}

		return $matchs;
	}

	public function _check_team_recruits($team_id)
	{
		// Le controle de presence du module etait place APRES la requete (cf. le `if` plus bas) :
		// sans `recruits` installe, nf_recruits n'existe pas et la page d'une equipe fatalisait
		// avant meme d'atteindre la garde. Corrige le 2026-09-15 — on sort d'abord.
		if (!$this->module('recruits') || !$this->db->table_exists('nf_recruits'))
		{
			return NULL;
		}

		$recruits = $this->db	->select('r.*', 'rl.title', 'rl.introduction', 'rl.description', 'rl.requierments', 'COUNT(DISTINCT rc.candidacy_id) as candidacies', 'COUNT(DISTINCT CASE WHEN rc.status = \'1\' THEN rc.candidacy_id END) as candidacies_pending', 'COUNT(DISTINCT CASE WHEN rc.status = \'2\' THEN rc.candidacy_id END) as candidacies_accepted', 'COUNT(DISTINCT CASE WHEN rc.status = \'3\' THEN rc.candidacy_id END) as candidacies_declined')
								->from('nf_recruits r')
								->join_lang('nf_recruits_lang rl', 'recruit_id', 'r.recruit_id', NULL, 'LEFT')
								// LEFT : voir modules/recruits/models/recruits.php.
								->join('nf_recruits_candidacies rc', 'rc.recruit_id = r.recruit_id', 'LEFT')
								->group_by('r.recruit_id')
								->where('r.closed', FALSE)
								->where('r.team_id', $team_id)
								->get();

		if ($recruits)
		{
			foreach ($recruits as $recruit)
			{
				if (\NF\Modules\Recruits\Lib\Offre::indisponible($recruit))
				{
					continue;
				}
				else
				{
					return $recruit;
				}
			}
		}

		return FALSE;
	}

	private function _team_recruits_link($team_id)
	{
		$recruit = $this->_check_team_recruits($team_id);
		if (!$recruit)
		{
			return '';
		}

		$url = url('recruits/'.$recruit['recruit_id'].'/'.url_title($recruit['title']));
		return '<a href="'.$url.'" class="btn btn-primary btn-sm">'.icon('fas fa-bullhorn').' '.$this->lang('Cette équipe recrute — Postuler').'</a>';
	}
}
