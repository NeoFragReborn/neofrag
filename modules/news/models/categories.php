<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\News\Models;

use NF\NeoFrag\Erreur_SQL;
use NF\NeoFrag\Loadables\Model;

class Categories extends Model
{
	public function check_category($category_id, $name, $lang = 'default')
	{
		if ($lang == 'default')
		{
			// Pas forcément la langue demandée : un contenu monolingue est servi dans la sienne,
			// avec un bandeau, plutôt que de rendre 404. Jamais de repli en administration.
			$lang = $this->langue_du_contenu('nf_news_categories_lang', 'category_id', $category_id);
		}

		return $this->db->select('c.category_id', 'cl.title', 'c.image_id', 'c.icon_id')
						->from('nf_news_categories c')
						->join_lang('nf_news_categories_lang cl', 'category_id', 'c.category_id', $lang)
						->where('c.category_id', $category_id)
						->where('c.name', $name)
						->row();
	}

	/**
	 * @param bool $visibles ne compter que ce que le public voit — ni brouillon, ni corbeille, ni
	 *                       parution future. L'administration compte tout ; le widget, jusqu'au
	 *                       2026-10-01, comptait tout aussi.
	 */
	public function get_categories(bool $visibles = FALSE)
	{
		return $this->db->select('c.category_id', 'c.icon_id', 'c.name', 'cl.title', 'COUNT(n.news_id) as nb_news')
						->from('nf_news_categories c')
						->join_lang('nf_news_categories_lang cl', 'category_id', 'c.category_id')
						// LEFT : cette jointure ne sert qu'a COMPTER les actualites. En stricte, une
						// categorie VIDE disparaissait de la liste des categories.
						->join('nf_news n', 'c.category_id = n.category_id'.($visibles ? ' AND n.published = "1" AND n.deleted_at IS NULL AND n.date <= "'.date('Y-m-d H:i:s').'"' : ''), 'LEFT')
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

	/** Crée la catégorie et son titre, ensemble. Rend son numéro, ou FAUX si la base refuse. */
	public function add_category($title, $image, $icon)
	{
		$this->db->transaction();

		try
		{
			$category_id = $this->db->insert('nf_news_categories', [
				'name'        => url_title($title),
				'image_id'    => $image ?: NULL,
				'icon_id'     => $icon ?: NULL
			]);

			$this->db->insert('nf_news_categories_lang', [
				'category_id' => $category_id,
				'lang'        => $this->config->lang->info()->name,
				'title'       => $title
			]);

			$this->db->commit();

			return $category_id;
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
	}

	/** Modifie la catégorie et son titre, ensemble. FAUX si la base refuse. */
	public function edit_category($category_id, $title, $image_id, $icon_id)
	{
		$this->db->transaction();

		try
		{
			$this->db	->where('category_id', $category_id)
						->update('nf_news_categories', [
							// Une image retirée arrive à zéro : la base refusait la ligne, donc aussi le nouveau titre.
							'image_id' => $image_id ?: NULL,
							'icon_id'  => $icon_id ?: NULL,
							'name'     => url_title($title)
						]);

			$this->db->ecrire_lang('nf_news_categories_lang',
				['category_id' => $category_id, 'lang' => $this->config->lang->info()->name],
				['title' => $title]);

			$this->db->commit();

			return TRUE;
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
	}

	public function delete_category($category_id): bool
	{
		$this->db->transaction();

		try
		{
			foreach ((array) $this->db->select('image_id', 'icon_id')->from('nf_news_categories')->where('category_id', $category_id)->row() as $file_id)
			{
				NeoFrag()->model2('file', $file_id)->delete();
			}

			$actualites = $this->model('news');

			if (!$actualites instanceof News)
			{
				throw new \RuntimeException('Le modèle des actualités est introuvable.');
			}

			// Chaque actualité part avec son image ET ses commentaires : la base n'efface que sa ligne.
			foreach ($this->db->select('news_id')->from('nf_news')->where('category_id', $category_id)->get() as $news_id)
			{
				$actualites->purge_news($news_id) || throw new Erreur_SQL('L\'actualité '.(int) $news_id.' n\'a pas pu être supprimée.');
			}

			$this->db	->where('category_id', $category_id)
						->delete('nf_news_categories');

			$this->db->commit();

			return TRUE;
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
	}
}
