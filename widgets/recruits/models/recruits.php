<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Widgets\Recruits\Models;

use NF\NeoFrag\Loadables\Model;

class Recruits extends Model
{
	public function get_last_recruits()
	{
		return $this->db->select('r.*', 'rl.title', 'rl.introduction', 'rl.description', 'rl.requierments', 'u.id as user_id', 'u.username', 'up.avatar', 'up.sex', 'COUNT(DISTINCT rc.candidacy_id) as candidacies', 'COUNT(DISTINCT CASE WHEN rc.status = \'1\' THEN rc.candidacy_id END) as candidacies_pending', 'COUNT(DISTINCT CASE WHEN rc.status = \'2\' THEN rc.candidacy_id END) as candidacies_accepted', 'COUNT(DISTINCT CASE WHEN rc.status = \'3\' THEN rc.candidacy_id END) as candidacies_declined', 'tl.title as team_name')
						->from('nf_recruits r')
						->join_lang('nf_recruits_lang rl', 'recruit_id', 'r.recruit_id', NULL, 'LEFT')
						->join('nf_user u',                  'r.user_id     = u.id')
						->join('nf_user_profile up',         'up.id         = u.id')
						->join('nf_recruits_candidacies rc', 'rc.recruit_id = r.recruit_id', 'LEFT')
						->join_lang('nf_teams_lang tl', 'team_id', 'r.team_id')
						->group_by('r.recruit_id')
						->order_by('r.date DESC')
						->limit(5)
						->get();
	}

	/**
	 * Les offres encore ouvertes, sans leurs textes : ce que le bloc montre quand le site masque les offres indisponibles. Le
	 * jour est celui de PHP, comme pour Offre::expiree() ; « complète » se juge ensuite, sur les candidatures acceptées.
	 */
	public function get_ouvertes()
	{
		return $this->db->select('r.*', 'rl.title', 'COUNT(DISTINCT CASE WHEN rc.status = \'2\' THEN rc.candidacy_id END) as candidacies_accepted', 'tl.title as team_name')
						->from('nf_recruits r')
						->join_lang('nf_recruits_lang rl', 'recruit_id', 'r.recruit_id', NULL, 'LEFT')
						->join('nf_recruits_candidacies rc', 'rc.recruit_id = r.recruit_id', 'LEFT')
						->join_lang('nf_teams_lang tl', 'team_id', 'r.team_id')
						->where('r.closed', FALSE)
						->where('(r.date_end IS NULL OR r.date_end >= "'.date('Y-m-d').'")')
						->group_by('r.recruit_id')
						->order_by('r.date DESC')
						->get();
	}

	public function get_recruits()
	{
		return $this->db->select('r.*', 'rl.title', 'rl.introduction', 'rl.description', 'rl.requierments', 'u.id as user_id', 'u.username', 'up.avatar', 'up.sex', 'COUNT(DISTINCT rc.candidacy_id) as candidacies', 'COUNT(DISTINCT CASE WHEN rc.status = \'1\' THEN rc.candidacy_id END) as candidacies_pending', 'COUNT(DISTINCT CASE WHEN rc.status = \'2\' THEN rc.candidacy_id END) as candidacies_accepted', 'COUNT(DISTINCT CASE WHEN rc.status = \'3\' THEN rc.candidacy_id END) as candidacies_declined', 'tl.title as team_name')
						->from('nf_recruits r')
						->join_lang('nf_recruits_lang rl', 'recruit_id', 'r.recruit_id', NULL, 'LEFT')
						->join('nf_user u',                  'r.user_id     = u.id')
						->join('nf_user_profile up',         'up.id         = u.id')
						->join('nf_recruits_candidacies rc', 'rc.recruit_id = r.recruit_id', 'LEFT')
						->join_lang('nf_teams_lang tl', 'team_id', 'r.team_id')
						->group_by('r.recruit_id')
						->order_by('r.date DESC')
						->get();
	}

	public function get_recruit($recruit_id)
	{
		return $this->db->select('r.*', 'rl.title', 'rl.introduction', 'rl.description', 'rl.requierments', 'COUNT(DISTINCT rc.candidacy_id) as candidacies', 'COUNT(DISTINCT CASE WHEN rc.status = \'1\' THEN rc.candidacy_id END) as candidacies_pending', 'COUNT(DISTINCT CASE WHEN rc.status = \'2\' THEN rc.candidacy_id END) as candidacies_accepted', 'COUNT(DISTINCT CASE WHEN rc.status = \'3\' THEN rc.candidacy_id END) as candidacies_declined', 'tl.title as team_name')
						->from('nf_recruits r')
						->join_lang('nf_recruits_lang rl', 'recruit_id', 'r.recruit_id', NULL, 'LEFT')
						->join('nf_recruits_candidacies rc', 'rc.recruit_id = r.recruit_id', 'LEFT')
						->join_lang('nf_teams_lang tl', 'team_id', 'r.team_id')
						->group_by('r.recruit_id')
						->where('r.recruit_id', $recruit_id)
						->row();
	}
}
