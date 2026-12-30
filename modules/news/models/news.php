<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\News\Models;

use NF\NeoFrag\Erreur_SQL;
use NF\NeoFrag\Loadables\Model;

class News extends Model
{
	// Back-end de parution programmée partagé avec le module articles (announce / publish_scheduled /
	// increment_views). La présentation reste propre à news (feed court votable).
	use \NF\NeoFrag\Traits\Publishable_Content;

	protected function publishable_config(): array
	{
		return [
			'table'         => 'nf_news',
			'id'            => 'news_id',
			'lang_table'    => 'nf_news_lang',
			'type'          => 'news',
			'url_prefix'    => 'news',
			'notif_message' => 'Nouvelle actualité : %s',
		];
	}

	/**
	 * Les actualités, de la plus récente à la plus ancienne. `$nombre` : pas plus, à partir de `$debut` ; 0, toutes. Sans
	 * `$contenu`, leur texte entier n'est pas lu : une liste qui n'en montre que le titre n'en a que faire.
	 */
	public function get_news($filter = '', $filter_data = '', int $debut = 0, int $nombre = 0, bool $contenu = TRUE)
	{
		$this->_visibles($filter, $filter_data);

		$this->db	->select('n.*', 'nl.title', 'nl.introduction', $contenu ? 'nl.content' : '"" as content', 'nl.tags', 'IFNULL(n.image_id, c.image_id) as image', 'c.icon_id as category_icon', 'c.name as category_name', 'cl.title as category_title', 'u.id as user_id', 'u.username', 'up.avatar', 'up.sex')
					->order_by('n.date DESC', 'n.news_id DESC');

		if ($nombre)
		{
			$this->db->limit($debut, $nombre);
		}

		return $this->db->get();
	}

	/**
	 * Les dernières actualités parues, sans leur texte : un widget, un bloc de page. Dans l'administration, où get_news() rend
	 * aussi les brouillons (l'aperçu d'une disposition), ils sont écartés.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function get_parues($filter, $filter_data, int $nombre): array
	{
		if (!$this->url->admin)
		{
			return array_values((array) $this->get_news($filter, $filter_data, 0, $nombre, FALSE));
		}

		return array_slice(array_values(array_filter((array) $this->get_news($filter, $filter_data, 0, 0, FALSE), static fn (array $n): bool => (bool) $n['published'])), 0, $nombre);
	}

	/** Combien get_news() en rendrait. */
	public function count_news($filter = '', $filter_data = ''): int
	{
		$this->_visibles($filter, $filter_data);

		return (int) $this->db->count();
	}

	/** Commence la requête : les actualités que celui qui regarde peut voir, dans la langue affichée. */
	private function _visibles($filter, $filter_data): void
	{
		/*
		 * La langue d'une LISTE est celle qu'on demande — sauf pour la page d'une catégorie, qui
		 * est une page de contenu comme une autre. Si la catégorie n'existe que dans une langue,
		 * la lister dans une autre rendait une liste vide, donc un 404 pour le visiteur. On sert
		 * alors la langue de la catégorie, et la page le dit.
		 */
		$lang = $filter == 'category' && !empty($filter_data)
			? $this->langue_du_contenu('nf_news_categories_lang', 'category_id', $filter_data)
			: $this->config->lang->info()->name;

		$this->db	->from('nf_news n')
					->join('nf_news_categories c',       'n.category_id = c.category_id')
					->join_lang('nf_news_categories_lang cl', 'category_id', 'c.category_id', $lang)
					->join('nf_user u',                  'n.user_id     = u.id AND u.deleted = "0"')
					->join('nf_user_profile up',         'up.id         = u.id')
					->where('n.deleted_at', NULL);

		/*
		 * Côté public, la liste est dans la langue DEMANDÉE : une actualité écrite en allemand n'a rien à faire
		 * dans la liste française. Dans l'administration, c'est l'inverse : la liste doit tout montrer, sinon un
		 * contenu pas encore traduit dans la langue où l'on travaille est INVISIBLE, et on ne peut pas l'ouvrir
		 * pour le traduire — c'est ce qui arrivait (2026-10-14). On y sert la meilleure traduction du titre.
		 */
		if ($this->url->admin)
		{
			$this->db->join_lang('nf_news_lang nl', 'news_id', 'n.news_id', $lang);
		}
		else
		{
			$this->db->join('nf_news_lang nl', 'n.news_id = nl.news_id')->where('nl.lang', $lang);
		}

		if (!empty($filter) && !empty($filter_data))
		{
			if ($filter == 'tag')
			{
				$this->db->where('nl.tags FIND_IN_SET', $filter_data);
			}
			else if ($filter == 'category')
			{
				$this->db->where('n.category_id', $filter_data);
			}
		}

		if (!$this->url->admin)
		{
			// Publication programmée : une date future masque l'actualité jusqu'à son heure.
			$this->db->where('n.published', TRUE)->where('n.date <=', date('Y-m-d H:i:s'));
		}
	}

	public function get_news_by_user($user_id, $news_id)
	{
		return $this->db->select('n.news_id', 'nl.title', 'cl.title as category_title')
						->from('nf_news n')
						->join('nf_news_lang nl',            'n.news_id     = nl.news_id')
						->join('nf_news_categories c',       'n.category_id = c.category_id')
						->join_lang('nf_news_categories_lang cl', 'category_id', 'c.category_id')
						->where('n.published', TRUE)
						->where('nl.lang', $this->config->lang->info()->name)
						->where('n.user_id', $user_id)
						->where('n.news_id <>', $news_id)
						->where('n.deleted_at', NULL)
						->order_by('n.date DESC')
						->limit(5)
						->get();
	}

	public function check_news($news_id, $title, $lang = 'default')
	{
		if ($lang == 'default')
		{
			// Pas forcément la langue demandée : un contenu monolingue est servi dans la sienne,
			// avec un bandeau, plutôt que de rendre 404. Jamais de repli en administration.
			$lang = $this->langue_du_contenu('nf_news_lang', 'news_id', $news_id);
		}

		/*
		 * Dans l'administration, la ligne de traduction est jointe à GAUCHE, sur la langue demandée EXACTEMENT :
		 * une actualité qu'on n'a pas encore traduite dans cette langue s'ouvre quand même, ses champs de texte
		 * vides, et on l'écrit. Avec la jointure stricte, l'écran répondait 404 : on voyait l'actualité dans la
		 * liste, et on ne pouvait pas la traduire (2026-10-14). Jamais de repli ici : proposer la version
		 * française dans l'écran allemand reviendrait à l'y recopier au premier enregistrement.
		 */
		$exacte = preg_match('/^[a-z]{2}$/', (string) $lang) ? (string) $lang : 'fr';

		$this->db	->select('n.news_id', 'n.category_id', 'u.id as user_id', 'n.image_id', 'n.date', 'n.published', 'n.views', 'n.vote', 'nl.title', 'nl.introduction', 'nl.content', 'nl.tags', 'c.name as category_name', 'cl.title as category_title', 'IFNULL(n.image_id, c.image_id) as image', 'c.icon_id as category_icon', 'u.username', 'u.admin', 'MAX(s.last_activity) > DATE_SUB(NOW(), INTERVAL 5 MINUTE) as online', 'up.quote', 'up.avatar', 'up.sex')
						->from('nf_news n')
						->join('nf_news_lang nl',            'n.news_id     = nl.news_id AND nl.lang = "'.$exacte.'"', $this->url->admin ? 'LEFT' : '')
						->join('nf_news_categories c',       'n.category_id = c.category_id')
						->join_lang('nf_news_categories_lang cl', 'category_id', 'c.category_id', $lang)
						->join('nf_user u',                  'u.id          = n.user_id AND u.deleted = "0"')
						->join('nf_user_profile up',         'u.id          = up.id')
						// LEFT, et non une jointure stricte : la table des sessions ne sert QU'À
						// calculer le témoin « en ligne » de l'auteur. En stricte, une actualité
						// dont l'auteur n'a aucune session ouverte devenait INTROUVABLE — la page
						// répondait 404 alors que l'article existait et était publié. Constaté en
						// production sur la démo : l'auteur de l'actualité 6 avait zéro session,
						// et « Continuer à lire » ne menait nulle part.
						->join('nf_session        s',        'u.id          = s.user_id', 'LEFT')
						->where('n.news_id', $news_id)
						->where('n.deleted_at', NULL);

		if (!$this->url->admin)
		{
			// Vue directe d'une actualité : une programmée (date future) reste masquée hors admin.
			$this->db->where('n.published', TRUE)->where('n.date <=', date('Y-m-d H:i:s'));
		}

		$news = $this->db->row();

		// MAX() sans GROUP BY : une actualité qui n'existe pas rend une ligne de NULL, pas rien.
		if ($news && !empty($news['news_id']) && !$this->url->admin)
		{
			// Le titre de l'adresse n'est pas celui de la langue servie — arrivé par le sélecteur de langue avec le titre
			// d'une autre version, un titre changé depuis, une faute — : l'adresse de celle-ci. Seul le premier cas
			// redirigeait ; les autres répondaient 404 (m06, 2026-10-10).
			nf_bon_titre((string) $title, (string) $news['title'], 'news/'.(int) $news_id);
		}

		// Dans l'administration, le titre de l'adresse ne juge de rien : on y arrive par la liste, et le titre peut
		// n'exister que dans une autre langue — c'est justement le cas qu'on vient traduire.
		if ($news && !empty($news['news_id']) && ($this->url->admin || url_title((string) $news['title']) == $title))
		{
			return $news;
		}
		else
		{
			return FALSE;
		}
	}

	/** Crée l'actualité et son texte, ensemble. Rend son numéro, ou FAUX si la base refuse (la cause est au journal). */
	public function add_news($title, $category_id, $image_id, $introduction, $content, $tags, $published, $date = '')
	{
		$this->db->transaction();

		try
		{
			$news_id = $this->db->insert('nf_news', [
									'category_id' => $category_id,
									'user_id'     => $this->user->id,
									'image_id'    => $image_id ?: NULL,
									'published'   => $published,
									'date'        => $date ?: date('Y-m-d H:i:s')
								]);

			$this->db	->insert('nf_news_lang', [
							'news_id'      => $news_id,
							'lang'         => $this->config->lang->info()->name,
							'title'        => $title,
							'introduction' => $introduction,
							'content'      => $content,
							'tags'         => $this->_tags($tags)
						]);

			$this->db->commit();

			return $news_id;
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

	/** Modifie l'actualité et son texte, ensemble. FAUX si la base refuse. */
	public function edit_news($news_id, $category_id, $image_id, $published, $title, $introduction, $content, $tags, $lang, $date = '')
	{
		$this->db->transaction();

		try
		{
			$this->db	->where('news_id', $news_id)
						->update('nf_news', array_merge([
							'category_id' => $category_id,
							// Une image retirée arrive à zéro : la base refusait la ligne, donc aussi le reste.
							'image_id'    => $image_id ?: NULL,
							'published'   => $published
						], $date ? ['date' => $date] : []));

			$this->db->ecrire_lang('nf_news_lang', ['news_id' => $news_id, 'lang' => $lang], [
				'title'        => $title,
				'introduction' => $introduction,
				'content'      => $content,
				'tags'         => $this->_tags($tags)
			]);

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

	// Soft-delete : l'actualité part à la corbeille (restaurable), elle n'est pas effacée.
	public function delete_news($news_id)
	{
		$this->db	->where('news_id', $news_id)
					->update('nf_news', [
						'deleted_at' => date('Y-m-d H:i:s'),
						'deleted_by' => $this->user() ? (int)$this->user->id : NULL
					]);
	}

	/** FALSE quand la base refuse : la corbeille le dit, au lieu de compter l'élément comme restauré. */
	public function restore_news($news_id): bool
	{
		return $this->db->where('news_id', $news_id)
						->update('nf_news', 'deleted_at = NULL, deleted_by = NULL') !== NULL;
	}

	// Purge : vraie suppression définitive (image + commentaires + lignes).
	public function purge_news($news_id): bool
	{
		$this->db->transaction();

		try
		{
			NeoFrag()->model2('file', $this->db->select('image_id')->from('nf_news')->where('news_id', $news_id)->row())->delete();

			if ($comments = $this->module('comments'))
			{
				$comments->delete('news', $news_id);
			}

			$this->db	->where('news_id', $news_id)
						->delete('nf_news');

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

	private function _tags($tags)
	{
		return implode(',', array_unique(array_map('trim', preg_split('/[ ,;]+/', $tags, -1, PREG_SPLIT_NO_EMPTY))));
	}
}
