<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Events\Models;

use NF\NeoFrag\Loadables\Model;

// couplage(games): les matchs lisent jeux, modes et cartes — seulement quand possibles() dit Jeux et Équipes installés (m17)
// couplage(teams): l'équipe d'un match — même garde, get_match_info() ne lit rien sans elle
class Matches extends Model
{
	/**
	 * Les matchs — une équipe du site contre un adversaire, sur un jeu, en manches — demandent les modules Jeux et
	 * Équipes, installés et actifs (m17, 2026-10-10). Sans eux, le module Événements sert une association, un club :
	 * un événement de type « match » s'affiche comme un événement, et rien ne touche aux tables des jeux.
	 */
	public static function possibles(): bool
	{
		static $possibles = NULL;

		return $possibles ??= ($jeux = NeoFrag()->module('games')) && $jeux->is_enabled() && ($equipes = NeoFrag()->module('teams')) && $equipes->is_enabled();
	}

	/** @var array<int, array<string, mixed>|false> les matchs déjà lus ; FALSE : cet événement n'en est pas un */
	private static array $_matchs = [];

	public function get_match_info($event_id)
	{
		if (!self::possibles())
		{
			return FALSE;
		}

		$this->precharger([$event_id]);

		return self::$_matchs[(int) $event_id];
	}

	/**
	 * Lit d'un coup les matchs d'une liste d'événements : adversaire, manches, jeu et équipe en demandaient cinq requêtes chacun
	 * (audit du 2026-12-29).
	 *
	 * @param array<mixed> $event_ids
	 */
	public function precharger(array $event_ids): void
	{
		if (!self::possibles() || !$event_ids = array_values(array_diff(array_unique(array_map('intval', $event_ids)), array_keys(self::$_matchs))))
		{
			return;
		}

		self::$_matchs += array_fill_keys($event_ids, FALSE);

		if (!$matchs = (array) $this->db->from('nf_events_matches')->where('event_id', $event_ids)->get())
		{
			return;
		}

		$equipes     = array_values(array_unique(array_column($matchs, 'team_id')));
		$adversaires = array_column((array) $this->db->from('nf_events_matches_opponents')->where('opponent_id', array_values(array_unique(array_column($matchs, 'opponent_id'))))->get(), NULL, 'opponent_id');
		$manches     = [];

		foreach ($this->db->select('event_id', 'score1', 'score2')->from('nf_events_matches_rounds')->where('event_id', array_column($matchs, 'event_id'))->get() as $manche)
		{
			$manches[(int) $manche['event_id']][] = $manche;
		}

		$jeux = array_column((array) $this->db	->select('t.team_id', 'g.game_id', 'COALESCE(g.icon_id, g2.icon_id) as icon_id', 'gl.title', 'g.name')
												->from('nf_teams t')
												->join('nf_games g',       'g.game_id = t.game_id')
												->join('nf_games g2',      'g.parent_id = g2.game_id')
												->join_lang('nf_games_lang gl', 'game_id', 'g.game_id')
												->join_lang('nf_games_lang gl2', 'game_id', 'g2.game_id')
												->where('t.team_id', $equipes)
												->get(), NULL, 'team_id');

		$noms = array_column((array) $this->db	->select('t.team_id', 't.name', 'COALESCE(t.icon_id, g.icon_id) as icon_id', 'tl.title')
												->from('nf_teams t')
												->join_lang('nf_teams_lang tl', 'team_id', 't.team_id')
												->join('nf_games g',       'g.game_id  = t.game_id')
												->where('t.team_id', $equipes)
												->get(), NULL, 'team_id');

		foreach ($matchs as $match)
		{
			$equipe = (int) $match['team_id'];

			self::$_matchs[(int) $match['event_id']] = array_merge($match, [
				'opponent' => $adversaires[(int) $match['opponent_id']] ?? [],
				'scores'   => self::_scores($manches[(int) $match['event_id']] ?? []),
				'game'     => array_diff_key($jeux[$equipe] ?? [], ['team_id' => 0]),
				'team'     => $noms[$equipe] ?? []
			]);
		}
	}

	public function get_opponents_list()
	{
		$opponents = [];

		foreach ($this->db->select('opponent_id', 'title')->from('nf_events_matches_opponents')->get() as $opponent)
		{
			$opponents[$opponent['opponent_id']] = $opponent['title'];
		}

		array_natsort($opponents);

		return $opponents;
	}

	public function get_opponents()
	{
		return $this->db	->from('nf_events_matches_opponents')
							->order_by('title')
							->get();
	}

	public function check_opponent($opponent_id, $title)
	{
		$opponent = $this->db	->from('nf_events_matches_opponents')
								->where('opponent_id', $opponent_id)
								->row();

		if ($opponent && $title == url_title($opponent['title']))
		{
			return $opponent;
		}
	}

	public function count_matches($opponent_id)
	{
		return (int)$this->db	->from('nf_events_matches')
								->where('opponent_id', $opponent_id)
								->count();
	}

	public function add_opponent($title, $image_id, $country, $website)
	{
		return $this->db->insert('nf_events_matches_opponents', [
			'image_id' => $image_id ?: NULL,
			'title'    => $title,
			'country'  => $country,
			'website'  => $website
		]);
	}

	public function edit_opponent($opponent_id, $title, $image_id, $country, $website)
	{
		$this->db	->where('opponent_id', $opponent_id)
					->update('nf_events_matches_opponents', [
						'image_id' => $image_id ?: NULL,
						'title'    => $title,
						'country'  => $country,
						'website'  => $website
					]);
	}

	public function delete_opponent($opponent_id)
	{
		NeoFrag()->model2('file', $this->db->select('image_id')->from('nf_events_matches_opponents')->where('opponent_id', $opponent_id)->row())->delete();

		// La base efface ses rencontres avec lui, pas leurs manches, qui ne tiennent qu'à l'événement : il restait un résultat
		// sans adversaire.
		$this->db	->where('m.opponent_id', $opponent_id)
					->delete('r', 'nf_events_matches_rounds r INNER JOIN nf_events_matches m ON m.event_id = r.event_id');

		$this->db	->where('opponent_id', $opponent_id)
					->delete('nf_events_matches_opponents');
	}

	public function get_global_scores($event_id)
	{
		return self::_scores((array) $this->db->select('score1', 'score2')->from('nf_events_matches_rounds')->where('event_id', $event_id)->get());
	}

	/**
	 * Le résultat d'un match d'après ses manches : le score de la seule jouée, sinon les manches gagnées de chaque côté.
	 *
	 * @param array<array<string, mixed>> $manches
	 * @return list<mixed> vide tant qu'aucune n'est saisie
	 */
	private static function _scores(array $manches): array
	{
		if (count($manches) === 1)
		{
			return [$manches[0]['score1'], $manches[0]['score2']];
		}

		$scores = $manches ? [0, 0] : [];

		foreach ($manches as $manche)
		{
			if ($manche['score1'] != $manche['score2'])
			{
				$scores[(int) ($manche['score1'] < $manche['score2'])]++;
			}
		}

		return $scores;
	}

	public function label_scores($score1, $score2)
	{
		$class = 'default';

		if ($score1 > $score2)
		{
			$class = 'success';
		}
		else if ($score1 < $score2)
		{
			$class = 'danger';
		}
		else
		{
			$class = 'primary';
		}

		return '<span class="badge '.badge_class($class).'">'.$score1.' - '.$score2.'</span>';
	}

	public function label_global_scores($event_id)
	{
		return call_user_func_array([$this, 'label_scores'], $this->get_global_scores($event_id));
	}

	public function display_scores($scores, &$color, $opponents = FALSE)
	{
		if (!$scores)
		{
			return '';
		}

		if ($opponents)
		{
			$scores = array_reverse($scores);
		}

		if ($scores[0] > $scores[1])
		{
			$color = 'text-success';
			$icon  = 'fas fa-angle-up';
		}
		else if ($scores[0] < $scores[1])
		{
			$color = 'text-danger';
			$icon  = 'fas fa-angle-down';
		}
		else
		{
			$color = 'text-primary';

			if ($opponents)
			{
				$icon  = 'fas fa-angle-left';
			}
			else
			{
				$icon  = 'fas fa-angle-right';
			}
		}

		return icon($icon.' '.$color);
	}
}
