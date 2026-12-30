<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

use NF\Modules\Events\Models\Events;

/**
 * « Appliquer à toute la série » n'écrivait plus rien depuis que le texte vit dans `nf_events_lang` : la base refusait la
 * requête entière, et l'écran annonçait la série mise à jour. Et supprimer une séance effaçait l'image de toutes les autres
 * (audit du 2026-12-29).
 */
final class SeriesEvenementsTest extends HeadlessTestCase
{
	private function modele(): Events
	{
		$modele = \NeoFrag()->module('events')->model();
		self::assertInstanceOf(Events::class, $modele);

		return $modele;
	}

	/** Trois séances reliées, qui montrent la même image. @return array{list<int>, int} les séances, l'image */
	private function serie(): array
	{
		$type  = (int) $this->db()->insert('nf_events_types', ['type' => 0, 'color' => 'primary', 'icon' => 'fas fa-star']);
		$image = (int) $this->db()->insert('nf_file', ['name' => 'serie.png', 'path' => 'upload/events/essai-serie.png']);
		$auteur = $this->createUser('auteur');
		$seances = [];

		foreach (['2027-03-01', '2027-03-08', '2027-03-15'] as $jour)
		{
			$seances[] = $id = (int) $this->db()->insert('nf_events', ['user_id' => $auteur, 'type_id' => $type, 'date' => $jour.' 20:00:00', 'image_id' => $image, 'published' => FALSE]);
			$this->modele()->ecrire_texte($id, 'Avant', '', '', '');
		}

		$this->modele()->set_series($seances);

		return [$seances, $image];
	}

	public function test_toute_la_serie_prend_le_texte_et_garde_ses_dates(): void
	{
		[$seances, $image] = $this->serie();

		$touchees = $this->modele()->edit_series($seances[0], ['title' => 'Après', 'description' => 'd', 'private_description' => 'p', 'location' => 'l', 'image_id' => $image, 'published' => TRUE, 'date' => '2030-01-01 00:00:00']);

		self::assertSame(3, $touchees);

		foreach ($seances as $i => $id)
		{
			$ligne = $this->db()->select('date', 'published')->from('nf_events')->where('event_id', $id)->row();
			self::assertSame(['2027-03-01', '2027-03-08', '2027-03-15'][$i].' 20:00:00', $ligne['date']);
			self::assertSame('1', (string) (int) $ligne['published']);
			self::assertSame('Après', $this->modele()->texte_dans($id, (string) \NeoFrag()->config->lang->info()->name)['title'] ?? NULL);
		}
	}

	public function test_l_image_commune_part_avec_la_derniere_seance(): void
	{
		[$seances, $image] = $this->serie();
		$la = fn (): bool => !$this->db()->from('nf_file')->where('id', $image)->empty();

		self::assertTrue($this->modele()->image_partagee($seances[0], $image));
		self::assertTrue($this->modele()->delete($seances[0]));
		self::assertTrue($la(), 'les autres séances la montrent encore');

		self::assertTrue($this->modele()->delete($seances[1]));
		self::assertFalse($this->modele()->image_partagee($seances[2], $image));
		self::assertTrue($this->modele()->delete($seances[2]));
		self::assertFalse($la(), 'plus personne ne la montre');
	}

	public function test_retirer_l_image_d_un_evenement_s_enregistre(): void
	{
		[$seances, $image] = $this->serie();
		$type = (int) $this->db()->select('type_id')->from('nf_events')->where('event_id', $seances[0])->row();

		$this->modele()->edit($seances[0], 'Sans image', $type, '2027-03-01 20:00:00', '', '', '', '', 0, TRUE);

		self::assertEmpty($this->db()->select('image_id')->from('nf_events')->where('event_id', $seances[0])->row());
		self::assertSame($image, (int) $this->db()->select('image_id')->from('nf_events')->where('event_id', $seances[1])->row());
	}
}
