<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\TestCase;
use NF\Modules\Gamification\Gamification;
use NF\NeoFrag\Traits\Publishable_Content;

/**
 * Ce qui rapporte des points ne paie qu'une fois, même demandé dix fois en même temps.
 *
 * Le plafond du jour se lisait sans verrou, une réaction retirée puis remise payait à chaque fois, et deux passages
 * annonçaient la même parution (audit du 2026-12-29). Une base factice note l'ordre des requêtes et répond ce qu'on lui
 * dit ; la vraie base est éprouvée par tests/Headless/GamificationModelTest.
 */
final class GainsDePointsTest extends TestCase
{
	private function gamification(JournalDeBase $db): Gamification
	{
		$g = (new \ReflectionClass(Gamification::class))->newInstanceWithoutConstructor();
		$g->db     = $db; // propriétés dynamiques : `$this->db` et `$this->config` ne passent plus par le cœur
		$g->config = new class {
			public function __get(string $cle): bool
			{
				return FALSE;
			}
		};

		return $g;
	}

	public function test_le_membre_est_verrouille_avant_de_relire_ses_gains(): void
	{
		$db = new JournalDeBase(['nf_points_log' => 0, 'nf_user' => 7]);

		self::assertSame(5, $this->gamification($db)->earn(7, 'login', 'Connexion quotidienne'));
		self::assertSame(['lit nf_points_log', 'ouvre', 'verrouille nf_user', 'lit nf_points_log', 'crédite', 'insère nf_points_log', 'lit nf_user_points', 'valide'], $db->journal);
	}

	public function test_au_plafond_rien_n_est_verrouille(): void
	{
		$db = new JournalDeBase(['nf_points_log' => 5, 'nf_user' => 7]);

		self::assertSame(0, $this->gamification($db)->earn(7, 'login'));
		self::assertSame(['lit nf_points_log'], $db->journal, 'la page suivante du jour ne bloque personne');
	}

	public function test_un_motif_deja_paye_ne_paie_plus_seulement_si_on_le_demande(): void
	{
		// La base répond « il y a une ligne » : pour la recherche du motif, déjà payé ; pour la somme du jour, un point.
		$db = new JournalDeBase(['nf_points_log' => 1, 'nf_user' => 7]);
		self::assertSame(0, $this->gamification($db)->earn(7, 'reaction_received', 'nf_comment:12:3', TRUE));
		self::assertNotContains('crédite', $db->journal);

		$db = new JournalDeBase(['nf_points_log' => 1, 'nf_user' => 7]);
		self::assertSame(5, $this->gamification($db)->earn(7, 'comment'), 'un commentaire de plus paie toujours');
	}

	public function test_un_membre_disparu_ne_recoit_rien(): void
	{
		$db = new JournalDeBase(['nf_points_log' => 0, 'nf_user' => []]);

		self::assertSame(0, $this->gamification($db)->earn(7, 'news'));
		self::assertNotContains('crédite', $db->journal);
		self::assertSame('valide', end($db->journal), 'la transaction est refermée');
	}

	public function test_deux_passages_n_annoncent_qu_une_fois(): void
	{
		$premier = $this->parution(1);
		self::assertTrue($premier->announce(12));
		self::assertSame(['news.published'], $premier->events->emis);
		self::assertSame(['news_id' => 12, 'announced_at' => NULL], $premier->db->conditions, 'la base ne marque que ce qui ne l\'est pas');

		$second = $this->parution(0); // l'autre passage a marqué la ligne entre la lecture et l'écriture
		self::assertFalse($second->announce(12));
		self::assertSame([], $second->events->emis);
	}

	private function parution(int $lignes): Parution
	{
		$ligne = ['user_id' => 3, 'category_id' => 1, 'date' => '2026-01-01 00:00:00', 'published' => '1', 'announced_at' => NULL, 'title' => 'Titre'];

		return new Parution(new JournalDeBase(['nf_news t' => $ligne], $lignes));
	}
}

/** Un modèle de contenu réduit à ce que le trait lui demande. */
final class Parution
{
	use Publishable_Content;

	public object $config;

	/** @var object{emis: list<string>} */
	public object $events;

	public function __construct(public JournalDeBase $db)
	{
		$this->config = new class {
			public object $lang;

			public function __construct()
			{
				$this->lang = new class {
					public function info(): object
					{
						return (object) ['name' => 'fr'];
					}
				};
			}
		};
		$this->events = new class {
			/** @var list<string> */
			public array $emis = [];

			public function fire(string $evenement, mixed ...$arguments): void
			{
				$this->emis[] = $evenement;
			}
		};
	}

	protected function publishable_config(): array
	{
		return ['table' => 'nf_news', 'id' => 'news_id', 'lang_table' => 'nf_news_lang', 'type' => 'news', 'url_prefix' => 'news', 'notif_message' => '%s'];
	}

	public function module(string $nom): null
	{
		return NULL;
	}

	public function lang(string $texte, mixed ...$arguments): string
	{
		return $texte;
	}
}

/** Une base factice : elle note ce qui part, dans l'ordre, et répond selon la table lue. */
final class JournalDeBase
{
	/** @var list<string> */
	public array $journal = [];

	/** @var array<string, mixed> */
	public array $conditions = [];

	private string $table = '';

	private bool $verrou = FALSE;

	/** @param array<string, mixed> $reponses */
	public function __construct(private array $reponses, private int $lignes = 1)
	{
	}

	public function select(string ...$colonnes): self
	{
		return $this;
	}

	public function from(string $table): self
	{
		$this->table      = $table;
		$this->conditions = [];

		return $this;
	}

	public function join(string $table, string $sur): self
	{
		return $this;
	}

	public function join_lang(string $table, string $cle, string $parent, ?string $langue = NULL, string $type = ''): self
	{
		return $this;
	}

	public function where(string $nom, mixed $valeur = NULL): self
	{
		$this->conditions[$nom] = $valeur;

		return $this;
	}

	public function for_update(): self
	{
		$this->verrou = TRUE;

		return $this;
	}

	public function row(): mixed
	{
		$this->journal[]  = ($this->verrou ? 'verrouille ' : 'lit ').$this->table;
		$this->verrou     = FALSE;
		$this->conditions = [];

		return $this->reponses[$this->table] ?? 0;
	}

	public function empty(): bool
	{
		return !$this->row();
	}

	public function update(string $table, mixed $donnees): int
	{
		$this->journal[] = 'modifie '.$table;

		return $this->lignes;
	}

	/** @param array<string, mixed> $donnees */
	public function insert(string $table, array $donnees): int
	{
		$this->journal[] = 'insère '.$table;

		return 1;
	}

	public function execute(string $requete): self
	{
		$this->journal[] = 'crédite';

		return $this;
	}

	public function transaction(): self
	{
		$this->journal[] = 'ouvre';

		return $this;
	}

	public function commit(): self
	{
		$this->journal[] = 'valide';

		return $this;
	}

	public function rollback(): self
	{
		$this->journal[] = 'annule';

		return $this;
	}
}
