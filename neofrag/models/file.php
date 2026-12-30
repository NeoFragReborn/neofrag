<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\NeoFrag\Models;

use NF\NeoFrag\Loadables\Model2;

class File extends Model2
{
	/**
	 * La table des fichiers est celle du cœur, d'où qu'on charge le modèle. Sans cette déclaration, le chargeur
	 * préfixe la table du module appelant : `$this->model2('file', …)` dans un module lisait `nf_settings_file`,
	 * `nf_forum_file`, `nf_talks_file`, `nf_user_file` — qui n'existent pas (2026-10-05). Le favicon du site
	 * manquait au manifeste des téléphones (23 avertissements à la vitrine), et supprimer une pièce jointe du
	 * forum ou de la messagerie, ou effacer un compte, laissait le fichier sur le disque. Comme Comment et User.
	 */
	public $__table = 'file';

	static public function __schema()
	{
		return [
			'id'   => self::field()->primary(),
			'user' => self::field()->depends('user/user')->default(NeoFrag()->user)->null(),
			'name' => self::field()->text(100),
			'path' => self::field()->text(100),
			'date' => self::field()->datetime()
		];
	}

	static public function filename($dir, $extension)
	{
		dir_create($dir = 'upload/'.($dir ?: 'unknow'));

		do
		{
			$file = unique_id().'.'.$extension;
		}
		while (check_file($filename = $dir.'/'.$file));

		return $filename;
	}

	/** @var array<int, true> Les fichiers qu'un formulaire remplace ou retire, à effacer si l'enregistrement aboutit. */
	static private array $_remplaces = [];

	/** Ce fichier s'en ira avec la réponse, si rien n'est refusé d'ici là ; `$garder` : finalement, il reste. */
	static public function remplacer(int $id, bool $garder = FALSE): void
	{
		if ($garder)
		{
			unset(self::$_remplaces[$id]);
		}
		else if ($id > 0)
		{
			self::$_remplaces[$id] = TRUE;
		}
	}

	/**
	 * La réponse part : ce que les formulaires ont remplacé s'efface. Détruite dès la lecture du formulaire, l'ancienne image
	 * manquait quand la base refusait ensuite l'enregistrement, et l'écran disait que rien n'avait changé (2026-12-29).
	 */
	static public function effacer_remplaces(): void
	{
		$anciens          = array_keys(self::$_remplaces);
		self::$_remplaces = [];

		if ($anciens && !NeoFrag()->db->refus() && (int) http_response_code() < 400)
		{
			foreach ($anciens as $id)
			{
				NeoFrag()->model2('file', $id)->delete();
			}
		}
	}

	/** Le nom tel que la base le garde : cent caractères, l'extension comprise. */
	static private function _nom(string $nom): string
	{
		if (mb_strlen($nom) <= 100)
		{
			return $nom;
		}

		$extension = mb_substr(pathinfo($nom, PATHINFO_EXTENSION), 0, 20);

		return mb_substr($nom, 0, 100 - ($extension !== '' ? mb_strlen($extension) + 1 : 0)).($extension !== '' ? '.'.$extension : '');
	}

	/** Le fichier déjà sur le disque, noté en base. NULL si elle refuse : il repart, plus rien n'y mènerait. */
	static public function add($path, $name)
	{
		$fichier = NULL;

		// `finally` : dans une transaction, la base refuse par une exception.
		try
		{
			$fichier = NeoFrag()->model2('file')
								->set('name', self::_nom((string) $name))
								->set('path', $path)
								->create();
		}
		finally
		{
			if (!$fichier && is_file($path))
			{
				@unlink($path);
			}
		}

		return $fichier;
	}

	static public function uploaded_file($files, $dir = NULL, $var = NULL)
	{
		// $var peut être l'index 0 d'un upload multiple ($_FILES[...]['name'][0]) : tester !== NULL plutôt
		// que la véracité, sinon 0 (falsy) fait prendre le tableau entier au lieu de l'élément
		// (→ basename(array) → TypeError). Identique pour NULL / nom de champ / index >= 1.
		$orig_name = $var !== NULL ? $files['name'][$var] : $files['name'];

		// Site de démonstration : aucun fichier n'est accepté. La remise à zéro horaire recharge la
		// BASE ; elle ne touche pas au disque. Un fichier déposé par un visiteur resterait donc sur
		// le serveur indéfiniment — avec tout ce que ça suppose si le fichier est illicite.
		if (nf_demo())
		{
			return FALSE;
		}

		// Garde central : refuse les extensions exécutables/dangereuses quel que soit le
		// type MIME annoncé par le client (défense en profondeur, cf. upload/.htaccess).
		if (is_dangerous_upload(basename($orig_name)))
		{
			return FALSE;
		}

		// L'extension écrite sur le disque, c'est le site qui la choisit (audit du 2026-11-02) : une image prend celle de
		// son type RÉEL, lu dans son contenu ; tout autre fichier garde la sienne, sauf ce qu'un navigateur exécute ou
		// interprète quand le site le sert lui-même (`.js`, `.css`, `.xml`…, nf_piece_jointe_refusee()). L'extension du
		// client passait telle quelle, hors de la petite liste noire.
		$tmp       = $var !== NULL ? $files['tmp_name'][$var] : $files['tmp_name'];
		$extension = nf_extension_d_apres_le_type((string) $tmp, basename($orig_name));

		if ($extension === NULL)
		{
			return FALSE;
		}

		$filename = static::filename($dir, $extension);

		if (move_uploaded_file($var !== NULL ? $files['tmp_name'][$var] : $files['tmp_name'], $filename))
		{
			return static::add($filename, $orig_name);
		}

		return FALSE;
	}

	static public function save_file($content, $file, $dir = NULL)
	{
		file_put_contents($filename = static::filename($dir, extension($file)), $content);
		return static::add($filename, $file);
	}

	public function path()
	{
		if ($this->path)
		{
			return url($this->path);
		}
	}

	/**
	 * La balise <img> du fichier, ou RIEN quand il n'y a pas de fichier.
	 *
	 * `'<img src="'.$fichier->path().'" …'` écrit sans garde donnait `src=""` pour une catégorie ou
	 * un jeu sans icône : le navigateur recharge alors la PAGE elle-même comme image, et dessine une
	 * image cassée. check-mise-en-page en a trouvé dans cinq listes de l'administration (2026-09-23).
	 */
	public function img(string $attributs = 'alt=""'): string
	{
		return ($chemin = $this->path()) ? '<img src="'.$chemin.'" '.$attributs.' />' : '';
	}

	public function delete()
	{
		// Sur une démonstration, rien n'est supprimé, ni le fichier ni sa ligne : la remise à zéro ne
		// restaure ni le disque ni `nf_file`, et une image supprimée par un visiteur restait cassée pour
		// tous (galeries, icônes, logos, pièces jointes par cascade — audit du 2026-10-02). Aucun fichier
		// n'y entre (uploaded_file() refuse) : en garder ne fait rien grossir.
		if (nf_demo())
		{
			return TRUE;
		}

		// Le chemin se lit avant : la ligne effacée, le modèle est vide. Le fichier part APRÈS elle, et seulement si la
		// transaction en cours se valide : effacé d'abord, il manquait à la pièce jointe que l'annulation remettait.
		$chemin = (string) $this->path;
		$id     = (int) $this->_id;
		$efface = parent::delete();

		// Refusée hors transaction, la suppression ne lève rien : la ligne est toujours là, et son fichier doit y rester.
		if ($id && !\NeoFrag()->db->from('nf_file')->where('id', $id)->empty())
		{
			return $efface;
		}

		\NeoFrag()->db->apres_validation(static function () use ($chemin): void {
			if ($chemin !== '' && is_file($chemin))
			{
				@unlink($chemin);
			}
		});

		return $efface;
	}
}
