<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Widgets\Html\Controllers;

use NF\NeoFrag\Loadables\Controllers\Widget as Controller_Widget;

class Index extends Controller_Widget
{
	public function index($settings = [])
	{
		return $this->panel()->body(bbcode($settings['content']));
	}

	public function html($settings = [])
	{
		// Le code d'un administrateur (seul le Live Editor l'écrit) : ses scripts EN LIGNE reçoivent le nonce de la page, que
		// le filtre de sortie ne pose plus de lui-même (audit du 2026-11-02). Un script d'un autre site (`src` en http(s))
		// n'en reçoit pas : il ne passe que si son origine est dans la politique, comme avant.
		$contenu = (string) preg_replace_callback('/<script(?=[\s>])(?![^>]*\bnonce=)([^>]*)>/i', static function (array $m): string {
			return preg_match('#\bsrc\s*=\s*["\']?\s*(?:https?:)?//#i', $m[1]) ? $m[0] : '<script'.nf_nonce_attr().$m[1].'>';
		}, (string) $settings['content']);

		return $this->panel()->body($contenu);
	}
}
