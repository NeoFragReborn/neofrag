<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

//Camelcase to Underscored
function cc2u($string): string
{
	return strtolower(preg_replace('/([^A-Z])([A-Z])/', '\\1_\\2', $string));
}

//Underscored to lower-camelcase
function u2lcc($string): string
{
	$string = strtolower(preg_replace('/_+/', '_', trim($string, '_')));
	if (preg_match_all('/_(.?)/', $string, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER))
	{
		$count = 0;
		foreach ($matches as $match)
		{
			$string = substr_replace($string, strtoupper($match[1][0]), $match[0][1] - $count++, 2);
		}
	}

	return $string;
}

//Underscored to upper-camelcase
function u2ucc($string): string
{
	return ucfirst(u2lcc($string));
}

function in_string($needle, $haystack, $strict = TRUE): bool
{
	$needle = (string)$needle;

	if (is_empty($needle))
	{
		return FALSE;
	}

	if ($strict)
	{
		return strpos($haystack, $needle) !== FALSE;
	}
	else
	{
		return stripos($haystack, $needle) !== FALSE;
	}
}

function is_empty($data): bool
{
	if (is_array($data))
	{
		return !$data;
	}
	else
	{
		return (string)$data === '';
	}
}

function url_title($string): string
{
	static $strings = [];

	$string = (string)$string;

	if (!array_key_exists($string, $strings))
	{
		$output = strip_tags(utf8_html_entity_decode($string));

		if (function_exists('transliterator_transliterate'))
		{
			$output = transliterator_transliterate('Any-Latin; Latin-ASCII; [\u0080-\u7fff] remove', $output);
		}
		else
		{
			static $a, $b;

			if ($a === NULL)
			{
				$chars = [
					'a'  => 'ÀÁÂÃÄÅÆàáâãäå',
					'ae' => 'æ',
					'c'  => 'Çç',
					'e'  => 'ÈÉÊËèéêë',
					'i'  => 'ÌÍÎÏìíîï',
					'n'  => 'Ññ',
					'o'  => 'ÒÓÔÕÖòóôõö',
					'oe' => 'Œœ',
					'u'  => 'ÙÚÛÜùúûü',
					'y'  => 'Ýýÿ',
					'-'  => '_ '
				];

				$a = $b = [];
				foreach ($chars as $key => $value)
				{
					foreach (preg_split('/(?<!^)(?!$)/u', $value) as $char)
					{
						$a[] = $char;
						$b[] = $key;
					}
				}
			}

			$output = str_replace($a, $b, $output);
		}

		$strings[$string] = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($output)), '-');
	}

	return $strings[$string];
}

function str_nat($a, $b, $data = NULL): int
{
	if ($data === NULL || !is_callable($data))
	{
		$data = function($a){
			return $a;
		};
	}

	return strnatcasecmp((string) url_title($data($a)), (string) url_title($data($b)));
}

function escape_html_tags($string, $callback): string
{
	$offset = 0;
	$string = '>'.$string;

	while ($offset < strlen($string) && preg_match('_>([^<]+(</)?)_', $string, $match, PREG_OFFSET_CAPTURE, $offset))
	{
		$offset = $match[1][1];

		if (!isset($match[2]))
		{
			$replacement = $callback($match[1][0]);
			$string      = substr_replace($string, $replacement, $offset, strlen($match[1][0]));
			$offset     += strlen($replacement);
		}
		else
		{
			$offset += strlen($match[1][0]);
		}
	}

	return substr($string, 1);
}

function strtoarray($delimiter, $string, $limit = PHP_INT_MAX): array
{
	return !is_empty($string) ? explode($delimiter, $string, $limit) : [];
}

function strtolink($string, $is_html = FALSE)
{
	if ($is_html)
	{
		return escape_html_tags($string, 'strtolink');
	}

	//regex by @diegoperini
	$string = preg_replace_callback('_(?:(?:https?|ftp)://)(?:\S+(?::\S*)?@)?(?:(?!10(?:\.\d{1,3}){3})(?!127(?:\.\d{1,3}){3})(?!169\.254(?:\.\d{1,3}){2})(?!192\.168(?:\.\d{1,3}){2})(?!172\.(?:1[6-9]|2\d|3[0-1])(?:\.\d{1,3}){2})(?:[1-9]\d?|1\d\d|2[01]\d|22[0-3])(?:\.(?:1?\d{1,2}|2[0-4]\d|25[0-5])){2}(?:\.(?:[1-9]\d?|1\d\d|2[0-4]\d|25[0-4]))|(?:(?:[a-z\x{00a1}-\x{ffff}0-9]+-?)*[a-z\x{00a1}-\x{ffff}0-9]+)(?:\.(?:[a-z\x{00a1}-\x{ffff}0-9]+-?)*[a-z\x{00a1}-\x{ffff}0-9]+)*(?:\.(?:[a-z\x{00a1}-\x{ffff}]{2,})))(?::\d{2,5})?(?:/[^\s]*)?_iuS', function($match){
		return '<a href="'.$match[0].'">'.str_shortener($match[0], 50).'</a>';
	}, $string);

	// Ici et non dans la fonction ci-dessous : refaite à chaque texte, elle oublierait les pseudos du précédent.
	static $membres = [];

	return preg_replace_callback('_@((?:&quot;(.+?)&quot;)|([^@\s]+))_', function($match) use (&$membres){
		$username = !empty($match[3]) ? $match[3] : $match[2];

		// Le seul pseudo rencontré : la première arobase lisait tous ceux du site. La base confond majuscules et accents, d'où
		// la seconde comparaison.
		if (!array_key_exists($username, $membres))
		{
			$membres[$username] = NULL;

			foreach (NeoFrag()->db->standalone(static fn ($db) => $db->select('id', 'username')->from('nf_user')->where('username', $username)->where('deleted', FALSE)->order_by('id')->get()) as $user)
			{
				if ($user['username'] === $username)
				{
					$membres[$username] = (int) $user['id'];

					break;
				}
			}
		}

		return ($user_id = $membres[$username]) !== NULL ? NeoFrag()->user->link($user_id, $username, '@') : $match[0];
	}, $string);
}

function unique_id($list = []): string
{
	// CSPRNG obligatoire : ces IDs servent de secrets (ID de session, tokens de reset
	// mot de passe / validation email, jetons CSRF) — uniqid() était prédictible.
	do
	{
		$id = bin2hex(random_bytes(16));
	}
	while ($list && in_array($id, $list));

	return $id;
}

function is_valid_email($email): bool
{
	return filter_var($email, FILTER_VALIDATE_EMAIL) !== FALSE;
}

function is_valid_url($url): bool
{
	$url = (string)$url; // strict_types : éviter la TypeError si un non-string (ex. ID int) arrive ici
	return preg_match('/^(tel|geo):.+/', $url) || filter_var($url, FILTER_VALIDATE_URL) !== FALSE;
}

function utf8_htmlentities($string, $flags = ENT_COMPAT): string
{
	// (string) : appelé avec des objets stringables (Label, Lang…) ; strict_types ferait sinon
	// lever une TypeError à htmlentities().
	return htmlentities((string)$string, $flags, 'UTF-8') /* codage: la fonction d’enregistrement elle-même */;
}

/**
 * Le même texte, ses accents écrits tels quels : « é » plutôt que `&eacute;`, huit caractères pour un seul. Il s'affiche
 * pareil, et tient dans une colonne de cent caractères quand il en fait cent. Ce qui protège la page (`&lt;`, `&gt;`,
 * `&amp;`, `&quot;`, `&apos;`) reste codé : un texte riche ne change pas de sens.
 */
function nf_texte_compact(string $texte): string
{
	return (string) preg_replace_callback('/&(?!(?:lt|gt|amp|quot|apos);)[a-z][a-z0-9]*;/i', static fn (array $m): string => utf8_html_entity_decode($m[0]), $texte);
}

/**
 * Les façons dont un même texte peut être rangé : codé par le formulaire (« Zo&eacute; »), ou ses accents tels quels (inscrit
 * par un service extérieur, ou raccourci pour tenir dans sa colonne). Pour retrouver un pseudo, chercher les deux : un membre
 * au nom accentué ne se trouvait qu'écrit comme il l'avait été (audit du 2026-12-29).
 *
 * @return list<string> la forme codée d'abord
 */
function nf_ecritures(string $texte): array
{
	$code = utf8_htmlentities(utf8_html_entity_decode($texte));

	return array_values(array_unique([$code, nf_texte_compact($code)]));
}

/**
 * Les conditions d'une recherche de `$mot` dans des colonnes, à donner telles quelles à `where(...)`. Le mot est cherché dans
 * toutes les écritures où un texte peut être rangé (codé par le formulaire, accents tels quels, brut) : un titre accentué
 * écrit dans l'administration ne se trouvait pas (2026-12-29). `%`, `_` et `\` se cherchent comme n'importe quel signe.
 *
 * Avec `$exclure`, aucune colonne ne doit contenir le mot.
 *
 * @param list<string> $colonnes
 * @return list<string> nom, valeur, opérateur, nom, valeur… sans opérateur final : il relierait la condition SUIVANTE
 */
function nf_recherche(string $mot, array $colonnes, bool $exclure = FALSE): array
{
	$conditions = [];
	$formes     = array_unique([...nf_ecritures($mot), utf8_html_entity_decode($mot)]);

	foreach ($colonnes as $colonne)
	{
		foreach ($formes as $forme)
		{
			array_push($conditions, $colonne.($exclure ? ' NOT LIKE' : ' LIKE'), '%'.addcslashes($forme, '%_\\').'%', $exclure ? 'AND' : 'OR');
		}
	}

	array_pop($conditions);

	return $conditions;
}

/** Un texte pour comparer ou trier : décodé, sans casse ni accents. « Été », « &Eacute;t&eacute; » et « ete » y sont le même. */
function nf_texte_plat(mixed $texte): string
{
	// Gardé d'un appel à l'autre : le recréer à chaque ligne d'une liste coûtait quarante fois la comparaison.
	static $sans_accents = NULL;

	$texte = nf_texte_brut($texte);

	// Une date, un nombre, un mot anglais : rien à translittérer.
	if (preg_match('/[^\x00-\x7F]/', $texte))
	{
		$sans_accents ??= class_exists('Transliterator') ? \Transliterator::create('Any-Latin; Latin-ASCII') : NULL;
		$texte          = $sans_accents ? (string) $sans_accents->transliterate($texte) : $texte;
	}

	return mb_strtolower($texte);
}

/** Ce texte contient-il ce mot ? Sans casse ni accents, quelle que soit la façon dont chacun est écrit. */
function nf_contient(mixed $texte, string $mot): bool
{
	return $mot === '' || str_contains(nf_texte_plat($texte), nf_texte_plat($mot));
}

function utf8_html_entity_decode($string, $flags = ENT_COMPAT): string
{
	return html_entity_decode((string)$string, $flags, 'UTF-8');
}

/**
 * Un texte, prêt à poser dans une page — en contenu comme en attribut.
 *
 * Le site range ses textes codés pour le web : le formulaire écrit « é » `&eacute;` et « — » `&mdash;`
 * (`utf8_htmlentities()` à l'enregistrement), l'API code les balises. D'autres arrivent bruts : le SQL
 * livré, un service extérieur, une traduction. Échapper un texte déjà codé le codait une seconde fois
 * — `&amp;eacute;`, que la page affichait « &eacute; » (titres de conversation, Boutique, Dons, nom
 * du site… vu par le mainteneur le 2026-10-05) ; ne pas l'échapper laissait passer la balise d'un texte
 * brut. On décode donc d'abord, puis on échappe une seule fois : juste, quelle que soit l'origine.
 *
 * `$max` raccourcit le texte DÉCODÉ — une entité n'est jamais coupée en deux — et finit par « … ».
 *
 * Seule exception, que `check-double-codage` demande d'annoter : ce qui doit se lire tel quel,
 * entités comprises (une ligne du journal, le JSON posé dans un attribut).
 */
function nf_texte(mixed $texte, int $max = 0): string
{
	$texte = nf_texte_brut($texte);

	if ($max > 0 && mb_strlen($texte) > $max)
	{
		$texte = rtrim(mb_substr($texte, 0, $max - 1)).'…';
	}

	return htmlspecialchars($texte, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); // codage: la fonction elle-même
}

/**
 * Une adresse e-mail laissée par un visiteur, telle que l'administration peut la montrer : entière, sauf sur une
 * démonstration — tout visiteur y est administrateur, et lisait les adresses que d'autres avaient laissées dans la
 * newsletter ou une candidature jusqu'à la remise à zéro (audit du 2026-11-02). `a•••@exemple.org` y suffit.
 */
function nf_email_visible(string $email): string
{
	if (!function_exists('nf_demo') || !nf_demo())
	{
		return $email;
	}

	[$local, $domaine] = array_pad(explode('@', $email, 2), 2, '');

	return mb_substr($local, 0, 1).'•••'.($domaine !== '' ? '@'.$domaine : '');
}

/**
 * Un CONTENU — ce qu'un administrateur a écrit, le nom d'un groupe… — passé là où l'on attend un texte de l'interface,
 * comme le titre d'un libellé, que sa bibliothèque traduit. Rendu tel quel : lang() laisse passer un objet.
 *
 * Le groupe « Modérateur » portait le même nom qu'un texte du module access : hors du français, chaque page qui le
 * montrait le cherchait dans les traductions du cœur, et écrivait « Unfound lang » au journal (2026-10-16, trouvé par
 * la recette).
 */
function nf_contenu(string $texte): Stringable
{
	return new class($texte) implements Stringable
	{
		public function __construct(private readonly string $texte)
		{
		}

		public function __toString(): string
		{
			return $this->texte;
		}
	};
}

/**
 * Un texte saisi dans l'éditeur riche, prêt pour la page : son HTML assaini s'il en est, sinon l'ancien
 * texte mis en forme par bbcode(). Les valeurs qu'un formulaire form2 rangeait CODÉES (`&lt;p&gt;&lt;img…`,
 * jusqu'au 2026-10-05 : une image de signature s'affichait en code) sont d'abord décodées — elles
 * s'affichent sans être ressaisies.
 */
function nf_contenu_editeur(mixed $valeur): string
{
	$texte = trim((string) $valeur);

	if (preg_match('#^&lt;(?:p|div|h[1-6]|ul|ol|blockquote|figure|pre|table|img|a|strong|em|span)\b#i', $texte))
	{
		$texte = nf_texte_brut($texte);
	}

	if (preg_match('#^<(?:p|div|h[1-6]|ul|ol|blockquote|figure|pre|table|hr|img)[\s>/]#i', $texte))
	{
		return custom_emojis(sanitize_html($texte));
	}

	return bbcode($texte);
}

/**
 * Du HTML (celui de l'éditeur riche, d'un modèle de courriel) mis en TEXTE lisible : les titres et
 * paragraphes deviennent des blocs séparés d'une ligne vide, les listes des puces « • » ou des numéros,
 * un lien son texte suivi de son adresse ; les entités sont décodées, styles et scripts écartés.
 *
 * Écrite pour le message de bienvenue de la messagerie (Talks\Security::texte_depuis_html(), 2026-10-04),
 * elle sert aussi la version texte des courriels : un simple strip_tags() y collait les paragraphes — le
 * lien de validation d'une inscription se lisait « navigateur :https://…/validation/…Si tu n'es pas… »,
 * cassé dans une messagerie qui n'affiche que le texte (épreuve du 2026-10-05).
 */
function nf_texte_depuis_html(string $html): string
{
	if (trim($html) === '')
	{
		return '';
	}

	$document = new \DOMDocument();
	$ancien   = libxml_use_internal_errors(TRUE);
	$document->loadHTML('<?xml encoding="utf-8"?><div>'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
	libxml_clear_errors();
	libxml_use_internal_errors($ancien);

	$blocs = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'pre', 'table', 'tr', 'hr'];

	$parcourir = function (\DOMNode $noeud) use (&$parcourir, $blocs): string {
		$texte = '';

		foreach ($noeud->childNodes as $enfant)
		{
			if ($enfant instanceof \DOMText)
			{
				$texte .= preg_replace('/\s+/u', ' ', $enfant->nodeValue ?? '');
				continue;
			}

			if (!$enfant instanceof \DOMElement)
			{
				continue;
			}

			$balise = strtolower($enfant->tagName);

			if (in_array($balise, ['script', 'style'], TRUE))
			{
				continue;
			}

			if ($balise === 'br')
			{
				$texte .= "\n";
			}
			else if ($balise === 'li')
			{
				$liste  = $enfant->parentNode instanceof \DOMElement ? strtolower($enfant->parentNode->tagName) : 'ul';
				$rang   = 1;

				for ($frere = $enfant->previousSibling; $frere; $frere = $frere->previousSibling)
				{
					$rang += $frere instanceof \DOMElement && strtolower($frere->tagName) === 'li' ? 1 : 0;
				}

				$texte .= "\n".($liste === 'ol' ? $rang.'. ' : '• ').trim($parcourir($enfant));
			}
			else if ($balise === 'a')
			{
				$libelle = trim($parcourir($enfant));
				$adresse = trim($enfant->getAttribute('href'));
				$texte  .= $adresse !== '' && $adresse !== $libelle && preg_match('#^(https?://|mailto:)#i', $adresse) ? ($libelle !== '' ? $libelle.' ('.$adresse.')' : $adresse) : $libelle;
			}
			else if (in_array($balise, $blocs, TRUE))
			{
				$texte .= "\n\n".trim($parcourir($enfant))."\n\n";
			}
			else
			{
				$texte .= $parcourir($enfant);
			}
		}

		return $texte;
	};

	$texte = html_entity_decode($parcourir($document->documentElement ?? $document), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	$texte = preg_replace('/[ \t]+\n/u', "\n", $texte);
	$texte = preg_replace('/\n[ \t]+/u', "\n", $texte);
	$texte = preg_replace('/\n{3,}/u', "\n\n", $texte);

	return trim((string) $texte);
}

/**
 * Le même texte, tel qu'il se lit hors d'une page : l'objet d'un courriel, un message Discord, une
 * donnée qu'un script pose avec `textContent`. Cf. nf_texte().
 */
function nf_texte_brut(mixed $texte): string
{
	return html_entity_decode((string) $texte, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function utf8_string($string, $default = '')
{
	$encoding = mb_detect_encoding($string, 'auto', TRUE);

	if ($encoding != 'UTF-8')
	{
		$string = mb_convert_encoding($string, 'UTF-8', $encoding ?: $default ?: 'ASCII');
	}

	return $string;
}

function str_shortener($string, $max_length, $end = '&#8230;'): string
{
	if (strlen($string) <= $max_length)
	{
		return $string;
	}
	else
	{
		if (utf8_html_entity_decode($end) === $end)
		{
			$max_length -= strlen($end);
		}

		for ($i = $max_length; $i > 1; $i--)
		{
			if (in_array(substr($string, $i, 1), str_split(' .,;:!?-_"')) &&
				in_array(substr(url_title($string), $i - 1, 1), array_merge(range('a', 'z'), range('A', 'Z'), range(0, 9))))
			{
				return substr($string, 0, $i).$end;
			}
		}

		return substr($string, 0, $max_length).$end;
	}
}

// Rend du contenu riche stocké (HTML de l'éditeur TinyMCE) de façon sûre : auto-lien des URLs/@mentions
// puis sanitization serveur (allow-list, anti XSS stocké). Garde le nom historique `bbcode()` car
// appelé par de nombreuses vues ; la conversion BBCode→HTML legacy a été retirée (plus aucun contenu
// BBCode : fork vidé, l'éditeur produit du HTML).
function bbcode($string): string
{
	// custom_emojis() APRÈS sanitize_html : on injecte un <img> à src contrôlée (notre upload) pour des
	// noms allowlistés (DB) → pas re-filtré par HTMLPurifier, et no-op s'il n'y a aucun emoji custom.
	return custom_emojis(sanitize_html(nl2br(strtolink((string)$string, TRUE))));
}

/** Map des emojis custom : ':nom:' → balise <img>. Chargée une fois par requête (cache statique). */
function custom_emojis_map(): array
{
	static $map = NULL;

	if ($map === NULL)
	{
		$map = [];

		try
		{
			foreach (NeoFrag()->db->select('name', 'image_id')->from('nf_custom_emojis')->get(FALSE) as $e)
			{
				if (!empty($e['image_id']) && ($url = NeoFrag()->model2('file', (int)$e['image_id'])->path()))
				{
					$token       = ':'.$e['name'].':';
					$map[$token] = '<img class="nf-emoji" src="'.$url.'" alt="'.nf_texte($token).'" title="'.nf_texte($token).'" style="height:1.4em;width:auto;vertical-align:text-bottom;">';
				}
			}
		}
		catch (\Throwable $e)
		{
			$map = [];
		}
	}

	return $map;
}

/** Remplace les ':nom:' déclarés par leur <img>. $map injectable (tests) ; sinon chargée depuis la DB. */
function custom_emojis($html, ?array $map = NULL): string
{
	$map = $map ?? custom_emojis_map();

	return $map ? strtr((string)$html, $map) : (string)$html;
}

/**
 * Marque les mots cherchés dans un extrait, et cadre l'extrait sur la première occurrence.
 *
 * Deux défauts bien réels tenaient dans la dernière ligne, et ils rendaient une page d'ERREUR au
 * visiteur qui cherchait un mot courant — `/fr/search?q=le` répondait 404 sur une installation de
 * démonstration parfaitement saine :
 *
 *   - `strpos()` rend FALSE quand le mot ne figure pas dans CE champ-ci, ce qui arrive tout le
 *     temps puisque la requête SQL cherche dans PLUSIEURS colonnes. Un sujet intitulé « Salut tout
 *     le monde ! » répond à « le » par son TITRE, et le message affiché sous lui ne contient pas le
 *     mot. `substr($s, FALSE)` lève alors une TypeError en PHP 8 ; le dispatcher l'attrape, vide la
 *     sortie et rend une page d'erreur à la place des résultats ;
 *   - MySQL compare **sans les accents**, PHP non : `'éléphant' LIKE '%ele%'` est VRAI côté base et
 *     faux pour `/ele/i`. La ligne remontait donc dans les résultats sans qu'un seul mot n'y soit
 *     marqué — et on retombait sur le même FALSE. Sur un site francophone, c'est la règle plus que
 *     l'exception.
 *
 * Le second est corrigé à la source : le motif accepte les variantes accentuées de chaque lettre,
 * ce qui aligne le marquage sur ce que la base a réellement trouvé. Le premier reste légitime — le
 * mot peut n'être que dans le titre — et l'extrait commence alors au début du texte, ce qu'un
 * lecteur comprend, plutôt que de faire échouer la page entière.
 *
 * @param string[] $keywords mots cherchés, tels que saisis
 */
function highlight($string, $keywords, $max_length = 256): string
{
	// Équivalences de `utf8mb4_general_ci`, réduites aux lettres latines qu'un francophone tape.
	// La table est indexée par CHAQUE variante : chercher « éléphant » doit marquer « elephant »
	// aussi bien que l'inverse, exactement comme la base les confond.
	static $classes = NULL;

	if ($classes === NULL)
	{
		$classes = [];

		foreach (['aàáâãäå', 'cç', 'eèéêë', 'iìíîï', 'nñ', 'oòóôõö', 'uùúûü', 'yýÿ'] as $groupe)
		{
			foreach (preg_split('//u', $groupe, -1, PREG_SPLIT_NO_EMPTY) as $lettre)
			{
				$classes[$lettre] = $groupe;
			}
		}
	}

	$motifs = [];

	foreach ((array)$keywords as $mot)
	{
		if (($mot = (string)$mot) === '')
		{
			continue;
		}

		$motif = '';

		foreach (preg_split('//u', $mot, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $lettre)
		{
			$bas    = mb_strtolower($lettre, 'UTF-8');
			$motif .= isset($classes[$bas]) ? '['.$classes[$bas].']' : preg_quote($lettre, '/');
		}

		$motifs[] = $motif;
	}

	$texte = nf_texte(strip_tags(bbcode($string)));

	// Sans mot, pas de motif : une alternance vide marquerait CHAQUE position du texte. Une entité (`&amp;`) n'est pas un mot.
	$motif = $motifs ? '/&(?:#\d+|\w+);(*SKIP)(*FAIL)|'.implode('|', $motifs).'/iu' : NULL;

	// L'extrait part du premier mot trouvé. Il se raccourcit AVANT de recevoir ses balises : coupé après, il finissait parfois
	// au milieu d'un `<br />`, et la suite de la page se rangeait dans le résultat (2026-12-30).
	if ($motif && preg_match($motif, $texte, $trouve, PREG_OFFSET_CAPTURE))
	{
		$texte = substr($texte, $trouve[0][1]);
	}

	if (strlen($texte) > $max_length)
	{
		// Ni un caractère ni une entité à moitié.
		$court = mb_scrub(str_shortener($texte, $max_length, ''), 'UTF-8');
		$texte = preg_replace('/(?:&#?\w*|\?)$/', '', $court).'&#8230;';
	}

	return nl2br($motif ? preg_replace($motif, '<mark>\0</mark>', $texte) ?? $texte : $texte);
}

function version_format($version): string
{
	$rc = '';

	if (preg_match('/(.*?) (RC\d+)?$/', $version, $match))
	{
		list(, $version, $rc) = $match;
	}

	return strtolower(trim(preg_replace('/[^\d.]/', '', $version), '.').$rc);
}

function print_number($number, $decimals = 0)
{
	return (string)(float)$number === (string)$number ? number_format($number, $decimals, ',', '&nbsp;') : $number;
}
