<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Teams\Models;

use NF\NeoFrag\Loadables\Model;

class Teams extends Model
{
	public function get_teams()
	{
		return $this->db->select('t.team_id', 't.name', 'tl.title', 't.image_id', 't.icon_id', 'COUNT(DISTINCT u.id) as users', 't.game_id', 'g.name as game', 'gl.title as game_title', 'g.icon_id as game_icon')
						->from('nf_teams t')
						->join_lang('nf_teams_lang tl', 'team_id', 't.team_id')
						// LEFT : ces deux jointures ne servent qu'a COMPTER les joueurs. En stricte, une
						// equipe sans joueur disparaissait de la liste des equipes.
						->join('nf_teams_users tu', 't.team_id  = tu.team_id', 'LEFT')
						->join('nf_user u',         'tu.user_id = u.id AND u.deleted = "0"', 'LEFT')
						->join('nf_games g',        'g.game_id  = t.game_id')
						->join_lang('nf_games_lang gl', 'game_id', 'g.game_id')
						->group_by('t.team_id')
						->order_by('t.order', 't.team_id')
						->get();
	}

	public function get_teams_list()
	{
		$teams = [];

		foreach ($this->db	->select('t.team_id', 'tl.title', 'gl.title as game_title')
							->from('nf_teams t')
							->join_lang('nf_teams_lang tl', 'team_id', 't.team_id')
							->join_lang('nf_games_lang gl', 'game_id', 't.game_id')
							->order_by('gl.title', 'tl.title')
							->get() as $team)
		{
			$teams[$team['team_id']] = $team['title'].' ('.$team['game_title'].')';
		}

		return $teams;
	}

	public function get_games_list()
	{
		$list = [];

		foreach ($this->db->select('g.game_id', 'gl.title')->from('nf_games g')->join_lang('nf_games_lang gl', 'game_id', 'g.game_id')->where('g.parent_id', NULL)->get() as $game)
		{
			$list[$game['game_id']] = $game['title'];
		}

		return $list;
	}

	public function get_players($team_id)
	{
		return $this->db->select('u.id as user_id', 'u.username', 'u.admin', 'up.avatar', 'up.sex', 'MAX(s.last_activity) > DATE_SUB(NOW(), INTERVAL 5 MINUTE) as online', 'rl.title')
						->from('nf_teams_users    tu')
						->join('nf_user           u',  'tu.user_id = u.id AND u.deleted = "0"', 'INNER')
						->join('nf_user_profile up', 'u.id         = up.id')
						->join('nf_teams_roles    r',  'r.role_id  = tu.role_id')
						->join_lang('nf_teams_roles_lang rl', 'role_id', 'r.role_id', NULL, 'LEFT')
						// LEFT : voir news.php. En stricte, un joueur sans session ouverte
						// disparaissait de l'effectif de son equipe.
						->join('nf_session        s',  'u.id       = s.user_id', 'LEFT')
						->where('tu.team_id', $team_id)
						->group_by('u.username')
						->order_by('r.order', 'r.role_id', 'u.username')
						->get();
	}

	public function check_team($team_id, $name)
	{
		// Résolu AVANT la requête : `$this->db` est un constructeur partagé, et l'interroger au
		// milieu d'une chaîne écrase celle qu'on est en train de bâtir.
		$lang = $this->langue_du_contenu('nf_teams_lang', 'team_id', $team_id);

		return $this->db	->select('t.team_id', 't.name', 'tl.title', 't.image_id', 't.icon_id', 'tl.description', 't.game_id', 'gl.title as game', 'g.icon_id as game_icon')
							->from('nf_teams t')
							->join_lang('nf_teams_lang tl', 'team_id', 't.team_id', $lang)
							->join('nf_games g',       'g.game_id = t.game_id')
							->join_lang('nf_games_lang gl', 'game_id', 'g.game_id')
							->where('t.team_id', $team_id)
							->where('t.name', $name)
							// Une équipe décrite dans une seule langue reste consultable dans les autres.
							->row();
	}

	public function add_team($title, $game_id, $image_id, $icon_id, $description)
	{
		$team_id = $this->db->insert('nf_teams', [
								'game_id'  => $game_id,
								'image_id' => $image_id ?: NULL,
								'icon_id'  => $icon_id ?: NULL,
								'name'     => url_title($title)
							]);

		$this->db	->insert('nf_teams_lang', [
						'team_id'     => $team_id,
						'lang'        => $this->config->lang->info()->name,
						'title'       => $title,
						'description' => $description
					]);

		return $team_id;
	}

	public function edit_team($team_id, $title, $game_id, $image_id, $icon_id, $description)
	{
		$this->db	->where('team_id', $team_id)
					->update('nf_teams', [
						'image_id' => $image_id ?: NULL,
						'icon_id'  => $icon_id ?: NULL,
						'game_id'  => $game_id,
						'name'     => url_title($title)
					]);

		$this->db->ecrire_lang('nf_teams_lang', ['team_id' => $team_id, 'lang' => $this->config->lang->info()->name], [
			'title'       => $title,
			'description' => $description
		]);
	}

	public function delete_team($team_id)
	{
		$fichiers = (array) $this->db->select('image_id', 'icon_id')->from('nf_teams')->where('team_id', $team_id)->row();

		// La base efface les palmarès de l'équipe avec elle : leurs images restaient sur le disque (audit du 2026-12-29).
		// couplage(awards): facultatif — sans le module, il n'y a pas de palmarès.
		if ($this->db->table_exists('nf_awards'))
		{
			array_push($fichiers, ...array_values($this->db->select('image_id')->from('nf_awards')->where('team_id', $team_id)->get()));
		}

		foreach (array_filter(array_values($fichiers)) as $file_id)
		{
			NeoFrag()->model2('file', (int) $file_id)->delete();
		}

		$this->groups->delete('teams', $team_id);

		$this->db	->where('team_id', $team_id)
					->delete('nf_teams');
	}
}
