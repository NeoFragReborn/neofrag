<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Les boutons de partage (share_buttons(), helpers/location.php). Le script qui les animait vivait dans un thème retiré :
 * « Copier le lien » ne faisait rien, le partage de l'appareil n'apparaissait jamais, et le message préparé pour X et
 * WhatsApp disait « r&eacute;agit » (2026-12-30). Leur comportement : tests/Browser/partage.test.html.
 */
#[RunTestsInSeparateProcesses]
final class PartageTest extends TestCase
{
	protected function setUp(): void
	{
		require_once __DIR__.'/faux-site.php';
		require_once __DIR__.'/../../neofrag/helpers/location.php';
	}

	public function test_les_boutons_chargent_leur_script(): void
	{
		share_buttons('https://exemple.test/a', 'Un titre');

		self::assertSame(['partage'], \NeoFrag()->scripts);
		self::assertFileExists(__DIR__.'/../../js/partage.js');
	}

	public function test_le_titre_part_lisible(): void
	{
		$html = share_buttons('https://exemple.test/a?b=1&c=2', 'L&rsquo;&eacute;quipe r&eacute;agit &amp; gagne');

		self::assertStringContainsString('text=L%E2%80%99%C3%A9quipe%20r%C3%A9agit%20%26%20gagne"', $html, 'X');
		self::assertStringContainsString('text=L%E2%80%99%C3%A9quipe%20r%C3%A9agit%20%26%20gagne%20https%3A%2F%2Fexemple.test', $html, 'WhatsApp');
		self::assertStringContainsString('data-share-title="L’équipe réagit &amp; gagne"', $html);
		self::assertStringContainsString('data-share-url="https://exemple.test/a?b=1&amp;c=2"', $html);
		self::assertStringNotContainsString('eacute', $html);
	}

	public function test_un_titre_ne_sort_pas_de_son_attribut(): void
	{
		$html = share_buttons('https://exemple.test/a', '"><img src=x>');

		self::assertStringNotContainsString('<img', $html);
	}

	public function test_les_textes_se_traduisent(): void
	{
		\NeoFrag()->traductions = ['Partager' => 'Share', 'Copier le lien' => 'Copy link', 'Lien copié' => 'Link copied', 'Copie cette adresse :' => 'Copy this address:'];
		$html = share_buttons('https://exemple.test/a', 'A');

		self::assertStringContainsString('aria-label="Copy link" title="Copy link"', $html);
		self::assertStringContainsString('aria-label="Share" title="Share" hidden', $html);
		self::assertStringContainsString('data-share-copie="Link copied"', $html);
		self::assertStringContainsString('data-share-echec="Copy this address:"', $html);
		self::assertDoesNotMatchRegularExpression('/Partager|Copie/', $html);
	}

	public function test_les_trois_liens_restent_et_le_bouton_natif_arrive_cache(): void
	{
		$html = share_buttons('https://exemple.test/a', 'A');

		self::assertSame(3, preg_match_all('/<a class="btn/', $html), 'X, Facebook, WhatsApp');
		self::assertMatchesRegularExpression('/nf-share-native"[^>]* hidden>/', $html);
		// Caché en tête ou en queue du groupe, il laisserait des coins carrés à son voisin.
		self::assertStringStartsWith('<a ', (string) preg_replace('/^<div[^>]*>/', '', $html));
		self::assertMatchesRegularExpression('/nf-share-copy"[^>]*>.*<\/button><\/div>$/', $html);
	}
}
