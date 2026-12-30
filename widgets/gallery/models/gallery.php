<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Widgets\Gallery\Models;

use NF\NeoFrag\Loadables\Model;

class Gallery extends Model
{
	/**
	 * Les albums que le visiteur a le droit de voir, selon les règles du module : hors corbeille,
	 * publiés et parus (publication programmée), et ouverts à son groupe (`gallery.gallery_see`).
	 *
	 * Le widget n'en appliquait aucune : la liste des albums, l'image tirée au hasard et le
	 * diaporama montraient aussi les albums brouillons, programmés, à la corbeille ou réservés à un
	 * groupe — à tous les visiteurs (relevé le 2026-10-04). En administration (réglage du widget dans
	 * le Live Editor), un album non publié reste proposable, comme dans le module.
	 *
	 * @return list<int>
	 */
	public function albums_visibles(): array
	{
		$this->db	->select('gallery_id')
					->from('nf_gallery')
					->where('deleted_at', NULL);

		if (!$this->url->admin)
		{
			$this->db->where('published', TRUE)->where('date <=', date('Y-m-d H:i:s'));
		}

		// Une requête à UNE colonne rend des scalaires (`Db::get()`).
		return array_values(array_filter(array_map('intval', (array) $this->db->get()), function(int $gallery_id): bool {
			return (bool) $this->access('gallery', 'gallery_see', $gallery_id);
		}));
	}

	public function get_gallery($category_id = FALSE)
	{
		$visibles = $this->albums_visibles();

		$this->db	->select('g.*', 'gl.title', 'gl.description', 'g.image_id as image', 'COUNT(DISTINCT gi.image_id) as images')
					->from('nf_gallery g');

		// Le réglage du widget propose tous les albums, avec leur meilleur titre : l'album choisi, pas traduit dans la langue
		// de l'administration, manquait à la liste, et le widget changeait d'album à l'enregistrement. Côté public, la
		// liste reste dans la langue demandée, comme celle du module.
		if ($this->url->admin)
		{
			$this->db->join_lang('nf_gallery_lang gl', 'gallery_id', 'g.gallery_id');
		}
		else
		{
			$this->db->join('nf_gallery_lang gl', 'g.gallery_id = gl.gallery_id')->where('gl.lang', $this->config->lang->info()->name);
		}

		$this->db	->join('nf_gallery_images gi',          'g.gallery_id  = gi.gallery_id')
					->where('g.gallery_id', $visibles)
					->group_by('g.gallery_id')
					->order_by('g.gallery_id DESC');

		if (!empty($category_id))
		{
			$this->db->where('g.category_id', $category_id);
		}

		return $this->db->get();
	}

	public function get_random_image($gallery_id = FALSE)
	{
		$albums = $this->albums_visibles();

		if (!empty($gallery_id))
		{
			$albums = array_values(array_intersect($albums, [(int) $gallery_id]));
		}

		// Un rang tiré au sort, puis la photo de ce rang : `ORDER BY RAND()` lisait et triait toutes les photos du site.
		$nombre = $albums ? (int) $this->db->from('nf_gallery_images')->where('gallery_id', $albums)->count() : 0;

		if (!$nombre)
		{
			return [];
		}

		$image_id = $this->db->select('image_id')->from('nf_gallery_images')->where('gallery_id', $albums)->order_by('image_id')->limit(random_int(0, $nombre - 1), 1)->get();

		return $image_id ? $this->db->from('nf_gallery_images')->where('image_id', (int) $image_id[0])->row() : [];
	}

	public function get_images($gallery_id)
	{
		if (!in_array((int) $gallery_id, $this->albums_visibles(), TRUE))
		{
			return [];
		}

		// Le diaporama d'un album : ses vingt dernières photos. Il les chargeait toutes, en grand, l'une derrière l'autre.
		return $this->db->from('nf_gallery_images')
						->where('gallery_id', $gallery_id)
						->order_by('date DESC', 'image_id DESC')
						->limit(20)
						->get();
	}

	/**
	 * Les dernières photos parues, prises dans les albums que le visiteur peut voir (« Les dernières photos »,
	 * 2026-10-06, pour le thème Pulse ; il sert à tout thème).
	 */
	public function get_dernieres_images(int $nombre = 5)
	{
		if (!($visibles = $this->albums_visibles()))
		{
			return [];
		}

		return $this->db->select('gi.image_id', 'gi.file_id', 'gi.thumbnail_file_id', 'gi.title', 'gi.gallery_id')
						->from('nf_gallery_images gi')
						->where('gi.gallery_id', $visibles)
						->order_by('gi.date DESC', 'gi.image_id DESC')
						->limit($nombre)
						->get();
	}

	public function get_categories()
	{
		$visibles = $this->albums_visibles();

		return $this->db->select('c.category_id', 'c.image_id', 'c.icon_id', 'c.name', 'cl.title', 'COUNT(g.gallery_id) as nb_gallery')
						->from('nf_gallery_categories c')
						->join_lang('nf_gallery_categories_lang cl', 'category_id', 'c.category_id')
						->join('nf_gallery g', 'c.category_id = g.category_id')
						// Comptées et listées : les seules catégories qui ont un album visible.
						->where('g.gallery_id', $visibles)
						->group_by('c.category_id')
						->order_by('cl.title')
						->get();
	}
}
