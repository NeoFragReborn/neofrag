<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Events\Models;

use NF\NeoFrag\Erreur_SQL;
use NF\NeoFrag\Loadables\Model;

// couplage(games): le mode de jeu d'un match, joint seulement si Matches::possibles() (m17)
class Events extends Model
{
	/**
	 * Les seules colonnes qu'une édition « toute la série » recopie sur chaque occurrence.
	 *
	 * Constante, et non liste locale, pour qu'un test puisse l'inspecter : la propriété qui compte
	 * ici — *aucune colonne de date n'y figure* — est de celles dont la violation ne se voit pas à
	 * la relecture et ne se rattrape pas après coup. Propager `date` ferait tenir les douze séances
	 * d'une série le même soir, en perdant définitivement les dates d'origine.
	 *
	 * @var list<string>
	 */
	const SERIES_FIELDS = ['title', 'type_id', 'description', 'private_description', 'location', 'image_id', 'published'];

	/**
	 * Ce qui vient d'abord, le plus proche en tête ; puis ce qui est passé, du plus récent au plus ancien. Trié par date
	 * décroissante, « Prochains matchs » montrait les plus lointains et cachait celui de ce soir (2026-12-30). Un rendez-vous
	 * commencé et pas fini vient encore.
	 *
	 * @var list<string>
	 */
	const PROCHAINS_D_ABORD = [
		'(IFNULL(e.date_end, e.date) >= NOW()) DESC',
		'IF(IFNULL(e.date_end, e.date) >= NOW(), e.date, NULL)',
		'e.date DESC',
		'e.event_id DESC'
	];

	/** Celles qui vivent dans `nf_events_lang`, écrites dans la langue où l'on travaille. @var list<string> */
	const SERIES_TEXTE = ['title', 'description', 'private_description', 'location'];

	public function check_event($event_id, $title)
	{
		// Le mode de jeu d'un match n'existe qu'avec le module Jeux (m17) : sans lui, sa table est absente.
		$jeux = \NF\Modules\Events\Models\Matches::possibles();

		$this->db	->select('e.event_id', 'el.title', 'e.type_id', 'e.date', 'e.date_end', 'el.description', 'el.private_description', 'el.location', 'e.image_id', 'e.published', 'e.publish_date', 'e.series_id', 't.type', 'm.mode_id', 'm.webtv', 'm.website', $jeux ? 'gml.title as mode_title' : 'NULL as mode_title')
					->from('nf_events e')
					->join_lang('nf_events_lang el', 'event_id', 'e.event_id', NULL, 'LEFT')
					->join('nf_events_types t',        'e.type_id = t.type_id')
					->join('nf_events_participants p', 'e.event_id = p.event_id', 'LEFT')
					->join('nf_events_matches m', 'e.event_id = m.event_id', 'LEFT');

		if ($jeux)
		{
			$this->db	->join('nf_games_modes gm', 'm.mode_id = gm.mode_id', 'LEFT')
						->join_lang('nf_games_modes_lang gml', 'mode_id', 'gm.mode_id', NULL, 'LEFT');
		}

		$this->db	->where('e.event_id', $event_id)
					->group_by('e.event_id');

		if (!$this->url->admin)
		{
			// Publication programmée : une publish_date future masque l'événement (NULL = visible dès publié).
			$this->db->where('e.published', TRUE)->where('(e.publish_date IS NULL OR e.publish_date <= NOW())');
		}

		$event = $this->db->row();

		if ($event && $title == url_title($event['title']) && $this->access('events', 'access_events_type', $event['type_id']))
		{
			return $event;
		}
	}

	/**
	 * Les rendez-vous que celui qui regarde peut voir. `$nombre` : pas plus, à partir de `$debut` ; 0, tous.
	 */
	public function get_events($filter = '', $filter_data = '', int $debut = 0, int $nombre = 0)
	{
		$this->_visibles($filter, $filter_data);

		$this->db	->select('e.event_id', 'el.title', 'e.type_id', 'tl.title as type_title', 't.type', 't.color', 't.icon', 'e.date', 'e.date_end', 'el.description', 'el.private_description', 'el.location', 'e.image_id', 'e.published', 'e.publish_date', 'e.series_id', 'u.id as user_id', 'u.username', '(SELECT COUNT(*) FROM nf_events_matches_rounds mr WHERE mr.event_id = e.event_id) as nb_rounds', 'm.webtv', 'm.website')
					->order_by(...(($filter === 'filter' && $filter_data === 'upcoming' ? self::PROCHAINS_D_ABORD : ['e.date DESC', 'e.event_id DESC'])));

		if ($nombre)
		{
			$this->db->limit($debut, $nombre);
		}

		return $this->db->get();
	}

	/** Combien get_events() en rendrait. */
	public function count_events($filter = '', $filter_data = ''): int
	{
		$this->_visibles($filter, $filter_data);

		return (int) $this->db->count();
	}

	/**
	 * Combien de matchs joués pour chacune de ces équipes, parmi ceux que celui qui regarde peut voir.
	 *
	 * @param list<int> $equipes
	 * @return array<int, int>
	 */
	public function resultats_par_equipe(array $equipes): array
	{
		if (!$equipes)
		{
			return [];
		}

		$this->_visibles('resultats', $equipes);

		return array_map('intval', array_column((array) $this->db->select('m.team_id', 'COUNT(*) as nb')->group_by('m.team_id')->get(FALSE), 'nb', 'team_id'));
	}

	/** Commence la requête. Les inscrits et les manches se comptent à part : joints, ils multipliaient chaque ligne. */
	private function _visibles($filter, $filter_data): void
	{
		$types = array_keys($this->model('types')->get_types());

		$this->db	->from('nf_events e')
					->join_lang('nf_events_lang el', 'event_id', 'e.event_id', NULL, 'LEFT')
					->join('nf_events_types t',           'e.type_id = t.type_id')
					->join_lang('nf_events_types_lang tl', 'type_id', 't.type_id', NULL, 'LEFT')
					->join('nf_user u',                   'u.id = e.user_id', 'LEFT')
					->join('nf_events_matches m',         'e.event_id = m.event_id', 'LEFT');

		if (!empty($filter) && !empty($filter_data))
		{
			if ($filter == 'filter')
			{
				if ($filter_data == 'standards')
				{
					$this->db->where('t.type', 0);
				}
				else if ($filter_data == 'matches')
				{
					// Des manches sans rencontre (l'adversaire a été supprimé) ne font pas un résultat : il n'y a plus de match à montrer.
					$this->db	->where('t.type', 1)
								->where('m.event_id IS NOT NULL')
								->where('EXISTS (SELECT 1 FROM nf_events_matches_rounds mr WHERE mr.event_id = e.event_id)');
				}
				else if ($filter_data == 'upcoming')
				{
					$this->db	->where('t.type', 1)
								->where('NOT EXISTS (SELECT 1 FROM nf_events_matches_rounds mr WHERE mr.event_id = e.event_id)');

					// Passé sans que personne n'ait saisi le score, un match n'est plus à venir. L'administration le garde : c'est
					// là que le score se saisit.
					if (!$this->url->admin)
					{
						$this->db->where('IFNULL(e.date_end, e.date) >= NOW()');
					}
				}
			}
			else if ($filter == 'type')
			{
				$this->db->where('t.type_id', $filter_data);
			}
			else if ($filter == 'team')
			{
				$this->db->where('m.team_id', $filter_data);
			}
			else if ($filter == 'resultats')
			{
				// Les matchs joués d'une équipe, ou de plusieurs.
				$this->db	->where('m.team_id', $filter_data)
							->where('EXISTS (SELECT 1 FROM nf_events_matches_rounds mr WHERE mr.event_id = e.event_id)');
			}

			// Hors de l'administration, une liste filtrée ne garde que les types que celui qui regarde peut voir : la page
			// d'une équipe et le widget d'un type rendaient les matchs d'un type réservé (audit du 2026-10-09).
			if (!$this->url->admin)
			{
				$this->db->where('t.type_id', $types ?: [0]);
			}
		}
		else if ($this->user->id)
		{
			$this->db->where('(t.type_id IN ('.implode(', ', array_map('intval', $types) ?: [0]).') OR EXISTS (SELECT 1 FROM nf_events_participants p WHERE p.event_id = e.event_id AND p.user_id = '.(int) $this->user->id.'))');
		}
		else
		{
			// Un visiteur n'a pas de numéro : « participant : personne » lui rendait les rendez-vous réservés sans inscrit.
			$this->db->where('t.type_id', $types);
		}

		if (!$this->url->admin)
		{
			// Publication programmée : une publish_date future masque l'événement (NULL = visible dès publié).
			$this->db->where('e.published', TRUE)->where('(e.publish_date IS NULL OR e.publish_date <= NOW())');
		}
	}

	/*
	 * Le titre, le texte, la note des inscrits et le lieu vivent dans `nf_events_lang`, une ligne par langue
	 * (m31, 2026-10-15). `join_lang()` sert la MEILLEURE : la langue demandée, sinon le français, sinon la
	 * première écrite — un rendez-vous décrit dans une seule langue reste annoncé dans les cinq autres, au
	 * lieu de disparaître du calendrier. Jointure GAUCHE : un événement sans aucun texte garde sa date.
	 */
	public function add($title, $type_id, $date, $date_end, $description, $private_description, $location, $image_id, $published, $publish_date = '')
	{
		$event_id = $this->db->insert('nf_events', [
			'user_id'             => $this->user->id,
			'type_id'             => $type_id,
			'date'                => $date,
			'date_end'            => $date_end ?: NULL,
			'image_id'            => $image_id ?: NULL,
			'published'           => $published,
			'publish_date'        => $publish_date ?: NULL
		]);

		$this->ecrire_texte((int) $event_id, $title, $description, $private_description, $location);

		return $event_id;
	}

	/** D'autres événements montrent-ils la même image ? Celle d'une série est commune à toutes ses séances. */
	public function image_partagee(int $event_id, mixed $image_id): bool
	{
		return $image_id && !$this->db->from('nf_events')->where('image_id', (int) $image_id)->where('event_id <>', $event_id)->empty();
	}

	/** L'image que plus aucun événement ne montre s'en va, avec son fichier. */
	private function _liberer_image(mixed $image_id): void
	{
		if ($image_id && $this->db->from('nf_events')->where('image_id', (int) $image_id)->empty())
		{
			NeoFrag()->model2('file', (int) $image_id)->delete();
		}
	}

	public function edit($event_id, $title, $type_id, $date, $date_end, $description, $private_description, $location, $image_id, $published, $publish_date = '')
	{
		$ancienne = $this->db->select('image_id')->from('nf_events')->where('event_id', $event_id)->row();

		$this->db	->where('event_id', $event_id)
					->update('nf_events', [
						'type_id'             => $type_id,
						'date'                => $date,
						'date_end'            => $date_end ?: NULL,
						'image_id'            => $image_id ?: NULL,
						'published'           => $published,
						'publish_date'        => $publish_date ?: NULL
					]);

		$this->_liberer_image($ancienne);
		$this->ecrire_texte((int) $event_id, $title, $description, $private_description, $location);
	}

	/**
	 * Le texte d'un rendez-vous DANS LA LANGUE OÙ L'ON TRAVAILLE. `ecrire_lang()` crée la ligne si elle
	 * manque : la première fois qu'on décrit un événement dans une langue, un `update` n'aurait rien écrit
	 * et le texte saisi serait perdu (m30).
	 */
	public function ecrire_texte(int $event_id, string $title, string $description, string $private_description, string $location, ?string $langue = NULL): void
	{
		$this->db->ecrire_lang('nf_events_lang', ['event_id' => $event_id, 'lang' => (string) ($langue ?: $this->config->lang->info()->name)], [
			'title'               => $title,
			'description'         => $description,
			'private_description' => $private_description,
			'location'            => $location
		]);
	}

	/**
	 * Le texte tel qu'il est écrit DANS UNE LANGUE, sans repli : c'est ce que l'administration édite — sinon
	 * on proposerait la version française à corriger dans l'écran allemand, et on l'écrirait en allemand.
	 *
	 * @return array{title: string, description: string, private_description: string, location: string}|null
	 */
	public function texte_dans(int $event_id, string $langue): ?array
	{
		$ligne = $this->db	->select('title', 'description', 'private_description', 'location')
							->from('nf_events_lang')
							->where('event_id', $event_id)
							->where('lang', $langue)
							->row();

		return is_array($ligne) && $ligne ? $ligne : NULL;
	}

	public function delete($event_id): bool
	{
		return $this->_ensemble(function() use ($event_id): void {
			$image_id = $this->db->select('image_id')->from('nf_events')->where('event_id', $event_id)->row();

			if ($comments = $this->module('comments'))
			{
				$comments->delete('events', $event_id);
			}

			$this->db	->where('event_id', $event_id)
						->delete('nf_events');

			// Supprimer une séance effaçait l'image de toute la série (audit du 2026-12-29).
			$this->_liberer_image($image_id);
		});
	}

	/** Relie une liste d'occurrences en série (series_id = la 1re). No-op si < 2 occurrences. */
	public function set_series(array $event_ids)
	{
		if (count($event_ids) < 2)
		{
			return;
		}

		$this->db	->where('event_id', array_map('intval', $event_ids))
					->update('nf_events', ['series_id' => (int) $event_ids[0]]);
	}

	/** Supprime toutes les occurrences d'une série (réutilise delete() : image + commentaires + ligne). */
	public function delete_series($series_id): bool
	{
		return $this->_ensemble(function() use ($series_id): void {
			foreach ($this->db->select('event_id')->from('nf_events')->where('series_id', (int) $series_id)->get() as $event_id)
			{
				// Une séance qui résiste retient toute la série : à moitié supprimée, elle se dirait supprimée.
				$this->delete((int) $event_id) || throw new Erreur_SQL('La séance '.(int) $event_id.' n\'a pas pu être supprimée.');
			}
		});
	}

	/** Nombre d'occurrences d'une série. 0 si l'identifiant est vide — un événement isolé n'en a pas. */
	public function count_series($series_id)
	{
		return $series_id ? (int) $this->db->from('nf_events')->where('series_id', (int) $series_id)->count() : 0;
	}

	/**
	 * Applique à TOUTES les occurrences d'une série ce qui ne dépend pas de la date.
	 *
	 * Le filtrage des champs n'est pas une précaution de style : les DATES doivent rester propres à
	 * chaque occurrence, puisque c'est la seule chose qui distingue une séance de la suivante. Les
	 * propager ferait tenir les douze séances d'une série le même soir — et sans retour possible,
	 * les dates d'origine étant alors perdues. `publish_date` suit la même règle, pour la même
	 * raison.
	 *
	 * @param  array<string,mixed> $champs colonnes candidates ; celles hors liste sont ignorées
	 * @return int nombre d'occurrences touchées
	 */
	public function edit_series($series_id, array $champs)
	{
		if (!($series_id && ($champs = array_intersect_key($champs, array_flip(self::SERIES_FIELDS)))))
		{
			return 0;
		}

		if (array_key_exists('image_id', $champs))
		{
			$champs['image_id'] = $champs['image_id'] ?: NULL;
		}

		$anciennes = $this->db->select('DISTINCT image_id')->from('nf_events')->where('series_id', (int) $series_id)->where('image_id <>', NULL)->get();
		// Le texte vit dans `nf_events_lang` depuis m31 : écrit avec le reste, il faisait refuser TOUTE l'édition, et l'écran
		// annonçait la série mise à jour (audit du 2026-12-29).
		$texte  = array_intersect_key($champs, array_flip(self::SERIES_TEXTE));
		$champs = array_diff_key($champs, $texte);

		if ($champs)
		{
			$this->db->where('series_id', (int) $series_id)->update('nf_events', $champs);
		}

		if ($texte)
		{
			foreach ($this->db->select('event_id')->from('nf_events')->where('series_id', (int) $series_id)->get() as $event_id)
			{
				$this->db->ecrire_lang('nf_events_lang', ['event_id' => (int) $event_id, 'lang' => (string) $this->config->lang->info()->name], $texte);
			}
		}

		foreach ($anciennes as $image_id)
		{
			$this->_liberer_image($image_id);
		}

		return $this->count_series($series_id);
	}

	/**
	 * Rappels : notifie les participants (tout sauf « Absent ») des événements publiés qui débutent dans
	 * la fenêtre `events_reminder_hours` (défaut 24 h ; 0 = désactivé). Appelé par l'endpoint cron.
	 * Idempotent : `reminder_sent_at` est posé atomiquement avant l'envoi → un seul rappel par événement.
	 * @return int événements rappelés
	 */
	public function send_due_reminders($limit = 50)
	{
		$raw   = $this->config->events_reminder_hours;
		$hours = ($raw === FALSE || $raw === NULL || $raw === '') ? 24 : (int)$raw; // FALSE = setting absent (cf. Config::__get)

		if ($hours <= 0)
		{
			return 0;
		}

		$now      = date('Y-m-d H:i:s');
		$deadline = date('Y-m-d H:i:s', strtotime('+'.$hours.' hours'));
		$count    = 0;

		foreach ($this->db	->select('e.event_id', 'el.title')
							->from('nf_events e')
							->join_lang('nf_events_lang el', 'event_id', 'e.event_id', NULL, 'LEFT')
							->where('e.published', '1')
							->where('e.reminder_sent_at', NULL)
							->where('e.date >', $now)
							->where('e.date <=', $deadline)
							->order_by('e.date ASC')
							->limit($limit)
							->get(FALSE) as $event)
		{
			// Claim atomique : seul le 1er passage qui pose reminder_sent_at envoie les notifs.
			$claimed = (int)$this->db	->where('event_id', (int)$event['event_id'])
										->where('reminder_sent_at', NULL)
										->update('nf_events', ['reminder_sent_at' => $now]);

			if ($claimed < 1)
			{
				continue;
			}

			$this->_remind_participants((int)$event['event_id'], (string)$event['title']);
			$count++;
		}

		return $count;
	}

	// Notif cloche à chaque participant encore concerné. push_unique = anti-doublon.
	protected function _remind_participants($event_id, $title)
	{
		if (!($notifications = $this->module('notifications')))
		{
			return;
		}

		$url = 'events/'.$event_id.'/'.url_title($title);

		foreach ($this->reminder_recipients($event_id) as $user_id)
		{
			$notifications->push_unique((int)$user_id, 'event-reminder', $this->lang('Rappel : l\'événement « %s » commence bientôt', $title), $url, NULL);
		}
	}

	/**
	 * Destinataires d'un rappel : tous les participants SAUF les absents (status 2), et ceux qui n'ont plus le droit de voir
	 * ce type d'événement — un joueur sorti de l'équipe en recevait encore le titre et l'adresse (2026-12-29).
	 */
	public function reminder_recipients($event_id)
	{
		$type_id      = (int) $this->db->select('type_id')->from('nf_events')->where('event_id', $event_id)->row();
		$participants = $this->db	->select('user_id')
									->from('nf_events_participants')
									->where('event_id', $event_id)
									->where('status <>', 2)
									->get();

		$this->access->precharger((array) $participants);

		return array_values(array_filter($participants, fn ($user_id): bool => (bool) $this->access('events', 'access_events_type', $type_id, NULL, (int) $user_id)));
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
