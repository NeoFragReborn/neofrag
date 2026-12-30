<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

use NF\Modules\Events\Models\Events;
use NF\Modules\Events\Models\Types;

/**
 * « Prochains matchs » montrait les plus lointains d'abord, et gardait ceux d'hier dont personne n'a saisi le score. Et le
 * nombre de manches se multipliait par celui des participants (audit du 2026-12-29).
 */
final class ProchainsMatchsTest extends HeadlessTestCase
{
	private int $type;
	private int $auteur;

	protected function setUp(): void
	{
		parent::setUp();

		$this->type   = (int) $this->db()->insert('nf_events_types', ['type' => 1, 'color' => 'primary', 'icon' => 'fas fa-star']);
		$this->auteur = $this->createUser('auteur');

		// Celui qui regarde ne voit que ce type : les matchs déjà en base restent hors de l'épreuve.
		(new \ReflectionProperty(Types::class, '_types'))->setValue(NULL, [$this->type => ['type_id' => $this->type]]);
	}

	protected function tearDown(): void
	{
		if (self::amorce())
		{
			(new \ReflectionProperty(Types::class, '_types'))->setValue(NULL, NULL);
		}

		parent::tearDown();
	}

	private function match(string $quand, ?string $fin = NULL, int $manches = 0): int
	{
		$date = static fn (string $q): string => date('Y-m-d H:i:s', (int) strtotime($q));
		$id   = (int) $this->db()->insert('nf_events', ['user_id' => $this->auteur, 'type_id' => $this->type, 'date' => $date($quand), 'date_end' => $fin === NULL ? NULL : $date($fin), 'published' => TRUE]);
		$this->db()->insert('nf_events_lang', ['event_id' => $id, 'lang' => 'fr', 'title' => 'Match '.$quand, 'description' => '', 'private_description' => '', 'location' => '']);

		for ($i = 0; $i < $manches; $i++)
		{
			$this->db()->insert('nf_events_matches_rounds', ['event_id' => $id, 'score1' => 13, 'score2' => $i]);
		}

		return $id;
	}

	/** @return array<string, Events|\NF\Widgets\Events\Models\Events> les pages et le bloc ont chacun leur requête */
	private function modeles(): array
	{
		return ['module' => new Events(\NeoFrag()->module('events')), 'widget' => new \NF\Widgets\Events\Models\Events(\NeoFrag())];
	}

	/** @return list<int> */
	private static function ids(mixed $evenements): array
	{
		return array_values(array_map(static fn (array $e): int => (int) $e['event_id'], (array) $evenements));
	}

	public function test_le_plus_proche_d_abord_et_rien_de_ce_qui_est_passe(): void
	{
		$loin     = $this->match('+30 days');
		$demain   = $this->match('+1 day');
		$dix      = $this->match('+10 days');
		$en_cours = $this->match('-1 hour', '+2 hours');
		$this->match('-2 days');
		$this->match('-3 days', NULL, 2);

		foreach ($this->modeles() as $ou => $modele)
		{
			self::assertSame([$en_cours, $demain, $dix, $loin], self::ids($modele->get_events('filter', 'upcoming')), $ou);
		}
	}

	public function test_le_bloc_generique_montre_ce_qui_vient_puis_le_passe_du_plus_recent(): void
	{
		$vieux  = $this->match('-20 days');
		$loin   = $this->match('+30 days');
		$hier   = $this->match('-1 day');
		$demain = $this->match('+1 day');

		$bloc = $this->modeles()['widget'];
		self::assertSame([$demain, $loin, $hier, $vieux], self::ids($bloc->get_events('type', $this->type)));
		self::assertSame([$demain, $loin, $hier, $vieux], self::ids($bloc->get_events()));

		// Les pages gardent leur ordre : de la plus lointaine à la plus ancienne.
		self::assertSame([$loin, $demain, $hier, $vieux], self::ids($this->modeles()['module']->get_events('type', $this->type)));
	}

	public function test_les_manches_ne_se_multiplient_pas_par_les_participants(): void
	{
		$match = $this->match('-1 day', NULL, 3);

		foreach (['un', 'deux'] as $qui)
		{
			$this->db()->insert('nf_events_participants', ['event_id' => $match, 'user_id' => $this->createUser($qui), 'status' => 1]);
		}

		foreach ($this->modeles() as $ou => $modele)
		{
			self::assertSame(3, (int) ($modele->get_events('type', $this->type)[0]['nb_rounds'] ?? 0), $ou);
		}
	}

	/** Des manches dont la rencontre a disparu faisaient un « résultat » sans équipe ni adversaire. */
	public function test_des_manches_sans_rencontre_ne_font_pas_un_resultat(): void
	{
		$this->match('-1 day', NULL, 2);

		foreach ($this->modeles() as $ou => $modele)
		{
			self::assertSame([], self::ids($modele->get_events('filter', 'matches')), $ou);
		}
	}
}
