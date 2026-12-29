<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\TestCase;
use NF\NeoFrag\Libraries\Audit_Log;

/**
 * Le journal d'audit ne garde que cinq colonnes : seize actions — bannir, valider une sanction, bannir une adresse… — lui
 * passaient d'autres clés, perdues sans un mot. On y lisait « Sanction émise », sans savoir contre qui (2026-12-29).
 */
final class JournalAuditTest extends TestCase
{
	private const RACINE = __DIR__.'/../..';

	/** Les clés du journal ; toute autre se range dans `details`. */
	private const CLES = ['user_id', 'username', 'target_type', 'target_id', 'details', 'success'];

	public function test_une_cle_inconnue_rejoint_les_details(): void
	{
		self::assertNull(Audit_Log::details([]));
		self::assertNull(Audit_Log::details(['details' => []]), 'rien à dire : pas de « [] » à l\'écran');
		self::assertNull(Audit_Log::details(['user_id' => 3, 'target_id' => 4, 'raison' => NULL]));
		self::assertSame('texte', Audit_Log::details(['details' => 'texte']));
		self::assertSame(['a' => 1], Audit_Log::details(['details' => ['a' => 1]]));
		self::assertSame(['ip' => '192.0.2.1'], Audit_Log::details(['ip' => '192.0.2.1']));
		self::assertSame(['details' => 'texte', 'ip' => '192.0.2.1'], Audit_Log::details(['details' => 'texte', 'ip' => '192.0.2.1']));
		self::assertSame(['a' => 1, 'ip' => '192.0.2.1'], Audit_Log::details(['details' => ['a' => 1], 'ip' => '192.0.2.1']));
	}

	/** @return array<string, list<array{string, string}>>  action => [fichier, arguments] */
	private static function appels(): array
	{
		$appels = [];

		foreach (['modules', 'neofrag', 'widgets'] as $dossier)
		{
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::RACINE.'/'.$dossier, \FilesystemIterator::SKIP_DOTS)) as $f)
			{
				if ($f->getExtension() === 'php'
					&& preg_match_all('/->log\(\s*\'([a-z_]+(?:\.[a-z_]+)+)\'\s*(?:,\s*(\[(?:[^\[\]]|(?2))*\]))?/', (string) file_get_contents($f->getPathname()), $m, PREG_SET_ORDER))
				{
					foreach ($m as $appel)
					{
						$appels[$appel[1]][] = [substr($f->getPathname(), strlen(self::RACINE) + 1), $appel[2] ?? '[]'];
					}
				}
			}
		}

		return $appels;
	}

	public function test_chaque_action_a_un_libelle_et_ne_passe_que_les_cles_du_journal(): void
	{
		$appels   = self::appels();
		$libelles = (string) file_get_contents(self::RACINE.'/neofrag/libraries/audit_log.php');
		$defauts  = [];

		self::assertGreaterThan(40, count($appels), 'trop peu d\'actions trouvées : le motif ne lit plus le code');

		foreach ($appels as $action => $lignes)
		{
			if (!preg_match('/\''.preg_quote($action, '/').'\'\s*=>/', $libelles))
			{
				$defauts[] = "{$action} : sans libellé dans Audit_Log::libelle()";
			}

			foreach ($lignes as [$fichier, $arguments])
			{
				// Les clés du premier niveau : ce qui reste une fois les tableaux et les appels intérieurs retirés.
				$plat = substr($arguments, 1, -1);

				do
				{
					$plat = preg_replace(['/\[[^\[\]]*\]/', '/\([^()]*\)/'], '', $avant = (string) $plat);
				}
				while ($plat !== $avant);

				preg_match_all('/\'(\w+)\'\s*=>/', (string) $plat, $cles);

				if ($autres = array_diff($cles[1], self::CLES))
				{
					$defauts[] = "{$action} ({$fichier}) : ".implode(', ', $autres).' hors de `details`';
				}
			}
		}

		self::assertSame([], $defauts);
	}
}
