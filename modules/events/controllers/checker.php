<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Events\Controllers;

use NF\NeoFrag\Loadables\Controllers\Module_Checker;

/**
 * @method ($name is 'types' ? \NF\Modules\Events\Models\Types : ($name is 'matches' ? \NF\Modules\Events\Models\Matches : ($name is 'participants' ? \NF\Modules\Events\Models\Participants : \NF\Modules\Events\Models\Events))) model(string $name = '')
 */
// couplage(teams): la page d'une équipe n'existe que si Matches::possibles() (m17)
class Checker extends Module_Checker
{
	public function index($page = '')
	{
		return [$this->_liste('', '', $page)];
	}

	/** Une page de la liste : la base n'en lit que celle-là. */
	private function _liste(string $filtre, $valeur, $page): array
	{
		return $this->module->pagination->fix_items_per_page($this->config->events_per_page)->get_tranche(
			$this->model()->count_events($filtre, $valeur),
			fn (int $debut, int $nombre) => $this->model()->get_events($filtre, $valeur, $debut, $nombre),
			$page
		);
	}

	// Sans tiret bas, comme le contrôleur public et comme la cible de la route : le nom de la
	// cible doit se retrouver A L'IDENTIQUE dans le checker ET dans le contrôleur. Avec le
	// tiret bas, le checker n'etait pas trouve, aucun argument n'etait calcule, et le
	// contrôleur recevait le segment d'URL a la place de la liste d'evenements — d'ou
	// « foreach() argument must be of type array|object, string given » a chaque visite de
	// /events/standards et /events/matches.
	public function standards($page = '')
	{
		return [$this->_liste('filter', 'standards', $page)];
	}

	public function matches($page = '')
	{
		// Les matchs et les équipes demandent les modules Jeux et Équipes (m17) : sans eux, ces pages n'existent pas.
		if (!\NF\Modules\Events\Models\Matches::possibles())
		{
			return;
		}

		return [$this->_liste('filter', 'matches', $page)];
	}

	public function upcoming($page = '')
	{
		// Les matchs et les équipes demandent les modules Jeux et Équipes (m17) : sans eux, ces pages n'existent pas.
		if (!\NF\Modules\Events\Models\Matches::possibles())
		{
			return;
		}

		return [$this->_liste('filter', 'upcoming', $page)];
	}

	public function _type($type_id, $title, $page = '')
	{
		// Un type qui n'existe pas, ou qu'on n'a pas le droit de voir, n'a pas de page (elle répondait 200, vide) ; un
		// titre qui n'est pas le bon mène au bon (m06).
		$type = nf_titre_lu($this->db	->select('tl.title')
										->from('nf_events_types t')
										->join_lang('nf_events_types_lang tl', 'type_id', 't.type_id', NULL, 'LEFT')
										->where('t.type_id', (int) $type_id)
										->row());

		if ($type === '' || !$this->access('events', 'access_events_type', (int) $type_id))
		{
			return;
		}

		nf_bon_titre((string) $title, $type, 'events/type/'.(int) $type_id, (string) $page);

		return [$this->_liste('type', $type_id, $page)];
	}

	public function _team($team_id, $title, $page = '')
	{
		// Les matchs et les équipes demandent les modules Jeux et Équipes (m17) : sans eux, ces pages n'existent pas.
		if (!\NF\Modules\Events\Models\Matches::possibles())
		{
			return;
		}

		// Une équipe qui n'existe pas n'a pas de page (elle répondait 200, vide) ; l'adresse porte le nom court de
		// l'équipe, celui des liens (event.tpl.php).
		$equipe = nf_titre_lu($this->db->select('name')->from('nf_teams')->where('team_id', (int) $team_id)->row());

		if ($equipe === '')
		{
			return;
		}

		nf_bon_titre((string) $title, $equipe, 'events/team/'.(int) $team_id, (string) $page);

		return [$this->_liste('team', $team_id, $page)];
	}

	public function _event($event_id, $title)
	{
		// Vérifié avec son VRAI titre (publication, droit de voir son type) ; l'adresse au mauvais titre mène à la bonne
		// au lieu de répondre 404 (m06).
		$titre = nf_titre_lu($this->db	->select('el.title')
										->from('nf_events e')
										->join_lang('nf_events_lang el', 'event_id', 'e.event_id', NULL, 'LEFT')
										->where('e.event_id', (int) $event_id)
										->row());

		if ($titre !== '' && ($event = $this->model()->check_event($event_id, url_title($titre))))
		{
			nf_bon_titre((string) $title, $titre, 'events/'.(int) $event_id);

			// Dans l'ordre de la signature d'Index::_event(), colonne par colonne, comme le fait l'administration : la
			// ligne entière, passée telle quelle, décalait tout depuis l'ajout de `publish_date` et `series_id` à la
			// requête — `$type` recevait la date de publication, et la fiche d'un match n'en montrait plus rien
			// (adversaire, score, jeu ; trouvé le 2026-10-10 en éprouvant m17).
			return [
				$event['event_id'],
				$event['title'],
				$event['type_id'],
				$event['date'],
				$event['date_end'],
				$event['description'],
				$event['private_description'],
				$event['location'],
				$event['image_id'],
				$event['published'],
				$event['type'],
				$event['mode_id'],
				$event['webtv'],
				$event['website'],
				$event['mode_title'],
			];
		}
	}

	public function _participant_add($event_id, $title, $current_status)
	{
		// Un visiteur qui suit le lien de participation doit être invité à se connecter. Il recevait un
		// refus nu (404) et le journal une ligne d'erreur à chaque passage (check-mise-en-page en
		// profil visiteur, 2026-09-23).
		if (!$this->user())
		{
			$this->error->unauthorized();
		}

		$status = $this->model('participants')->status();

		if (isset($status[$current_status]) && $this->model()->check_event($event_id, $title) && !$this->db->from('nf_events_participants')->where('user_id', $this->user->id)->where('event_id', $event_id)->empty())
		{
			return [$event_id, $title, $current_status];
		}
	}

	public function _participant_delete($event_id, $title, $user_id)
	{
		if (!$this->access->effective_admin())
		{
			$this->error->unauthorized();
		}

		$this->ajax();

		if ($this->model()->check_event($event_id, $title) && !$this->db->from('nf_events_participants')->where('user_id', $user_id)->where('event_id', $event_id)->empty())
		{
			return [$event_id, $user_id];
		}
	}
}
