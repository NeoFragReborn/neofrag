<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\NeoFrag\Libraries\Forms;

use NF\NeoFrag\Core\Debug;

class File extends Labelable
{
	protected $_mimes = [];
	protected $_thumbnail;
	protected $_uploaded;
	protected $_precheck;
	protected $_temp;

	/** @var ?int Le fichier reçu avec cet envoi : il repart si un autre champ est refusé. */
	protected ?int $_recu = NULL;

	public function __invoke($name, $upload_dir = '')
	{
		$this->_template[] = function(&$input){
			$input = parent	::html('input', TRUE)
							->attr('type', 'file')
							->attr_if($this->_disabled, 'disabled');
		};

		parent::__invoke($name);

		$this->_template[] = function(&$input){
			if ($this->_thumbnail)
			{
				$input = parent	::html()
								->content(call_user_func_array($this->_thumbnail, []))
								->append($input);
			}
		};

		$this->_check[1] = function($post, &$data) use ($upload_dir){
			if (($this->_required && !$this->_value) || !empty($_FILES[$this->_name]['name']))
			{
				if (!empty($_FILES[$this->_name]['error']))
				{
					$errors = [
						1 => $this->lang('La taille du fichier téléchargé excède la valeur de upload_max_filesize, configurée dans le php.ini'),
						2 => $this->lang('La taille du fichier téléchargé excède la valeur de MAX_FILE_SIZE, qui a été spécifiée dans le formulaire HTML'),
						3 => $this->lang('Le fichier n\'a été que partiellement téléchargé'),
						4 => $this->lang('Aucun fichier n\'a été téléchargé'),
						6 => $this->lang('Un dossier temporaire est manquant'),
						7 => $this->lang('Échec de l\'écriture du fichier sur le disque'),
						8 => $this->lang('Une extension PHP a arrêté l\'envoi de fichier')
					];

					$this->_errors[] = $this->lang($errors[$_FILES[$this->_name]['error']]);
				}
				else if ($this->_mimes && !empty($_FILES[$this->_name]['tmp_name']) && !in_array(detect_mime_type($_FILES[$this->_name]['tmp_name']), $this->_mimes, TRUE))
				{
					// Type réel (magic bytes), jamais $_FILES['type'] qui est fourni par le client.
					$this->_errors[] = NeoFrag()->lang('Type de fichier non autorisé');
				}
				else if (!empty($_FILES[$this->_name]['tmp_name']))
				{
					if (($this->_precheck && call_user_func_array($this->_precheck, [$_FILES[$this->_name]['tmp_name']])) || $this->_temp)
					{
						$data[$this->_name] = $_FILES[$this->_name]['tmp_name'];
					}
					else if (!$this->_errors)
					{
						$data[$this->_name] = NeoFrag()->model2('file')->static_uploaded_file($_FILES[$this->_name], $upload_dir);

						// La réception rend FALSE quand elle refuse (démonstration, extension interdite) : un
						// appel de méthode dessus faisait tomber la page (erreur 500), l'avatar d'un visiteur
						// de la démo par exemple (2026-10-02).
						if (!is_object($data[$this->_name]))
						{
							$data[$this->_name] = NULL;
							$this->_errors[]    = nf_demo() ? NeoFrag()->lang('Envoi de fichiers désactivé sur le site de démonstration.') : NeoFrag()->lang('Erreur de transfert');
						}
						else if ($data[$this->_name]->path())
						{
							if ($this->_uploaded)
							{
								call_user_func_array($this->_uploaded, [$data[$this->_name]]);
							}

							// L'ancien ne part qu'une fois l'enregistrement abouti : remplacé dès la réception, l'avatar d'avant était
							// perdu quand la base refusait le nouveau (audit du 2026-12-29).
							$this->_recu = (int) $data[$this->_name]->id;
							\NF\NeoFrag\Models\File::remplacer((int) ($this->_value->id ?? 0));
						}
						else
						{
							$this->_errors[] = NeoFrag()->lang('Erreur de transfert');
						}
					}
				}
			}
		};

		return $this;
	}

	public function value($file, $erase = FALSE)
	{
		if (!is_a($file, 'NF/NeoFrag/Models/File') && ($file = NeoFrag()->model2('file', $file)) && !$file())
		{
			$file = NULL;
		}

		return parent::value($file, $erase);
	}

	/** Un autre champ est refusé : rien ne s'enregistre, le fichier reçu repart et l'ancien reste. */
	public function abandonner(): void
	{
		if ($this->_recu)
		{
			\NF\NeoFrag\Models\File::remplacer((int) ($this->_value->id ?? 0), TRUE);
			NeoFrag()->model2('file', $this->_recu)->delete();
			$this->_recu = NULL;
		}
	}

	public function mime($mime)
	{
		$this->_mimes[] = $mime;
		return $this;
	}

	public function uploaded($uploaded)
	{
		$this->_uploaded = $uploaded;
		return $this;
	}

	public function temp()
	{
		$this->_temp = TRUE;
		return $this;
	}
}
