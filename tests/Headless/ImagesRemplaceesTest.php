<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

use NF\NeoFrag\Models\File;

/**
 * Retirer l'image d'un palmarès supprimait le palmarès, et une image remplacée était détruite avant même que
 * l'enregistrement n'aboutisse (audit du 2026-12-29).
 */
final class ImagesRemplaceesTest extends HeadlessTestCase
{
	/** Un essai joué avant celui-ci peut avoir fait refuser une écriture exprès : ce souvenir vit le temps d'une requête. */
	protected function setUp(): void
	{
		parent::setUp();
		(new \ReflectionProperty(\NF\NeoFrag\Core\Db::class, '_refus'))->setValue(NULL, FALSE);
	}

	private function fichier(string $nom): int
	{
		return (int) $this->db()->insert('nf_file', ['name' => $nom, 'path' => 'upload/essai-'.$nom]);
	}

	private function existe(int $id): bool
	{
		return !$this->db()->from('nf_file')->where('id', $id)->empty();
	}

	public function test_le_palmares_reste_quand_son_image_part(): void
	{
		$image = $this->fichier('palmares.png');
		$jeu   = (int) $this->db()->insert('nf_games', ['name' => 'essai']);
		$titre = (int) $this->db()->insert('nf_awards', ['game_id' => $jeu, 'image_id' => $image, 'date' => '2026-12-01', 'platform' => 'PC', 'ranking' => 1, 'participants' => 8]);

		\NeoFrag()->model2('file', $image)->delete();

		$ligne = $this->db()->select('award_id', 'image_id')->from('nf_awards')->where('award_id', $titre)->row();
		self::assertIsArray($ligne, 'le palmarès est toujours là');
		self::assertNull($ligne['image_id']);
	}

	public function test_l_ancienne_image_ne_part_qu_avec_la_reponse(): void
	{
		[$remplacee, $gardee] = [$this->fichier('a.png'), $this->fichier('b.png')];

		File::remplacer($remplacee);
		File::remplacer($gardee);
		File::remplacer($gardee, TRUE);

		self::assertTrue($this->existe($remplacee), 'rien ne s’efface avant la réponse');

		File::effacer_remplaces();

		self::assertFalse($this->existe($remplacee));
		self::assertTrue($this->existe($gardee), 'l’enregistrement refusé la garde');
	}

	/** L'équipe, le jeu, le type d'événement, l'article, la catégorie : la base efface ce qui en dépend, pas les fichiers. */
	public function test_ce_que_la_base_efface_en_cascade_rend_ses_images(): void
	{
		\NeoFrag()->{'core_groups'}; // supprimer une équipe retire son groupe ; le démarrage des essais ne charge pas les groupes
		$db       = $this->db();
		$palmares = fn (int $jeu, int $equipe, string $nom): int => (int) $db->insert('nf_awards', ['game_id' => $jeu, 'team_id' => $equipe, 'image_id' => $this->fichier($nom), 'date' => '2026-12-01', 'platform' => 'PC', 'ranking' => 1, 'participants' => 8]);
		$image    = fn (int $titre): int => (int) $db->select('image_id')->from('nf_awards')->where('award_id', $titre)->row();

		// Un palmarès de l'équipe, remporté sur un autre jeu que le sien.
		$jeu    = (int) $db->insert('nf_games', ['name' => 'essai']);
		$autre  = (int) $db->insert('nf_games', ['name' => 'autre']);
		$equipe = (int) $db->insert('nf_teams', ['game_id' => $jeu, 'name' => 'essai']);
		$gagnee = $image($palmares($autre, $equipe, 'equipe.png'));
		$this->modele('teams', 'teams')->delete_team($equipe);
		self::assertFalse($this->existe($gagnee), 'l\'image du palmarès part avec l\'équipe');

		$equipe = (int) $db->insert('nf_teams', ['game_id' => $jeu, 'name' => 'essai']);
		$gagnee = $image($palmares($autre, $equipe, 'jeu.png'));
		$this->modele('games', 'games')->delete_game($jeu);
		self::assertFalse($this->existe($gagnee), 'l\'image du palmarès part avec le jeu de l\'équipe');

		$type      = (int) $db->insert('nf_events_types', ['type' => 1, 'color' => 'primary', 'icon' => 'far fa-calendar']);
		$affiche   = $this->fichier('evenement.png');
		$evenement = (int) $db->insert('nf_events', ['type_id' => $type, 'user_id' => 1, 'date' => '2027-01-01 20:00:00', 'image_id' => $affiche, 'published' => 1]);
		$db->insert('nf_comment', ['user_id' => 1, 'module' => 'events', 'module_id' => $evenement, 'content' => 'essai']);
		$this->modele('events', 'types')->delete($type);
		self::assertFalse($this->existe($affiche), 'l\'affiche part avec le type');
		self::assertTrue($db->from('nf_comment')->where('module', 'events')->where('module_id', $evenement)->empty(), 'et les commentaires aussi');
		self::assertTrue($db->from('nf_events_types')->where('type_id', $type)->empty());

		$une     = $this->fichier('article.png');
		$article = (int) $db->insert('nf_articles', ['category_id' => 1, 'user_id' => 1, 'image_id' => $une]);
		self::assertTrue($this->modele('articles', 'articles')->purge_article($article));
		self::assertFalse($this->existe($une), 'l\'image part avec l\'article purgé');
	}

	public function test_une_image_d_album_refusee_ne_laisse_pas_ses_copies(): void
	{
		$nom    = 'essai-'.bin2hex(random_bytes(6)).'.png';
		$chemin = 'upload/gallery/'.$nom;
		$image  = imagecreatetruecolor(20, 20);
		dir_create('upload/gallery');
		imagepng($image, $chemin);
		$fichier = (int) $this->db()->insert('nf_file', ['name' => $nom, 'path' => $chemin]);

		try
		{
			self::assertFalse($this->modele('gallery', 'gallery')->add_image($fichier, 4294967295, 'essai'), 'aucun album ne porte ce numéro');
			self::assertFileDoesNotExist('upload/gallery/thumbnails/'.$nom);
			self::assertFileDoesNotExist('upload/gallery/originals/'.$nom);
			self::assertSame(1, (int) $this->db()->from('nf_file')->where('name', [$nom, 'essai'])->count());
		}
		finally
		{
			unlink($chemin);
		}
	}

	public function test_l_image_d_une_categorie_du_forum_n_est_pas_orpheline(): void
	{
		$image     = (int) $this->db()->insert('nf_file', ['name' => 'categorie.png', 'path' => 'upload/forum/essai-categorie.png', 'date' => '2026-01-01 00:00:00']);
		$categorie = (int) $this->db()->insert('nf_forum_categories', ['title' => 'essai', 'image_id' => $image]);
		$orpheline = fn (): bool => in_array($image, array_column(nf_fichiers_orphelins('forum', 'nf_forum_attachments', ['nf_forum_categories' => 'image_id']), 'file_id'), TRUE);

		self::assertFalse($orpheline(), 'l\'image d\'une catégorie en service');

		$this->db()->where('category_id', $categorie)->update('nf_forum_categories', ['image_id' => NULL]);
		self::assertTrue($orpheline(), 'plus rien ne la montre');

		$this->db()->where('category_id', $categorie)->update('nf_forum_categories', ['image_id' => $image]);
		$this->modele('forum', 'forum')->delete_category($categorie);
		self::assertFalse($this->existe($image), 'elle part avec sa catégorie');
	}

	private function modele(string $module, string $modele): mixed
	{
		return \NeoFrag()->module($module)->model($modele);
	}

	public function test_un_nom_de_fichier_tres_long_garde_son_extension(): void
	{
		$fichier = File::add('upload/essai-long.pdf', str_repeat('é', 150).'.pdf');

		self::assertInstanceOf(File::class, $fichier);
		$nom = (string) $this->db()->select('name')->from('nf_file')->where('path', 'upload/essai-long.pdf')->row();
		self::assertSame(100, mb_strlen($nom));
		self::assertStringEndsWith('.pdf', $nom);
	}
}
