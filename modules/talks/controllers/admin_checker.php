<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Talks\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module_Checker;

class Admin_Checker extends Module_Checker
{
	public function index($page = '')
	{
		return [$this->module->pagination->get_data($this->model()->get_talks(), $page)];
	}

	public function _edit($talk_id, $title)
	{
		if ($talk = $this->model()->check_talk($talk_id, $title))
		{
			return $talk;
		}
	}

	public function _admin_delete($talk_id, $title)
	{
		$this->ajax();

		// Pas le salon de l'équipe (Admin::index()).
		$modele = $this->model('talks');

		if ($modele instanceof \NF\Modules\Talks\Models\Talks && ($talk = $modele->check_talk($talk_id, $title)) && ($modele->get_conversation($talk_id)['audience'] ?? '') !== 'staff')
		{
			return $talk;
		}
	}
}
