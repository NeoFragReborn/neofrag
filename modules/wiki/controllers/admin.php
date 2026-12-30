<?php
declare(strict_types=1);
namespace NF\Modules\Wiki\Controllers;
use NF\NeoFrag\Erreur_SQL;
use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Admin extends Controller_Module
{
	public function index($pages, $filters)
	{
		$this->title($this->lang('Wiki'))->icon('fas fa-book');

		$published = (int)$filters['published'];
		$drafts    = (int)$filters['drafts'];

		$by_id = [];
		foreach ($pages as $p) { $by_id[$p['id']] = $p; }

		if (empty($pages)) {
			$body = !empty($filters['active'])
				? $this->admin_empty('fas fa-search', $this->lang('Aucune page ne correspond à ces critères.'))
				: $this->admin_empty('fas fa-book', $this->lang('Aucune page wiki pour le moment.'));
		} else {
			$body = '<div class="nf-card-grid">';
			foreach ($pages as $p) {
				$published_p = !empty($p['published']);
				$parent      = $p['parent_id'] && isset($by_id[$p['parent_id']]) ? $by_id[$p['parent_id']]['title'] : null;

				$body .= '<div class="nf-content-card">';
				$body .= '<div class="nf-content-card-head">';
				$body .= '<div class="nf-content-card-title"><a href="'.url('wiki/'.$p['slug']).'">'.nf_texte($p['title']).'</a></div>';
				$body .= '<span class="nf-content-card-status '.($published_p ? 'published' : 'draft').'">';
				$body .= '<i class="fas '.($published_p ? 'fa-check' : 'fa-clock').'"></i> '.($published_p ? $this->lang('Publiée') : $this->lang('Brouillon'));
				$body .= '</span>';
				$body .= '</div>';
				$body .= '<div class="nf-content-card-meta">';
				$body .= '<span><i class="fas fa-link"></i> <code>'.nf_texte($p['slug']).'</code></span>';
				if ($parent) $body .= '<span><i class="fas fa-sitemap"></i> '.nf_texte($parent).'</span>';
				$body .= '<span title="'.$this->lang('Vues').'"><i class="far fa-eye"></i> '.(int)$p['views'].'</span>';
				$body .= '<span title="'.$this->lang('Révisions').'"><i class="fas fa-history"></i> '.(int)$p['nb_revisions'].'</span>';
				$body .= '</div>';
				$body .= '<div class="nf-content-card-foot">';
				$body .= '<span class="nf-content-card-spacer"></span>';
				$body .= '<a class="btn btn-sm btn-outline-secondary" href="'.url('admin/wiki/edit/'.$p['slug']).'" title="'.$this->lang('Éditer').'"><i class="fas fa-pen"></i></a>';
				$body .= '<a class="btn btn-sm btn-outline-danger" href="'.$this->csrf_url('admin/wiki/delete/'.$p['slug']).'" data-confirm="'.nf_texte($this->lang('Supprimer cette page ? Les révisions seront aussi perdues.')).'" title="'.$this->lang('Supprimer').'"><i class="far fa-trash-alt"></i></a>';
				$body .= '</div>';
				$body .= '</div>';
			}
			$body .= '</div>';
		}

		// Barre recherche / filtre (GET). $_GET préservé à travers la pagination par get_pagination().
		$form_action = url($this->module->pagination->get_url());
		$toolbar  = '<form method="get" action="'.$form_action.'" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px;">';
		$toolbar .= '<input type="text" name="q" value="'.nf_texte($filters['q']).'" class="form-control form-control-sm" placeholder="'.nf_texte($this->lang('Rechercher un titre ou slug…')).'" style="max-width:240px;">';
		$toolbar .= '<select name="status" class="form-select form-select-sm" style="width:auto;">';
		foreach (['' => $this->lang('Tous les statuts'), 'published' => $this->lang('Publiées'), 'draft' => $this->lang('Brouillons')] as $val => $label)
		{
			$toolbar .= '<option value="'.$val.'"'.($filters['status'] === $val ? ' selected' : '').'>'.nf_texte($label).'</option>';
		}
		$toolbar .= '</select>';
		$toolbar .= $this->sort_select($filters['sort_cols'], $filters['sort']);
		$toolbar .= '<button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-filter"></i> '.$this->lang('Filtrer').'</button>';
		if (!empty($filters['active']))
		{
			$toolbar .= '<a href="'.$form_action.'" class="btn btn-sm btn-light"><i class="fas fa-times"></i> '.$this->lang('Réinitialiser').'</a>';
			$toolbar .= '<span class="text-muted" style="font-size:12px;margin-left:auto;">'.$this->lang('%d résultat|%d résultats', (int)$filters['matched'], (int)$filters['matched']).'</span>';
		}
		$toolbar .= '</form>';

		$pagination = (string)$this->module->pagination->get_pagination();
		if ($pagination !== '')
		{
			$pagination = '<div style="margin-top:12px;text-align:center;">'.$pagination.'</div>';
		}

		$body = $toolbar.$body.$pagination;

		$subtitle = $this->lang('%d publiée|%d publiées', $published, $published).($drafts > 0 ? ' · '.$this->lang('%d brouillon|%d brouillons', $drafts, $drafts) : '');
		$actions  = '<a class="btn btn-primary btn-sm" href="'.url('admin/wiki/add').'"><i class="fas fa-plus"></i> '.$this->lang('Nouvelle page').'</a>';

		return $this->admin_card('fas fa-book', $this->lang('Pages wiki'), $body, $subtitle, $actions);
	}

	public function _add()    { return $this->_form(NULL); }
	public function _edit($p) { return $this->_form($p); }
	public function _delete($p)
	{
		$this->check_csrf('admin/wiki');

		// Aussi supprimer les pages enfants ? Pour l'instant non, on les libère (parent_id NULL)
		$supprimee = FALSE;
		NeoFrag()->db->transaction();

		try
		{
			NeoFrag()->db->where('parent_id', $p['id'])->update('nf_wiki_pages', ['parent_id' => NULL]);
			NeoFrag()->db->where('page_id', $p['id'])->delete('nf_wiki_revisions');
			NeoFrag()->db->where('id', $p['id'])->delete('nf_wiki_pages');
			NeoFrag()->db->commit();
			$supprimee = TRUE;
		}
		catch (Erreur_SQL)
		{
			NeoFrag()->db->rollback();
		}
		catch (\Throwable $e)
		{
			NeoFrag()->db->rollback();
			throw $e;
		}

		notify($supprimee ? $this->lang('Page supprimée. Les pages enfants éventuelles ont été remontées à la racine.') : $this->lang('La suppression a échoué. Réessaie dans un instant.'), $supprimee ? 'success' : 'danger');
		redirect('admin/wiki');
	}

	/** L'adresse d'une page telle qu'elle s'enregistre : minuscules sans accent, chiffres et tirets. */
	private static function adresse(string $saisie): string
	{
		return (string) preg_replace('/[^a-z0-9-]/', '', strtolower(str_replace([' ', '_'], '-', $saisie)));
	}

	protected function _form($p)
	{
		$is_new = $p === NULL;
		$this->title($is_new ? $this->lang('Nouvelle page wiki') : $this->lang('Éditer : %s', $p['title']))->icon('fas fa-book')->breadcrumb();

		// Possibles parents : toutes les pages, sauf celle-ci ET SES SOUS-PAGES. Ranger une page sous l'une de ses
		// propres sous-pages faisait une boucle, et toute la rubrique disparaissait du sommaire (relevé le 2026-10-15).
		$parents = NeoFrag()->db->select('p.id', 'p.parent_id', 'wl.title')->from('nf_wiki_pages p')->join_lang('nf_wiki_pages_lang wl', 'page_id', 'p.id', NULL, 'LEFT')->order_by('wl.title ASC')->get();

		if (!$is_new)
		{
			$exclues = [(int) $p['id'] => TRUE];

			do
			{
				$avant = count($exclues);

				foreach ($parents as $par)
				{
					if ($par['parent_id'] !== NULL && isset($exclues[(int) $par['parent_id']]))
					{
						$exclues[(int) $par['id']] = TRUE;
					}
				}
			}
			while (count($exclues) > $avant);

			$parents = array_filter($parents, static fn (array $par): bool => !isset($exclues[(int) $par['id']]));
		}

		// Le titre et le texte TELS QU'ILS SONT ÉCRITS dans la langue de l'administration, vides si rien n'y est encore
		// écrit (m32, 2026-10-15) : on traduit une page en changeant de langue. L'en-tête garde le titre LU.
		$langue = (string) $this->config->lang->info()->name;
		$ecrit  = $is_new ? NULL : NeoFrag()->db->select('title', 'content')->from('nf_wiki_pages_lang')->where('page_id', (int) $p['id'])->where('lang', $langue)->row();
		// row() rend un tableau VIDE quand rien n'est écrit dans cette langue : ce n'est pas une version à archiver.
		$ecrit  = is_array($ecrit) && $ecrit !== [] ? $ecrit : NULL;
		$parents_array = ['' => '— '.$this->lang('Aucun (racine)').' —'];
		foreach ($parents as $par) { $parents_array[$par['id']] = $par['title']; }

		$this->form()
			 ->add_rules([
				'title'        => ['label' => $this->lang('Titre'), 'type' => 'text', 'value' => (string) ($ecrit['title'] ?? ''), 'rules' => 'required',
				                   'description' => $this->lang('Écrit pour %s. Change la langue de l\'administration pour traduire cette page ; les autres langues gardent leur texte, et leur historique.', $this->config->lang->info()->title)],
				'slug'         => ['label' => $this->lang('Slug (URL)'), 'type' => 'text', 'value' => $is_new ? '' : $p['slug'], 'rules' => 'required',
				                    'description' => $this->lang('Identifiant URL unique. Ex : %s', '<code>installation</code>, <code>guide-debutant</code>'),
				                    // Jugée NETTOYÉE, telle qu'elle s'enregistre : « Mon Guide » et « mon-guide » sont la même.
				                    'check' => function($value) use ($p){
				                        if (($slug = self::adresse((string) $value)) === '')
				                        {
				                            return $this->lang('Cette adresse ne garde aucun caractère : écris-la en lettres sans accent, chiffres et tirets.');
				                        }

				                        $prise = NeoFrag()->db->select('id')->from('nf_wiki_pages')->where('slug', $slug)->row();

				                        if (is_scalar($prise) && (int) $prise !== (int) ($p['id'] ?? 0))
				                        {
				                            return $this->lang('Cette adresse est déjà prise par une autre page du wiki.');
				                        }
				                    }],
				'parent_id'    => ['label' => $this->lang('Page parente'), 'type' => 'select', 'values' => $parents_array, 'value' => $is_new ? '' : ($p['parent_id'] ?? '')],
				'sort_order'   => ['label' => $this->lang('Ordre de tri'), 'type' => 'text', 'value' => $is_new ? '0' : $p['sort_order']],
				'content'      => ['label' => $this->lang('Contenu'), 'type' => 'editor', 'value' => (string) ($ecrit['content'] ?? ''), 'rules' => 'required'],
				'edit_comment' => ['label' => $this->lang('Commentaire de modification (optionnel)'), 'type' => 'text', 'value' => '',
				                    'description' => $this->lang('Décris brièvement ce qui change. Stocké dans l\'historique.')],
				'published'    => ['label' => $this->lang('Publier'), 'type' => 'checkbox', 'value' => ['1'], 'values' => ['1' => $this->lang('Page publiée')], 'checked' => ['1' => ($is_new || !empty($p['published']))]]
			 ])
			 ->add_submit($is_new ? $this->lang('Créer') : $this->lang('Enregistrer'), $is_new ? 'fas fa-plus' : 'fas fa-check');

		if ($this->form()->is_valid($post))
		{
			$slug = self::adresse((string) $post['slug']);

			$data = [
				'slug'       => $slug,
				// Une page parente hors de la liste proposée (une sous-page, envoyée à la main) n'est pas reçue : la boucle.
				'parent_id'  => $post['parent_id'] !== '' && isset($parents_array[$post['parent_id']]) ? (int)$post['parent_id'] : NULL,
				'sort_order' => (int)$post['sort_order'],
				'published'  => in_array('1', $post['published'] ?? []) ? 1 : 0
			];

			$enregistree = FALSE;

			// La page, son texte et sa révision ensemble : un refus au milieu laissait une page vide, ou perdait
			// l'ancienne version (audit du 2026-12-29).
			NeoFrag()->db->transaction();

			try
			{
				if ($is_new)
				{
					$data['user_id'] = $this->user->id;
					$page_id = (int) NeoFrag()->db->insert('nf_wiki_pages', $data);
				}
				else
				{
					$page_id = (int)$p['id'];

					// Stocker l'ancienne version comme révision avant update — celle de CETTE langue, avec sa langue. Une
					// première traduction n'a pas d'ancienne version : rien à archiver.
					if ($ecrit !== NULL)
					{
						NeoFrag()->db->insert('nf_wiki_revisions', [
							'page_id'  => $page_id,
							'lang'     => $langue,
							'content'  => (string) $ecrit['content'],
							'title'    => (string) $ecrit['title'],
							'user_id'  => $this->user->id,
							// Deux cents caractères, la largeur de la colonne : plus long, il ferait refuser toute la modification.
							'comment'  => mb_substr((string) ($post['edit_comment'] ?? ''), 0, 200)
						]);
					}

					$data['user_id'] = $this->user->id;
					NeoFrag()->db->where('id', $page_id)->update('nf_wiki_pages', $data);
				}

				// `ecrire_lang` CRÉE la ligne quand elle manque (leçon de m30).
				NeoFrag()->db->ecrire_lang('nf_wiki_pages_lang', ['page_id' => $page_id, 'lang' => $langue],
					['title' => $post['title'], 'content' => $post['content']]);

				NeoFrag()->db->commit();
				$enregistree = TRUE;
			}
			catch (Erreur_SQL)
			{
				NeoFrag()->db->rollback();
				$this->form()->error($this->lang('L’enregistrement a échoué. Vérifie la longueur des textes, puis réessaie.'), 'title');
			}
			catch (\Throwable $e)
			{
				NeoFrag()->db->rollback();
				throw $e;
			}

			if ($enregistree)
			{
				// Une page qui change d'adresse laisse l'ancienne mener à la nouvelle.
				if (!$is_new && $slug !== $p['slug'])
				{
					nf_redirection_ajouter('wiki/'.$p['slug'], 'wiki/'.$slug);
				}

				notify($is_new ? $this->lang('Page créée.') : $this->lang('Page modifiée. Ancienne version archivée dans l\'historique.'));
				redirect('admin/wiki');
			}
		}

		// Le titre et la description que la page donne aux moteurs, une fois la page créée.
		$referencement = $is_new ? '' : '<div class="mb-3">'.nf_seo_bouton('wiki', (int) $p['id']).'</div>';

		return $this->row($this->col($this->panel()->heading()->body($referencement.$this->form()->display()))->size('col-12'));
	}
}
