<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

/**
 * La mise à jour qui donne à chaque ancienne adhésion payée la période qu'elle couvre : un remboursement ne reprend que ce
 * qui en reste. Les requêtes viennent du fichier livré, sans l'ajout des colonnes.
 */
final class AdhesionsAnciennesTest extends HeadlessTestCase
{
	private int $membre;

	protected function setUp(): void
	{
		parent::setUp();
		$pseudo       = 'adhesion-'.bin2hex(random_bytes(4));
		$this->membre = (int) $this->db()->insert('nf_user', ['username' => $pseudo, 'password' => '', 'salt' => '', 'email' => $pseudo.'@exemple.test', 'data' => '']);
	}

	/**
	 * @param array<string, int> $paiements le jour du paiement, et les jours payés
	 * @return list<string> la période de chacun
	 */
	private function periodes(array $paiements, string $echeance): array
	{
		foreach ($paiements as $jour => $jours)
		{
			$this->db()->insert('nf_payments', ['event_id' => 'essai-'.bin2hex(random_bytes(6)), 'user_id' => $this->membre, 'kind' => 'adhesion', 'units' => $jours, 'created_at' => $jour]);
		}

		$this->db()->insert('nf_adhesions', ['user_id' => $this->membre, 'expires_at' => $echeance, 'source' => 'stripe']);

		$sql = (string) file_get_contents(NEOFRAG_CMS.'/modules/payments/install/migrations/2026_12_30_paiements_a_verifier.up.sql');
		preg_match_all('/^UPDATE .*?;$/ms', $sql, $requetes);
		self::assertCount(4, $requetes[0]);

		foreach ($requetes[0] as $requete)
		{
			$this->db()->execute(rtrim($requete, ';'));
		}

		return array_values(array_map(
			static fn (array $p): string => substr((string) $p['covers_from'], 0, 10).' '.substr((string) $p['covers_until'], 0, 10),
			$this->db()->select('covers_from', 'covers_until')->from('nf_payments')->where('user_id', $this->membre)->order_by('id')->get(FALSE)
		));
	}

	public function test_un_renouvellement_suit_le_precedent(): void
	{
		self::assertSame(
			['2026-10-05 2026-11-04', '2026-11-04 2026-12-04'],
			$this->periodes(['2026-10-05 10:00:00' => 30, '2026-10-20 10:00:00' => 30], '2026-12-04 10:00:00')
		);
	}

	/** Arrêtée, puis payée de nouveau : le second paiement couvre depuis son jour, pas depuis la fin prévue du premier. */
	public function test_une_adhesion_arretee_puis_reprise_repart_du_second_paiement(): void
	{
		self::assertSame(
			['2026-10-05 2026-11-10', '2026-11-10 2027-11-10', '2027-11-10 2028-11-09'],
			$this->periodes(['2026-10-05 10:00:00' => 365, '2026-11-10 10:00:00' => 365, '2026-12-01 10:00:00' => 365], '2028-11-09 10:00:00')
		);
	}

	public function test_une_cotisation_a_la_main_n_est_prise_a_personne(): void
	{
		self::assertSame(['2026-10-05 2026-11-04'], $this->periodes(['2026-10-05 10:00:00' => 30], '2027-10-05 10:00:00'));
	}

	public function test_une_adhesion_arretee_ne_deborde_pas_de_son_echeance(): void
	{
		self::assertSame(['2026-10-05 2026-10-15'], $this->periodes(['2026-10-05 10:00:00' => 30], '2026-10-15 10:00:00'));
	}
}
