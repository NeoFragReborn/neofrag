<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: HiddenCMS — porté sur NeoFrag Reborn
 */

namespace NF\Modules\Files\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Index extends Controller_Module
{
	public function _file($file)
	{
		$path = trim(str_replace('\\', '/', (string)$file->path), '/');

		if (strpos($path, './') === 0)
		{
			$path = substr($path, 2);
		}

		dir_create(NEOFRAG_CMS.'/upload/files');

		$full = str_replace('\\', '/', NEOFRAG_CMS.'/'.$path);
		$root = str_replace('\\', '/', realpath(NEOFRAG_CMS.'/upload/files'));
		$check = file_exists($full) ? str_replace('\\', '/', realpath($full)) : NULL;

		if (!$root || !$check || stripos($check, $root) !== 0)
		{
			$this->error();
		}

		// Servi par le module, après la permission « Lecture » du fichier (Checker::_file) : c'est la seule porte. Le
		// serveur web doit refuser `upload/files/` en accès direct (audit du 2026-11-02, règle à poser dans
		// .htaccess, nginx.conf et Caddyfile comme pour upload/forum et upload/talks).
		//
		// Même conduite que nf_servir_piece_jointe() (neofrag/helpers/file.php) : une image matricielle ou un PDF
		// s'affichent ; tout le reste se TÉLÉCHARGE, en application/octet-stream. Le contrôleur servait en ligne,
		// avec leur vrai type, html, svg, js et css : un fichier déposé exécutait son script sur le domaine du site.
		$extension  = strtolower((string) extension($file->name));
		$affichable = [
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'pdf'  => 'application/pdf'
		][$extension] ?? NULL;

		$nom = trim(str_replace(['"', '\\', "\r", "\n"], '', basename((string) $file->name))) ?: basename($full);

		while (ob_get_level() > 0)
		{
			ob_end_clean();
		}

		header('Content-Type: '.($affichable ?? 'application/octet-stream'));
		header('Content-Length: '.(int) filesize($full));
		header('Content-Disposition: '.($affichable ? 'inline' : 'attachment').'; filename="'.preg_replace('/[^\x20-\x7e]/', '_', $nom).'"; filename*=UTF-8\'\''.rawurlencode($nom));
		header('X-Content-Type-Options: nosniff');
		header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
		// Un fichier peut être réservé : aucun cache partagé ne le garde.
		header('Cache-Control: private, max-age=86400');

		readfile($full);
		exit;
	}
}
