<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Search\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Index extends Controller_Module
{
	public function index($module_name = '', $page = '')
	{
		// Une page de résultats n'a rien à faire dans un moteur : elle n'est qu'un reflet des autres,
		// et chaque recherche en fabriquerait une de plus. Ses liens, eux, se suivent.
		$this->output->data->set('module', 'robots', 'noindex, follow');

		$count  = 0;
		$row    = $this->array;
		$search = '';

		$bloquee = FALSE;

		// Une requête démesurée se coupe à 200 caractères (audit du 2026-11-02).
		if (!empty($_GET['q']) && is_string($_GET['q']) && ($search = mb_substr(rawurldecode($_GET['q']), 0, 200)) !== '')
		{
			// Chaque mot coûte un LIKE non indexé par colonne et par module : la page complète n'avait ni
			// limite de débit ni plafond de mots, quand la recherche instantanée (ajax::suggest) en a une.
			// Même mesure qu'elle, un peu plus serrée (une page entière, tous modules) : 20 recherches par
			// minute et par réseau, puis une minute d'attente (audit du 2026-11-02).
			$limite = new \NF\NeoFrag\Libraries\Rate_Limit($this);
			$cle    = 'search_page:ip:'.\NF\NeoFrag\Libraries\Rate_Limit::bloc_ip();

			if (!$limite->check($cle)['allowed'])
			{
				$bloquee = TRUE;
				$search  = '';
			}
			else
			{
				$limite->hit($cle, 20, 60, 60);
			}
		}

		if ($search !== '')
		{
			$keywords = $not_keywords = [];
			$results  = [];

			$trim = function($a){
				return trim($a, ';,."\\\'');
			};

			foreach (array_map($trim, preg_split('/[\s;,.]*(-?"[^"]+")[\s;,.]*|[\s;,.]*(-?\'[^\']+\')[\s;,.]*|[\s;,.]+/', $search, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE)) as $keyword)
			{
				if (substr($keyword, 0, 1) == '-')
				{
					$not_keywords[] = $trim(substr($keyword, 1));
				}
				else
				{
					$keywords[] = $trim($keyword);
				}
			}

			// Au plus huit mots cherchés et quatre exclus : au-delà, ils sont ignorés (audit du 2026-11-02).
			$keywords     = array_slice(array_values(array_unique(array_filter($keywords))), 0, 8);
			$not_keywords = array_slice(array_values(array_unique(array_filter($not_keywords))), 0, 4);

			if ($keywords)
			{
				$pagination = $this->module->pagination->fix_items_per_page(10);

				foreach (NeoFrag()->model2('addon')->get('module') as $module)
				{
					// Un module désactivé ne se cherche plus : il restait interrogé, et ses titres et
					// adresses sortaient dans les résultats (audit du 2026-11-02).
					if (!$module->is_enabled())
					{
						continue;
					}

					// La base compte, puis rend les seuls résultats montrés : « volume » lisait en entier les vingt mille messages
					// trouvés pour en montrer trois (audit du 2026-12-29).
					$trouve = $this->db->standalone(function ($db) use ($module, $keywords, $not_keywords, $module_name, $page, $pagination) {
						if (!($search_controller = @$module->controller('search')) || !($columns = $search_controller->search()))
						{
							return NULL;
						}

						// Aucun des mots exclus, ET l'un des mots cherchés.
						foreach ([[$not_keywords, TRUE], [$keywords, FALSE]] as [$mots, $exclure])
						{
							$conditions = [];

							foreach ($mots as $mot)
							{
								$conditions = [...$conditions, ...($conditions ? [$exclure ? 'AND' : 'OR'] : []), ...nf_recherche($mot, $columns, $exclure)];
							}

							if ($conditions)
							{
								$db->where(...$conditions);
							}
						}

						$total   = (int) (clone $db)->count();
						$montres = [];

						if ($total && !$module_name)
						{
							$montres = $db->limit(3)->get(FALSE);
						}
						else if ($total && url_title($module->info()->name) == $module_name)
						{
							$montres = $pagination->get_tranche($total, static fn (int $debut, int $nombre) => ($nombre ? $db->limit($debut, $nombre) : $db)->get(FALSE), $page);
						}

						return $total ? [$module, $search_controller, $montres, $total] : NULL;
					});

					if ($trouve)
					{
						$results[] = $trouve;
						$count += $trouve[3];
					}
				}
			}

			if ($count)
			{
				array_natsort($results, function($a){
					return $a[0]->info()->title;
				});

				$panels = $this->array;

				foreach ($results as $result)
				{
					$content = [];
					$details = FALSE;

					if (($name = url_title($result[0]->info()->name)) == $module_name)
					{
						foreach ($result[2] as $data)
						{
							$content[] = call_user_func_array([$result[1], 'detail'], [$data, $keywords]);
						}

						$details = TRUE;
					}
					else if (!$module_name)
					{
						foreach ($result[2] as $data)
						{
							$content[] = call_user_func_array([$result[1], 'index'], [$data, $keywords]);
						}
					}

					if ($content)
					{
						$panels->append($this	->panel()
												->heading($result[0]->info()->title, $result[0]->info()->icon, 'search/'.$result[0]->info()->name.'?q='.rawurlencode($search))
												->body(implode('<hr />', $content))
												->footer_if(!$details && $result[3] > 3, $this	->button()
																								->title($this->lang('Voir l\'ensemble des résultats'))
																								->url('search/'.$result[0]->info()->name.'?q='.rawurlencode($search))
																								->color('light')
																								->align('center')
												)
						);
					}

					if ($details)
					{
						$panels->append($pagination->panel());
					}
				}

				if ($panels->empty())
				{
					redirect('search?q='.rawurlencode($search));
				}

				$row->append($this->row(
					$this	->col(
								$this	->panel()
										->body($this->view('results', [
											'keywords' => $search,
											'results'  => $results,
											'count'    => $count
										]), FALSE)
							)
							->size('col-12 col-lg-3'),
					$this	->col($panels)
							->size('col-12 col-lg-9')
				));
			}
		}

		if ($bloquee)
		{
			$row->prepend($this->row($this->col($this->panel()->body('<div class="alert alert-warning mb-0">'.icon('fas fa-hourglass-half').' '.$this->lang('Trop de recherches d\'affilée : patiente une minute avant de recommencer.').'</div>'))));
		}

		return $row->prepend(
			$this->row(
				$this->col(
					$this	->panel()
							->style('search')
							->body($this->view('index', [
								'results'  => (bool)$count,
								'keywords' => $search
							]))
				)
			)
		);
	}
}
