<?php
declare(strict_types=1);
namespace NF\Modules\Wiki\Controllers;
use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;
use NF\Modules\Wiki\Lib\Wiki_Ancres;

class Index extends Controller_Module
{
	public function index($pages)
	{
		// Comme ses pages : l'accueil du wiki n'est annoncé que dans les langues où des pages sont écrites. Annoncé dans
		// toutes, sa table des matières faisait six canoniques d'un même texte, que check-seo a relevées après m32
		// (2026-10-14) ; une langue sans page écrite renvoie sa canonique vers la première qui en a (m33).
		nf_seo_traduit(array_keys(nf_textes_ecrits('nf_wiki_pages_lang', 'page_id')));

		$this->title('Wiki')->icon('fas fa-book')->breadcrumb();

		// Regroupe par parent : les pages de 1er niveau sont les catégories.
		$by_parent = [];
		foreach ($pages as $p)
		{
			$by_parent[$p['parent_id'] ?? 0][] = $p;
		}

		if (empty($pages))
		{
			$body = '<div class="alert alert-info text-center">'.$this->lang('Aucune page wiki pour le moment.').'</div>';
		}
		else
		{
			// Les textes des pages sans sous-pages, d'un coup : la carte de chacune lisait le sien.
			$seules = array_values(array_filter(array_column($by_parent[0] ?? [], 'id'), static fn ($id): bool => empty($by_parent[$id])));
			$textes = $seules ? array_column((array) NeoFrag()->db->select('p.id', 'wl.content')->from('nf_wiki_pages p')->join_lang('nf_wiki_pages_lang wl', 'page_id', 'p.id', NULL, 'LEFT')->where('p.id', $seules)->get(), 'content', 'id') : [];

			$body = '<div class="wiki-toc">';
			foreach (($by_parent[0] ?? []) as $cat)
			{
				$children = $by_parent[$cat['id']] ?? [];
				$body .= '<section class="wiki-cat">'
					   .  '<a class="wiki-cat-head" href="'.url('wiki/'.$cat['slug']).'">'
					   .  '<span class="wiki-cat-ico"><i class="'.($children ? 'fas fa-folder-open' : 'far fa-file-lines').'"></i></span>'
					   .  '<span class="wiki-cat-title">'.nf_texte($cat['title']).'</span>'
					   .  ($children ? '<span class="wiki-cat-count">'.count($children).'</span>' : '')
					   .  '</a>';
				if ($children)
				{
					$body .= '<ul class="wiki-cat-list">';
					foreach ($children as $p)
					{
						$body .= '<li><a href="'.url('wiki/'.$p['slug']).'"><i class="far fa-file-lines"></i><span>'.nf_texte($p['title']).'</span><i class="fas fa-chevron-right wiki-go"></i></a></li>';
					}
					$body .= '</ul>';
				}
				else
				{
					// Une page de premier niveau sans sous-pages n'est pas une rubrique : sa carte montre
					// ses premières sections (ou le début de son texte), plutôt que de rester vide — le
					// « Journal des versions » de la vitrine l'était (relevé le 2026-10-01).
					$body .= $this->_apercu_de_page($cat, (string) ($textes[(int) $cat['id']] ?? ''));
				}
				$body .= '</section>';
			}
			$body .= '</div>';
		}

		return $this->css('wiki')->panel()->title('Wiki', 'fas fa-book')->body($body);
	}

	public function _page($page)
	{
		// Le titre et la description que la page donne aux moteurs, si elle en donne ; annoncée dans les langues où elle
		// est écrite, à son adresse, la même partout (m33).
		nf_seo_contenu('wiki', (int) $page['id']);
		nf_seo_traduit_contenu('nf_wiki_pages_lang', 'page_id', (int) $page['id'], 'title', FALSE);

		$this->title($page['title'])->icon('fas fa-book')->breadcrumb();

		// Navigation latérale : arbre des pages (page active surlignée).
		$all = NeoFrag()->db->select('p.id', 'p.slug', 'wl.title', 'p.parent_id')->from('nf_wiki_pages p')->join_lang('nf_wiki_pages_lang wl', 'page_id', 'p.id', NULL, 'LEFT')->where('p.published', '1')->order_by('p.parent_id ASC, p.sort_order ASC, p.id ASC')->get();
		$kids = [];
		foreach ($all as $p) { $kids[$p['parent_id'] ?? 0][] = $p; }

		$nav = '<nav class="wiki-nav" data-nf-colle><a class="wiki-nav-head" href="'.url('wiki').'"><i class="fas fa-book"></i> '.$this->lang('Documentation').'</a>';
		foreach (($kids[0] ?? []) as $cat)
		{
			// Une page de premier niveau sans sous-pages est un lien, pas un titre de rubrique.
			if (empty($kids[$cat['id']]))
			{
				$nav .= '<ul class="wiki-nav-seule"><li><a href="'.url('wiki/'.$cat['slug']).'"'.($cat['slug'] === $page['slug'] ? ' class="active"' : '').'>'.nf_texte($cat['title']).'</a></li></ul>';
				continue;
			}

			$nav .= '<div class="wiki-nav-cat">'.nf_texte($cat['title']).'</div><ul>';
			foreach ($kids[$cat['id']] ?? [] as $c)
			{
				$nav .= '<li><a href="'.url('wiki/'.$c['slug']).'"'.($c['slug'] === $page['slug'] ? ' class="active"' : '').'>'.nf_texte($c['title']).'</a></li>';
			}
			$nav .= '</ul>';
		}
		$nav .= '</nav>';

		$meta = '<div class="wiki-meta"><small>';
		$meta .= '<i class="far fa-eye"></i> '.$this->lang('%d vue|%d vues', (int)$page['views'], (int)$page['views']);
		if ($page['author_id'])
		{
			$meta .= ' &middot; <i class="far fa-user"></i> '.$this->user->link($page['author_id'], $page['username']);
		}
		$meta .= ' &middot; <i class="far fa-clock"></i> '.nf_date_heure($page['updated_ts']);
		$meta .= '</small><a class="btn btn-sm btn-outline-secondary" href="'.url('wiki/history/'.$page['slug']).'"><i class="fas fa-history"></i> '.$this->lang('Historique').'</a></div>';

		$main = $meta.'<div class="wiki-content">'.Wiki_Ancres::poser(render_content($page['content'])).'</div>';

		$body = '<div class="wiki-layout">'.$nav.'<div class="wiki-main">'.$main.'</div></div>';

		// Le titre vient de la base : il n'a pas de traduction à chercher (sinon « Unfound lang » à chaque
		// visite dans une autre langue — 22 lignes de journal en deux jours de production).
		return $this->css('wiki')->panel()->title($this->no_translate($page['title']), 'fas fa-book')->body($body);
	}

	public function _history($page, $revisions)
	{
		$this->title($this->lang('Historique : %s', $page['title']))->icon('fas fa-history')->breadcrumb();

		$body = '<a class="btn btn-secondary btn-sm mb-3" href="'.url('wiki/'.$page['slug']).'"><i class="fas fa-arrow-left"></i> '.$this->lang('Retour à la page').'</a>';

		if (empty($revisions))
		{
			$body .= '<div class="alert alert-info">'.$this->lang('Aucune révision archivée.').'</div>';
		}
		else
		{
			$body .= '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>'.$this->lang('Date').'</th><th>'.$this->lang('Auteur').'</th><th>'.$this->lang('Titre').'</th><th>'.$this->lang('Commentaire').'</th><th></th></tr></thead><tbody>';
			$revs = array_values($revisions);
			foreach ($revs as $idx => $r)
			{
				$actions = '<a class="btn btn-sm btn-outline-info" href="'.url('wiki/revision/'.$r['id']).'"><i class="fas fa-eye"></i> '.$this->lang('Voir').'</a> '
					.'<a class="btn btn-sm btn-outline-secondary" href="'.url('wiki/diff/'.$r['id']).'" title="'.$this->lang('Comparer à la version actuelle').'"><i class="fas fa-exchange-alt"></i> '.$this->lang('Actuelle').'</a>';

				// Révision précédente (plus ancienne) = ligne suivante (tri DESC).
				if (isset($revs[$idx + 1]))
				{
					$actions .= ' <a class="btn btn-sm btn-outline-secondary" href="'.url('wiki/diff/'.$revs[$idx + 1]['id'].'/'.$r['id']).'" title="'.$this->lang('Comparer à la révision précédente').'"><i class="fas fa-exchange-alt"></i> '.$this->lang('Précédente').'</a>';
				}

				$body .= '<tr>'
					.'<td>'.nf_date_heure($r['ts']).'</td>'
					.'<td>'.($r['user_id'] ? $this->user->link($r['user_id'], $r['username']) : $this->lang('Anonyme')).'</td>'
					.'<td>'.nf_texte($r['title']).'</td>'
					.'<td><small>'.nf_texte($r['comment'] ?? '').'</small></td>'
					.'<td>'.$actions.'</td>'
					.'</tr>';
			}
			$body .= '</tbody></table></div>';
		}

		return $this->panel()->title('Historique', 'fas fa-history')->body($body);
	}

	public function _revision($rev)
	{
		$this->title($this->lang('Révision archivée : %s', $rev['title']))->icon('fas fa-history')->breadcrumb();

		$body = '<div class="alert alert-warning"><i class="fas fa-info-circle"></i> '.$this->lang('Tu visualises une <strong>ancienne version</strong> de cette page (révision du %s par %s).', nf_date_heure($rev['ts']), $rev['user_id'] ? $this->user->link($rev['user_id'], $rev['username']) : $this->lang('Anonyme'));
		if (!empty($rev['comment']))
		{
			$body .= ' '.$this->lang('Commentaire : %s', '<em>'.nf_texte($rev['comment']).'</em>');
		}
		$body .= '</div>';

		$body .= '<div class="wiki-content">'.render_content($rev['content']).'</div>';

		$body .= '<div class="mt-3">'
			.'<a class="btn btn-secondary btn-sm" href="'.url('wiki/history/'.$rev['page_slug']).'"><i class="fas fa-arrow-left"></i> '.$this->lang('Retour à l\'historique').'</a> '
			.'<a class="btn btn-primary btn-sm" href="'.url('wiki/'.$rev['page_slug']).'"><i class="fas fa-eye"></i> '.$this->lang('Voir la version actuelle').'</a>'
			.'</div>';

		return $this->panel()->title($this->lang('Révision archivée'), 'fas fa-history')->body($body);
	}

	public function _diff($from, $to, $page)
	{
		$this->title($this->lang('Comparaison : %s', $page['title']))->icon('fas fa-exchange-alt')->breadcrumb();

		$label = function($rev){
			$who  = $rev['user_id'] ? $this->user->link($rev['user_id'], $rev['username']) : $this->lang('Anonyme');
			$when = nf_date_heure($rev['ts']);
			$name = !empty($rev['current']) ? $this->lang('Version actuelle') : $this->lang('Révision');
			return '<strong>'.$name.'</strong><br><small>'.$when.' · '.$who.'</small>';
		};

		$head = '<div class="wiki-diff-head">'
			.'<div class="wiki-diff-side del">'.$label($from).'</div>'
			.'<div class="wiki-diff-arrow"><i class="fas fa-arrow-right"></i></div>'
			.'<div class="wiki-diff-side add">'.$label($to).'</div>'
			.'</div>';

		$title_diff = '';
		if ($from['title'] !== $to['title'])
		{
			$title_diff = '<div class="wiki-diff-titlerow"><span class="wiki-diff-tag">'.$this->lang('Titre').'</span> '
				.'<span class="wiki-diff-inline del">'.nf_texte($from['title']).'</span> '
				.'<i class="fas fa-arrow-right text-muted"></i> '
				.'<span class="wiki-diff-inline add">'.nf_texte($to['title']).'</span></div>';
		}

		$ops     = $this->_diff_ops($this->_diff_lines($from['content']), $this->_diff_lines($to['content']));
		$changed = array_filter($ops, function($o){ return $o[0] !== '='; });

		if (!$changed)
		{
			$diff_body = '<div class="alert alert-info mb-0"><i class="fas fa-equals"></i> '.$this->lang('Aucune différence de contenu entre ces deux versions.').'</div>';
		}
		else
		{
			$diff_body = '<div class="wiki-diff">';
			foreach ($ops as $op)
			{
				$cls = $op[0] === '+' ? 'add' : ($op[0] === '-' ? 'del' : 'ctx');
				$sym = $op[0] === '+' ? '+' : ($op[0] === '-' ? '−' : '');
				$diff_body .= '<div class="wiki-diff-line '.$cls.'"><span class="wiki-diff-sym">'.$sym.'</span><span class="wiki-diff-txt">'.nf_texte($op[1]).'</span></div>';
			}
			$diff_body .= '</div>';
		}

		$back = '<div class="mt-3">'
			.'<a class="btn btn-secondary btn-sm" href="'.url('wiki/history/'.$page['slug']).'"><i class="fas fa-arrow-left"></i> '.$this->lang('Retour à l\'historique').'</a> '
			.'<a class="btn btn-primary btn-sm" href="'.url('wiki/'.$page['slug']).'"><i class="fas fa-eye"></i> '.$this->lang('Voir la version actuelle').'</a>'
			.'</div>';

		return $this->css('wiki')->panel()->title($this->lang('Comparaison de versions'), 'fas fa-exchange-alt')->body($head.$title_diff.$diff_body.$back);
	}

	/**
	 * La carte d'une page de premier niveau sans sous-pages : ses premières sections (titres de niveau
	 * 2), chacune menant à son ancre, ou à défaut le début de son texte ; et le lien vers la page.
	 */
	private function _apercu_de_page(array $page, string $contenu): string
	{
		$titres  = preg_match_all('#<h2\b[^>]*>(.*?)</h2>#is', $contenu, $m) ? array_slice(array_filter(array_map(static fn (string $t): string => trim(html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8')), $m[1])), 0, 5) : [];
		$lien    = url('wiki/'.$page['slug']);

		if ($titres)
		{
			$html = '<ul class="wiki-cat-list">';

			foreach ($titres as $t)
			{
				$html .= '<li><a href="'.$lien.'#'.Wiki_Ancres::ancre($t).'"><i class="fas fa-hashtag"></i><span>'.nf_texte($t).'</span><i class="fas fa-chevron-right wiki-go"></i></a></li>';
			}

			return $html.'</ul>';
		}

		$texte = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('#<h1\b.*?</h1>#is', '', $contenu)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
		$debut = mb_strlen($texte) > 200 ? rtrim(mb_substr($texte, 0, (int) (mb_strrpos(mb_substr($texte, 0, 200), ' ') ?: 200))).'…' : $texte;

		return '<div class="wiki-cat-resume"><p>'.nf_texte($debut).'</p><a href="'.$lien.'">'.$this->lang('Lire la page').' <i class="fas fa-chevron-right"></i></a></div>';
	}

	/** Contenu HTML -> lignes de texte lisibles (frontières de blocs = sauts de ligne). */
	private function _diff_lines($html)
	{
		$text = preg_replace('#</(p|li|h[1-6]|div|tr|blockquote|pre)>|<br\s*/?>#i', "\n", (string)$html);
		$text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		$lines = [];
		foreach (preg_split('/\R/u', $text) as $line)
		{
			if (($line = trim(preg_replace('/[ \t]+/u', ' ', $line))) !== '')
			{
				$lines[] = $line;
			}
		}

		return $lines;
	}

	/** Diff ligne à ligne par plus longue sous-séquence commune. @return list<array{0:string,1:string}> */
	private function _diff_ops(array $a, array $b)
	{
		$n = count($a);
		$m = count($b);

		// Garde-fou anti-explosion mémoire (table LCS en O(n*m)) : diff grossier au-delà.
		if ($n * $m > 1000000)
		{
			$ops = [];
			foreach ($a as $l) { $ops[] = ['-', $l]; }
			foreach ($b as $l) { $ops[] = ['+', $l]; }
			return $ops;
		}

		$lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
		for ($i = $n - 1; $i >= 0; $i--)
		{
			for ($j = $m - 1; $j >= 0; $j--)
			{
				$lcs[$i][$j] = $a[$i] === $b[$j]
					? $lcs[$i + 1][$j + 1] + 1
					: max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
			}
		}

		$ops = [];
		$i = $j = 0;
		while ($i < $n && $j < $m)
		{
			if ($a[$i] === $b[$j])
			{
				$ops[] = ['=', $a[$i]]; $i++; $j++;
			}
			else if ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1])
			{
				$ops[] = ['-', $a[$i]]; $i++;
			}
			else
			{
				$ops[] = ['+', $b[$j]]; $j++;
			}
		}
		while ($i < $n) { $ops[] = ['-', $a[$i]]; $i++; }
		while ($j < $m) { $ops[] = ['+', $b[$j]]; $j++; }

		return $ops;
	}
}
