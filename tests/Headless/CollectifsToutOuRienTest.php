<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

use NF\Modules\Collectives\Models\Collectives;
use NF\NeoFrag\Erreur_SQL;

/**
 * Un collectif naît avec ses rôles, sa section et son chef, ou ne naît pas ; et chacun garde les siens : créer le second
 * donnait à TOUS les collectifs les rôles et la section du dernier (audit du 2026-12-29).
 */
final class CollectifsToutOuRienTest extends HeadlessTestCase
{
	private function modele(): Collectives
	{
		$modele = \NeoFrag()->module('collectives')->model();
		self::assertInstanceOf(Collectives::class, $modele);

		return $modele;
	}

	/** @return array{int, int, int} rôle, rôle de modération, section */
	private function liens(int $collectif): array
	{
		$c = $this->modele()->un($collectif);
		self::assertNotNull($c);

		return [(int) $c['role_id'], (int) $c['role_moderation_id'], (int) $c['category_id']];
	}

	public function test_un_second_collectif_ne_prend_pas_les_liens_du_premier(): void
	{
		$premier = $this->modele()->creer('Premier', '', $this->createUser('chef'), FALSE);
		$avant   = $this->liens($premier);
		$second  = $this->modele()->creer('Second', '', $this->createUser('chef'), FALSE);

		self::assertSame($avant, $this->liens($premier), 'le premier garde ses rôles et sa section');

		foreach ($this->liens($second) as $i => $lien)
		{
			self::assertGreaterThan(0, $lien);
			self::assertNotSame($avant[$i], $lien, 'le second a les siens');
		}
	}

	public function test_un_collectif_refuse_ne_laisse_ni_role_ni_section(): void
	{
		$compter = fn (): array => array_map(fn (string $table): int => (int) $this->db()->from($table)->count(), ['nf_collectives', 'nf_roles', 'nf_forum_categories', 'nf_forum']);
		$avant   = $compter();
		$levee   = FALSE;

		try
		{
			// Le chef n'existe pas : la dernière écriture est refusée, après les rôles et la section.
			@$this->modele()->creer('Refusé', '', 999999999, FALSE);
		}
		catch (Erreur_SQL)
		{
			$levee = TRUE;
		}

		self::assertTrue($levee);
		self::assertSame($avant, $compter());
	}
}
