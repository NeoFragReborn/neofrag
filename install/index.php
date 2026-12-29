<?php
/**
 * NeoFrag — wizard d'installation (standalone, hors framework).
 *
 * Inclus très tôt par index.php racine tant que install/db.txt est absent. Tourne
 * AVANT le boot du CMS : aucune dépendance au service locator, juste mysqli + FS,
 * via neofrag/installer.php.
 *
 * Garde « déjà installé » (double verrou) : sonde DB d'abord (robuste même si
 * db.txt a été perdu), fichier db.txt en complément. Si une install existe déjà,
 * on pose le verrou et on rend la main au boot — jamais de réinstallation.
 */

require_once dirname(__DIR__) . '/neofrag/installer.php';

use NF\NeoFrag\Installer;

$NF_ROOT   = dirname(__DIR__);
$NF_CONFIG = $NF_ROOT . '/config';
$NF_LOCK   = __DIR__ . '/db.txt';

// NEOFRAG_VERSION est défini par le root index.php au boot du CMS, mais l'installeur est servi
// EN DIRECT sur /install/ (hors de ce boot) → layout.php fatale sur la constante absente. On la
// lit donc nous-mêmes depuis le root index.php (même source que tools/build-release.php).
if (!defined('NEOFRAG_VERSION')) {
	$nf_index = (string) @file_get_contents($NF_ROOT . '/index.php');
	define('NEOFRAG_VERSION', preg_match("/NEOFRAG_VERSION',\\s*'([^']+)'/", $nf_index, $nf_m) ? $nf_m[1] : '1.0.0');
}

// --- Garde « déjà installé » ------------------------------------------------
$nf_etat = Installer::etat_installation($NF_CONFIG);

if ($nf_etat === 'installe') {
	if (!is_file($NF_LOCK)) {
		@file_put_contents($NF_LOCK, gmdate('c') . "\n");
	}
	return; // rend la main à index.php racine → boot normal du CMS
}

// Une configuration dont la base ne répond pas n'est pas une installation à reprendre : l'assistant,
// qui sait réécrire config/db.php, ne s'ouvre pas. Le visiteur lit la page « base injoignable » du
// cœur, traduite et autonome (cf. Installer::etat_installation()).
if ($nf_etat === 'injoignable') {
	require_once dirname(__DIR__) . '/neofrag/helpers/erreurs.php';
	nf_page_erreur_autonome(503);
	exit;
}

// --- Petit framework de wizard ----------------------------------------------
session_start();

if (empty($_SESSION['nf_install_csrf'])) {
	$_SESSION['nf_install_csrf'] = bin2hex(random_bytes(16));
}
$CSRF = $_SESSION['nf_install_csrf'];

// --- L'installation appartient au navigateur qui l'a commencée -----------------------------------------------------
// Tant que le site n'était pas installé, n'importe quel visiteur pouvait finir l'installation d'un autre : pointer
// config/db.php vers sa propre base, ou créer le super-administrateur (audit du 2026-11-02). Le premier navigateur reçoit
// un jeton (cookie), dont config/installation.php garde l'empreinte ; les autres sont refusés. Une installation
// abandonnée se libère d'elle-même au bout de six heures — sauf si sa base est déjà écrite : il faut alors effacer ce
// fichier par FTP, ce qu'un visiteur ne peut pas.
$nf_fiche  = $NF_CONFIG . '/installation.php';
$nf_proprio = is_file($nf_fiche) ? (include $nf_fiche) : NULL;
$nf_jeton  = (string) ($_COOKIE['nf_installation'] ?? '');
$nf_perime = !is_array($nf_proprio) || time() - (int) ($nf_proprio['vu'] ?? 0) > 6 * 3600;

if (is_array($nf_proprio) && $nf_jeton !== '' && hash_equals((string) ($nf_proprio['jeton'] ?? ''), hash('sha256', $nf_jeton))) {
	// Le bon navigateur : son passage repousse l'échéance.
	@file_put_contents($nf_fiche, '<?php return ' . var_export(['jeton' => hash('sha256', $nf_jeton), 'vu' => time()], TRUE) . ';' . "\n", LOCK_EX);
} elseif (!is_array($nf_proprio) || ($nf_perime && $nf_etat === 'vierge')) {
	$nf_jeton = bin2hex(random_bytes(32));

	if (@file_put_contents($nf_fiche, '<?php return ' . var_export(['jeton' => hash('sha256', $nf_jeton), 'vu' => time()], TRUE) . ';' . "\n", LOCK_EX) !== FALSE) {
		setcookie('nf_installation', $nf_jeton, ['path' => '/', 'httponly' => TRUE, 'samesite' => 'Strict',
			'secure' => (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')]);
	}
} else {
	http_response_code(403);
	echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>NeoFrag Reborn</title>'
		. '<p style="font-family:system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem;line-height:1.5">'
		. nf_e(lang('Une installation est déjà en cours depuis un autre navigateur. Si c’est la vôtre et que vous l’avez perdue, supprimez le fichier config/installation.php du serveur (par FTP), puis rechargez cette page.')) . '</p>';
	exit;
}

// L'étape « Profil » choisit ce que l'installation embarque en plus du cœur ; l'installation
// proprement dite se fait à l'étape « Base de données » (Installer::install_complete), à laquelle
// on passe la sélection retenue. Sans sélection en session, le profil « Complet » s'applique —
// c'est le comportement historique du modèle « tout bundlé ».
//
// Une FONCTION et non une constante : les libellés passent par lang(), qu'une constante ne peut
// pas appeler. La langue se choisit dès la première requête (install/lib/langue.php).
function nf_steps(): array
{
	return [
		'requirements' => lang('Prérequis'),
		'modules'      => lang('Profil du site'),
		'database'     => lang('Base de données'),
		'admin'        => lang('Administrateur'),
		'finish'       => lang('Terminé'),
	];
}

function nf_e(?string $s): string
{
	return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function nf_redirect(string $step): never
{
	header('Location: ?step=' . $step);
	exit;
}

/** Détermine l'étape courante selon l'état (config présente ? ) + le paramètre. */
function nf_current_step(string $config_dir): string
{
	$step       = $_GET['step'] ?? '';
	$has_config = Installer::read_db_config($config_dir) !== null;

	if (!isset(nf_steps()[$step])) {
		return $has_config ? 'admin' : 'requirements';
	}
	// Garde-fou de cohérence : pas d'admin sans config DB (schéma + modules importés).
	if ($step === 'admin' && !$has_config) {
		return 'database';
	}
	// Ni de base de données sans profil choisi : l'installation a besoin de savoir quoi installer.
	if ($step === 'database' && !isset($_SESSION['nf_install_preset'])) {
		return 'modules';
	}

	return $step;
}

$errors = [];
$old    = $_POST;
$done   = false; // passe à true après création de l'admin → écran final
$step   = nf_current_step($NF_CONFIG);

// --- Traitement des soumissions ---------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if (!hash_equals($CSRF, $_POST['csrf'] ?? '')) {
		$errors[] = lang('Session expirée, merci de recommencer l\'étape.');
	} elseif ($step === 'modules') {
		$errors = nf_handle_modules($NF_ROOT);
		if (!$errors) {
			nf_redirect('database');
		}
	} elseif ($step === 'database') {
		$errors = nf_handle_database($NF_CONFIG, $NF_ROOT);
		if (!$errors) {
			nf_redirect('admin');
		}
	} elseif ($step === 'admin') {
		$errors = nf_handle_admin($NF_CONFIG, $NF_LOCK);
		if (!$errors) {
			$done = true;
			$step = 'finish';
			@unlink($nf_fiche);
		}
	}
}

/**
 * Étape « profil » : retient le profil choisi et les modules cochés, ferme la sélection sur les
 * dépendances déclarées, et range le tout en session jusqu'à l'installation.
 *
 * On ne fait CONFIANCE À RIEN de ce qui arrive : seuls les modules appartenant réellement au profil
 * choisi sont retenus (un POST forgé ne peut pas faire installer autre chose), et les dépendances
 * manquantes sont ajoutées d'office — cocher « Palmarès » sans « Équipes » produirait sinon le 500
 * qui a fait abandonner le paquet allégé en juin 2026.
 */
function nf_handle_modules(string $root): array
{
	$presets = Installer::presets($root);
	$choisi  = (string) ($_POST['preset'] ?? '');

	if (!isset($presets[$choisi])) {
		return [lang('Profil inconnu — choisissez-en un dans la liste.')];
	}

	$profil  = $presets[$choisi];
	$coches  = array_values(array_intersect(
		array_map('strval', (array) ($_POST['modules'] ?? [])),
		$profil['module']
	));

	[$modules, $ajoutes] = Installer::close_requires($coches, $root);

	// Les widgets et thèmes du profil suivent, mais un widget dont un module requis n'est pas retenu
	// n'a rien à faire là : il ne s'afficherait pas (Widget::modules_manquants()). Le cœur est toujours là.
	$decl    = Installer::addon_declarations($root);
	$widgets = array_values(array_filter(
		$profil['widget'],
		static fn (string $w): bool => !array_filter(
			$decl['widget:'.$w]['requires'] ?? [],
			static fn (string $m): bool => !in_array($m, $modules, TRUE) && empty($decl['module:'.$m]['core'])
		)
	));

	$_SESSION['nf_install_preset']    = $choisi;
	$_SESSION['nf_install_selection'] = [
		'module' => $modules,
		'widget' => $widgets,
		'theme'  => $profil['theme'],
	];
	$_SESSION['nf_install_added']     = $ajoutes;

	return [];
}

/**
 * Étape « base de données » : teste la connexion, écrit la config, crée la base
 * au besoin, importe schéma + seed + migrations, puis installe TOUS les modules/widgets/thèmes
 * locaux (Installer::install_complete, modèle « tout bundlé »). Renvoie la liste d'erreurs (vide = OK).
 */
function nf_handle_database(string $config_dir, string $root): array
{
	$cfg = [
		'hostname' => trim($_POST['hostname'] ?? ''),
		'port'     => (int) ($_POST['port'] ?? 3306),
		'username' => trim($_POST['username'] ?? ''),
		'password' => (string) ($_POST['password'] ?? ''),
		'database' => trim($_POST['database'] ?? ''),
	];

	if ($cfg['hostname'] === '' || $cfg['username'] === '' || $cfg['database'] === '') {
		return [lang('Hôte, utilisateur et nom de la base sont obligatoires.')];
	}

	$test = Installer::test_db($cfg);
	if (!$test['ok']) {
		return [lang('Connexion impossible : %s', $test['error'])];
	}

	try {
		$server = Installer::connect($cfg, false);
		Installer::ensure_database($server, $cfg['database']);

		if (Installer::table_has_rows($server, 'nf_user')) {
			return [lang('La base « %s » contient déjà une installation NeoFrag. Choisissez une base vierge.', $cfg['database'])];
		}

		Installer::write_config($config_dir, $cfg);
		Installer::write_site_url($config_dir, Installer::request_origin($_SERVER));

		$db = Installer::connect($cfg);
		Installer::import_sql_file($db, $root . '/install/schema.sql');
		Installer::import_sql_file($db, $root . '/install/seed.sql');
		Installer::run_migrations($db, $root . '/migrations', null);

		// Installe le cœur (toujours) plus la sélection du profil. Sans sélection en session — cas
		// d'un accès direct — on retombe sur TOUT, le comportement historique « tout bundlé ».
		$summary = Installer::install_complete($db, $root, $_SESSION['nf_install_selection'] ?? NULL);
		$_SESSION['nf_install_summary'] = [
			'modules'  => $summary['installed_modules'],
			'widgets'  => $summary['installed_widgets'],
			'themes'   => $summary['installed_themes'],
			'homepage' => $summary['default_page'],
			'errors'   => $summary['errors'],
			'preset'   => $_SESSION['nf_install_preset'] ?? 'complete',
			'added'    => $_SESSION['nf_install_added'] ?? [],
		];

		$db->close();
	} catch (\Throwable $e) {
		return [lang('Échec de l\'initialisation de la base : %s', $e->getMessage())];
	}

	return [];
}

/** Étape « administrateur » : crée le super-admin, applique le nom du site, pose le verrou. */
function nf_handle_admin(string $config_dir, string $lock): array
{
	$site     = trim($_POST['site_name'] ?? '');
	$username = trim($_POST['username'] ?? '');
	$email    = trim($_POST['email'] ?? '');
	$pass     = (string) ($_POST['password'] ?? '');
	$pass2    = (string) ($_POST['password2'] ?? '');
	$wm       = (string) ($_POST['webmaster_password'] ?? '');
	$wm2      = (string) ($_POST['webmaster_password2'] ?? '');

	$errors = [];
	if ($site === '') {
		$errors[] = lang('Le nom du site est obligatoire.');
	}
	if ($username === '') {
		$errors[] = lang('Le pseudo administrateur est obligatoire.');
	} elseif (filter_var($username, FILTER_VALIDATE_EMAIL) !== FALSE) {
		$errors[] = lang('Un identifiant ne peut pas être une adresse email');
	}
	if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
		$errors[] = lang('Adresse email invalide.');
	}
	if (strlen($pass) < 8) {
		$errors[] = lang('Le mot de passe doit faire au moins 8 caractères.');
	}
	if ($pass !== $pass2) {
		$errors[] = lang('Les deux mots de passe ne correspondent pas.');
	}
	// Mot de passe webmaster : facultatif ici (peut être défini plus tard depuis Monitoring), mais
	// s'il est fourni il doit être valide et confirmé.
	if ($wm !== '' && strlen($wm) < 8) {
		$errors[] = lang('Le mot de passe webmaster doit faire au moins 8 caractères.');
	}
	if ($wm !== '' && $wm !== $wm2) {
		$errors[] = lang('Les deux mots de passe webmaster ne correspondent pas.');
	}
	if ($errors) {
		return $errors;
	}

	$cfg = Installer::read_db_config($config_dir);
	if ($cfg === null) {
		return [lang('Configuration de base de données introuvable, reprenez l\'étape précédente.')];
	}

	try {
		$db = Installer::connect($cfg);

		// Jamais un second administrateur par l'assistant. Il ne s'affiche sur un site installé que si
		// le verrou et la détection ont tous deux manqué (verrou perdu, base momentanément muette) ;
		// sans cette garde, quiconque passait alors par ici se créait un compte d'administrateur dans
		// la base en service (relevé le 2026-10-04, par check-serveur-web). Le verrou est reposé.
		if (Installer::table_has_rows($db, 'nf_user'))
		{
			$db->close();
			@file_put_contents($lock, gmdate('c') . "\n");

			return [lang('Ce site a déjà un administrateur : l\'installation est terminée.')];
		}

		Installer::create_admin($db, ['username' => $username, 'email' => $email, 'password' => $pass]);
		Installer::set_setting($db, 'nf_name', $site);

		if ($wm !== '') {
			Installer::set_webmaster_password($config_dir, $wm);
		}

		// Email « De » par défaut sur le DOMAINE d'installation (sinon le défaut noreply@neofrag.com
		// est rejeté par le MTA : un serveur n'envoie pas « au nom de » un domaine qu'il ne possède pas).
		// Jamais depuis une IP : « noreply@203.0.113.7 » est une adresse invalide que PHPMailer refuse,
		// et c'est exactement ce qu'une installation faite par IP — DNS pas encore posé — inscrivait.
		$host = preg_replace(['/:\d+$/', '/^www\./'], '', strtolower($_SERVER['HTTP_HOST'] ?? ''));
		if ($host !== '' && strpos($host, '.') !== false && !str_contains($host, 'localhost') && !filter_var($host, FILTER_VALIDATE_IP)) {
			Installer::set_setting($db, 'nf_contact', 'noreply@' . $host);
		}

		// Le wiki arrive vide : la documentation du produit ne vit que sur le site officiel, elle n'est plus
		// livrée ni chargée à l'installation (2026-10-09).

		// Mise en page de la VITRINE (paquet PRINCIPAL uniquement) : dispositions + thème vitrine actif.
		// Le code du thème vitrine (accueil ancré dans le thème) est bundlé à part ;
		// ce fichier ne porte que la mise en page, perdue à la réinstallation. Best-effort : un échec ne bloque pas l'install
		// (le site reste fonctionnel sur nebula). Appliqué APRÈS le seed (override nf_default_theme).
		if (is_file($vitrine_sql = __DIR__ . '/vitrine.sql')) {
			try {
				Installer::import_sql_file($db, $vitrine_sql);
			} catch (\Throwable $e) {
				error_log('[install] vitrine.sql ignoré : ' . $e->getMessage());
			}
		}

		// Paquet DÉMO : best-effort. demo.sql (dump cœur-riche) référence des tables de modules ; en
		// « tout bundlé » elles existent toutes, mais on garde le try/catch (un échec ne bloque pas l'install).
		if (is_file($demo_sql = __DIR__ . '/demo.sql')) {
			try {
				Installer::import_sql_file($db, $demo_sql);
			} catch (\Throwable $e) {
				error_log('[install] demo.sql ignoré : ' . $e->getMessage());
			}
		}

		$db->close();
	} catch (\Throwable $e) {
		return [lang('Création du compte impossible : %s', $e->getMessage())];
	}

	@file_put_contents($lock, gmdate('c') . "\n");
	unset($_SESSION['nf_install_csrf']);

	return [];
}

// --- Rendu -------------------------------------------------------------------
require __DIR__ . '/layout.php';
exit;
