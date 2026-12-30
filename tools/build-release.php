<?php
declare(strict_types=1);

/**
 * build-release — produit les paquets prêts à uploader par FTP (hébergement mutualisé).
 *
 * Famille : outil
 * Diffusion : publique
 *
 *   - dist/neofrag-reborn-demo-<v>.zip   : site DÉMO. + install/demo.sql + NEOFRAG_DEMO=TRUE.
 *   - dist/neofrag-reborn-public-<v>.zip : DISTRIBUTION générique FTP-ready (sans la vitrine).
 *   - dist/neofrag-reborn-update-<v>.zip : paquet de MISE À JOUR, à PLAT (aucun dossier racine).
 *   - dist/version.json, dist/checksum.json : manifestes servis avec le paquet de mise à jour.
 *
 * Aucun paquet ne porte la VITRINE (son thème, son widget d'accueil, sa mise en page) : elle n'existe
 * que sur le site officiel, qui la reçoit par copie depuis le dépôt de développement.
 * Un paquet « principal » qui la contenait a été fabriqué jusqu'au 2026-10-02 ; il ne servait à rien
 * et partait dans les artefacts de la CI — « le thème vitrine ne doit jamais être diffusé ».
 *
 * Le paquet de mise à jour est PLAT, et c'est la différence qui compte : l'auto-updater écrit chaque
 * entrée à son propre chemin. Un paquet d'installation, qui range tout sous `neofrag-reborn/`, aurait
 * donc créé un sous-dossier de ce nom au lieu de remplacer quoi que ce soit — la mise à jour aurait
 * « réussi » sans rien mettre à jour.
 *
 * Inclut vendor/ (pas de composer sur mutualisé) et .htaccess (mod_rewrite). Exclut les secrets
 * (config/db.php|crypt.php|password.php — générés par l'installeur web), le runtime (cache/logs/
 * backups/upload), le scratch dev (.git, tests, .playwright-mcp…) et le verrou d'install.
 *
 * Le user upload le contenu du zip, visite /install/ (DB + admin), met les dossiers writable,
 * et (démo) ajoute le cron de reset. Cf. docs/deploy-ftp.md.
 *
 * Ce qui entre dans un paquet est une LISTE BLANCHE de la racine, tenue par `tools/lib/paquet.php` :
 * un fichier posé à la racine du dépôt ne part plus dans les paquets sans qu'on l'y ait admis.
 *
 * Usage
 * -----
 *   php tools/build-release.php
 *   php tools/build-release.php --avant=<dossier>    les paquets de mise à jour déjà publiés : ce que leur vendor/ ne porte plus est retiré des sites
 *   php tools/build-release.php --racine-autorisee   la liste blanche, une entrée par ligne (inventaire des paquets fabriqués)
 */

require __DIR__.'/lib/outil.php';
require __DIR__.'/lib/depot.php';
require __DIR__.'/lib/paquet.php';
require_once dirname(__DIR__).'/neofrag/installer.php';

[$o] = nf_options(['racine-autorisee' => FALSE, 'avant' => '']);

if ($o['racine-autorisee'])
{
    echo implode("\n", array_merge(NF_PAQUET_RACINE, NF_PAQUET_ENGENDRES)), "\n";
    exit(NF_OK);
}

$root    = nf_racine();
$version = nf_version($root);
$dist    = $root . '/dist';

@mkdir($dist, 0775, true);

// Ce que les paquets publiés ont livré dans vendor/ (nf_paquet_vendor_publies()) : lu avant tout travail, pour refuser tôt.
$vendor_publies = [];

if ($o['avant'] !== '')
{
    $vendor_publies = nf_paquet_vendor_publies((string) $o['avant'], $version)
        ?? nf_refus("--avant={$o['avant']} : aucun paquet de mise à jour d'une version antérieure à {$version}");
}
else
{
    echo "  sans --avant : les fichiers abandonnés par les bibliothèques (vendor/) ne seront pas retirés des sites\n";
}

// vendor de PRODUCTION : on régénère sans require-dev (l'autoloader « files » require certains
// packages en dur au boot — supprimer des dossiers casserait l'autoload). Restauré en fin de script.
if (has_composer()) {
    register_shutdown_function(static function () use ($root) {
        echo "  restauration du vendor de dev…\n";
        run_composer($root, ['install', '--no-interaction', '-q']);
    });
    echo "  vendor de production (composer install --no-dev)…\n";
    if (!run_composer($root, ['install', '--no-dev', '--optimize-autoloader', '--no-interaction', '-q'])) {
        nf_refus('composer install --no-dev a échoué — abandon (vendor de dev restauré)');
    }
} elseif (is_dir($root.'/vendor/phpunit') || is_dir($root.'/vendor/phpstan')) {
    // Sans composer, on ne peut pas régénérer le vendor : on vérifie qu'il est DÉJÀ celui de la
    // production. L'ancien avertissement passait inaperçu dans le journal de la CI, et le paquet de
    // mise à jour partait avec PHPUnit et PHPStan (76 Mo au lieu de 17, 2026-09-23).
    nf_refus("composer est introuvable et vendor/ contient les outils de développement (PHPUnit, PHPStan) :\n"
        ."  le paquet les embarquerait. Lancer d'abord `composer install --no-dev --optimize-autoloader`.");
}

// Garde-fou (#5 audit) : le table-map doit recouvrir EXACTEMENT les tables vives, sinon un module
// serait packagé avec un install.sql incomplet (tables manquantes → module cassé chez l'utilisateur).
// On valide la partition avant de packager ; échec = abandon (relancer extract-module-sql + package-addons).
echo "  validation du table-map (extract-module-sql --check)…\n";
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/extract-module-sql.php') . ' --check 2>&1', $vout, $vcode);
if ($vcode !== 0) {
    nf_refus(implode("\n", $vout) . "\nABANDON : table-map périmé ou base injoignable — corrige puis relance.");
}

build($root, $dist, $version, 'demo');      // site démo (+ demo.sql)
build($root, $dist, $version, 'public');    // DISTRIBUTION générique FTP-ready (sans vitrine, vendor inclus)

// Paquet de mise à jour + ses deux manifestes. Les trois forment un JEU COHÉRENT : version.json
// porte le SHA-256 du zip, checksum.json l'empreinte MD5 de chaque fichier livré. Publier l'un sans
// les autres fait échouer la vérification d'intégrité côté site — publier les trois ensemble.
$entries = build($root, $dist, $version, 'update', $vendor_publies);
manifests($dist, $version, $entries);

echo "\n✓ Paquets dans dist/ (v{$version}).\n";
echo "  à publier ensemble sur l'origine de mise à jour : neofrag-reborn-update-{$version}.zip, version.json, checksum.json\n";

function has_composer(): bool
{
    // Cross-plateforme : `command -v` n'existe pas sous Windows (cmd.exe) → utiliser `where`.
    // Sans ça, has_composer() renvoyait toujours FALSE sous Windows et build-release.php embarquait
    // les dépendances DEV (phpunit, phpstan…) dans les zips « production ». Les paquets publiés se
    // fabriquent sous Linux.
    $probe = (stripos(PHP_OS, 'WIN') === 0) ? 'where composer 2>NUL' : 'command -v composer 2>/dev/null';
    return trim((string) @shell_exec($probe)) !== '';
}

function run_composer(string $root, array $args): bool
{
    $cmd = 'composer ' . implode(' ', array_map('escapeshellarg', $args))
         . ' --working-dir=' . escapeshellarg($root) . ' 2>&1';
    exec($cmd, $out, $code);
    if ($code !== 0) {
        fwrite(STDERR, implode("\n", $out) . "\n");
    }
    return $code === 0;
}

/**
 * Construit une variante. Renvoie la table « chemin dans le zip => chemin sur le disque », dont
 * manifests() se sert pour calculer les empreintes du paquet de mise à jour.
 *
 * @param  list<string> $vendor_publies ce que les paquets publiés ont livré dans vendor/ (mise à jour seulement)
 * @return array<string,string>
 */
function build(string $root, string $dist, string $version, string $variant, array $vendor_publies = []): array
{
    $suffix   = ['demo' => '-demo', 'public' => '-public', 'update' => '-update'][$variant];
    $demo     = $variant === 'demo';
    $name     = "neofrag-reborn{$suffix}-{$version}";
    // Paquet de mise à jour : AUCUN dossier racine (cf. en-tête). Les autres en gardent un, pour que
    // l'utilisateur qui décompresse obtienne un dossier propre plutôt que 1400 fichiers en vrac.
    $top      = $variant === 'update' ? '' : 'neofrag-reborn';
    $prefix   = $top === '' ? '' : $top.'/';
    $zip_path = "{$dist}/{$name}.zip";
    @unlink($zip_path);

    $zip = new ZipArchive();
    if ($zip->open($zip_path, ZipArchive::CREATE) !== true) {
        nf_refus("impossible de créer {$zip_path}");
    }

    $entries = [];
    $count   = 0;

    // `.git`, `node_modules` et `dist` ne sont jamais descendus : excluded() les refuserait fichier
    // par fichier, mais les parcourir coûte des dizaines de milliers d'entrées pour rien.
    foreach (nf_parcourir($root, ['.git', 'node_modules', 'dist']) as $rel => $file) {
        if (excluded($rel, $variant)) {
            continue;
        }
        $entries[$prefix.$rel] = $file->getPathname();
    }

    foreach ($entries = nf_paquet_ordre($entries, $prefix) as $entree => $chemin) {
        $zip->addFile($chemin, $entree);
        $count++;
    }

    // Manifeste du paquet de mise à jour : ce qu'il PROTÈGE et ce qu'il SUPPRIME.
    //
    // Déclaré, et non déduit. Jusqu'ici, `apply_update_package()` retirait de `neofrag/` tout ce que
    // le paquet ne livrait pas — un raisonnement juste tant que le paquet est complet, et dévastateur
    // dès qu'il ne l'est pas : il a failli effacer le framework entier sur un paquet d'une autre
    // nature. Une liste écrite ne se trompe pas de la même façon.
    //
    // Seul le paquet de mise à jour en porte un : les autres variantes servent à une installation
    // neuve, où il n'y a rien à protéger ni à retirer.
    if ($variant === 'update') {
        $zip->addFromString($prefix.'nf-manifest.json', update_manifest($root, $version, $vendor_publies));
        $count++;
    }

    // config/neofrag.php généré (non versionné). Démo : NEOFRAG_DEMO=TRUE.
    $zip->addFromString($prefix.'config/neofrag.php', \NF\NeoFrag\Installer::config_neofrag($demo));
    // NB : config/email.php n'est PAS embarqué — l'installeur le génère (host vide => mail()). Ainsi
    // un redéploiement ne réécrase pas un SMTP configuré. La config dev (mailpit) reste exclue.
    $count++;

    $zip->close();
    printf("  %-32s %5d fichiers  %6.1f Mo\n", $name . '.zip', $count, filesize($zip_path) / 1048576);

    return $entries;
}

/**
 * Le manifeste embarqué dans le paquet de mise à jour.
 *
 * `protected` : ce que la mise à jour ne doit JAMAIS écrire, même si le paquet en porte une version.
 * Ce sont les données et la configuration du site qui reçoit la mise à jour — sa base, ses fichiers
 * envoyés, ses journaux, ses sauvegardes. `apply_update_package()` protège aussi `config/` en place et
 * `install/db.txt` en dur ; les déclarer ici les rend lisibles, et permet d'en ajouter sans toucher au code
 * de l'installeur.
 *
 * `remove` : les fichiers que le produit a retirés. D'abord la liste versionnée `tools/lib/fichiers-retires.php`
 * (`php tools/fichiers-retires.php`, depuis l'historique git) : la fabrique travaille sur une copie sans `.git`, et
 * sans l'inventaire précédent sous la main — elle ne trouvait rien, et de la 1.2.48 au moins à la 1.2.52 aucun
 * fichier retiré n'a quitté les sites mis à jour (2026-10-16). Ensuite, s'il est là, l'écart avec l'inventaire
 * précédent, `dist/checksum.json`. Et, pour `vendor/` que git ignore, ce que les paquets publiés en ont livré
 * (`--avant`). Un chemin que l'arbre porte encore n'en fait jamais partie.
 *
 * @param list<string> $vendor_publies
 */
function update_manifest(string $root, string $version, array $vendor_publies = []): string
{
    $proteges = [
        'config/',      // identifiants de base, clés, réglages du site
        'install/db.txt', // le verrou d'installation : il appartient au site (le reste d'install/ suit les versions)
        'upload/',      // ce que les membres ont envoyé
        'logs/',        // le journal, qui sert justement à comprendre une mise à jour ratée
        'backups/',     // les sauvegardes, dont celle prise juste avant d'écrire
        'cache/',       // reconstruit seul, et jamais livré
    ];

    $candidats = array_merge(nf_paquet_retires($root), $vendor_publies);
    $ancien    = $root.'/dist/checksum.json';   // `dist/` vit DANS la racine du projet, pas a cote

    if (is_file($ancien) && is_array($avant = json_decode((string) file_get_contents($ancien), TRUE))) {
        $candidats = array_merge($candidats, array_map('strval', array_keys($avant)));
    }

    $retires = [];

    foreach (array_unique($candidats) as $rel) {
        if (!file_exists($root.'/'.$rel) && !nf_paquet_exclu($rel, 'update')) {
            $retires[] = $rel;
        }
    }

    sort($retires);

    return (string) json_encode([
        'format'       => 1,
        'version'      => $version,
        'generated_at' => date('c'),
        'protected'    => $proteges,
        'remove'       => $retires,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

/**
 * Écrit dist/version.json et dist/checksum.json, les deux manifestes que le Monitoring télécharge.
 *
 *   - version.json  : ce que le site compare à SA version, et de quoi télécharger le paquet en
 *                     toute sûreté. Il ne porte qu'un NOM DE FICHIER, jamais une URL : l'origine
 *                     vient de l'allow-list côté site, et compromettre ce manifeste ne la déplace pas.
 *   - checksum.json : une empreinte MD5 par fichier livré, restreinte aux dossiers que le Monitoring
 *                     parcourt réellement (cf. $folders du modèle, moins le runtime) plus index.php.
 *                     Un fichier absent de cette liste serait signalé « ne devrait pas se trouver là ».
 *
 * @param array<string,string> $entries chemin dans le zip => chemin sur le disque
 */
function manifests(string $dist, string $version, array $entries): void
{
    $zip_name = "neofrag-reborn-update-{$version}.zip";
    $zip_path = "{$dist}/{$zip_name}";

    // Dossiers réellement parcourus par le Monitoring : $folders moins backups/cache/config/logs/
    // overrides/upload (runtime, propre à chaque site — jamais comparé à une empreinte).
    $scanned = ['addons/', 'css/', 'fonts/', 'images/', 'js/', 'lib/', 'modules/', 'neofrag/', 'themes/', 'widgets/'];

    $checksum = [];
    foreach ($entries as $rel => $path) {
        if ($rel === 'index.php') {
            $checksum[$rel] = md5_file($path);
            continue;
        }
        foreach ($scanned as $d) {
            if (str_starts_with($rel, $d)) {
                $checksum[$rel] = md5_file($path);
                break;
            }
        }
    }
    ksort($checksum);

    $manifest = ['neofrag' => [
        'version' => $version,
        'file'    => $zip_name,
        'sha256'  => hash_file('sha256', $zip_path),
        'size'    => filesize($zip_path),
        'date'    => gmdate('Y-m-d\TH:i:s\Z'),
        // Le PHP que la version exige : un site qui ne l'a pas refuse la mise à jour avant de toucher à un fichier.
        'php'     => \NF\NeoFrag\Installer::PREREQUIS['php'],
    ]];

    file_put_contents("{$dist}/version.json",  json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    file_put_contents("{$dist}/checksum.json", json_encode($checksum, JSON_UNESCAPED_SLASHES));

    printf("  %-32s %5d empreintes\n", 'checksum.json', count($checksum));
    printf("  %-32s sha256 %s\n",      'version.json',  substr($manifest['neofrag']['sha256'], 0, 16).'…');
}

/** Ce fichier du dépôt reste-t-il hors du paquet ? La règle vit dans tools/lib/paquet.php. */
function excluded(string $rel, string $variant): bool
{
    return nf_paquet_exclu($rel, $variant);
}

function nf_version(string $root): string
{
    $index = (string) @file_get_contents($root . '/index.php');
    if (preg_match("/NEOFRAG_VERSION',\s*'([^']+)'/", $index, $m)) {
        return $m[1];
    }
    return '1.0.0';
}
