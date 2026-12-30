<?php
declare(strict_types=1);
namespace NF\Modules\Media\Controllers;
use NF\NeoFrag\Loadables\Controllers\Module_Checker;

class Checker extends Module_Checker
{
	public function index($page = '')
	{
		// Public : seulement les médias images/PDF (pas les autres types perso)
		$medias = $this->db()	->select('m.filename', 'm.title', 'm.original_name')
								->from('nf_media m')
								->where('m.mime_type LIKE', 'image/%')
								->order_by('m.created_at DESC', 'm.id DESC');

		// Par pages : la galerie s'arrêtait aux 60 plus récentes, sans le dire.
		return [$this->module->pagination->fix_items_per_page(24)->get_requete($medias, $page)];
	}
}
