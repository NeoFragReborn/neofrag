<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * Corbeille admin : liste le contenu soft-deleted, filtre par type, restauration / purge en masse.
 */

namespace NF\Modules\Trash\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Admin extends Controller_Module
{
	public function index($page = '')
	{
		$this->title($this->lang('Corbeille'))->icon('fas fa-trash-restore');

		// On ne garde que les types dont la table existe : un module optionnel non installé (modèle tout
		// bundlé, activé à la carte) n'a pas sa table → sinon la requête fataliserait (« table doesn't exist »).
		$types = array_filter($this->module('trash')->types(), function($cfg){
			return NeoFrag()->db->table_exists($cfg['table']);
		});

		// Action en masse (POST) : restaurer / purger la sélection.
		if (!empty($_POST['bulk_action']) && !empty($_POST['selected']) && is_array($_POST['selected']))
		{
			$this->check_csrf('admin/trash');

			$action = (string)$_POST['bulk_action'];
			$done   = 0;
			$refuses = 0;

			foreach ($_POST['selected'] as $item)
			{
				list($type, $id) = array_pad(explode(':', (string)$item, 2), 2, '');
				$id = (int)$id;

				if (!$id || !isset($types[$type]))
				{
					continue;
				}

				$cfg = $types[$type];

				if (!in_array($action, ['restore', 'purge'], TRUE) || !$this->is_authorized($action))
				{
					continue;
				}

				// Un élément que la base refuse n'arrête pas les suivants, et ne se compte pas comme fait.
				try
				{
					$this->module($cfg['module'])->model()->{$cfg[$action]}($id) === FALSE ? $refuses++ : $done++;
				}
				catch (\NF\NeoFrag\Erreur_SQL)
				{
					$refuses++;
				}
			}

			if ($done)
			{
				notify($this->lang($action === 'purge' ? '%d élément(s) purgé(s) définitivement.' : '%d élément(s) restauré(s).', $done));
			}

			if ($refuses)
			{
				notify($this->lang('%d élément(s) n’ont pas changé : ils restent dans la corbeille.', $refuses), 'danger');
			}

			redirect('admin/trash');
		}

		// Filtre par type.
		$filter = isset($_GET['type']) && isset($types[$_GET['type']]) ? (string)$_GET['type'] : '';
		$items  = $this->_page(array_filter($types, static fn (string $type): bool => $filter === '' || $filter === $type, ARRAY_FILTER_USE_KEY), $page);

		return $this->admin_card('fas fa-trash-restore', $this->lang('Corbeille'), $this->_render($items, $types, $filter));
	}

	/**
	 * Une page de la corbeille, tous types mêlés, du plus récemment supprimé au plus ancien : les numéros d'abord, puis le titre
	 * des seuls éléments montrés. Tout se lisait, textes entiers compris, et le numéro de page ne servait à rien (audit du
	 * 2026-12-29).
	 *
	 * @param array<string, array<string, mixed>> $types
	 * @return list<array<string, mixed>>
	 */
	private function _page(array $types, $page): array
	{
		if (!$types)
		{
			return [];
		}

		$tous = [];

		foreach ($types as $type => $cfg)
		{
			$tous[] = 'SELECT "'.preg_replace('/[^a-z0-9_-]/i', '', $type).'" AS type, '.$cfg['pk'].' AS id, deleted_at FROM '.$cfg['table'].' WHERE deleted_at IS NOT NULL';
		}

		$montres = $this->module->pagination->fix_items_per_page(50)->get_requete(
			$this->db()->select('x.type', 'x.id')->from('('.implode(' UNION ALL ', $tous).') x')->order_by('x.deleted_at DESC', 'x.type', 'x.id DESC'),
			$page
		);

		$lus = [];

		foreach ($types as $type => $cfg)
		{
			if ($ids = array_column(array_filter($montres, static fn (array $m): bool => $m['type'] === $type), 'id'))
			{
				$db = $this->db()	->select('t.'.$cfg['pk'].' AS id', isset($cfg['lang']) ? 'l.'.$cfg['title'].' AS title' : 'LEFT(t.'.$cfg['content'].', 1000) AS title', 't.deleted_at', 'u.username AS deleted_by')
									->from($cfg['table'].' t')
									->join('nf_user u', 'u.id = t.deleted_by', 'LEFT')
									->where('t.'.$cfg['pk'], $ids);

				if (isset($cfg['lang']))
				{
					// La corbeille montre TOUT, avec la meilleure traduction du titre, comme les listes des modules : filtrée
					// sur la langue de l'administration, elle se disait vide devant un contenu écrit dans une autre langue.
					$db->join_lang($cfg['lang'].' l', $cfg['pk'], 't.'.$cfg['pk'], NULL, 'LEFT');
				}

				foreach ($db->get(FALSE) as $ligne)
				{
					// Traduction a l'affichage : la declaration du module reste de la donnee pure
					// (pas de dependance a la couche langue), ce qui la rend testable hors HTTP.
					$lus[$type.':'.$ligne['id']] = $ligne + ['type' => $type, 'label' => $this->libelle($cfg)];
				}
			}
		}

		return array_values(array_filter(array_map(static fn (array $m) => $lus[$m['type'].':'.$m['id']] ?? NULL, $montres)));
	}

	/**
	 * Le libellé d'un type, traduit au nom du module qui le DÉCLARE : « Galerie » est un texte du module
	 * gallery, et la corbeille ne l'a pas dans ses traductions. Traduit au nom de la corbeille, il restait
	 * en français sur le site anglais, avec une alerte au journal à chaque affichage (2026-09-23).
	 */
	private function libelle(array $cfg)
	{
		$proprietaire = !empty($cfg['module']) ? NeoFrag()->module($cfg['module']) : NULL;

		return ($proprietaire ?: $this)->lang($cfg['label']);
	}

	private function _render(array $items, array $types, $filter)
	{
		// Barre de filtre par type.
		$toolbar = '<form method="get" action="'.url('admin/trash').'" style="margin-bottom:12px;">'
			.'<select name="type" class="form-select form-select-sm" style="width:auto;display:inline-block;" data-nf-submit-on-change>'
			.'<option value="">'.$this->lang('Tous les types').'</option>';
		foreach ($types as $type => $cfg)
		{
			$toolbar .= '<option value="'.$type.'"'.($filter === $type ? ' selected' : '').'>'.nf_texte($this->libelle($cfg)).'</option>';
		}
		$toolbar .= '</select></form>';

		if (!$items)
		{
			return $toolbar.'<div class="alert alert-info text-center">'.$this->lang('La corbeille est vide.').'</div>';
		}

		$rows = '';
		foreach ($items as $it)
		{
			$titre = str_shortener(trim(strip_tags((string)$it['title'])), 80, '…');

			$rows .= '<tr>'
				.'<td><input type="checkbox" name="selected[]" value="'.nf_texte($it['type'].':'.(int)$it['id']).'" class="nf-trash-cb"></td>'
				.'<td><span class="badge text-bg-secondary">'.nf_texte($it['label']).'</span></td>'
				// Sans aucun titre (jamais traduit, ou une image pour tout message), son numéro : une case vide ne se choisit pas.
				.'<td>'.($titre !== '' ? nf_texte($titre) : '#'.(int)$it['id']).'</td>'
				.'<td><small>'.nf_date_heure($it['deleted_at']).'</small></td>'
				.'<td><small>'.($it['deleted_by'] ? nf_texte($it['deleted_by']) : '—').'</small></td>'
				.'</tr>';
		}

		$confirm_purge = nf_texte($this->lang('Purger définitivement la sélection ? Action irréversible.'));

		return $toolbar
			.'<form method="post" action="'.url('admin/trash').'"><input type="hidden" name="_" value="'.$this->csrf_token().'">'
			.'<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:12px;">'
				.'<label style="display:flex;align-items:center;gap:6px;font-size:13px;margin:0;cursor:pointer;"><input type="checkbox" id="nf-trash-all"> '.$this->lang('Tout sélectionner').'</label>'
				.'<button type="submit" name="bulk_action" value="restore" class="btn btn-sm btn-outline-success">'.icon('fas fa-trash-restore').' '.$this->lang('Restaurer').'</button>'
				.'<button type="submit" name="bulk_action" value="purge" class="btn btn-sm btn-outline-danger" data-confirm="'.$confirm_purge.'">'.icon('far fa-trash-alt').' '.$this->lang('Purger').'</button>'
			.'</div>'
			.'<div class="table-responsive"><table class="table table-sm table-hover"><thead><tr>'
			.'<th></th><th>'.$this->lang('Type').'</th><th>'.$this->lang('Titre').'</th><th>'.$this->lang('Supprimé le').'</th><th>'.$this->lang('Par').'</th>'
			.'</tr></thead><tbody>'.$rows.'</tbody></table></div>'
			.'</form>'
			.$this->module->pagination->get_pagination()
			.'<script'.nf_nonce_attr().'>(function(){var a=document.getElementById("nf-trash-all");if(a){a.addEventListener("change",function(){document.querySelectorAll(".nf-trash-cb").forEach(function(c){c.checked=a.checked;});});}})();</script>';
	}
}
