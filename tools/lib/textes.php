<?php
declare(strict_types=1);

/**
 * textes — reconnaître, dans une source PHP, un gabarit ou un script, les textes français écrits en dur.
 *
 * Diffusion : publique
 *
 * Pourquoi
 * --------
 * `check-textes-en-dur` portait ces fonctions, et s'exécute dès qu'on l'inclut : rien ne pouvait les éprouver. Il disait
 * « aucun texte en dur » alors que cinq restaient (2026-12-30) : un attribut écrit dans une chaîne PHP ou JavaScript
 * (`'<button aria-label="Fermer">'`) partait avec sa balise au nettoyage, et un script assemblé par des chaînes PHP n'était
 * jamais lu comme un script. Elles vivent ici, avec leurs essais (`tests/Unit/ToolsTextesTest.php`).
 *
 * Usage
 * -----
 *   foreach (textes_php($source) as [$ligne, $texte]) { … }   // un fichier PHP, gabarit compris ; lignes à partir de 1
 *   foreach (textes_js($code) as [$ligne, $texte]) { … }      // un script ; lignes à partir de 0
 */

/**
 * Les appels dont l'argument est traduit, ou n'est pas destiné à l'interface.
 *
 * `lang()` reçoit le texte SOURCE : c'est là que le français a sa place. Les autres ne sont là
 * que parce qu'ils ne s'adressent pas à un œil humain.
 */
const APPELS_EXEMPTS = [
    // la source d'une traduction
    'lang',
    // pour la machine
    'preg_match', 'preg_match_all', 'preg_replace', 'preg_replace_callback', 'preg_split', 'define',
];

/**
 * Les méthodes qui traduisent leur argument — MAIS seulement sur un CHAMP de formulaire.
 *
 * `Labelable::title()` (un champ) appelle `lang()` ; `Label::title()`, `Panel::title()`,
 * `Panel::heading()`, `Modal::__invoke()` et `Label::label()` NE LE FONT PAS. Les ranger tous
 * ensemble dans les exemptions était une supposition, et elle cachait trente et un titres d'écran
 * écrits en français en dur, servis tels quels aux six langues (2026-10-15). On regarde donc qui
 * reçoit l'appel, en remontant la chaîne jusqu'à un constructeur de champ.
 */
const APPELS_DE_CHAMP = ['title', 'placeholder', 'info'];

/** Ce qui, au bout de la chaîne, prouve qu'on est sur un champ de formulaire. */
const CONSTRUCTEURS_DE_CHAMP = ['form2', 'form_captcha'];

/**
 * Les appels qui s'adressent au DÉVELOPPEUR : tout ce qui est écrit dedans, même à travers un
 * `sprintf()`, part aux journaux ou dans un diagnostic, jamais à l'écran d'un visiteur.
 */
const APPELS_DEVELOPPEUR = ['trigger_error', 'error_log', 'debug', 'nf_refus', 'nf_journaliser_erreur',
    'erreur_sql',        // `new Erreur_SQL(…)` : une requête refusée, pour le journal ; l'écran dit sa propre phrase, traduite
    '_sans_destination', // un don reçu et non enregistré : passe son motif à nf_journaliser_erreur()
];

/**
 * Les clés dont la valeur n'est pas un texte à passer par lang() ICI : une identité (`author`…), ou
 * un texte que le produit traduit plus loin, au nom du bon module — le gabarit de notification
 * (`notif_message`, traduit par le trait `Publishable_Content` avec son `%s`), le libellé d'un type
 * de la corbeille (`label` dans `trash_types()`). `check-langs` exige leurs traductions.
 */
const CLES_EXEMPTES = ['author', 'license', 'link', 'email', 'lang', 'locale', 'notif_message'];

/** Les clés dont la valeur est, par nature, un texte d'interface. */
const CLES_LIBELLES = ['title', 'label', 'description', 'placeholder', 'tagline'];

/** Les noms de langues, écrits dans leur langue : un sélecteur de langue les montre ainsi, exprès. */
const NOMS_DE_LANGUES = ['Français', 'English', 'Deutsch', 'Español', 'Italiano', 'Português'];

/** Les attributs qu'un visiteur lit ou entend. */
const ATTRIBUTS_LUS = 'title|placeholder|alt|label|aria-label|aria-description|aria-roledescription|aria-placeholder|aria-valuetext|value|data-confirm(?:-(?:title|ok|cancel))?|data-(?:bs-)?(?:original-title|title|content|label|placeholder|message|text)|data-(?:on|off)-(?:title|desc)';

const MOTS_FORTS  = 'aucun|aucune|votre|vos|veuillez|jour|nuit|cette|avec|pour|dans|sont|être|été|merci|supprimer|modifier|ajouter|enregistrer|annuler|fermer|valider|rechercher|retour|suivant|précédent|connexion|déconnexion|inscription|envoyer|membres|accueil|voir|lire|fichier|dossier|nouveau|nouvelle|catégorie|élément|erreur|oui|mot de passe|réglages|paramètres|télécharger|afficher|masquer|désactiver|activer|ici|déjà|encore|toujours|jamais|mettre|choisir|sélectionner|glisser';
/** Des libellés d'un seul mot, sans accent, que seul le français écrit ainsi — ou qu'une autre langue que l'anglais traduit. */
const MOTS_SEULS  = 'continuer|utilisateur|utilisateurs|pseudo|titre|contenu|publier|brouillon|actif|inactif|non|tous|toutes|partager|imprimer|copier|importer|exporter|trier|filtrer|jour|jours|semaine|mois|heure|heures|auteur|sujet|sujets|commentaire|commentaires|lien|liens|profil|compte|groupe|groupes|nom|adresse|ville|pays|langue|confirmation|administration|terminer|installer|tester|chercher|options|statut|actions|aucune|aide|accueil|forum|message|messages|image|images|description|position|couleur|taille|ordre|type|date|version|valeur|visible|public|site|page|pages|lire|joueurs|joueur|partenaires|offres|offre|candidature|candidatures|votes|vote|sondage|sondages|dons|boutique|objets|panier|paiement|paiements|tickets|ticket|annonces|annonce|lieux|lieu|recettes|recette|citations|citation|pseudo';
const MOTS_FAIBLES = 'les|des|une|est|sur|par|pas|du|au|aux|le|la|et|un|de|en|qui|que|ne|se|il|nous|vous|ou|sa|son|ses|leur|tous|tout|toutes';

/**
 * Le texte, débarrassé de ce qui n'est pas de la langue : balises, entités, jokers, adresses.
 */
function nettoyer(string $texte): string
{
    $texte = preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $texte) ?? $texte;
    $texte = strip_tags($texte);
    $texte = html_entity_decode($texte, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $texte = preg_replace('#\b(?:https?://|www\.)\S+#u', ' ', $texte) ?? $texte;
    $texte = preg_replace('/%(?:\d+\$)?[-+ 0]*\d*(?:\.\d+)?[sdfuxXbc]|\{\d+\}|\{\w+\}/', ' ', $texte) ?? $texte;

    return trim(preg_replace('/\s+/u', ' ', $texte) ?? $texte);
}

/** Le texte nettoyé est-il du français destiné à être lu ? */
function est_francais(string $propre): bool
{
    if (!preg_match('/\p{L}{2}/u', $propre) || in_array($propre, NOMS_DE_LANGUES, TRUE))
    {
        return FALSE;
    }

    // Un commentaire de code porté par une chaîne — le fichier de configuration que l'installeur
    // écrit, un script généré — s'adresse au développeur, pas au visiteur.
    if (preg_match('#^(//|/\*|\*|\#)#', $propre))
    {
        return FALSE;
    }

    // Une chaîne SQL : ce qu'elle porte est de la donnée.
    if (preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|SHOW|WITH)\s/i', $propre))
    {
        return FALSE;
    }

    // Un mot seul, sans accent : un nom de fichier, de classe, de route — sauf un LIBELLÉ connu, écrit
    // avec sa majuscule (« Continuer », « Utilisateur ») : les identifiants sont en minuscules.
    if (!str_contains($propre, ' ') && !preg_match('/[àâçéèêëîïôûùÿœæ]/iu', $propre))
    {
        return (bool) preg_match('/^\p{Lu}(?<=^.)/u', $propre) && preg_match('/^(?:'.MOTS_FORTS.'|'.MOTS_SEULS.')[.!…:]*$/iu', $propre);
    }

    if (preg_match('/[àâçéèêëîïôûùÿœæ]/iu', $propre))
    {
        return TRUE;
    }

    if (preg_match('/(?<!\p{L})(?:'.MOTS_FORTS.')(?!\p{L})/iu', $propre))
    {
        return TRUE;
    }

    // Un libellé qui COMMENCE par un mot connu, avec sa majuscule : « Adresse IP », « Compte tiers ».
    if (preg_match('/^\p{Lu}/u', $propre) && preg_match('/^(?:'.MOTS_SEULS.')(?!\p{L})/iu', $propre))
    {
        return TRUE;
    }

    preg_match_all('/(?<!\p{L})(?:'.MOTS_FAIBLES.')(?!\p{L})/iu', $propre, $faibles);

    return count(array_unique(array_map('mb_strtolower', $faibles[0]))) >= 2;
}

/**
 * Le nom de l'appel qu'ouvre la parenthèse `$i` : `lang` pour `$this->lang(`, `Exception` pour `new Exception(`.
 */
function nom_appel(array $jetons, int $i): string
{
    for ($j = $i - 1; $j >= 0; $j--)
    {
        if (is_array($jetons[$j]) && $jetons[$j][0] === T_WHITESPACE)
        {
            continue;
        }

        if (is_array($jetons[$j]) && in_array($jetons[$j][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], TRUE))
        {
            $nom = $jetons[$j][1];

            return strtolower(substr($nom, (int) strrpos('\\'.$nom, '\\')));
        }

        // Une fonction rangée dans une variable : `$lang('…')`, la traduction de la page d'erreur
        // autonome, qui tourne sans le site (neofrag/helpers/erreurs.php). `check-langs` la lit déjà.
        if (is_array($jetons[$j]) && $jetons[$j][0] === T_VARIABLE)
        {
            return strtolower(ltrim($jetons[$j][1], '$'));
        }

        return '';
    }

    return '';
}

/** Le jeton significatif voisin (sans les blancs), vers l'avant ou vers l'arrière. */
function voisin(array $jetons, int $i, int $pas): mixed
{
    for ($j = $i + $pas; $j >= 0 && $j < count($jetons); $j += $pas)
    {
        if (!is_array($jetons[$j]) || !in_array($jetons[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], TRUE))
        {
            return [$j, $jetons[$j]];
        }
    }

    return [-1, NULL];
}

/**
 * L'appel dont le jeton $i est un argument : l'index de son NOM.
 *
 * @return array{0: int, 1: string}
 */
function appel_englobant(array $jetons, int $i): array
{
    $profondeur = 0;

    for ($j = $i - 1; $j >= 0; $j--)
    {
        if ($jetons[$j] === ')')
        {
            $profondeur++;
        }
        else if ($jetons[$j] === '(')
        {
            if ($profondeur === 0)
            {
                [$k, $nom] = voisin($jetons, $j, -1);

                return is_array($nom) && $nom[0] === T_STRING ? [$k, $nom[1]] : [-1, ''];
            }

            $profondeur--;
        }
    }

    return [-1, ''];
}

/**
 * Le maillon précédent de la chaîne : `$this->form_text('x')->title(…)` rend « form_text ».
 */
function maillon_precedent(array $jetons, int $k): array
{
    [$j, $fleche] = voisin($jetons, $k, -1);

    if (!is_array($fleche) || $fleche[0] !== T_OBJECT_OPERATOR)
    {
        return [-1, ''];
    }

    [$m, $jeton] = voisin($jetons, $j, -1);

    if ($jeton !== ')')
    {
        return is_array($jeton) && $jeton[0] === T_STRING ? [$m, $jeton[1]] : [-1, ''];
    }

    // Le maillon précédent est un appel : on remonte à sa parenthèse ouvrante.
    $profondeur = 1;

    for ($n = $m - 1; $n >= 0; $n--)
    {
        if ($jetons[$n] === ')')
        {
            $profondeur++;
        }
        else if ($jetons[$n] === '(')
        {
            if (--$profondeur === 0)
            {
                [$o, $nom] = voisin($jetons, $n, -1);

                return is_array($nom) && $nom[0] === T_STRING ? [$o, $nom[1]] : [-1, ''];
            }
        }
    }

    return [-1, ''];
}

/**
 * L'appel nommé par le jeton $k porte-t-il sur un CHAMP de formulaire ?
 *
 * On remonte la chaîne tant qu'elle n'est faite que de méthodes de champ (`->title()->info()`),
 * et l'on s'arrête au premier maillon qui tranche : `form_text` (un champ, donc traduit) ou
 * `panel` (un panneau, donc PAS traduit).
 */
function sur_un_champ(array $jetons, int $k): bool
{
    for ($tours = 0; $tours < 12; $tours++)
    {
        [$k, $nom] = maillon_precedent($jetons, $k);

        if ($k < 0)
        {
            return FALSE;
        }

        if (str_starts_with($nom, 'form_') || in_array($nom, CONSTRUCTEURS_DE_CHAMP, TRUE))
        {
            return TRUE;
        }

        if (!in_array($nom, APPELS_DE_CHAMP, TRUE) && !in_array($nom, ['rule', 'required', 'addon', 'size', 'data', 'value'], TRUE))
        {
            return FALSE;
        }
    }

    return FALSE;
}

/**
 * Les textes français d'un fichier PHP (gabarits compris).
 *
 * @return list<array{0: int, 1: string}>  ligne, texte nettoyé
 */
function textes_php(string $source): array
{
    $jetons  = @token_get_all($source) ?: [];
    $pile    = [];
    $trouves = [];
    $script  = FALSE;   // un <script> ouvert dans un morceau de HTML, refermé dans un autre

    // Un script assemblé par des chaînes PHP : ses morceaux, et la profondeur d'appel où il s'est ouvert — une chaîne plus
    // profonde (`url('…')`) est l'argument d'un appel, pas du code. NULL quand aucun n'est ouvert.
    $morceaux   = NULL;
    $profondeur = 0;
    $clore      = static function () use (&$morceaux, &$trouves): void {
        array_push($trouves, ...textes_script_php($morceaux ?? []));
        $morceaux = NULL;
    };

    // Les lignes des déclarations de la corbeille : leur `'label'` est traduit par la corbeille.
    $corbeille = [];

    if (preg_match_all('/function trash_types\(\)(.*?)\n\t\}/s', $source, $blocs, PREG_OFFSET_CAPTURE))
    {
        foreach ($blocs[0] as [$bloc, $position])
        {
            $debut       = substr_count(substr($source, 0, $position), "\n") + 1;
            $corbeille[] = [$debut, $debut + substr_count($bloc, "\n")];
        }
    }

    foreach ($jetons as $i => $jeton)
    {
        if ($jeton === '(')
        {
            $pile[] = nom_appel($jetons, $i);

            // `->js_load('…')` : son argument EST le script.
            if ($morceaux === NULL && end($pile) === 'js_load')
            {
                $morceaux   = [];
                $profondeur = count($pile);
            }

            continue;
        }

        if ($jeton === '[')
        {
            $pile[] = '[';
            continue;
        }

        if ($jeton === ')' || $jeton === ']')
        {
            array_pop($pile);

            if ($morceaux !== NULL && count($pile) < $profondeur)
            {
                $clore();
            }

            continue;
        }

        if (!is_array($jeton))
        {
            continue;
        }

        [$id, $brut, $ligne] = $jeton;

        // Un script jamais refermé ne déborde pas sur la fonction suivante.
        if ($id === T_FUNCTION && $morceaux !== NULL && count($pile) <= $profondeur)
        {
            $clore();
        }

        if ($id === T_INLINE_HTML)
        {
            foreach (textes_html($brut, $script) as [$decalage, $texte])
            {
                $trouves[] = [$ligne + $decalage, $texte];
            }

            continue;
        }

        if ($id === T_CONSTANT_ENCAPSED_STRING)
        {
            $valeur = $brut[0] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], substr($brut, 1, -1)) : stripcslashes(substr($brut, 1, -1));
        }
        else if ($id === T_ENCAPSED_AND_WHITESPACE)
        {
            $valeur = $brut;
        }
        else
        {
            continue;
        }

        // L'appel qui contient la chaîne : le plus proche, les tableaux traversés.
        $appel = '';

        for ($p = count($pile) - 1; $p >= 0; $p--)
        {
            if ($pile[$p] !== '[')
            {
                $appel = $pile[$p];
                break;
            }
        }

        if (in_array($appel, APPELS_EXEMPTS, TRUE) || str_ends_with($appel, 'exception') || array_intersect($pile, APPELS_DEVELOPPEUR))
        {
            continue;
        }

        // `->title()` sur un CHAMP traduit ; sur un panneau ou un bouton, non (voir APPELS_DE_CHAMP).
        if (in_array($appel, APPELS_DE_CHAMP, TRUE))
        {
            [$k_appel] = appel_englobant($jetons, $i);

            if ($k_appel >= 0 && sur_un_champ($jetons, $k_appel))
            {
                continue;
            }
        }

        // Une clé de tableau n'est pas affichée ; la valeur d'une clé d'identité non plus.
        [, $suivant] = voisin($jetons, $i, 1);

        if (is_array($suivant) && $suivant[0] === T_DOUBLE_ARROW)
        {
            continue;
        }

        [$k, $precedent] = voisin($jetons, $i, -1);
        $libelle = FALSE;   // la valeur d'une clé qui porte, par nature, un texte d'interface

        if (is_array($precedent) && $precedent[0] === T_DOUBLE_ARROW)
        {
            [, $cle] = voisin($jetons, $k, -1);
            $libelle = is_array($cle) && in_array(trim($cle[1], '\'"'), CLES_LIBELLES, TRUE);

            if (is_array($cle) && $cle[0] === T_CONSTANT_ENCAPSED_STRING && in_array(trim($cle[1], '\'"'), CLES_EXEMPTES, TRUE))
            {
                continue;
            }

            if (is_array($cle) && trim($cle[1], '\'"') === 'label')
            {
                foreach ($corbeille as [$debut, $fin])
                {
                    if ($ligne >= $debut && $ligne <= $fin)
                    {
                        continue 2;
                    }
                }
            }
        }

        // Ce qui est du script se lit comme du script, le reste de la chaîne comme du texte.
        if ($morceaux === NULL || count($pile) === $profondeur)
        {
            $valeur = separer_script($valeur, $ligne, $morceaux, $clore, $profondeur, count($pile));
        }

        foreach (textes_attributs($valeur) as [$decalage, $texte])
        {
            $trouves[] = [$ligne + $decalage, $texte];
        }

        $propre = nettoyer($valeur);

        // `'title' => 'Petites annonces'` : ni accent ni mot typique, et pourtant un libellé — la clé
        // le dit. Neuf titres de permissions l'étaient ainsi, en dur (2026-09-23). Un titre technique
        // (`'cURL'`, `'InnoDB'`) n'a pas d'espace.
        if (est_francais($propre) || ($libelle && str_contains($propre, ' ') && preg_match('/^\p{Lu}\p{Ll}/u', $propre)))
        {
            $trouves[] = [$ligne, $propre];
        }
    }

    if ($morceaux !== NULL)
    {
        $clore();
    }

    return $trouves;
}

/**
 * Retire d'une chaîne PHP ce qui est du script, et le range dans `$morceaux`. Un `<script` sans son chevron — le nonce le
 * coupe — ouvre quand même : le chevron arrive au morceau suivant, et ne gêne pas la lecture.
 *
 * @param list<array{0: int, 1: string}>|null $morceaux
 */
function separer_script(string $valeur, int $ligne, ?array &$morceaux, \Closure $clore, int &$profondeur, int $pile): string
{
    $hors  = '';
    $reste = $valeur;

    while ($reste !== '')
    {
        $debut = $ligne + substr_count(substr($valeur, 0, strlen($valeur) - strlen($reste)), "\n");

        if ($morceaux !== NULL)
        {
            $fin        = stripos($reste, '</script');
            $morceaux[] = [$debut, $fin === FALSE ? $reste : substr($reste, 0, $fin)];

            if ($fin === FALSE)
            {
                break;
            }

            $clore();
            $reste = substr($reste, $fin);
        }

        if (!preg_match('#<script\b[^>]*(?:>|$)#i', $reste, $ouvrant, PREG_OFFSET_CAPTURE))
        {
            $hors .= $reste;
            break;
        }

        $jusqu_ici  = $ouvrant[0][1] + strlen($ouvrant[0][0]);
        $hors      .= substr($reste, 0, $jusqu_ici);
        $reste      = substr($reste, $jusqu_ici);
        $morceaux   = [];
        $profondeur = $pile;
    }

    return $hors;
}

/**
 * Les textes français des attributs qu'on lit, dans un morceau de HTML — celui d'un gabarit, ou celui qu'une chaîne PHP ou
 * JavaScript assemble. Un attribut coupé par un `echo` ou une concaténation finit avec le morceau : il se lit aussi.
 *
 * @return list<array{0: int, 1: string}>  décalage de ligne dans le morceau, texte nettoyé
 */
function textes_attributs(string $html): array
{
    $trouves = [];

    preg_match_all('/(?<![\w-])(?:'.ATTRIBUTS_LUS.')=(?|"([^"<]*)|\'([^\'<]*))/iu', $html, $attributs, PREG_OFFSET_CAPTURE);

    foreach ($attributs[1] ?? [] as [$valeur, $position])
    {
        $propre = nettoyer($valeur);

        // « ex: play.example.com OU … » : un exemple introduit en français, dont le reste n'est d'aucune langue.
        if (est_francais($propre) || preg_match('/^ex\s?\.?\s?:/iu', $propre))
        {
            $trouves[] = [substr_count(substr($html, 0, $position), "\n"), $propre];
        }
    }

    return $trouves;
}

/**
 * Les textes français d'un script assemblé par des chaînes PHP : ses morceaux recollés, une valeur calculée comptant pour un
 * zéro. Lu morceau par morceau, `||"Erreur"` passait pour un mot sans espace, donc pour un identifiant.
 *
 * @param list<array{0: int, 1: string}> $morceaux  ligne, code
 * @return list<array{0: int, 1: string}>  ligne, texte nettoyé
 */
function textes_script_php(array $morceaux): array
{
    $code   = '';
    $debuts = [];

    foreach ($morceaux as [$ligne, $morceau])
    {
        $code    .= $code === '' ? '' : '0';
        $debuts[] = [strlen($code), $ligne];
        $code    .= $morceau;
    }

    $trouves = [];

    foreach (textes_js($code) as [, $texte, $position])
    {
        $ligne = 0;

        foreach ($debuts as [$debut, $premiere])
        {
            if ($debut <= $position)
            {
                $ligne = $premiere + substr_count(substr($code, $debut, $position - $debut), "\n");
            }
        }

        $trouves[] = [$ligne, $texte];
    }

    return $trouves;
}

/**
 * Les textes français d'un morceau de HTML : les nœuds de texte, et les attributs qu'on lit.
 *
 * @return list<array{0: int, 1: string}>  décalage de ligne dans le morceau, texte nettoyé
 */
function textes_html(string $html, bool &$script = FALSE): array
{
    $trouves      = [];
    $sans_scripts = '';
    $reste        = $html;
    $position     = 0;

    // Les scripts en ligne se lisent comme du JavaScript. Un gabarit coupe souvent un script par un
    // `echo` PHP : il s'ouvre dans un morceau de HTML et se ferme dans un autre, d'où l'état `$script`,
    // qui passe d'un morceau au suivant.
    while ($reste !== '')
    {
        if ($script)
        {
            $fin  = stripos($reste, '</script');
            $code = $fin === FALSE ? $reste : substr($reste, 0, $fin);

            foreach (textes_js($code) as [$decalage, $texte])
            {
                $trouves[] = [substr_count(substr($html, 0, $position), "\n") + $decalage, $texte];
            }

            $sans_scripts .= str_repeat("\n", substr_count($code, "\n"));
            $position     += strlen($code);
            $reste         = (string) substr($reste, strlen($code));
            $script        = $fin === FALSE;
            continue;
        }

        // Une balise ouvrante coupée par un `echo` PHP (le nonce, posé à l'écriture depuis le 2026-11-02 par
        // nf_nonce_attr()) finit le morceau sans son chevron fermant : elle ouvre quand même le script.
        if (!preg_match('#<(script|style)\b[^>]*(?:>|$)#i', $reste, $ouvrant, PREG_OFFSET_CAPTURE))
        {
            $sans_scripts .= $reste;
            break;
        }

        $avant         = substr($reste, 0, $ouvrant[0][1] + strlen($ouvrant[0][0]));
        $sans_scripts .= $avant;
        $position     += strlen($avant);
        $reste         = (string) substr($reste, strlen($avant));

        if (strtolower($ouvrant[1][0]) === 'script')
        {
            $script = TRUE;
            continue;
        }

        $fin           = stripos($reste, '</style');
        $style         = $fin === FALSE ? $reste : substr($reste, 0, $fin);
        $sans_scripts .= str_repeat("\n", substr_count($style, "\n"));
        $position     += strlen($style);
        $reste         = (string) substr($reste, strlen($style));
    }

    array_push($trouves, ...textes_attributs($sans_scripts));

    // Les nœuds de texte, ligne par ligne. Un morceau peut commencer au milieu d'une balise (`">Texte`)
    // ou s'arrêter au milieu d'une autre (`<a title="`) : on retire ces bouts.
    $texte = preg_replace_callback('/^[^<]*?>/s', static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n")), $sans_scripts, 1) ?? $sans_scripts;
    $texte = preg_replace('/<[^>]*$/s', '', $texte) ?? $texte;
    $texte = preg_replace_callback('/<[^>]*>/s', static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n")) ?: ' ', $texte) ?? $texte;

    foreach (explode("\n", $texte) as $n => $ligne)
    {
        if (est_francais($propre = nettoyer($ligne)))
        {
            $trouves[] = [$n, $propre];
        }
    }

    return $trouves;
}

/**
 * Les chaînes françaises d'un script. Le PHP interpolé (`<?php echo $this->lang('…') ?>`) est retiré
 * d'abord : c'est justement la bonne écriture.
 *
 * @return list<array{0: int, 1: string, 2: int}>  ligne (à partir de 0), texte nettoyé, position dans le code
 */
function textes_js(string $code): array
{
    $code    = preg_replace_callback('/<\?(?:php|=).*?\?>/s', static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n")).'0', $code) ?? $code;
    $trouves = [];
    $n       = strlen($code);
    $ligne   = 0;

    for ($i = 0; $i < $n; $i++)
    {
        $c = $code[$i];

        if ($c === "\n")
        {
            $ligne++;
            continue;
        }

        // Commentaires
        if ($c === '/' && ($code[$i + 1] ?? '') === '/')
        {
            while ($i < $n && $code[$i] !== "\n")
            {
                $i++;
            }

            $i--;
            continue;
        }

        if ($c === '/' && ($code[$i + 1] ?? '') === '*')
        {
            $fin    = strpos($code, '*/', $i + 2);
            $fin    = $fin === FALSE ? $n : $fin + 2;
            $ligne += substr_count(substr($code, $i, $fin - $i), "\n");
            $i      = $fin - 1;
            continue;
        }

        if ($c === "'" || $c === '"' || $c === '`')
        {
            $debut    = $ligne;
            $position = $i;
            $valeur   = '';

            for ($i++; $i < $n && $code[$i] !== $c; $i++)
            {
                if ($code[$i] === '\\' && $i + 1 < $n)
                {
                    $valeur .= $code[++$i] === "\n" ? '' : $code[$i];
                    $ligne  += (int) ($code[$i] === "\n");
                    continue;
                }

                if ($code[$i] === "\n")
                {
                    if ($c !== '`')
                    {
                        break;  // une chaîne ordinaire ne traverse pas la ligne : lecture désynchronisée
                    }

                    $ligne++;
                }

                $valeur .= $code[$i];
            }

            if ($c === '`')
            {
                $valeur = preg_replace('/\$\{[^}]*\}/', ' ', $valeur) ?? $valeur;
            }

            foreach (textes_attributs($valeur) as [$decalage, $texte])
            {
                $trouves[] = [$debut + $decalage, $texte, $position];
            }

            if (est_francais($propre = nettoyer($valeur)))
            {
                $trouves[] = [$debut, $propre, $position];
            }
        }
    }

    return $trouves;
}
