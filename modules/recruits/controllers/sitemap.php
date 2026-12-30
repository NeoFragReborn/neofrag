<?php
declare(strict_types=1);
/**
 * Le plan du site (carrefour `sitemap`) : la page des recrutements et chaque offre ouverte. Une
 * offre close garde sa page, mais n'a plus rien à proposer à qui la trouverait par un moteur. Monolingue.
 *
 * Appelé par Settings\Controllers\Ajax::sitemap() dans la langue du plan.
 */

namespace NF\Modules\Recruits\Controllers;

use NF\Modules\Recruits\Lib\Offre;
use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Sitemap extends Controller_Module
{
	/** @return list<array{adresse: string, date?: int|string|null}> */
	public function sitemap(): array
	{
		$adresses = [['adresse' => 'recruits']];

		foreach ($this->db->select('r.recruit_id', 'rl.title', 'r.date', 'r.date_end')->from('nf_recruits r')->join_lang('nf_recruits_lang rl', 'recruit_id', 'r.recruit_id', NULL, 'LEFT')->where('r.closed', '0')->order_by('r.date DESC')->get() as $offre)
		{
			if (Offre::expiree($offre['date_end']))
			{
				continue;
			}

			$adresses[] = ['adresse' => 'recruits/'.$offre['recruit_id'].'/'.url_title($offre['title']), 'date' => $offre['date'], 'langues' => array_keys(nf_textes_ecrits('nf_recruits_lang', 'recruit_id', (int) $offre['recruit_id']))];
		}

		// Une rubrique vide n'est pas annoncée aux moteurs : sa page ne dirait que « rien pour l'instant ».
		return count($adresses) > 1 ? $adresses : [];
	}
}
