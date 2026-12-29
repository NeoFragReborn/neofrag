<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 *
 * Les gardes du serveur web (`.htaccess`) et les copies de l'éditeur de fichiers.
 *
 * Une mise à jour ne touche pas au `.htaccess` d'un site, qui peut l'avoir adapté : les règles ajoutées depuis (pièces
 * jointes, chemins cachés, fichiers `.md`) n'arrivaient donc jamais à un site déjà installé, alors que les notes de
 * version les disaient en service (constaté le 2026-12-29). Au premier passage d'un code neuf — posé par le bouton ou par
 * FTP —, un `.htaccess` resté tel que nous l'avions livré est remplacé par celui de la version ; un fichier adapté ne
 * change pas, et le Monitoring dit les protections qui y manquent.
 *
 * Classe sans dépendance au framework : elle s'éprouve sur un dossier temporaire (tests/Unit/GardesServeurTest.php).
 * `tools/check-htaccess.php` garde les copies de référence et la liste des empreintes en phase avec les fichiers livrés.
 */

namespace NF\NeoFrag\Libraries;

class Gardes_Serveur
{
	/** Les gardes tenues à jour, et leur copie de référence dans neofrag/install/ (que les mises à jour réécrivent). */
	const FICHIERS = [
		'.htaccess'        => 'neofrag/install/htaccess-racine.txt',
		'upload/.htaccess' => 'neofrag/install/htaccess-upload.txt'
	];

	/** L'empreinte (cf. empreinte()) de chaque version que nous avons livrée, de la plus ancienne à la présente. */
	const LIVREES = [
		'.htaccess' => [
			'ce893611ed29576afa9c19f828bdef1522d70b749e50bda13ce538529c799af4',
			'cc7626f8b531ee1f366a009b83fa14671660e6a2421c32ae8e1d75f801e77c00',
			'e011e9feb187bf4bacf273da81d063f153c51078f451037f13dfc8d88f713995',
			'5c13d24d4903c012f2e682f997106856b6ee45af076e7bad5e38194c8f7902cf',
			'c7e5aaf6fd4fe4ffd21f0885456b19707bd3f0f17c1c36411ef97c8653280da2',
			'5093cd3536c7cdc609c4b61939a624288aab0d243bba6f42cff03d9e361de155',
			'1e38be617665e912d678a522f212813f9b613051884e094613f8217ad4282c28',
			'e151988b4a75807fb6566bb33f28192086d0e9693795f9104b665fb5da64c6bc',
			'08b84d96250b5bf0ac333d9d7dfa1950b73e7ce58f8f80572d134cd50cf52100',
			'64389acd3135d2a2fade035a63e6221f1789a5014093e672c6b3b196b12c6b75',
			'59b3b6cd33a746ba9773f60f925071b3a59cbbabec411d12aa27c025437615de',
			'f490839a7391cf56580124470266e9aa22063bb7aa8cae6e384062976a3c0fb8',
			'b99381bc9c4787f396c8b344b1ec37550ed809801f618aa36fad61dc1ffb9733',
			'25edb9a185128d444d245ee74977b25eaa5c589e33bdb412034a9894872a1f25',
		],
		'upload/.htaccess' => [
			'1e1e9b8443ba6fc4d81df2b271ac910bd8361d25b79adc338a5a546d66bda22e',
			'27b6c2d0dabe4109635f3e251f230833c90e45cedbcb498fbb014ddf59e090f3',
			'2daed8891af4ca96c2ac87f85f886fe7a3494ff05209d94345a771fc00a8303d',
			'1c2b6256bdd4e9739f1bdd8cff101329b9701880525b6f3435299eee82e0195e',
		]
	];

	/** Où l'éditeur du Monitoring garde l'ancienne version d'un fichier : rien, sous backups/, ne se sert par HTTP. */
	const COPIES = 'backups/editeur';

	/**
	 * Tout ce qu'un code neuf doit faire une fois : remplacer les gardes périmées et ranger les copies. VRAI si rien ne
	 * reste à faire ; FAUX si une garde ou une copie a résisté, ou si une référence manque (envoi par FTP en cours).
	 */
	public static function appliquer(string $racine): bool
	{
		static::mettre_a_jour($racine);
		self::ranger_copies($racine);

		foreach (self::FICHIERS as $fichier => $reference)
		{
			if ((string) @file_get_contents($racine.'/'.$reference) === '' || static::etat($racine, $fichier) === 'perime')
			{
				return FALSE;
			}
		}

		return !self::copies($racine);
	}

	/** SHA-256 du contenu, fins de ligne et dossier d'installation (`RewriteBase`) mis à part. */
	public static function empreinte(string $contenu): string
	{
		return hash('sha256', self::_avec_base(str_replace("\r", '', $contenu), '"/"'));
	}

	/**
	 * L'état d'une garde du site : `a_jour`, `perime` (une ancienne version à nous, donc remplaçable), `adapte`, `absent`.
	 */
	public static function etat(string $racine, string $fichier): string
	{
		if (!is_file($chemin = $racine.'/'.$fichier))
		{
			return 'absent';
		}

		$empreinte = self::empreinte((string) @file_get_contents($chemin));

		if ($empreinte === self::empreinte((string) @file_get_contents($racine.'/'.self::FICHIERS[$fichier])))
		{
			return 'a_jour';
		}

		return in_array($empreinte, static::LIVREES[$fichier], TRUE) ? 'perime' : 'adapte';
	}

	/**
	 * Remplace les gardes périmées. Celle d'`upload/` se repose aussi quand elle manque ; celle de la racine, non : qui l'a
	 * retirée est sans doute sous nginx ou Caddy.
	 *
	 * @return list<string>  les fichiers écrits
	 */
	public static function mettre_a_jour(string $racine): array
	{
		$ecrits = [];

		foreach (self::FICHIERS as $fichier => $reference)
		{
			$etat = static::etat($racine, $fichier);

			if ($etat !== 'perime' && !($etat === 'absent' && $fichier === 'upload/.htaccess' && is_dir($racine.'/upload')))
			{
				continue;
			}

			$neuf = (string) @file_get_contents($racine.'/'.$reference);

			if ($neuf === '')
			{
				continue;
			}

			// Un site dans un sous-dossier garde le sien.
			if ($etat === 'perime' && preg_match('/^\s*RewriteBase\s+(\S+)/m', (string) @file_get_contents($racine.'/'.$fichier), $base))
			{
				$neuf = self::_avec_base($neuf, $base[1]);
			}

			// Un nom par écriture : deux visites simultanées se partageaient le même, et l'une posait le fichier que l'autre
			// était en train d'écrire.
			$provisoire = $racine.'/'.$fichier.'.'.bin2hex(random_bytes(4)).'.nftmp';
			$droits     = @fileperms($racine.'/'.$fichier);

			if (@file_put_contents($provisoire, $neuf, LOCK_EX) === strlen($neuf))
			{
				$droits && @chmod($provisoire, $droits & 0777);

				if (@rename($provisoire, $racine.'/'.$fichier))
				{
					$ecrits[] = $fichier;
					continue;
				}
			}

			@unlink($provisoire);
		}

		return $ecrits;
	}

	/**
	 * Les protections de la version présente qui manquent à la garde d'un site : chaque `<Files>`, `<FilesMatch>` ou `<If>`
	 * et chaque règle qui refuse. Vide si le fichier les porte toutes, quoi qu'on y ait ajouté : une liste
	 * (`\.(sql|lock|…)$`) qui en refuse davantage, ou partagée entre deux blocs, vaut la nôtre. S'y ajoute la règle
	 * `index\.php` que nous livrions sans l'ancrer : elle laisse passer tout `…/index.php` d'un module.
	 *
	 * @return list<string>
	 */
	public static function protections_manquantes(string $racine, string $fichier): array
	{
		$lignes  = static fn (string $chemin): array => array_map(static fn (string $l): string => (string) preg_replace('/\s+/', ' ', trim($l)), preg_split('/\R/', (string) @file_get_contents($chemin)) ?: []);
		// Une règle : ce qu'elle dit hors de sa liste entre parenthèses, et cette liste.
		$decouper = static function (string $ligne): array {
			$liste = preg_match('/\(([^()]*\|[^()]*)\)/', $ligne, $m) ? explode('|', $m[1]) : [];

			return [$liste ? str_replace($m[0], '()', $ligne) : $ligne, $liste];
		};

		$du_site  = $lignes($racine.'/'.$fichier);
		$refusent = [];

		foreach ($du_site as $ligne)
		{
			[$regle, $liste]  = $decouper($ligne);
			$refusent[$regle] = array_merge($refusent[$regle] ?? [], $liste);
		}

		$manquantes = [];

		foreach (preg_grep('/^(?:<Files|<If\s|RewriteRule\s.*\[F\]$)/', $lignes($racine.'/'.self::FICHIERS[$fichier])) ?: [] as $ligne)
		{
			[$regle, $liste] = $decouper($ligne);

			if (!isset($refusent[$regle]) || array_diff($liste, $refusent[$regle]))
			{
				$manquantes[] = $ligne;
			}
		}

		if (preg_grep('/^RewriteRule "?index\\\\\.php\$?"? - \[L\]$/', $du_site))
		{
			$manquantes[] = 'RewriteRule ^index\.php$ - [L]';
		}

		return $manquantes;
	}

	/** Garde l'ancienne version de `$relatif` avant qu'on le modifie. FAUX si elle n'a pas pu l'être. */
	public static function garder_copie(string $racine, string $relatif): bool
	{
		return self::_preparer($racine, $copie = self::COPIES.'/'.$relatif.'.nfbak') && @copy($racine.'/'.$relatif, $racine.'/'.$copie);
	}

	/**
	 * Les copies que l'éditeur laissait à côté des fichiers, lisibles par leur adresse.
	 *
	 * @return list<string>
	 */
	public static function copies(string $racine): array
	{
		$racine  = rtrim(str_replace('\\', '/', $racine), '/');
		$copies  = [];
		$ecarter = ['backups', '.git', 'vendor', 'node_modules'];

		$parcours = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
			new \RecursiveDirectoryIterator($racine, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
			static fn (\SplFileInfo $f): bool => $f->isDir()
				? !$f->isLink() && !in_array(substr($f->getPathname(), strlen($racine) + 1), $ecarter, TRUE)
				: str_ends_with($f->getFilename(), '.nfbak')
		), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);

		foreach ($parcours as $f)
		{
			$copies[] = substr($f->getPathname(), strlen($racine) + 1);
		}

		return $copies;
	}

	/**
	 * Range ces copies sous backups/.
	 *
	 * @return list<string>  les chemins d'origine
	 */
	public static function ranger_copies(string $racine): array
	{
		$racine  = rtrim(str_replace('\\', '/', $racine), '/');
		$copies  = self::copies($racine);
		$rangees = [];

		foreach ($copies as $relatif)
		{
			// Une copie plus récente est peut-être déjà rangée : les deux restent.
			for ($cible = self::COPIES.'/'.$relatif, $n = 1; file_exists($racine.'/'.$cible); $n++)
			{
				$cible = self::COPIES.'/'.substr($relatif, 0, -6).'.'.$n.'.nfbak';
			}

			if (self::_preparer($racine, $cible) && @rename($racine.'/'.$relatif, $racine.'/'.$cible))
			{
				$rangees[] = $relatif;
			}
		}

		return $rangees;
	}

	/** Le dossier de `$copie` existe, et backups/ est fermé au web. */
	private static function _preparer(string $racine, string $copie): bool
	{
		$dossier = dirname($racine.'/'.$copie);

		if (!is_dir($dossier) && !@mkdir($dossier, 0755, TRUE) && !is_dir($dossier))
		{
			return FALSE;
		}

		return is_file($racine.'/backups/.htaccess') || @file_put_contents($racine.'/backups/.htaccess', "Require all denied\n") !== FALSE;
	}

	private static function _avec_base(string $contenu, string $base): string
	{
		return (string) preg_replace_callback('/^(\s*RewriteBase\s+)\S+[ \t]*$/m', static fn (array $m): string => $m[1].$base, $contenu);
	}
}
