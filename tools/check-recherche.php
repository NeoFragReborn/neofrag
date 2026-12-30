<?php
declare(strict_types=1);

/**
 * check-recherche — une recherche dans un texte passe par nf_recherche() ou nf_contient() : jamais la saisie brute dans un LIKE.
 *
 * Famille : statique
 * Diffusion : publique
 *
 * Pourquoi ce contrôle existe
 * ---------------------------
 * Le formulaire range « é » sous la forme `&eacute;` ; d'autres textes arrivent les accents tels quels. Une recherche
 * qui compare la saisie telle quelle ne trouve donc qu'une des deux écritures : un titre accentué, écrit dans
 * l'administration, était introuvable dans la recherche du site, dans quinze listes de l'administration et dans les
 * tableaux (2026-12-29). Treize de ces listes laissaient aussi `%` et `_` jouer les jokers : chercher « 100% »
 * rendait tout.
 *
 * Deux aides du cœur règlent les deux (neofrag/helpers/string.php) : `nf_recherche($mot, $colonnes)` rend les
 * conditions à donner à `where(...)`, `nf_contient($texte, $mot)` compare en PHP.
 *
 * Ce que le contrôle vérifie
 * --------------------------
 * Dans le code de produit, il refuse :
 *   - une condition `'… LIKE', <expression>` dont l'expression porte une variable ;
 *   - un motif `'%'.$x.'%'`, ou `"%{$x}%"`, composé à la main ;
 *   - `stripos()`, `mb_stripos()`, `strpos()` ou `str_contains()` sur le filtre `q` d'une liste.
 *
 * Passent : une colonne qui ne vient d'aucun formulaire (`path`, `mime_type`), et une fonction qui cherche elle-même
 * toutes les écritures — elle appelle `nf_ecritures()` et protège les jokers par `addcslashes()` (« ce pseudo commence
 * par… »).
 *
 * L'analyse passe par le tokeniseur PHP : un commentaire ou une chaîne qui CITE la forme ne compte pas.
 *
 * Usage
 * -----
 *   php tools/check-recherche.php             liste les recherches fautives, code 1 s'il y en a
 *   php tools/check-recherche.php --epreuve   ne joue QUE l'épreuve à l'envers
 *
 * L'épreuve à l'envers tourne de toute façon avant chaque analyse : un défaut planté doit être
 * refusé, une écriture correcte doit passer en silence — sans quoi le contrôle refuse de conclure.
 */

require __DIR__.'/lib/outil.php';
require __DIR__.'/lib/depot.php';

[$o] = nf_options(['epreuve' => FALSE]);

/** Les colonnes que le code écrit lui-même : ni accent codé, ni saisie. */
const COLONNES_DU_CODE = '/(?:^|\.)`?(?:path|mime_type)`? (?:NOT )?LIKE$/';

const COMPARAISONS = ['stripos', 'mb_stripos', 'strpos', 'mb_strpos', 'str_contains'];

/**
 * Les recherches fautives d'une source PHP.
 *
 * @return list<array{int, string}> [ligne, ce qui ne va pas]
 */
function analyser_source(string $src): array
{
    // Sans les blancs ni les commentaires, chaque jeton : [type, texte, ligne].
    $jetons = [];
    $ligne  = 1;

    foreach (token_get_all($src) as $t)
    {
        [$type, $texte] = is_array($t) ? [$t[0], $t[1]] : [NULL, $t];

        if (!in_array($type, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], TRUE))
        {
            $jetons[] = [$type, $texte, $ligne];
        }

        $ligne += substr_count($texte, "\n");
    }

    $avertis = fonctions_averties($jetons);
    $fautes  = [];

    foreach ($jetons as $i => [$type, $texte, $ligne])
    {
        if (isset($avertis[$i]))
        {
            continue;
        }

        $suivant = $jetons[$i + 1][1] ?? '';

        if ($type === T_CONSTANT_ENCAPSED_STRING)
        {
            $contenu = substr($texte, 1, -1);

            if ($suivant === ',' && preg_match('/ LIKE$/', $contenu) && !preg_match(COLONNES_DU_CODE, $contenu) && porte_une_variable($jetons, $i + 2))
            {
                $fautes[$ligne] = 'la saisie telle quelle dans un LIKE';
            }
            elseif ($suivant === '.' && $contenu === '%' && motif_compose($jetons, $i + 1))
            {
                $fautes[$ligne] ??= 'un motif `%…%` composé à la main';
            }
        }
        elseif ($type === T_ENCAPSED_AND_WHITESPACE && $texte === '%' && ($jetons[$i - 1][1] ?? '') === '"' && motif_compose($jetons, $i + 1))
        {
            $fautes[$ligne] ??= 'un motif `%…%` composé à la main';
        }
        elseif (in_array($type, [T_STRING, T_NAME_FULLY_QUALIFIED], TRUE) && $suivant === '(' && in_array(strtolower(ltrim($texte, '\\')), COMPARAISONS, TRUE)
            && !in_array($jetons[$i - 1][0] ?? NULL, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], TRUE)
            && porte_le_filtre_q($jetons, $i + 1))
        {
            $fautes[$ligne] = ltrim($texte, '\\').'() sur le filtre `q`';
        }
    }

    ksort($fautes);

    return array_map(static fn (int $l, string $f): array => [$l, $f], array_keys($fautes), $fautes);
}

/** Après un premier `%`, l'expression porte-t-elle une variable puis un autre `%` ? `'%'.$largeur.'.s'` n'est pas une recherche. */
function motif_compose(array $jetons, int $i): bool
{
    $variable = FALSE;

    for ($profondeur = 0; isset($jetons[$i]); $i++)
    {
        [$type, $texte] = $jetons[$i];

        if ($profondeur === 0 && in_array($texte, [',', ')', ']', ';', '"'], TRUE))
        {
            return FALSE;
        }

        if ($variable && $profondeur === 0 && in_array($type, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], TRUE) && str_starts_with(ltrim($texte, '\'"'), '%'))
        {
            return TRUE;
        }

        $variable    = $variable || $type === T_VARIABLE;
        $profondeur += in_array($texte, ['(', '['], TRUE) <=> in_array($texte, [')', ']'], TRUE);
    }

    return FALSE;
}

/** L'expression qui commence ici porte-t-elle une variable ? */
function porte_une_variable(array $jetons, int $i): bool
{
    for ($profondeur = 0; isset($jetons[$i]); $i++)
    {
        [$type, $texte] = $jetons[$i];

        if (in_array($type, [T_VARIABLE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], TRUE))
        {
            return TRUE;
        }

        if ($profondeur === 0 && in_array($texte, [',', ')', ']', ';'], TRUE))
        {
            return FALSE;
        }

        $profondeur += in_array($texte, ['(', '['], TRUE) <=> in_array($texte, [')', ']'], TRUE);
    }

    return FALSE;
}

/** Les arguments de l'appel ouvert ici lisent-ils `…['q']` ? */
function porte_le_filtre_q(array $jetons, int $i): bool
{
    for ($profondeur = 0; isset($jetons[$i]); $i++)
    {
        $texte = $jetons[$i][1];

        if ($texte === '[' && in_array($jetons[$i + 1][1] ?? '', ["'q'", '"q"'], TRUE) && ($jetons[$i + 2][1] ?? '') === ']')
        {
            return TRUE;
        }

        $profondeur += ($texte === '(') <=> ($texte === ')');

        if ($profondeur === 0)
        {
            return FALSE;
        }
    }

    return FALSE;
}

/**
 * Les jetons des fonctions qui cherchent elles-mêmes toutes les écritures et protègent les jokers.
 *
 * @return array<int, true>
 */
function fonctions_averties(array $jetons): array
{
    $avertis = [];

    for ($i = 0; isset($jetons[$i]); $i++)
    {
        // Une fonction NOMMÉE : ses fermetures font partie d'elle.
        if ($jetons[$i][0] !== T_FUNCTION || ($jetons[$i + 1][0] ?? NULL) !== T_STRING)
        {
            continue;
        }

        for ($debut = $i; isset($jetons[$debut]) && !in_array($jetons[$debut][1], ['{', ';'], TRUE); $debut++);

        $profondeur = 0;
        $noms       = [];

        for ($fin = $debut; isset($jetons[$fin]); $fin++)
        {
            $noms[ltrim($jetons[$fin][1], '\\')] = TRUE;
            $profondeur += in_array($jetons[$fin][1], ['{', '${'], TRUE) <=> ($jetons[$fin][1] === '}');

            if ($profondeur === 0)
            {
                break;
            }
        }

        if (isset($noms['nf_ecritures'], $noms['addcslashes']))
        {
            $avertis += array_fill_keys(range($debut, $fin), TRUE);
        }

        $i = $fin;
    }

    return $avertis;
}

/**
 * L'épreuve à l'envers : des défauts plantés, des écritures correctes.
 *
 * @return list<string> les échecs de l'épreuve
 */
function epreuve(): array
{
    $echecs = [];

    $defauts = [
        'filtre d\'une liste'         => "<?php \$db->where('a.title LIKE', '%'.\$filters['q'].'%');",
        'motif dans une variable'     => "<?php \$like = '%'.\$q.'%';\n\$db->where('f.title LIKE', \$like, 'OR', 'f.version LIKE', \$like);",
        'jokers protégés seulement'   => "<?php \$db->where('t.title LIKE', '%'.addcslashes(\$q, '%_').'%');",
        'mot exclu'                   => "<?php \$db->where('t.title NOT LIKE', '%'.\$mot.'%');",
        'colonne calculée'            => "<?php array_push(\$args, \$col.' LIKE', \$like, 'OR');",
        'début d\'un pseudo'          => "<?php \$q->where('um.username LIKE', \$user.'%');",
        'chaîne interpolée'           => "<?php \$like = \"%{\$q}%\";",
        'chaîne interpolée, simple'   => "<?php \$like = \"%\$q%\";",
        'SQL écrit à la main'         => "<?php \$db->execute('SELECT 1 FROM t WHERE title LIKE '.quote('%'.\$q.'%'));",
        'comparaison en PHP'          => "<?php \$ok = stripos((string) \$n['title'], \$filters['q']) !== FALSE;",
        'espace de noms'              => "<?php namespace A; \$ok = \\str_contains(\$n['title'], \$_GET['q']);",
        'écritures sans les jokers'   => "<?php function f(\$d, \$q) { \$e = nf_ecritures(\$q); \$d->where('username LIKE', \$e[0].'%'); }",
        'voisine d\'une bonne'        => "<?php function a(\$f) { return addcslashes(nf_ecritures(\$f)[0], '%'); }\nfunction b(\$d, \$q) { \$d->where('title LIKE', \$q); }",
    ];

    $propres = [
        'nf_recherche'                => "<?php \$db->where(...nf_recherche(\$filters['q'], ['a.title', 'a.text']));",
        'nf_contient'                 => "<?php \$ok = nf_contient(\$n['title'], \$filters['q']);",
        'motif constant'              => "<?php \$db->where('m.kind LIKE', 'image/%');",
        'colonne du code'             => "<?php \$db->where('f.path LIKE', \$prefixe.'%')->where('m.mime_type LIKE', \$types[\$x]);",
        'toutes les écritures'        => "<?php function f(\$d) { foreach (nf_ecritures(\$d) as \$e) { \$c[] = ['u.username LIKE', addcslashes(\$e, '%_').'%']; } }",
        'filtre d\'un formulaire'     => "<?php \$this->form_text('username')->filter('_.username LIKE');",
        'pourcentage affiché'         => "<?php echo \$x.'%'; echo '<b>'.\$y.'%</b>'; echo \"{\$z}%\";",
        'format de colonne'           => "<?php \$s = sprintf('%'.\$size.'.s', \$x).\"%{\$n}s\";",
        'autre comparaison'           => "<?php \$ok = str_contains(\$_GET['page'], 'q') && \$filters['q'] !== '';",
        'commentaire qui cite'        => "<?php // where('t.title LIKE', '%'.\$q.'%')\n\$a = 1;",
        'chaîne qui cite'             => "<?php \$s = 'where(title LIKE, \$q)';",
        'méthode du même nom'         => "<?php \$o->stripos(\$t, \$filters['q']);",
    ];

    foreach ($defauts as $nom => $src)
    {
        if (!analyser_source($src))
        {
            $echecs[] = "défaut NON vu : $nom";
        }
    }

    foreach ($propres as $nom => $src)
    {
        if (analyser_source($src))
        {
            $echecs[] = "faux positif : $nom";
        }
    }

    return $echecs;
}

$echecs = epreuve();

if ($o['epreuve'])
{
    foreach ($echecs as $echec)
    {
        echo "  $echec\n";
    }

    $echecs ? nf_echec('épreuve à l\'envers : le contrôle est aveugle ou trop bavard') : nf_ok('épreuve à l\'envers : les défauts plantés sont refusés, les écritures correctes passent');
}

if ($echecs)
{
    // Un contrôle qui ne voit plus ce qu'il vise ne doit pas se dire vert.
    nf_refus('épreuve à l\'envers ratée — '.implode(' ; ', $echecs));
}

$fautes   = [];
$fichiers = 0;

foreach (nf_fichiers(NF_DOSSIERS_PRODUIT, ['php']) as $rel => $chemin)
{
    $fichiers++;

    foreach (analyser_source((string) file_get_contents($chemin)) as [$ligne, $quoi])
    {
        $fautes[] = [$rel.':'.$ligne, $quoi];
    }
}

if (!$fautes)
{
    nf_ok(sprintf('toute recherche dans un texte trouve ses deux écritures (%d fichier(s), épreuve à l\'envers passée)', $fichiers));
}

echo "RECHERCHES À UNE SEULE ÉCRITURE — un texte rangé `&eacute;t&eacute;` ne se trouverait pas en cherchant « été » :\n\n";

foreach ($fautes as [$lieu, $quoi])
{
    echo "  $lieu  $quoi\n";
}

echo "\nEn base : ->where(...nf_recherche(\$mot, ['t.title', 't.content'])). En PHP : nf_contient(\$texte, \$mot).\n";

nf_echec(count($fautes).' recherche(s) qui comparent la saisie telle quelle');
