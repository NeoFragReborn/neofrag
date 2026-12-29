<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\TestCase;
use NF\NeoFrag\Libraries\Forms\Options_Encoder;

/**
 * `method_exists($texte, …)` cherche une CLASSE de ce nom, et appelle le chargement automatique : une recherche ou un champ
 * de formulaire faisait inclure un fichier du site choisi par le visiteur. Seul un objet se demande (2026-12-29).
 */
final class SaisieEtChargementTest extends TestCase
{
	private const RACINE = __DIR__.'/../..';

	public function test_une_methode_ne_se_cherche_que_sur_un_objet(): void
	{
		$fautes = [];
		$vus    = 0;

		foreach (['neofrag', 'modules', 'widgets', 'addons', 'themes'] as $dossier)
		{
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::RACINE.'/'.$dossier, \FilesystemIterator::SKIP_DOTS)) as $f)
			{
				if ($f->getExtension() !== 'php')
				{
					continue;
				}

				foreach (file($f->getPathname()) ?: [] as $n => $ligne)
				{
					// `is_string($x) || … method_exists($x`, la forme qui restait dans la traduction, compte pour une faute.
					if (preg_match('/is_string\((\$[\w>-]+)\).*method_exists\(\1/', $ligne))
					{
						$fautes[] = substr($f->getPathname(), strlen(self::RACINE) + 1).':'.($n + 1);
					}

					if (preg_match('/method_exists\((\$[\w>-]+), \'__to(?:Array|String)\'\)/', $ligne, $m))
					{
						$vus++;

						if (!preg_match('/is_object\('.preg_quote($m[1], '/').'\) && !?method_exists\('.preg_quote($m[1], '/').'/', $ligne))
						{
							$fautes[] = substr($f->getPathname(), strlen(self::RACINE) + 1).':'.($n + 1);
						}
					}
				}
			}
		}

		self::assertGreaterThanOrEqual(9, $vus);
		self::assertSame([], $fautes);
	}

	public function test_un_texte_ne_charge_aucune_classe(): void
	{
		$demandees = [];
		spl_autoload_register($temoin = static function (string $classe) use (&$demandees): void {
			$demandees[] = $classe;
		}, TRUE, TRUE);

		try
		{
			Options_Encoder::encode(['a' => 'NF\Modules\Inconnu\Sonde']);

			// La traduction reçoit la recherche du visiteur : « Aucun résultat trouvé pour … ».
			$lang = (new \ReflectionClass(\NF\NeoFrag\Libraries\Lang::class))->newInstanceWithoutConstructor();
			(new \ReflectionProperty(\NF\NeoFrag\Library::class, '__caller'))->setValue($lang, $this);
			$lang('Aucun résultat trouvé pour <b>%s</b>', 'NF\Modules\Inconnu\Sonde');

			$liste = (new \ReflectionClass(\NF\NeoFrag\Libraries\Array_::class))->newInstanceWithoutConstructor();
			$liste(['NF\Modules\Inconnu\Sonde']);
			$liste->each('strtolower');
			$liste->filter('max');
		}
		finally
		{
			spl_autoload_unregister($temoin);
		}

		self::assertNotContains('NF\Modules\Inconnu\Sonde', $demandees);
	}
}
