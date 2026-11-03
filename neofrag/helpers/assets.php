<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

function is_asset($extension = NULL): bool
{
	return !in_array($extension ?: extension($_SERVER['REQUEST_URI']), ['', 'php', 'json', 'txt', 'xml']);
}

/**
 * Ce que Output::asset() a le droit de servir : les ressources du produit, et ce que les membres publient.
 *
 * Toute adresse à extension passe par Output::asset() (is_asset()), qui lit le fichier DEPUIS LA RACINE du site,
 * préfixe de langue retiré. Sans cette garde, il servait n'importe lequel : `/fr/logs/php.log` rendait le journal de
 * la démo (2026-10-16), et de même `/fr/backups/…`, les pièces jointes privées `/fr/upload/forum/…`, `/fr/cache/…`
 * ou `/fr/.github/…`. Les configurations livrées refusent `/logs/…`, mais aucune ne voit le même chemin derrière une
 * langue : il n'existe pas sur le disque, le serveur web le confie donc au site.
 *
 * D'où la liste de ce qui SE SERT, plutôt que de ce qui se cache : un dossier ajouté demain reste fermé.
 */
function nf_asset_servi(string $chemin): bool
{
	// Ni segment caché (.git, .github, .env), ni remontée (..), ni chemin absolu, ni barre inverse — ni segment fini
	// par un point ou une espace, que Windows efface (`upload/forum./x` y désigne `upload/forum/x`).
	if ($chemin === '' || preg_match('#(?:^|/)\.|^/|//|\\\\|\x00|[. ](?:/|$)#', $chemin))
	{
		return FALSE;
	}

	[$racine] = explode('/', $chemin, 2);

	// Les envois des membres, sauf les pièces jointes et le gestionnaire de fichiers : leur module les sert à qui a le
	// droit de les voir (upload/files/ depuis le 2026-11-02).
	if ($racine === 'upload')
	{
		return !preg_match('#^upload/(?:forum|talks|files)/#i', $chemin);
	}

	// Les ressources du produit, et seulement ce qu'un navigateur charge : feuilles, scripts, images, polices, médias.
	return in_array($racine, ['css', 'js', 'images', 'fonts', 'themes', 'modules', 'widgets'], TRUE)
		&& in_array(strtolower(extension($chemin)), ['css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'ico', 'webp', 'avif', 'eot', 'ttf', 'otf', 'woff', 'woff2', 'mp4', 'webm', 'mp3', 'ogg'], TRUE);
}

function icon($icon): string
{
	if (preg_match('/^(fa[bsrld] fa-.+)/', $icon, $match))
	{
		return '<i class="icon '.$match[0].' fa-fw"></i>';
	}
	else if (preg_match('/^pe-7s-.+/', $icon, $match))
	{
		return '<i class="icon '.$match[0].'"></i>';
	}

	return '<i class="icon">'.$icon.'</i>';
}

function path($file, $file_type = '', $caller = NULL): string
{
	if (is_valid_url($file))
	{
		return $file;
	}

	if (!in_array($file_type, ['images', 'css', 'js', 'fonts']))
	{
		return url($file_type.'/'.$file);
	}

	if (!$caller)
	{
		$caller = Neofrag()->output->theme() ?: Neofrag();
	}

	if ($path = $caller->__path('assets', $file_type.'/'.$file))
	{
		return url($path);
	}
	else if (check_file($file))
	{
		return url($file);
	}

	return url($file_type.'/'.$file);
}

/**
 * Version de cache d'un asset = mtime du fichier résolu (overrides inclus). Lie le ?v= au fichier :
 * toute modification (édition/upload) invalide automatiquement le cache du navigateur, sans bump manuel
 * de nf_version_css. Retourne 0 si le fichier n'est pas localisable (URL externe, introuvable) → l'appelant
 * retombe alors sur nf_version_css.
 */
function asset_version($file, $file_type = '', $caller = NULL): int
{
	if (is_valid_url($file) || !in_array($file_type, ['images', 'css', 'js', 'fonts']))
	{
		return 0;
	}

	if (!$caller)
	{
		$caller = Neofrag()->output->theme() ?: Neofrag();
	}

	if (($rel = $caller->__path('assets', $file_type.'/'.$file)) && is_file($abs = NEOFRAG_CMS.'/'.$rel))
	{
		return (int) @filemtime($abs);
	}

	return 0;
}

/**
 * Le `?v=` d'une feuille de style ou d'un script : la date du fichier (asset_version()) ET le compteur des réglages
 * (`nf_version_css`). Une feuille de thème est un gabarit PHP qui lit ses réglages — couleurs, images,
 * braises… — : changer un réglage doit changer son adresse, sinon le navigateur garde l'ancienne feuille. Les pages
 * de réglages des thèmes font avancer `nf_version_css` à chaque enregistrement ; depuis que le `?v=` suivait la
 * seule date du fichier, ce compteur n'était plus lu (trouvé le 2026-10-06 en éprouvant un réglage de Forge :
 * un réglage changé ne se voyait pas, pas plus qu'une nouvelle couleur d'accent sur un autre thème).
 */
function nf_version_asset(string $file, string $file_type, $caller = NULL): string
{
	$date     = asset_version($file, $file_type, $caller);
	$reglages = (int) NeoFrag()->config->nf_version_css;

	if ($date && $reglages)
	{
		return $date.'-'.$reglages;
	}

	return $date || $reglages ? (string) ($date ?: $reglages) : '';
}

function image($file, $caller = NULL): string
{
	return path($file, 'images', $caller);
}

/**
 * L'adresse du favicon du site : celui téléversé dans les réglages, sinon celui du cœur.
 *
 * La résolution était écrite deux fois — dans le gabarit principal et, depuis que `/favicon.ico` est
 * servi à la racine, dans le contrôleur des réglages. Deux copies d'une même règle finissent par
 * diverger ; et le modèle générique ne déclarant pas `path()`, chaque copie faisait trébucher
 * l'analyse statique. Une seule fonction, typée, employée par les deux.
 */
function favicon_url(): string
{
	$config = NeoFrag()->config;

	if ($config->nf_favicon)
	{
		$fichier = NeoFrag()->model2('file', $config->nf_favicon);

		if (method_exists($fichier, 'path') && ($chemin = $fichier->path()))
		{
			return (string) $chemin;
		}
	}

	return image('favicon.png');
}

function css($file, $caller = NULL): string
{
	return path($file, 'css', $caller);
}

function js($file, $caller = NULL): string
{
	return path($file, 'js', $caller);
}

/**
 * Le nonce de la politique de contenu pour cette réponse, et l'attribut à poser sur un <script> en ligne.
 *
 * Le nonce se pose À L'ÉCRITURE, par le code qui écrit le script (audit du 2026-11-02). Le filtre de sortie d'index.php le
 * posait sur tout <script> en ligne de la page finale : un script injecté par une faille le recevait aussi, et la
 * politique n'arrêtait rien. Un fragment AJAX reprend le nonce de la page qui l'a demandé (en-tête X-NF-Nonce, cf.
 * index.php), et NF.runScripts() n'exécute que les scripts qui le portent.
 */
function nf_nonce(): string
{
	return (string) ($GLOBALS['nf_csp_nonce'] ?? '');
}

function nf_nonce_attr(): string
{
	return ($nonce = nf_nonce()) !== '' ? ' nonce="'.$nonce.'"' : '';
}
