<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

/**
 * Qui lit quoi, demandé aux vrais modèles : les salons de la messagerie, et ce qu'un VISITEUR peut lire — seul critère de
 * ce qui s'annonce hors du site. Le salon Discord relié recevait le titre des sujets réservés (2026-12-29).
 */
final class OuvertureTest extends HeadlessTestCase
{
	private function talks(): \NF\Modules\Talks\Models\Talks
	{
		$modele = \NeoFrag()->module('talks')->model('talks');
		self::assertInstanceOf(\NF\Modules\Talks\Models\Talks::class, $modele);

		return $modele;
	}

	private function forum(): \NF\Modules\Forum\Models\Forum
	{
		$modele = \NeoFrag()->module('forum')->model('forum');
		self::assertInstanceOf(\NF\Modules\Forum\Models\Forum::class, $modele);

		return $modele;
	}

	private function role(string $nom): int
	{
		return (int) $this->db()->select('role_id')->from('nf_roles')->where('name', $nom)->row();
	}

	private function droit(string $role, string $droit, int $portee, string $valeur): void
	{
		$this->db()->insert('nf_role_permissions', ['role_id' => $this->role($role), 'permission' => $droit, 'scope_id' => $portee, 'authorized' => $valeur]);
		\NeoFrag()->access->reload();
	}

	/** @return list<int> */
	private function salons(int $membre, bool $admin = FALSE): array
	{
		return array_map(static fn (array $t): int => (int) $t['talk_id'], $this->talks()->get_public_channels($membre, $admin));
	}

	public function test_un_salon_public_suit_l_audience_et_le_droit_lire(): void
	{
		$membre = $this->createUser('salon');
		$admin  = $this->createUser('chef');
		$this->db()->where('id', $admin)->update('nf_user', ['admin' => '1']);
		$tous   = (int) $this->db()->insert('nf_talks', ['name' => 'Essai tous', 'type' => 'public', 'audience' => 'all']);
		$equipe = (int) $this->db()->insert('nf_talks', ['name' => 'Essai équipe', 'type' => 'public', 'audience' => 'staff']);

		self::assertContains($tous, $this->salons($membre));
		self::assertNotContains($equipe, $this->salons($membre));
		self::assertNotContains($equipe, $this->salons($membre, TRUE), 'demander en administrateur ne suffit pas à l\'être');
		self::assertContains($equipe, $this->salons($admin, TRUE));

		$this->droit('member', 'talks.read', $tous, 'never');
		self::assertNotContains($tous, $this->salons($membre));
	}

	public function test_on_rejoint_un_salon_qu_on_avait_quitte_des_yeux(): void
	{
		$membre = $this->createUser('retour');
		$salon  = (int) $this->db()->insert('nf_talks', ['name' => 'Essai retour', 'type' => 'public', 'audience' => 'all']);
		$modele = $this->talks();

		$modele->add_participant($salon, $membre);
		self::assertSame('member', $modele->is_participant($salon, $membre));

		// Archivé, il reste le sien.
		$modele->archive_for_user($salon, $membre);
		self::assertSame('member', $modele->is_participant($salon, $membre));

		// Supprimé pour lui, il n'en est plus ; le rejoindre le fait revenir, sans doublon.
		$modele->delete_for_user($salon, $membre);
		self::assertFalse($modele->is_participant($salon, $membre));
		$modele->add_participant($salon, $membre);
		self::assertSame('member', $modele->is_participant($salon, $membre));
		self::assertCount(1, (array) $this->db()->select('user_id')->from('nf_talks_participants')->where('talk_id', $salon)->where('deleted_at', NULL)->where('archived_at', NULL)->get());
	}

	public function test_seul_ce_qu_un_visiteur_lit_s_annonce_hors_du_site(): void
	{
		$categorie = (int) $this->db()->insert('nf_forum_categories', ['title' => 'Essai ouverture']);
		$forum     = (int) $this->db()->insert('nf_forum', ['parent_id' => $categorie, 'is_subforum' => '0', 'title' => 'Essai']);
		$sous      = (int) $this->db()->insert('nf_forum', ['parent_id' => $forum, 'is_subforum' => '1', 'title' => 'Essai sous-forum']);

		$this->droit('visitor', 'forum.category_read', $categorie, 'allow');
		self::assertTrue($this->forum()->ouvert_aux_visiteurs($forum));
		self::assertTrue($this->forum()->ouvert_aux_visiteurs($sous));

		$this->db()->where('category_id', $categorie)->update('nf_forum_categories', ['vip_only' => 1]);
		self::assertFalse($this->forum()->ouvert_aux_visiteurs($sous), 'réservée aux VIP');
		$this->db()->where('category_id', $categorie)->update('nf_forum_categories', ['vip_only' => 0]);

		$this->db()->where('role_id', $this->role('visitor'))->where('permission', 'forum.category_read')->where('scope_id', $categorie)->update('nf_role_permissions', ['authorized' => 'never']);
		\NeoFrag()->access->reload();
		self::assertFalse($this->forum()->ouvert_aux_visiteurs($sous), 'fermée aux visiteurs');
	}

	/** La question posée « en visiteur » ne prend pas les droits du membre connecté, même administrateur. */
	public function test_en_visiteur_oublie_le_membre_connecte(): void
	{
		$admin = $this->createUser('connecte');
		$this->db()->where('id', $admin)->update('nf_user', ['admin' => '1']);
		$avant  = \NeoFrag()->user;
		$access = \NeoFrag()->access;

		// Sans session en ligne de commande : « voir comme » n'est pas en service.
		\NeoFrag()->session = new class {
			public function __invoke(string ...$cles): null
			{
				return NULL;
			}
		};

		try
		{
			\NeoFrag()->user = \NeoFrag()->model2('user', $admin);

			self::assertTrue($access->effective_admin());
			self::assertTrue($access->can('essai.rien'));
			self::assertFalse($access->en_visiteur(static fn (): bool => $access->effective_admin()));
			self::assertFalse($access->en_visiteur(static fn (): bool => $access->can('essai.rien')));
			self::assertTrue($access->can('essai.rien'), 'et la parenthèse se referme');
		}
		finally
		{
			\NeoFrag()->user = $avant;
		}
	}
}
