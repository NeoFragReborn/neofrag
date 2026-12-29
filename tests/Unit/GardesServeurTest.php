<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\TestCase;
use NF\NeoFrag\Libraries\Gardes_Serveur;

require_once __DIR__.'/../../neofrag/libraries/gardes_serveur.php';

/**
 * Une mise à jour ne remplaçait jamais le `.htaccess` d'un site : les protections ajoutées depuis n'arrivaient qu'aux sites
 * neufs. Et l'éditeur de fichiers laissait l'ancienne version à côté du fichier, lisible par son adresse (2026-12-29).
 */
final class GardesServeurTest extends TestCase
{
	private const RACINE = __DIR__.'/../..';

	private string $site;

	protected function setUp(): void
	{
		$this->site = sys_get_temp_dir().'/nf-gardes-'.bin2hex(random_bytes(6));

		foreach (['neofrag/install', 'upload', 'backups', 'config', 'themes/x', 'vendor/y'] as $d)
		{
			mkdir($this->site.'/'.$d, 0755, TRUE);
		}

		foreach (Gardes_Serveur::FICHIERS as $fichier => $reference)
		{
			copy(self::RACINE.'/'.$reference, $this->site.'/'.$reference);
			copy(self::RACINE.'/'.$fichier, $this->site.'/'.$fichier);
		}
	}

	protected function tearDown(): void
	{
		$parcours = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($parcours as $f)
		{
			$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
		}

		rmdir($this->site);
	}

	/** Une version que nous avons livrée : un ancien contenu, dont on ajoute l'empreinte à la liste par une sous-classe. */
	private function gardes(string $ancien): string
	{
		$classe = 'Gardes_'.bin2hex(random_bytes(4));
		$e      = Gardes_Serveur::empreinte($ancien);
		eval("final class {$classe} extends ".Gardes_Serveur::class." { const LIVREES = ['.htaccess' => ['{$e}'], 'upload/.htaccess' => ['{$e}']]; }");

		return $classe;
	}

	public function test_les_gardes_livrees_sont_a_jour_et_connues(): void
	{
		foreach (Gardes_Serveur::FICHIERS as $fichier => $reference)
		{
			self::assertSame('a_jour', Gardes_Serveur::etat($this->site, $fichier));
			self::assertSame([], Gardes_Serveur::protections_manquantes($this->site, $fichier));
			self::assertContains(Gardes_Serveur::empreinte((string) file_get_contents(self::RACINE.'/'.$fichier)), Gardes_Serveur::LIVREES[$fichier], $fichier);
		}

		self::assertSame([], Gardes_Serveur::mettre_a_jour($this->site));
	}

	public function test_une_ancienne_version_livree_se_remplace_et_garde_son_dossier(): void
	{
		file_put_contents($this->site.'/.htaccess', "RewriteEngine On\r\nRewriteBase \"/jeux/\"\r\nRewriteRule .* index.php\r\n");
		$gardes = $this->gardes("RewriteEngine On\nRewriteBase \"/\"\nRewriteRule .* index.php\n");

		self::assertSame('perime', $gardes::etat($this->site, '.htaccess'));
		self::assertSame(['.htaccess'], $gardes::mettre_a_jour($this->site));
		self::assertSame('a_jour', $gardes::etat($this->site, '.htaccess'));

		$pose = (string) file_get_contents($this->site.'/.htaccess');
		self::assertStringContainsString('RewriteBase "/jeux/"', $pose);
		self::assertStringContainsString('nfbak', $pose);
		self::assertSame([], glob($this->site.'/.htaccess.*'));
	}

	public function test_un_fichier_adapte_ne_change_pas_et_ses_manques_se_disent(): void
	{
		file_put_contents($this->site.'/.htaccess', $mien = "# le mien\nRewriteEngine On\n");

		self::assertSame('adapte', Gardes_Serveur::etat($this->site, '.htaccess'));
		self::assertSame([], Gardes_Serveur::mettre_a_jour($this->site));
		self::assertSame($mien, file_get_contents($this->site.'/.htaccess'));

		$manquantes = Gardes_Serveur::protections_manquantes($this->site, '.htaccess');
		self::assertNotEmpty($manquantes);
		self::assertStringContainsString('nfbak', implode("\n", $manquantes));

		// Complété, avec ses propres lignes : plus rien à dire.
		file_put_contents($this->site.'/.htaccess', $mien.file_get_contents(self::RACINE.'/.htaccess'));
		self::assertSame([], Gardes_Serveur::protections_manquantes($this->site, '.htaccess'));
	}

	public function test_une_liste_plus_longue_vaut_la_notre_et_l_ancienne_regle_se_dit(): void
	{
		$livre = (string) file_get_contents(self::RACINE.'/.htaccess');

		// Plus de refus que les nôtres, ou la même liste en deux blocs : rien ne manque.
		file_put_contents($this->site.'/.htaccess', str_replace('|nfbak|nftmp)', '|nfbak|nftmp|bak)', $livre));
		self::assertSame([], Gardes_Serveur::protections_manquantes($this->site, '.htaccess'));

		file_put_contents($this->site.'/.htaccess', str_replace('|md|nfbak|nftmp)', '|md)', $livre)."\n<FilesMatch \"\\.(nfbak|nftmp)$\">\n</FilesMatch>\n");
		self::assertSame([], Gardes_Serveur::protections_manquantes($this->site, '.htaccess'));

		file_put_contents($this->site.'/.htaccess', str_replace('|nfbak|nftmp)', ')', $livre));
		self::assertCount(1, Gardes_Serveur::protections_manquantes($this->site, '.htaccess'));

		// L'ancienne règle, non ancrée, ouvre tout `…/index.php`.
		file_put_contents($this->site.'/.htaccess', str_replace('RewriteRule ^index\.php$ - [L]', 'RewriteRule index\.php - [L]', $livre));
		self::assertSame(['RewriteRule ^index\.php$ - [L]'], Gardes_Serveur::protections_manquantes($this->site, '.htaccess'));
	}

	public function test_appliquer_ne_conclut_que_si_tout_est_fait(): void
	{
		file_put_contents($this->site.'/themes/x/a.css.nfbak', 'a');
		self::assertTrue(Gardes_Serveur::appliquer($this->site));
		self::assertFileDoesNotExist($this->site.'/themes/x/a.css.nfbak');

		// Un envoi par FTP encore en cours : la référence n'est pas arrivée.
		$reference = $this->site.'/'.Gardes_Serveur::FICHIERS['.htaccess'];
		rename($reference, $reference.'.absent');
		self::assertFalse(Gardes_Serveur::appliquer($this->site));
		rename($reference.'.absent', $reference);

		// backups/ ne peut pas recevoir la copie : elle reste, et se dit.
		unlink($this->site.'/backups/editeur/themes/x/a.css.nfbak');
		rmdir($this->site.'/backups/editeur/themes/x');
		file_put_contents($this->site.'/backups/editeur/themes/x', 'un fichier à la place du dossier');
		file_put_contents($this->site.'/themes/x/b.css.nfbak', 'b');
		self::assertFalse(Gardes_Serveur::appliquer($this->site));
		self::assertSame(['themes/x/b.css.nfbak'], Gardes_Serveur::copies($this->site));
	}

	public function test_une_garde_absente(): void
	{
		unlink($this->site.'/.htaccess');
		unlink($this->site.'/upload/.htaccess');

		self::assertSame(['upload/.htaccess'], Gardes_Serveur::mettre_a_jour($this->site));
		self::assertFileDoesNotExist($this->site.'/.htaccess');
		self::assertSame('a_jour', Gardes_Serveur::etat($this->site, 'upload/.htaccess'));
	}

	public function test_les_copies_de_l_editeur_quittent_le_web(): void
	{
		file_put_contents($this->site.'/config/email.php', 'secret');
		self::assertTrue(Gardes_Serveur::garder_copie($this->site, 'config/email.php'));
		self::assertSame('secret', file_get_contents($this->site.'/backups/editeur/config/email.php.nfbak'));
		self::assertStringContainsString('Require all denied', (string) file_get_contents($this->site.'/backups/.htaccess'));
		self::assertFalse(Gardes_Serveur::garder_copie($this->site, 'config/absent.php'));

		file_put_contents($this->site.'/config/email.php.nfbak', 'ancien secret');
		file_put_contents($this->site.'/themes/x/a.css.nfbak', 'a');
		file_put_contents($this->site.'/.htaccess.nfbak', 'h');
		file_put_contents($this->site.'/vendor/y/b.nfbak', 'b');

		$rangees = Gardes_Serveur::ranger_copies($this->site);
		sort($rangees);
		self::assertSame(['.htaccess.nfbak', 'config/email.php.nfbak', 'themes/x/a.css.nfbak'], $rangees);
		self::assertFileDoesNotExist($this->site.'/config/email.php.nfbak');
		self::assertSame('secret', file_get_contents($this->site.'/backups/editeur/config/email.php.nfbak'), 'la copie déjà rangée reste');
		self::assertSame('ancien secret', file_get_contents($this->site.'/backups/editeur/config/email.php.1.nfbak'));
		self::assertSame([], Gardes_Serveur::ranger_copies($this->site));
	}
}
