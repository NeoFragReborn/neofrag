<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use NF\Modules\Tools\Lib\Sources_Sass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Les sources Sass passent par PHP avant d'être compilées : n'en font partie que celles du code, jamais un envoi.
 */
final class SourcesSassTest extends TestCase
{
	private string $site;

	protected function setUp(): void
	{
		$this->site = sys_get_temp_dir().'/nf-sass-'.bin2hex(random_bytes(6));
		mkdir($this->site);
	}

	protected function tearDown(): void
	{
		$fichiers = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($fichiers as $f)
		{
			$f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
		}

		rmdir($this->site);
	}

	private function poser(string $chemin): void
	{
		if (!is_dir($dossier = dirname($this->site.'/'.$chemin)))
		{
			mkdir($dossier, 0755, TRUE);
		}

		file_put_contents($this->site.'/'.$chemin, 'a { b: c }');
	}

	public function test_seules_les_sources_du_code_sont_lues(): void
	{
		$sources = ['modules/settings/css/hors-sass.scss', 'modules/settings/css/sass/maintenance.scss', 'themes/mien/css/sass/bootstrap/_boutons.scss', 'themes/mien/css/sass/style.scss'];

		foreach ([...$sources, 'upload/forum/notes.scss', 'upload/themes/sass/notes.scss', 'cache/sass/x.scss', 'backups/sass/x.scss', 'racine.scss'] as $chemin)
		{
			$this->poser($chemin);
		}

		$this->assertSame($sources, Sources_Sass::chercher($this->site));
	}

	public function test_un_lien_symbolique_ne_mene_pas_aux_envois(): void
	{
		$this->poser('upload/sass/notes.scss');
		$this->poser('themes/mien/css/style.css');

		if (!@symlink($this->site.'/upload/sass', $this->site.'/themes/mien/css/sass'))
		{
			$this->markTestSkipped('Ce système ne crée pas de lien symbolique.');
		}

		$this->assertSame([], Sources_Sass::chercher($this->site));
	}

	/** @return array<string, array{string, bool}> */
	public static function chemins(): array
	{
		return [
			'un module'                 => ['modules/awards/css/sass/awards.scss', TRUE],
			'la surcharge d\'un thème'  => ['themes/mien/overrides/modules/awards/css/sass/awards.scss', TRUE],
			'un envoi'                  => ['upload/forum/a.scss', FALSE],
			'un envoi dans un « sass »' => ['upload/sass/a.scss', FALSE],
			'une remontée'              => ['modules/../upload/sass/a.scss', FALSE],
			'un fragment rangé ailleurs' => ['themes/mien/css/partiels/_variables.scss', TRUE],
			'une autre extension'       => ['modules/awards/css/sass/a.php', FALSE],
		];
	}

	#[DataProvider('chemins')]
	public function test_est_une_source(string $chemin, bool $attendu): void
	{
		$this->assertSame($attendu, Sources_Sass::est_une_source($chemin));
	}

	public function test_les_sources_livrees_sont_trouvees(): void
	{
		$this->assertContains('modules/settings/css/sass/maintenance.scss', Sources_Sass::chercher(dirname(__DIR__, 2)));
	}
}
