<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * La lecture de `check-textes-en-dur` (tools/lib/textes.php). Il disait « aucun texte en dur » alors que « Partager »,
 * « Copier le lien », « Fermer » et « Erreur » restaient en français sur un site anglais : un attribut écrit dans une
 * chaîne partait avec sa balise, et un script assemblé par des chaînes PHP n'était pas lu comme un script (2026-12-30).
 */
#[RunTestsInSeparateProcesses]
final class ToolsTextesTest extends TestCase
{
	protected function setUp(): void
	{
		require_once __DIR__.'/../../tools/lib/textes.php';
	}

	/** @return array<string, array{0: string, 1: list<array{0: int, 1: string}>}> */
	public static function sources_php(): array
	{
		return [
			'un attribut dans une chaîne'      => ["<?php\nreturn '<b aria-label=\"Fermer\">x</b>';", [[2, 'Fermer']]],
			'entre apostrophes'                => ["<?php\nreturn \"<a title='Copier le lien'>\";", [[2, 'Copier le lien']]],
			'coupé par une concaténation'      => ["<?php\nreturn '<a title=\"Supprimer '.\$x.'\">';", [[2, 'Supprimer']]],
			'coupé par un echo dans un gabarit' => ["<p>\n<a title=\"Supprimer <?php echo \$x ?>\">", [[2, 'Supprimer']]],
			'un exemple introduit en français' => ['<input placeholder="ex: play.example.com OU 88.123.45.67">', [[1, 'ex: play.example.com OU 88.123.45.67']]],
			'un script assemblé'               => [
				"<?php\n\$s = '<script'.nf_nonce_attr().'>var U='.json_encode(\$u).';'\n\t.'else{e.textContent=(r&&r.error)||\"Erreur\";e.x=\"\";}'\n\t.'</script>';",
				[[3, 'Erreur']],
			],
			'l\'argument de js_load'           => ["<?php\n\$this->js_load('b.title=\"Fermer\";');", [[2, 'Fermer']]],
			'le texte après un script'         => ["<?php\n\$s = '<script>var a=1;</script><a title=\"Fermer\">';", [[2, 'Fermer']]],

			'un attribut traduit'              => ["<?php\nreturn '<b aria-label=\"'.\$this->lang('Fermer').'\">';", []],
			'un script traduit'                => ["<?php\n\$s = '<script>e.textContent='.json_encode(\$this->lang('Erreur')).';</script>';", []],
			'une valeur technique'             => ['<input value="oui" class="Fermer" name="x">', []],
			'une adresse passée dans un script' => ["<?php\n\$s = '<script>var U='.json_encode(url('admin/ajax/monitoring/sudo')).';</script>';", []],
			'une colonne en SQL'               => ["<?php\n\$q = \"UPDATE nf_x SET title = 'Contenu' WHERE id = 1\";", []],
			'un script jamais refermé'         => ["<?php\nfunction a() { return '<script>var a='; }\nfunction b() { return 'Fermer'; }", [[3, 'Fermer']]],
		];
	}

	/** @param list<array{0: int, 1: string}> $attendu */
	#[DataProvider('sources_php')]
	public function test_une_source_php(string $source, array $attendu): void
	{
		self::assertSame($attendu, textes_php($source));
	}

	public function test_un_script(): void
	{
		$lire = static fn (string $code): array => array_map(static fn (array $t): array => [$t[0], $t[1]], textes_js($code));

		self::assertSame([[1, 'Fermer']], $lire("var a;\nx.innerHTML = '<button aria-label=\"Fermer\"></button>';"));
		self::assertSame([], $lire("x.innerHTML = '<button aria-label=\"<?php echo addslashes(\$this->lang('Fermer')) ?>\"></button>';"));
		self::assertSame([], $lire("x.setAttribute('value', 'oui'); // Fermer la fenêtre"));
	}
}
