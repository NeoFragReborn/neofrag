<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use NF\NeoFrag\Libraries\Table;
use NF\NeoFrag\Loadables\Controllers\Module_Checker;
use PHPUnit\Framework\TestCase;

/** Un titre accentué, rangé `&Eacute;t&eacute;` par le formulaire, se classait sous « & », avant tous les autres (2026-12-30). */
final class TriAlphabetiqueTest extends TestCase
{
	protected function tearDown(): void
	{
		unset($_GET['sort'], $_GET['order']);
	}

	/**
	 * @param list<array<string, mixed>> $lignes
	 * @param array<string, mixed>       $colonnes
	 * @return list<mixed> la colonne `t`, dans l'ordre rendu
	 */
	private function trier(array $lignes, array $colonnes, string $cle, string $sens = 'asc'): array
	{
		$checker = (new \ReflectionClass(new class(NULL) extends Module_Checker { public function __construct($caller) {} }))->newInstanceWithoutConstructor();

		return array_column((new \ReflectionMethod(Module_Checker::class, 'sort_items'))->invoke($checker, $lignes, $colonnes, $cle, $sens)[0], 't');
	}

	public function test_la_cle_de_tri_est_decodee_sans_casse_ni_accents(): void
	{
		self::assertSame('ete', nf_texte_plat('&Eacute;t&eacute;'));
		self::assertSame('ete', nf_texte_plat('Été'));
		self::assertSame('oeuvre', nf_texte_plat('&OElig;uvre'));
		self::assertSame('r&d', nf_texte_plat('R&amp;D'));
		self::assertSame('', nf_texte_plat(NULL));
		self::assertSame('12', nf_texte_plat(12));
	}

	public function test_une_liste_se_range_dans_l_ordre_de_l_alphabet(): void
	{
		$lignes = array_map(static fn (string $t): array => ['t' => $t], ['Zorro', '&Eacute;t&eacute;', 'fable', 'Écran', 'Abeille']);

		self::assertSame(['Abeille', 'Écran', '&Eacute;t&eacute;', 'fable', 'Zorro'], $this->trier($lignes, ['titre' => 't'], 'titre'));
		self::assertSame(['Zorro', 'fable', '&Eacute;t&eacute;', 'Écran', 'Abeille'], $this->trier($lignes, ['titre' => 't'], 'titre', 'desc'));
	}

	public function test_un_nombre_reste_un_nombre_et_l_ordre_de_depart_departage(): void
	{
		$lignes = [['t' => 'a', 'n' => '10'], ['t' => 'b', 'n' => 9], ['t' => 'c', 'n' => '9'], ['t' => 'd', 'n' => NULL]];

		self::assertSame(['d', 'b', 'c', 'a'], $this->trier($lignes, ['nombre' => 'n'], 'nombre'));
		self::assertSame(['a', 'b', 'c', 'd'], $this->trier($lignes, ['nombre' => static fn (array $l): int => 0], 'nombre'));
	}
}
