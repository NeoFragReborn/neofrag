<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Talks\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module_Checker;

class Ajax_Checker extends Module_Checker
{
	public function delete($message_id)
	{
		$this->ajax();

		$message = $this->db	->select('user_id', 'talk_id')
								->from('nf_talks_messages')
								->where('message_id', (int)$message_id)
								->where('deleted_at', NULL)
								->row();
		$modele  = $this->model('talks');

		if ($message && $this->user() && $modele instanceof \NF\Modules\Talks\Models\Talks)
		{
			$talk = $modele->user_can_access((int) $message['talk_id'], (int) $this->user->id, (bool) $this->access->effective_admin());

			if ($talk && $modele->peut_supprimer($talk, (int) $message['user_id']))
			{
				return [$message_id, $message['talk_id']];
			}

			$this->error->unauthorized();
		}
	}
}
