<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

use NF\Modules\User\User;

/**
 * La base confond « Zoé » et « Zoe », et un formulaire range « Zoé » codé : le paiement, le message ou la mention destinés à
 * l'un pouvaient aller à l'autre, ou ne trouver personne (audit du 2026-12-29).
 */
final class PseudosAccentuesTest extends HeadlessTestCase
{
	private function membre(string $pseudo): int
	{
		return (int) $this->db()->insert('nf_user', ['username' => $pseudo, 'password' => '', 'salt' => 'essai', 'email' => 'essai@example.invalid', 'data' => '']);
	}

	public function test_un_pseudo_designe_un_seul_membre(): void
	{
		$sans  = $this->membre('EssaiZoe');
		$code  = $this->membre('EssaiZo&eacute;');
		$brut  = $this->membre('EssaiRené');

		self::assertSame($sans, User::membre_par_pseudo('EssaiZoe'));
		self::assertSame($code, User::membre_par_pseudo('EssaiZoé'), 'saisi');
		self::assertSame($code, User::membre_par_pseudo('EssaiZo&eacute;'), 'tel qu’il est rangé');
		self::assertSame($code, User::membre_par_pseudo(' essaizoé '), 'la casse ne compte pas');
		self::assertSame($brut, User::membre_par_pseudo('EssaiRené'), 'inscrit par un service');
		self::assertSame(0, User::membre_par_pseudo('EssaiRene'));
		self::assertSame(0, User::membre_par_pseudo(''));

		self::assertSame(0, User::membre_par_pseudo('EssaiZoé', $code), 'son propre pseudo reste à lui, homonyme ou pas');
	}

	public function test_une_mention_accentuee_trouve_son_membre(): void
	{
		$this->membre('EssaiZoe');
		$zoe   = $this->membre('EssaiZo&eacute;');
		$forum = \NeoFrag()->module('forum')->model('forum');
		self::assertInstanceOf(\NF\Modules\Forum\Models\Forum::class, $forum);

		self::assertSame(['EssaiZoé', 'Jean Paul'], $forum->parse_mentions('<p>Merci @EssaiZo&eacute;, et @"Jean Paul"</p>'));
		self::assertStringContainsString('user/'.$zoe.'/', \NeoFrag()->module('forum')->render_mentions('<p>Merci @EssaiZoé !</p>'));
		self::assertContains($zoe, array_map(static fn (array $m): int => (int) $m['id'], $forum->search_users_for_autocomplete('EssaiZoé')));
	}
}
