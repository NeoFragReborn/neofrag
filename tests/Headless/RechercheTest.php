<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

/** Les conditions de nf_recherche(), passées au vrai constructeur de requêtes et à la vraie base (2026-12-30). */
final class RechercheTest extends HeadlessTestCase
{
	private function membre(string $pseudo): int
	{
		return (int) $this->db()->insert('nf_user', ['username' => $pseudo, 'password' => '', 'salt' => 'essai', 'email' => 'essai@example.invalid', 'data' => '']);
	}

	/**
	 * Les membres que rend la recherche du site.
	 *
	 * @return list<int>
	 */
	private function chercher(string $mot, string $exclu = ''): array
	{
		$recherche = \NeoFrag()->module('members')->controller('search');
		self::assertInstanceOf(\NF\Modules\Members\Controllers\Search::class, $recherche);
		$colonnes = $recherche->search();

		if ($exclu !== '')
		{
			$this->db()->where(...nf_recherche($exclu, $colonnes, TRUE));
		}

		$ids = array_map(static fn (array $m): int => (int) $m['id'], $this->db()->where(...nf_recherche($mot, $colonnes))->get(FALSE));
		sort($ids);

		return $ids;
	}

	public function test_les_deux_ecritures_d_un_pseudo_se_trouvent(): void
	{
		$code = $this->membre('RechercheZo&eacute;');
		$brut = $this->membre('RechercheZoé');
		$rd   = $this->membre('RechercheR&amp;D');

		self::assertSame([$code, $brut], $this->chercher('rechercheZoé'));
		self::assertSame([$rd], $this->chercher('RechercheR&D'));
		self::assertSame([], $this->chercher('RechercheZ%'), '« % » est un signe');
	}

	public function test_un_mot_exclu_n_ecarte_pas_un_membre_sans_fiche_de_profil(): void
	{
		$sans = $this->membre('RechercheDupont');
		$this->membre('RechercheDupont-Martin');

		self::assertSame([$sans], $this->chercher('RechercheDupont', 'martin'));
	}

	/** Un « OR » laissé à la fin aurait relié la condition suivante, et élargi la liste. */
	public function test_la_condition_suivante_restreint_toujours(): void
	{
		$zoe = $this->membre('RechercheZo&eacute;');
		$this->membre('RechercheZoé');

		$ids = $this->db()->select('id')->from('nf_user')->where(...nf_recherche('RechercheZoé', ['username', 'email']))->where('id', $zoe)->get();

		self::assertSame([$zoe], array_map('intval', $ids));
	}
}
