<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * La feuille de la page de maintenance ne prend de la base que les valeurs que l'écran propose : elle est interprétée par
 * le serveur, et une valeur enregistrée avant le contrôle de l'écran y entrerait telle quelle.
 */
final class FeuilleMaintenanceTest extends TestCase
{
	/** @return array{source: string, position: string, repeat: string} */
	private function rendre(string $couleur, string $position = '', string $repeat = ''): array
	{
		$site = new class ($couleur, $position, $repeat) {
			public object $config;

			public function __construct(string $couleur, string $position, string $repeat)
			{
				$this->config = (object) [
					'nf_maintenance_background'          => 0,
					'nf_maintenance_background_color'    => $couleur,
					'nf_maintenance_text_color'          => $couleur,
					'nf_maintenance_background_position' => $position,
					'nf_maintenance_background_repeat'   => $repeat
				];
			}

			/** @return array{source: string, position: string, repeat: string} */
			public function rendre(): array
			{
				$nf_position = $nf_repeat = '';
				ob_start();
				include dirname(__DIR__, 2).'/modules/settings/css/sass/maintenance.scss';

				return ['source' => (string) ob_get_clean(), 'position' => $nf_position, 'repeat' => $nf_repeat];
			}
		};

		return $site->rendre();
	}

	/** @return array<string, array{string, string}> */
	public static function couleurs(): array
	{
		return [
			'un code'         => ['#123456', '#123456'],
			'la palette'      => ['dark', '#343a40'],
			'rien'            => ['', '#1a1d27'],
			'un nom'          => ['red', '#1a1d27'],
			'une suite piégée' => ["#fff; content: '\\3c ?=1?\\3e '", '#1a1d27'],
		];
	}

	#[DataProvider('couleurs')]
	public function test_la_couleur(string $reglage, string $attendue): void
	{
		$source = $this->rendre($reglage)['source'];

		$this->assertStringContainsString('background-color: '.$attendue.';', $source);
		$this->assertStringNotContainsString('?=', $source);
	}

	public function test_la_position_et_la_repetition(): void
	{
		foreach (['left top' => 'left top', 'top' => 'top', 'center' => 'center', '' => 'center center', 'top; x: y' => 'center center', "top\n" => 'center center'] as $reglage => $attendue)
		{
			$this->assertSame($attendue, $this->rendre('', $reglage)['position']);
		}

		$this->assertSame('repeat-x', $this->rendre('', '', 'repeat-x')['repeat']);
		$this->assertSame('no-repeat', $this->rendre('', '', 'repeat; x: y')['repeat']);
	}
}
