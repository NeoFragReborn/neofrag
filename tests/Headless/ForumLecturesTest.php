<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

/**
 * Ce qui est lu et ce qui ne l'est pas, sur le forum : l'inscription d'un membre compte comme une lecture, et une mention est
 * lue quand son membre a vu le message. Tout était « non lu », pour toujours (2026-12-30).
 */
final class ForumLecturesTest extends HeadlessTestCase
{
	private mixed $avant = NULL;

	protected function setUp(): void
	{
		parent::setUp();

		$this->avant = \NeoFrag()->user;

		// Sans session en ligne de commande : « voir comme » n'est pas en service.
		\NeoFrag()->session = new class {
			public function __invoke(string ...$cles): null
			{
				return NULL;
			}
		};
	}

	protected function tearDown(): void
	{
		if (self::amorce())
		{
			\NeoFrag()->user = $this->avant;
			unset(\NeoFrag()->session);
		}

		parent::tearDown();
	}

	private function modele(): \NF\Modules\Forum\Models\Forum
	{
		$modele = \NeoFrag()->module('forum')->model();
		self::assertInstanceOf(\NF\Modules\Forum\Models\Forum::class, $modele);

		return $modele;
	}

	/** Un membre inscrit à cette date. */
	private function inscrit(string $date): int
	{
		$id = $this->createUser('lecture');
		$this->db()->where('id', $id)->update('nf_user', ['registration_date' => $date]);

		return $id;
	}

	private function connecter(int $membre): void
	{
		\NeoFrag()->user = \NeoFrag()->model2('user', $membre);
		self::assertNotNull(\NeoFrag()->user(), 'le membre est connecté');
	}

	/** Un sujet, son ouverture et `$reponses` réponses, datés. @return array{int, list<int>} le forum, les messages */
	private function sujet(string $date, int $reponses = 0): array
	{
		$categorie = (int) $this->db()->insert('nf_forum_categories', ['title' => 'Lectures', 'order' => 99]);
		$forum     = (int) $this->db()->insert('nf_forum', ['parent_id' => $categorie, 'is_subforum' => '0', 'title' => 'Lectures', 'description' => '', 'order' => 99]);
		$sujet     = (int) $this->db()->insert('nf_forum_topics', ['forum_id' => $forum, 'title' => 'Un sujet', 'count_messages' => $reponses]);
		$messages  = [];

		for ($i = 0; $i <= $reponses; $i++)
		{
			$messages[] = (int) $this->db()->insert('nf_forum_messages', ['topic_id' => $sujet, 'message' => 'Message '.$i, 'date' => $date]);
		}

		$this->db()->where('topic_id', $sujet)->update('nf_forum_topics', ['message_id' => $messages[0], 'last_message_id' => $reponses ? end($messages) : NULL]);

		return [$forum, $messages];
	}

	public function test_un_nouveau_membre_n_a_pas_tout_le_passe_a_lire(): void
	{
		$forum = static fn (string $date): array => ['forum_id' => 0, 'count_topics' => 1, 'last_message_date' => $date];

		$this->connecter($this->inscrit('2024-06-01 12:00:00'));
		self::assertSame('2024-06-01', date('Y-m-d', $this->modele()->inscrit_le()));
		self::assertFalse($this->modele()->_has_unread($forum('2020-01-01 00:00:00')), 'écrit avant son inscription');
		self::assertTrue($this->modele()->_has_unread($forum('2025-01-01 00:00:00')), 'écrit après');

		// Un autre membre, dans la même requête, garde ses propres lectures.
		$this->connecter($this->inscrit('2019-01-01 12:00:00'));
		self::assertTrue($this->modele()->_has_unread($forum('2020-01-01 00:00:00')));
	}

	public function test_un_visiteur_n_a_rien_de_non_lu(): void
	{
		self::assertSame(0, $this->modele()->inscrit_le());
		self::assertFalse($this->modele()->_has_unread(['forum_id' => 0, 'count_topics' => 1, 'last_message_date' => '2025-01-01 00:00:00']));
	}

	public function test_la_liste_des_sujets_dit_la_meme_chose(): void
	{
		[$ancien] = $this->sujet('2020-01-01 00:00:00');
		[$neuf]   = $this->sujet('2025-01-01 00:00:00');
		$this->connecter($this->inscrit('2024-06-01 12:00:00'));

		self::assertStringContainsString('far fa-comments', $this->modele()->get_topics($ancien)[0]['icon']);
		self::assertStringContainsString('fas fa-comments', $this->modele()->get_topics($neuf)[0]['icon']);
	}

	public function test_une_mention_est_lue_quand_son_membre_voit_le_message(): void
	{
		[, $messages] = $this->sujet('2025-01-01 00:00:00', 2);
		$zoe          = $this->createUser('zoe');
		$paul         = $this->createUser('paul');
		$mention      = fn (int $message, int $membre, ?string $lue = NULL): int => (int) $this->db()->insert('nf_forum_mentions', ['message_id' => $message, 'mentioned_user_id' => $membre, 'read_at' => $lue]);
		$lue          = fn (int $id): ?string => $this->db()->select('read_at')->from('nf_forum_mentions')->where('mention_id', $id)->row();

		$vue      = $mention($messages[1], $zoe);
		$ailleurs = $mention($messages[2], $zoe);
		$de_paul  = $mention($messages[1], $paul);
		$deja     = $mention($messages[0], $zoe, '2025-02-01 10:00:00');

		self::assertSame(0, $this->modele()->mentions_vues($zoe, []), 'une page sans message');
		self::assertSame(0, $this->modele()->mentions_vues(0, $messages), 'personne');
		self::assertSame(1, $this->modele()->mentions_vues($zoe, [$messages[0], (string) $messages[1]]));
		self::assertNotNull($lue($vue));
		self::assertNull($lue($ailleurs), 'celle d\'une autre page attend');
		self::assertNull($lue($de_paul), 'celle d\'un autre membre aussi');
		self::assertSame('2025-02-01 10:00:00', $lue($deja), 'une date de lecture ne bouge plus');
	}

	public function test_le_filtre_des_mentions_prend_les_signes_et_les_accents_au_mot(): void
	{
		[, $messages] = $this->sujet('2025-01-01 00:00:00');
		$h            = bin2hex(random_bytes(3));
		$membres      = [];

		// « é » rangé codé, comme le formulaire l'écrivait, et un homonyme que « _ » ramenait.
		foreach (['accent' => "z{$h}&eacute;ro", 'signe' => "s{$h}_a", 'autre' => "s{$h}xa"] as $cle => $pseudo)
		{
			$membres[$cle] = $this->createUser('filtre');
			$this->db()->where('id', $membres[$cle])->update('nf_user', ['username' => $pseudo]);
			$this->db()->insert('nf_forum_mentions', ['message_id' => $messages[0], 'mentioned_user_id' => $membres[$cle]]);
		}

		$filtre = fn (string $debut, string $statut = ''): array => array_map('intval', array_column($this->modele()->get_all_mentions(['user' => $debut, 'status' => $statut]), 'mentioned_user_id'));

		self::assertSame([$membres['accent']], $filtre("z{$h}é"));
		self::assertSame([$membres['signe']], $filtre("s{$h}_"));
		self::assertSame([], $filtre("s{$h}%"));
		self::assertSame([], $filtre("s{$h}_", 'read'), 'les deux critères comptent ensemble');
		self::assertSame([$membres['signe']], array_map('intval', array_column($this->modele()->search_users_for_autocomplete("s{$h}_"), 'id')));
	}

	public function test_les_listes_d_administration_vont_jusqu_au_bout(): void
	{
		[, $messages] = $this->sujet('2025-01-01 00:00:00');
		$membre       = $this->createUser('longue');
		$avant        = count($this->modele()->get_all_mentions());
		$lignes       = array_fill(0, 501, ['message_id' => $messages[0], 'mentioned_user_id' => $membre]);

		foreach ($lignes as $ligne)
		{
			$this->db()->insert('nf_forum_mentions', $ligne);
		}

		self::assertCount($avant + 501, $this->modele()->get_all_mentions());
	}
}
