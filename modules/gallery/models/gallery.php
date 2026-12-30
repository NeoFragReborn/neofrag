<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Gallery\Models;

use NF\NeoFrag\Erreur_SQL;
use NF\NeoFrag\Loadables\Model;

class Gallery extends Model
{
	public function get_gallery($category_id = FALSE)
	{
		$this->db	->select('g.*', 'gl.title', 'gl.description', 'g.image_id as image', 'c.icon_id as category_icon', 'c.name as category_name', 'cl.title as category_title', 'COUNT(DISTINCT gi.image_id) as images')
					->from('nf_gallery g');

		/*
		 * Côté public, la liste est dans la langue DEMANDÉE, comme les actualités. Dans l'administration, elle montre
		 * tout, avec la meilleure traduction du titre : sinon un album pas encore traduit dans la langue où l'on
		 * travaille est INVISIBLE, et on ne peut pas l'ouvrir pour le traduire (m30, 2026-10-15).
		 */
		if ($this->url->admin)
		{
			$this->db->join_lang('nf_gallery_lang gl', 'gallery_id', 'g.gallery_id');
		}
		else
		{
			$this->db->join('nf_gallery_lang gl', 'g.gallery_id = gl.gallery_id')->where('gl.lang', $this->config->lang->info()->name);
		}

		$this->db	->join('nf_gallery_categories c',       'g.category_id = c.category_id')
					->join_lang('nf_gallery_categories_lang cl', 'category_id', 'c.category_id')
					// LEFT : cette table ne sert qu'au COMPTAGE des images. En jointure stricte, un
					// album VIDE disparaissait de la liste — la page annonçait « Aucun album »
					// alors que trois existaient et étaient publiés. Un album sans image doit
					// s'afficher avec 0 image, pas s'effacer.
					->join('nf_gallery_images gi',          'g.gallery_id  = gi.gallery_id', 'LEFT')
					->where('g.deleted_at', NULL)
					->group_by('g.gallery_id')
					->order_by('g.gallery_id DESC');

		if (!empty($category_id))
		{
			$this->db->where('g.category_id', $category_id);
		}

		if (!$this->url->admin)
		{
			// Publication programmée : une date future masque l'album jusqu'à son heure.
			$this->db->where('g.published', TRUE)->where('g.date <=', date('Y-m-d H:i:s'));
		}

		return $this->db->get();
	}

	public function check_gallery($gallery_id, $name, $lang = 'default')
	{
		if ($lang == 'default')
		{
			// Pas forcément la langue demandée : un contenu monolingue est servi dans la sienne,
			// avec un bandeau, plutôt que de rendre 404. Jamais de repli en administration.
			$lang = $this->langue_du_contenu('nf_gallery_lang', 'gallery_id', $gallery_id);
		}

		/*
		 * Dans l'administration, la traduction est jointe à GAUCHE, sur la langue demandée EXACTEMENT : un album pas
		 * encore traduit dans cette langue s'ouvre quand même, ses champs vides, et on l'écrit. Avec la jointure
		 * stricte, l'écran répondait 404 (m30). Jamais de repli ici : proposer le français dans l'écran allemand
		 * reviendrait à l'y recopier au premier enregistrement.
		 */
		$exacte = preg_match('/^[a-z]{2}$/', (string) $lang) ? (string) $lang : 'fr';

		$this->db	->select('g.*', 'gl.title', 'gl.description', 'c.name as category_name', 'cl.title as category_title', 'c.image_id as category_image', 'c.icon_id as category_icon')
					->from('nf_gallery g')
					->join('nf_gallery_lang gl',            'g.gallery_id  = gl.gallery_id AND gl.lang = "'.$exacte.'"', $this->url->admin ? 'LEFT' : '')
					->join('nf_gallery_categories c',       'g.category_id = c.category_id')
					->join_lang('nf_gallery_categories_lang cl', 'category_id', 'c.category_id', $lang)
					->where('g.gallery_id', $gallery_id)
					->where('g.name', $name)
					->where('g.deleted_at', NULL);

		if (!$this->url->admin)
		{
			// Publication programmée : une date future masque l'album jusqu'à son heure.
			$this->db->where('g.published', TRUE)->where('g.date <=', date('Y-m-d H:i:s'));
		}

		if ($gallery = $this->db->row())
		{
			return $gallery;
		}
		else
		{
			return FALSE;
		}
	}

	public function add_gallery($title, $category_id, $image_id, $description, $published, $date = '')
	{
		$gallery_id = 	$this->db->insert('nf_gallery', array_merge([
							'category_id' => $category_id,
							'image_id'    => $image_id ?: NULL,
							'name'        => url_title($title),
							'published'   => $published
						], $date ? ['date' => $date] : []));

		$this->db	->insert('nf_gallery_lang', [
						'gallery_id'  => $gallery_id,
						'lang'        => $this->config->lang->info()->name,
						'title'       => $title,
						'description' => $description
					]);

		$this->access->init('gallery', 'gallery', $gallery_id);

		return $gallery_id;
	}

	public function edit_gallery($gallery_id, $category_id, $image_id, $published, $title, $description, $lang, $date = '')
	{
		$this->db	->where('gallery_id', $gallery_id)
					->update('nf_gallery', array_merge([
						'category_id' => $category_id,
						'image_id'    => $image_id ?: NULL,
						'name'        => url_title($title),
						'published'   => $published
					], $date ? ['date' => $date] : []));

		$this->db->ecrire_lang('nf_gallery_lang', ['gallery_id' => $gallery_id, 'lang' => $lang], [
			'title'       => $title,
			'description' => $description
		]);
	}

	// Soft-delete : la galerie part à la corbeille (restaurable), fichiers conservés.
	public function delete_gallery($gallery_id)
	{
		$this->db	->where('gallery_id', $gallery_id)
					->update('nf_gallery', [
						'deleted_at' => date('Y-m-d H:i:s'),
						'deleted_by' => $this->user() ? (int)$this->user->id : NULL
					]);
	}

	/** FALSE quand la base refuse : la corbeille le dit, au lieu de compter l'élément comme restauré. */
	public function restore_gallery($gallery_id): bool
	{
		return $this->db->where('gallery_id', $gallery_id)
						->update('nf_gallery', 'deleted_at = NULL, deleted_by = NULL') !== NULL;
	}

	// Purge : suppression définitive (image de couverture + images + lignes).
	public function purge_gallery($gallery_id): bool
	{
		return $this->_ensemble(function() use ($gallery_id): void {
			NeoFrag()->model2('file', $this->db->select('image_id')->from('nf_gallery')->where('gallery_id', $gallery_id)->row())->delete();

			foreach ($this->db->select('image_id')->from('nf_gallery_images')->where('gallery_id', $gallery_id)->get() as $image_id)
			{
				$this->delete_image($image_id) || throw new Erreur_SQL('L\'image '.(int) $image_id.' n\'a pas pu être supprimée.');
			}

			$this->db	->where('gallery_id', $gallery_id)
						->delete('nf_gallery');
		});
	}

	public function get_images($gallery_id)
	{
		return $this->requete_images($gallery_id)->get(FALSE);
	}

	/** Les images d'un album, de la plus récente à la plus ancienne : la requête, à lire en entier ou page par page. */
	public function requete_images($gallery_id): \NF\NeoFrag\Core\Db
	{
		return $this->db()	->from('nf_gallery_images')
							->where('gallery_id', $gallery_id)
							->order_by('date DESC', 'image_id DESC');
	}

	public function check_image($image_id, $name)
	{
		// Une image suit les règles de son album, comme check_gallery() : rien d'un album mis à la
		// corbeille, rien d'un album non publié ou programmé hors administration, et le titre de
		// l'album dans la langue servie. La jointure sans langue rendait ce titre dans une langue
		// au hasard, et l'image d'un album supprimé restait affichable par son adresse.
		$gallery_id = $this->db->select('gallery_id')->from('nf_gallery_images')->where('image_id', $image_id)->row();

		if (!$gallery_id)
		{
			return FALSE;
		}

		$this->db	->select('i.*', 'g.name as gallery_name', 'gl.title as gallery_title', 'g.published')
					->from('nf_gallery_images i')
					->join('nf_gallery g', 'i.gallery_id  = g.gallery_id')
					->join('nf_gallery_lang gl', 'i.gallery_id  = gl.gallery_id')
					->where('i.image_id', $image_id)
					->where('g.deleted_at', NULL);

		// En administration, pas de filtre de langue : l'édition d'une image doit rester possible
		// même si son album n'est pas traduit dans la langue de l'administrateur.
		if (!$this->url->admin)
		{
			if (($langue = $this->langue_du_contenu('nf_gallery_lang', 'gallery_id', $gallery_id)) !== '')
			{
				$this->db->where('gl.lang', $langue);
			}

			$this->db->where('g.published', TRUE)->where('g.date <=', date('Y-m-d H:i:s'));
		}

		$image = $this->db->row();

		if ($image && url_title($image['title']) == $name)
		{
			return $image;
		}
		else
		{
			return FALSE;
		}
	}

	/** L'image reçue, sa vignette et son original, ensemble ou pas du tout. FALSE quand la base refuse : ses deux copies repartent. */
	public function add_image($file_id, $gallery_id, $title, $description = ''): bool
	{
		$file = $this->db	->select('name', 'path')
							->from('nf_file')
							->where('id', $file_id)
							->row();

		dir_create('upload/gallery/thumbnails', 'upload/gallery/originals');

		$thumbnail = str_replace('upload/gallery/', 'upload/gallery/thumbnails/', $file['path']);
		$original  = str_replace('upload/gallery/', 'upload/gallery/originals/', $file['path']);
		$ajoutee   = FALSE;

		// `finally` : refusées par la base ou arrêtées en chemin, les copies restaient sur le disque, sans rien pour les
		// retrouver (audit du 2026-12-29).
		try
		{
			copy($file['path'], $thumbnail);
			copy($file['path'], $original);

			if (!image_resize($thumbnail, 300) || !image_resize($file['path'], 1250))
			{
				return FALSE;
			}

			// Un titre s'enregistre codé, comme ceux des formulaires : le nom du fichier envoyé, que le membre choisit, sortait
			// brut en titre de la page, de la fenêtre et du carrousel (audit du 2026-11-02).
			$title   = $this->_titre(empty($title) ? utf8_htmlentities(basename((string) $file['name'])) : (string) $title);
			$ajoutee = $this->_ensemble(function() use ($thumbnail, $original, $file_id, $gallery_id, $title, $description): void {
				$this->db->insert('nf_gallery_images', [
					'thumbnail_file_id' => NeoFrag()->model2('file')->static_add($thumbnail, $title)->id,
					'original_file_id'  => NeoFrag()->model2('file')->static_add($original, $title)->id,
					'file_id'           => $file_id,
					'gallery_id'        => $gallery_id,
					'title'             => $title,
					'description'       => $description
				]);
			});
		}
		finally
		{
			foreach ($ajoutee ? [] : [$thumbnail, $original] as $copie)
			{
				if (is_file($copie))
				{
					@unlink($copie);
				}
			}
		}

		return $ajoutee;
	}

	/** Un titre qui tient dans sa colonne : le nom d'un fichier peut dépasser cent caractères. Une entité n'est jamais coupée. */
	private function _titre(string $titre): string
	{
		$texte = utf8_html_entity_decode($titre);

		for ($n = 100; mb_strlen(nf_texte_compact($titre)) > 100; $n--)
		{
			$titre = utf8_htmlentities(mb_substr($texte, 0, $n));
		}

		return $titre;
	}

	public function edit_image($image_id, $title, $description)
	{
		$this->db	->where('image_id', $image_id)
					->update('nf_gallery_images', [
						'title'       => $title,
						'description' => $description
					]);
	}

	public function delete_image($image_id): bool
	{
		return $this->_ensemble(function() use ($image_id): void {
			foreach ($this->db->select('file_id', 'thumbnail_file_id', 'original_file_id')->from('nf_gallery_images')->where('image_id', $image_id)->row() as $file_id)
			{
				NeoFrag()->model2('file', $file_id)->delete();
			}
		});
	}

	public function check_category($category_id, $name, $lang = 'default')
	{
		if ($lang == 'default')
		{
			// Pas forcément la langue demandée : un contenu monolingue est servi dans la sienne,
			// avec un bandeau, plutôt que de rendre 404. Jamais de repli en administration.
			$lang = $this->langue_du_contenu('nf_gallery_categories_lang', 'category_id', $category_id);
		}

		return $this->db->select('c.category_id', 'c.name', 'cl.title', 'c.image_id', 'c.icon_id')
						->from('nf_gallery_categories c')
						->join_lang('nf_gallery_categories_lang cl', 'category_id', 'c.category_id', $lang)
						->where('c.category_id', $category_id)
						->where('c.name', $name)
						->row();
	}

	public function get_categories()
	{
		return $this->db->select('c.category_id', 'c.image_id', 'c.icon_id', 'c.name', 'cl.title', 'COUNT(g.gallery_id) as nb_gallery')
						->from('nf_gallery_categories c')
						->join_lang('nf_gallery_categories_lang cl', 'category_id', 'c.category_id')
						->join('nf_gallery g', 'c.category_id = g.category_id')
						->group_by('c.category_id')
						->order_by('cl.title')
						->get();
	}

	public function get_categories_list()
	{
		$list = [];

		foreach ($this->get_categories() as $category)
		{
			$list[$category['category_id']] = $category['title'];
		}

		array_natsort($list);

		return $list;
	}

	public function add_category($title, $image, $icon)
	{
		$category_id = $this->db->insert('nf_gallery_categories', [
			'name'        => url_title($title),
			'image_id'    => $image ?: NULL,
			'icon_id'     => $icon ?: NULL
		]);

		$this->db->insert('nf_gallery_categories_lang', [
			'category_id' => $category_id,
			'lang'        => $this->config->lang->info()->name,
			'title'       => $title
		]);
	}

	public function edit_category($category_id, $title, $image_id, $icon_id)
	{
		$this->db	->where('category_id', $category_id)
					->update('nf_gallery_categories', [
						'image_id' => $image_id ?: NULL,
						'icon_id'  => $icon_id ?: NULL,
						'name'     => url_title($title)
					]);

		$this->db->ecrire_lang('nf_gallery_categories_lang',
			['category_id' => $category_id, 'lang' => $this->config->lang->info()->name],
			['title' => $title]);
	}

	public function delete_category($category_id): bool
	{
		return $this->_ensemble(function() use ($category_id): void {
			foreach ((array) $this->db->select('image_id', 'icon_id')->from('nf_gallery_categories')->where('category_id', $category_id)->row() as $file_id)
			{
				NeoFrag()->model2('file', $file_id)->delete();
			}

			// La base efface les albums avec leur catégorie, corbeille comprise : leurs images restaient sur le disque, sans rien
			// pour les retrouver (audit du 2026-12-29).
			foreach ($this->db->select('gallery_id')->from('nf_gallery')->where('category_id', $category_id)->get() as $gallery_id)
			{
				$this->purge_gallery($gallery_id) || throw new Erreur_SQL('L\'album '.(int) $gallery_id.' n\'a pas pu être supprimé.');
			}

			$this->db	->where('category_id', $category_id)
						->delete('nf_gallery_categories');
		});
	}

	/** Fait ces écritures ensemble, ou aucune. FALSE quand la base en refuse une : l'écran le dit, et rien n'est à moitié supprimé. */
	private function _ensemble(callable $ecritures): bool
	{
		$this->db->transaction();

		try
		{
			$ecritures();
			$this->db->commit();
		}
		catch (Erreur_SQL)
		{
			$this->db->rollback();

			return FALSE;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();

			throw $e;
		}

		return TRUE;
	}
}
