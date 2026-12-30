<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

/**
 * Une liste coûte le même nombre de requêtes qu'elle montre deux éléments ou vingt, et dit la même chose qu'élément par
 * élément (audit du 2026-12-29 : une page de mille lignes en demandait jusqu'à mille huit cents).
 */
final class VitesseTest extends HeadlessTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		// Il n'y a pas de page ici : le lien d'un membre et la barre de réactions y ajoutent pourtant leurs scripts.
		\NeoFrag()->output = new class (\NeoFrag()->array) {
			public function __construct(public readonly object $data) {}

			public function theme(): null
			{
				return NULL;
			}
		};
	}

	protected function tearDown(): void
	{
		if (self::amorce())
		{
			unset(\NeoFrag()->output);
			$this->masquer(NULL);
		}

		parent::tearDown();
	}

	/** Ce que ce geste demande à la base. */
	private function requetes(callable $geste): int
	{
		$compteur = fn (): int => (int) array_sum(array_column(
			$this->db()->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select', 'Com_insert', 'Com_replace', 'Com_update', 'Com_delete')")->get(), 'Value'));
		$avant    = $compteur();
		$geste();

		return $compteur() - $avant;
	}

	/** Ce membre est sous shadow ban ; NULL : la liste se relit. */
	private function masquer(?int $membre): void
	{
		(new \ReflectionProperty(\NF\NeoFrag\Libraries\Moderation::class, '_sous_shadow_ban'))->setValue(NULL, $membre ? [$membre] : NULL);
	}

	/** @return list<int> */
	private function membres(int $combien): array
	{
		return array_map(fn (int $i): int => $this->createUser('vitesse'.$i), range(1, $combien));
	}

	private function forum(): \NF\Modules\Forum\Models\Forum
	{
		$modele = \NeoFrag()->module('forum')->model();
		self::assertInstanceOf(\NF\Modules\Forum\Models\Forum::class, $modele);

		return $modele;
	}

	/** @return array{int, int} un forum et son sujet, sans message */
	private function sujet(): array
	{
		$categorie = (int) $this->db()->insert('nf_forum_categories', ['title' => 'Vitesse', 'order' => 99]);
		$forum     = (int) $this->db()->insert('nf_forum', ['parent_id' => $categorie, 'is_subforum' => '0', 'title' => 'Vitesse', 'description' => '', 'order' => 99]);

		return [$forum, (int) $this->db()->insert('nf_forum_topics', ['forum_id' => $forum, 'title' => 'Un sujet'])];
	}

	public function test_plusieurs_lignes_s_ecrivent_ensemble(): void
	{
		$noms     = ['Une', 'l’autre'];
		$requetes = $this->requetes(fn () => $this->db()->insert('nf_forum_identities', array_map(static fn (string $nom): array => ['provider' => 'vitesse', 'external_id' => $nom, 'username' => $nom], $noms)));

		self::assertSame(1, $requetes);
		self::assertSame($noms, array_values($this->db()->select('username')->from('nf_forum_identities')->where('provider', 'vitesse')->order_by('identity_id')->get()));
	}

	public function test_la_base_decoupe_une_liste_et_la_compte(): void
	{
		$membres = $this->membres(25);
		$requete = fn () => $this->db()->db()->select('id')->from('nf_user')->where('id', $membres)->order_by('id');
		$page    = static fn (string $page) => \NeoFrag()->pagination(NULL, '', 10);

		foreach (['' => [0, 10], 'page/2' => [10, 10], 'page/3' => [20, 5], 'all' => [0, 25]] as $adresse => [$debut, $nombre])
		{
			$pagination = $page($adresse);
			self::assertSame(array_slice($membres, $debut, $nombre), array_map(static fn (array $l): int => (int) $l['id'], $pagination->get_requete($requete(), $adresse)), "« {$adresse} »");
			self::assertSame(25, $pagination->count(), 'le total est celui de la liste, pas de la page');
		}

		self::assertSame([], $page('page/2')->get_requete($requete()->where('username', ''), 'page/2'), 'une liste vide se dit vide à toute page');
	}

	public function test_un_fil_dit_a_qui_l_on_repond_sans_lire_les_autres_pages(): void
	{
		[$forum, $sujet] = $this->sujet();
		$auteurs         = $this->membres(20);
		$pseudos         = array_column($this->db()->select('id', 'username')->from('nf_user')->where('id', $auteurs)->get(), 'username', 'id');
		$messages        = [];

		foreach ($auteurs as $i => $auteur)
		{
			$messages[] = (int) $this->db()->insert('nf_forum_messages', ['topic_id' => $sujet, 'user_id' => $auteur, 'message' => "<p>Texte<br />{$i}</p>"] + ($i ? ['parent_id' => $messages[$i - 1]] : []));
		}

		$fil = $this->forum()->get_fil($sujet);
		self::assertSame($messages, array_map('intval', array_column($fil, 'message_id')));
		self::assertArrayNotHasKey('message', $fil[0], 'le fil ne porte pas les textes');

		$page = NULL;
		$cout = function (int $nombre) use ($sujet, $fil, &$page): int {
			return $this->requetes(function () use ($sujet, $fil, $nombre, &$page): void {
				$page = $this->forum()->lire_messages($sujet, array_slice($fil, 1, $nombre));
			});
		};
		self::assertSame($cout(2), $cout(15), 'quinze messages coûtent autant que deux');
		self::assertCount(15, $page);
		self::assertSame('<p>Texte<br />1</p>', $page[0]['message']);
		self::assertSame($pseudos[$auteurs[0]], $page[0]['parent_username'], 'le message cité est sur une autre page');
		self::assertSame('Texte 0', $page[0]['parent_excerpt']);

		// Un message cité supprimé, et la même lecture que l'administration, qui prend tout.
		$this->db()->where('message_id', $messages[3])->update('nf_forum_messages', 'message = NULL');
		$tout = $this->forum()->get_messages($sujet, $forum);
		self::assertCount(20, $tout);
		self::assertNull($tout[3]['message']);
		self::assertSame(['', $pseudos[$auteurs[3]]], [$tout[4]['parent_excerpt'], $tout[4]['parent_username']]);
		self::assertSame([], $this->forum()->lire_messages($sujet, []));
	}

	public function test_un_forum_entierement_lu_se_marque_une_seule_fois(): void
	{
		[$forum, $sujet] = $this->sujet();
		$autre           = (int) $this->db()->insert('nf_forum_topics', ['forum_id' => $forum, 'title' => 'Un autre']);
		$membre          = $this->createUser('lecteur');
		$this->db()->where('id', $membre)->update('nf_user', ['registration_date' => '2020-01-01 00:00:00']);

		foreach ([$sujet, $autre] as $id)
		{
			$message = (int) $this->db()->insert('nf_forum_messages', ['topic_id' => $id, 'message' => 'x', 'date' => '2025-01-01 00:00:00']);
			$this->db()->where('topic_id', $id)->update('nf_forum_topics', ['message_id' => $message]);
		}

		$avant             = \NeoFrag()->user;
		\NeoFrag()->user   = \NeoFrag()->module('user')->model2('user', $membre);
		$marques           = fn (): int => (int) $this->db()->from('nf_forum_topics_read')->where('user_id', $membre)->count();
		$forum_lu          = fn (): bool => (bool) $this->db()->select('forum_id')->from('nf_forum_read')->where('user_id', $membre)->where('forum_id', $forum)->get();
		$lire              = fn (int $id) => $this->db()->insert('nf_forum_topics_read', ['topic_id' => $id, 'user_id' => $membre, 'date' => '2025-02-01 00:00:00']);

		try
		{
			$lire($sujet);
			$this->forum()->marquer_lu_si_tout_lu($forum);
			self::assertFalse($forum_lu(), 'l’autre sujet attend toujours');
			self::assertSame(1, $marques());

			$lire($autre);
			$this->forum()->marquer_lu_si_tout_lu($forum);
			self::assertTrue($forum_lu());
			self::assertSame(0, $marques(), 'une marque pour le forum remplace celles des sujets');
		}
		finally
		{
			\NeoFrag()->user = $avant;
		}
	}

	public function test_un_message_dans_un_sujet_cache_ne_laisse_pas_le_forum_non_lu(): void
	{
		[$forum, $sujet]      = $this->sujet();
		[$membre, $masque, $autre] = $this->membres(3);
		$this->db()->where('id', $membre)->update('nf_user', ['registration_date' => '2020-01-01 00:00:00']);
		$ouverture = (int) $this->db()->insert('nf_forum_messages', ['topic_id' => $sujet, 'user_id' => $masque, 'message' => 'x', 'date' => '2025-01-01 00:00:00']);
		$reponse   = (int) $this->db()->insert('nf_forum_messages', ['topic_id' => $sujet, 'user_id' => $autre, 'message' => 'x', 'date' => '2025-01-02 00:00:00']);
		$this->db()->where('topic_id', $sujet)->update('nf_forum_topics', ['message_id' => $ouverture, 'last_message_id' => $reponse]);
		$this->db()->where('forum_id', $forum)->update('nf_forum', ['count_topics' => 1, 'count_messages' => 1, 'last_message_id' => $reponse]);
		$lu = fn (): bool => (bool) $this->db()->select('forum_id')->from('nf_forum_read')->where('user_id', $membre)->where('forum_id', $forum)->get();

		$avant           = \NeoFrag()->user;
		\NeoFrag()->user = \NeoFrag()->module('user')->model2('user', $membre);

		try
		{
			$this->forum()->marquer_lu_si_tout_lu($forum);
			self::assertFalse($lu(), 'le sujet se voit et n’a pas été lu');

			$this->masquer($masque);
			$this->forum()->marquer_lu_si_tout_lu($forum);
			self::assertTrue($lu(), 'plus rien à lire pour ce membre');
		}
		finally
		{
			\NeoFrag()->user = $avant;
		}
	}

	public function test_les_comptes_supprimes_viennent_apres_les_membres_d_un_salon(): void
	{
		$membres = $this->membres(5);
		$salon   = (int) $this->db()->insert('nf_talks', ['name' => 'Vitesse', 'type' => 'public']);

		foreach ($membres as $membre)
		{
			$this->db()->insert('nf_talks_participants', ['talk_id' => $salon, 'user_id' => $membre]);
		}

		$this->db()->where('id', array_slice($membres, 0, 3))->update('nf_user', ['deleted' => '1']);
		$modele = \NeoFrag()->module('talks')->model();
		self::assertInstanceOf(\NF\Modules\Talks\Models\Talks::class, $modele);
		self::assertSame(array_slice($membres, 3), array_map('intval', array_column($modele->get_participants($salon, FALSE, 2), 'user_id')));
		self::assertCount(5, $modele->get_participants($salon));
		self::assertSame(5, $modele->count_participants($salon));
	}

	public function test_des_reactions_et_des_commentaires_se_comptent_ensemble(): void
	{
		$reactions = \NeoFrag()->module('reactions');
		$comments  = \NeoFrag()->module('comments');
		$membres   = $this->membres(3);
		$base      = 900000000;

		foreach ($membres as $i => $membre)
		{
			$this->db()->insert('nf_reactions', ['user_id' => $membre, 'content_type' => 'comment', 'content_id' => $base + $i % 2, 'reaction' => $i ? 'love' : 'haha']);
			$this->db()->insert('nf_comment', ['user_id' => $membre, 'module' => 'vitesse', 'module_id' => $base + $i % 2, 'content' => 'x'] + ($i === 2 ? ['deleted_at' => '2025-01-01 00:00:00'] : []));
		}

		$ids = range($base, $base + 9);
		$reactions->bar('comment', 1); // les contenus qui acceptent une réaction se lisent une fois
		self::assertSame(1, $this->requetes(fn () => $reactions->precharger('comment', $ids)));
		self::assertSame(1, $this->requetes(fn () => $comments->precharger('vitesse', $ids)));
		self::assertSame(0, $this->requetes(static fn () => array_map(static fn (int $id) => [$comments->count('vitesse', $id), (string) $reactions->bar('comment', $id)], $ids)), 'plus rien à demander ensuite');

		foreach ($ids as $id)
		{
			self::assertSame($comments->model()->count_live('vitesse', $id), $comments->count('vitesse', $id));
			self::assertSame($reactions->count('comment', $id), array_sum(self::lue($reactions, $id)), "contenu {$id}");
		}
	}

	/** @return array<string, int> */
	private static function lue(object $reactions, int $id): array
	{
		return (new \ReflectionProperty($reactions, '_lues'))->getValue()['comment'][$id][0];
	}

	public function test_les_membres_d_une_liste_se_lisent_ensemble(): void
	{
		$membres = $this->membres(12);
		$this->db()->insert('nf_user_profile', ['id' => $membres[0], 'first_name' => 'Zoé'] + array_fill_keys(['last_name', 'signature', 'country', 'location', 'quote', 'website', 'linkedin', 'github', 'instagram', 'twitch'], ''));
		$modele  = static fn (int $id = 0) => \NeoFrag()->module('user')->model2('user', ...($id ? [$id] : []));
		$cout    = $this->requetes(static fn () => $modele()->precharger($membres));

		self::assertLessThanOrEqual(4, $cout);
		self::assertSame(0, $this->requetes(static fn () => array_map(static fn (int $id): string => $modele($id)->username.$modele($id)->avatar(), $membres)), 'pseudos, profils et photos sont déjà là');
		self::assertSame('Zoé', $modele($membres[0])->profile()->first_name);
		self::assertNull($modele($membres[1])->profile()(), 'sans fiche : une fiche vide, comme avant');
		self::assertSame(0, $this->requetes(static fn () => $modele()->precharger([$membres[0]])), 'une seconde fois ne relit rien');
	}

	public function test_les_droits_lus_ensemble_sont_les_memes(): void
	{
		$membres = $this->membres(3);
		$role    = (int) $this->db()->insert('nf_roles', ['name' => 'vitesse', 'title' => 'Vitesse']);
		$this->db()->insert('nf_role_permissions', ['role_id' => $role, 'permission' => 'news.add_news', 'scope_id' => 0]);
		$this->db()->insert('nf_users_roles', ['user_id' => $membres[1], 'role_id' => $role]);
		$this->db()->where('id', $membres[2])->update('nf_user', ['admin' => '1']);

		$access = \NeoFrag()->access;
		$droits = static fn (): array => array_map(static fn (int $id): bool => $access->can('news.add_news', 0, $id), $membres);

		$access->reload();
		$un_par_un = $droits();
		$access->reload();
		$access->precharger($membres);
		self::assertSame(0, $this->requetes(static fn () => $droits()));
		self::assertSame($un_par_un, $droits());
		self::assertSame([FALSE, TRUE, TRUE], $un_par_un);
		$access->reload();
	}

	public function test_les_groupes_de_tous_les_membres_se_lisent_ensemble(): void
	{
		$membres = $this->membres(12);
		$this->db()->where('id', $membres[1])->update('nf_user', ['admin' => '1']);
		$groupes = new \NF\NeoFrag\Core\Groups;
		$groupes();
		self::assertSame(0, $this->requetes(static fn () => array_map(static fn (int $id) => $groupes($id), $membres)), 'le bot Discord les demande membre par membre');
		self::assertContains('admins', $groupes($membres[1]));
		self::assertNotContains('admins', $groupes($membres[0]));
		self::assertContains('members', $groupes($membres[0]));
	}

	public function test_une_mention_ne_lit_que_son_membre(): void
	{
		$membre = $this->createUser('Mention');
		$pseudo = (string) $this->db()->select('username')->from('nf_user')->where('id', $membre)->row();

		self::assertStringContainsString('/user/'.$membre.'/', strtolink("Salut @{$pseudo} !"));
		self::assertSame('Salut @'.strtolower($pseudo).' !', strtolink('Salut @'.strtolower($pseudo).' !'), 'un pseudo se cite à la lettre près');
		self::assertSame('Écris à @personne-'.$membre, strtolink('Écris à @personne-'.$membre));
		self::assertSame(0, $this->requetes(static fn () => strtolink("Encore @{$pseudo}")), 'déjà rencontré');
	}

	public function test_un_menu_sait_si_une_page_est_servie_sans_la_lire(): void
	{
		$modele = \NeoFrag()->module('pages')->model();
		self::assertInstanceOf(\NF\Modules\Pages\Models\Pages::class, $modele);
		$h      = bin2hex(random_bytes(3));

		foreach (['parue' => ['1', '2020-01-01', TRUE], 'brouillon' => ['0', '2020-01-01', TRUE], 'programmee' => ['1', '2037-01-01', TRUE], 'sans-texte' => ['1', '2020-01-01', FALSE]] as $nom => [$publiee, $date, $ecrite])
		{
			$id = (int) $this->db()->insert('nf_pages', ['name' => "{$nom}-{$h}", 'published' => $publiee, 'date' => $date]);

			if ($ecrite)
			{
				$this->db()->insert('nf_pages_lang', ['page_id' => $id, 'lang' => 'fr', 'title' => $nom, 'subtitle' => '', 'content' => 'x']);
				$this->db()->insert('nf_pages_lang', ['page_id' => $id, 'lang' => 'en', 'title' => $nom, 'subtitle' => '', 'content' => 'x']);
			}
		}

		foreach (['parue' => TRUE, 'brouillon' => FALSE, 'programmee' => FALSE, 'sans-texte' => FALSE, 'inconnue' => FALSE] as $nom => $servie)
		{
			self::assertSame($servie, $modele->est_servie("{$nom}-{$h}"), $nom);
			self::assertSame($servie, (bool) $modele->page_publique("{$nom}-{$h}"), $nom.' : la page répond pareil');
		}
	}

	public function test_le_rang_du_collectif_se_juge_sans_relire(): void
	{
		$au_dessus = [\NF\Modules\Collectives\Models\Collectives::class, 'au_dessus'];

		foreach ([
			['chef', 'admin', FALSE, TRUE], ['admin', 'moderateur', FALSE, TRUE], ['admin', 'admin', FALSE, FALSE], ['moderateur', 'membre', FALSE, FALSE],
			['admin', 'chef', FALSE, FALSE], [NULL, 'membre', FALSE, FALSE], [NULL, 'admin', TRUE, TRUE], [NULL, 'chef', TRUE, FALSE], ['chef', NULL, TRUE, FALSE],
		] as [$rang, $cible, $gestionnaire, $attendu])
		{
			self::assertSame($attendu, $au_dessus($rang, $cible, $gestionnaire), ($rang ?? 'personne').' sur '.($cible ?? 'personne'));
		}
	}

	public function test_les_inscrits_de_plusieurs_evenements_se_comptent_ensemble(): void
	{
		$type    = (int) $this->db()->insert('nf_events_types', ['type' => 0, 'color' => 'primary', 'icon' => 'fas fa-star']);
		$membres = $this->membres(3);
		$ids     = [];

		foreach ([0, 1, 3] as $inscrits)
		{
			$ids[] = $id = (int) $this->db()->insert('nf_events', ['type_id' => $type, 'user_id' => $membres[0], 'date' => '2025-01-01 20:00:00', 'published' => '1']);

			foreach (array_slice($membres, 0, $inscrits) as $i => $membre)
			{
				$this->db()->insert('nf_events_participants', ['event_id' => $id, 'user_id' => $membre, 'status' => $i ? '2' : '1']);
			}
		}

		$modele = \NeoFrag()->module('events')->model('participants');
		$seuls  = array_map(static fn (int $id) => $modele->count_participants($id), $ids);
		self::assertSame(['0', '1', '1 / 3'], $seuls);
		self::assertSame(1, $this->requetes(static fn () => $modele->precharger($ids)));
		self::assertSame($seuls, array_map(static fn (int $id) => $modele->count_participants($id), $ids));
		self::assertSame(0, $this->requetes(static fn () => array_map(static fn (int $id) => $modele->count_participants($id), $ids)));
	}
}
