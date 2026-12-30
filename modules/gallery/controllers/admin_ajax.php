<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Gallery\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Admin_Ajax extends Controller_Module
{
	public function _image_add($gallery_id)
	{
		$envoi  = $_FILES['file'] ?? NULL;
		$erreur = is_array($envoi) ? (int) $envoi['error'] : UPLOAD_ERR_NO_FILE;

		// Trop lourde pour l'hébergement, l'image arrive sans fichier (`error`), ou l'envoi entier arrive vide.
		if (in_array($erreur, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], TRUE) || (!$_FILES && !$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0))
		{
			$this->_refuser(413, (string) $this->lang('Cette image est trop lourde : %s au plus.', human_size(file_upload_max_size())));
		}

		if ($erreur === UPLOAD_ERR_OK && (!in_array(extension((string) $envoi['name']), ['gif', 'jpeg', 'jpg', 'png']) || !@getimagesize((string) $envoi['tmp_name'])))
		{
			$this->_refuser(415, (string) $this->lang('Ce type de fichier n\'est pas accepté.'));
		}

		if (nf_demo())
		{
			$this->_refuser(403, (string) NeoFrag()->lang('Envoi de fichiers désactivé sur le site de démonstration.'));
		}

		// Une image refusée le dit : la zone la retirait comme les autres, et elle manquait à l'album sans un mot (audit du
		// 2026-12-29). Le fichier reçu ne reste pas derrière elle.
		$ajoutee = FALSE;
		$file    = $erreur === UPLOAD_ERR_OK ? NeoFrag()->model2('file')->static_uploaded_file($envoi, 'gallery') : NULL;

		try
		{
			$ajoutee = $file && $this->model()->add_image($file->id, $gallery_id, utf8_htmlentities(basename((string) $envoi['name'])));
		}
		catch (\Throwable $e)
		{
			nf_journaliser_erreur('gallery', $e->getMessage(), nf_chemin_relatif($e->getFile().':'.$e->getLine()));
		}

		if (!$ajoutee)
		{
			if ($file)
			{
				$file->delete();
			}

			$this->_refuser(500, (string) $this->lang('L\'image n\'a pas pu être enregistrée. Réessaie dans un instant.'));
		}

		exit;
	}

	/** La zone de dépôt affiche ce texte sur l'image, qui y reste. */
	private function _refuser(int $statut, string $raison): never
	{
		http_response_code($statut);
		header('Content-Type: text/plain; charset=utf-8');
		exit($raison);
	}
}
