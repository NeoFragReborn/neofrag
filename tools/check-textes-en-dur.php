<?php
declare(strict_types=1);
/**
 * check-textes-en-dur — aucun texte d'interface écrit en dur en français : tout passe par les traductions.
 *
 * Famille : statique
 * Diffusion : publique
 *
 * Pourquoi
 * --------
 * NeoFrag s'installe en six langues. Un texte qui passe par `lang()` a sa traduction dans chacune,
 * et `check-langs` le garantit ; un texte écrit EN DUR — `notify('Élément supprimé')`, `<th>Décision</th>`
 * dans une vue, `title = 'Retour en haut'` dans un script — reste en français sur un site anglais,
 * et aucun contrôle ne le voyait : `check-langs` ne regarde que ce qui passe déjà par `lang()`.
 *
 * Le 2026-09-23, le parcours du site en anglais (`check-mise-en-page --langue=en`) en a relevé 340
 * sur les pages qu'il visite. Mais il ne voit que les pages qu'il visite : ni les fenêtres qu'on
 * ouvre, ni les messages d'une action, ni les e-mails. La règle, posée le même jour : « tout le site
 * et tout le CMS (modules, widgets, thèmes, réglages, boutons…) doit être multilingue ». Ce contrôle
 * lit donc les SOURCES : chaque chaîne, chaque texte de gabarit, chaque chaîne de script.
 *
 * Ce qui compte comme un texte français
 * -------------------------------------
 * Une lettre accentuée propre au français, un mot que seul le français emploie (« aucun », « votre »,
 * « veuillez »…), ou deux petits mots français (« le », « des », « pour »…). Les balises, les entités,
 * les `%s` et les adresses sont retirés d'abord. Les commentaires ne sont jamais lus.
 *
 * Une balise retirée emporte ses attributs : ceux qu'un visiteur lit ou entend (`title`, `aria-label`, `placeholder`…) sont
 * donc lus à part, dans les gabarits comme dans les chaînes PHP et JavaScript. Un script assemblé par des chaînes PHP est lu
 * comme un script. La lecture vit dans `tools/lib/textes.php`.
 *
 * Ce qui n'est pas un défaut
 * --------------------------
 *   - l'argument d'un appel qui TRADUIT : `lang()` (et `$lang()`, la traduction de la page d'erreur
 *     autonome, qui tourne sans le site), et ce que la bibliothèque traduit elle-même —
 *     `->title()`, `->heading()`, `->tooltip()`, `->label()`, `->modal()`, `->popover()`,
 *     `->placeholder()`, `->info()` (liste tenue avec `check-langs`) — pas `->no_data()`, que le tableau
 *     classique affiche tel quel : on lui passe `$this->lang('…')` ;
 *   - un message pour le DÉVELOPPEUR : `trigger_error()`, `error_log()`, `->debug()` ;
 *   - une expression régulière, une clé de tableau, la valeur d'une clé d'identité (`author`…) ;
 *   - une chaîne SQL : ce qu'elle insère est de la DONNÉE, traitée par les migrations ;
 *   - un nom de langue écrit dans sa langue (« Français », « Deutsch ») : c'est voulu.
 *
 * Un texte qui DOIT rester tel quel se déclare dans `EXEMPTIONS`, avec sa raison.
 *
 * Usage
 * -----
 *   php tools/check-textes-en-dur.php                    le relevé complet, fichier par fichier
 *   php tools/check-textes-en-dur.php modules/forum      un dossier (ou un fichier) seulement
 *   php tools/check-textes-en-dur.php --resume           un compte par fichier, le plus chargé d'abord
 */

require __DIR__.'/lib/outil.php';
require __DIR__.'/lib/depot.php';
require __DIR__.'/lib/textes.php';

[$o, $cibles] = nf_options(['resume' => FALSE, 'detail' => FALSE]);

/**
 * Les textes qui restent tels quels, avec leur raison. Clé : `chemin|texte` (le texte nettoyé) ; le
 * chemin accepte les jokers de `fnmatch()` (`themes/*` + `/*.php`).
 *
 * @var array<string, string>
 */
const EXEMPTIONS = [
    // Les noms de mois que chaque addon de langue sait LIRE dans une date saisie : c'est sa langue.
    'addons/language_fr/language_fr.php|février'     => 'lecture des dates saisies en français',
    'addons/language_fr/language_fr.php|août'        => 'lecture des dates saisies en français',
    'addons/language_fr/language_fr.php|décembre'    => 'lecture des dates saisies en français',
    'addons/language_pt/language_pt.php|terça-feira' => 'lecture des dates saisies en portugais',
    'addons/language_pt/language_pt.php|março'       => 'lecture des dates saisies en portugais',
    'addons/language_es/language_es.php|miércoles'   => 'lecture des dates saisies en espagnol',
    // Les noms de zones sont aussi leurs IDENTIFIANTS (dispositions, `Output::region()`) : traduits à
    // l'affichage par neofrag/displayables/zone.php.
    'themes/extend/extend.php|Barre d’état'          => 'identifiant de zone, traduit à l’affichage',
    'themes/*/*.php|Contenu'                         => 'identifiant de zone, traduit à l’affichage',
    'themes/forge/forge.php|Après le contenu'         => 'identifiant de zone, traduit à l’affichage',
    'themes/granite/granite.php|Après le contenu'     => 'identifiant de zone, traduit à l’affichage',
    'themes/chronique/chronique.php|À côté'          => 'identifiant de zone, traduit à l’affichage',
    'themes/pulse/pulse.php|À côté'                  => 'identifiant de zone, traduit à l’affichage',
    'themes/pulse/pulse.php|Mosaïque'                => 'identifiant de zone, traduit à l’affichage',
    // Le nom de l'administration, identique en français et dans la langue de ses premiers auteurs.
    'themes/admin/admin.php|Administration'          => 'nom propre du thème',
    // La valeur PAR DÉFAUT du titre d'une action : `Action` la traduit à l'affichage.
    'neofrag/actions/create.php|Ajouter'             => 'traduit par Action::__button() et Action::modal()',
    'neofrag/actions/update.php|Éditer'              => 'traduit par Action::__button() et Action::modal()',
    'neofrag/actions/delete.php|Supprimer'           => 'traduit par Action::__button() et Action::modal()',
    // Une méthode HTTP, pas un mot : les lectures que nf_envoi_d_un_autre_site() laisse passer.
    'neofrag/helpers/location.php|OPTIONS' => 'méthode HTTP',
    // Les erreurs du client HTTP des services de connexion : une exception PSR-18, lue au journal (`[auth]`), jamais à l'écran.
    'neofrag/libraries/client_http.php|adresse refusée, HTTPS seulement :' => 'exception pour le journal',
    'neofrag/libraries/client_http.php|réponse de plus de 2 Mo :'          => 'exception pour le journal',
    // La cause mise au journal quand la base refuse sans en donner.
    'neofrag/drivers/mysqli.php|requête refusée par la base' => 'cause d\'un refus, pour le journal',
    // Le diagnostic d'un refus de checker, à l'écran du DÉVELOPPEUR seulement (NEOFRAG_DEBUG_BAR).
    'neofrag/core/output.php|extension d\'URL refusée par le checker (demandée :' => 'diagnostic pour le développeur',
    'neofrag/core/output.php|au lieu d\'un tableau de segments'                => 'diagnostic pour le développeur',
    'neofrag/core/output.php|adresse incomplète : il manque un segment à'       => 'diagnostic pour le développeur',
    'neofrag/core/output.php|Requête refusée par un checker.'                   => 'diagnostic pour le développeur',
    'neofrag/core/output.php|(réponse 400 et non 404 parce que NEOFRAG_DEBUG_BAR est actif ;' => 'diagnostic pour le développeur',
    'neofrag/core/output.php|en production, ce motif ne part qu\'aux journaux)' => 'diagnostic pour le développeur',
    // Les réponses texte de l'adresse appelée par la tâche planifiée : pour l'exploitant.
    'modules/monitoring/controllers/index.php|Reset démo indisponible (NEOFRAG_DEMO non actif).' => 'réponse à la tâche planifiée',
    'modules/monitoring/controllers/index.php|ERREUR demo reset:'                               => 'réponse à la tâche planifiée',
    // Le copyright LIVRÉ, reconnu pour être remplacé par sa traduction (widget copyright).
    'widgets/copyright/controllers/index.php|Copyright , tous droits réservés Propulsé par' => 'le texte livré, comparé pour être traduit',
    // Un mot-clé du format iCalendar (RFC 5545), et un fragment SQL.
    'modules/calendar/controllers/index.php|DESCRIPTION:' => 'mot-clé iCalendar',
    'widgets/clock/models/clock.php|DATE_FORMAT(up.date_of_birth, "%m- ") = DATE_FORMAT(NOW(), "%m- ")' => 'fragment SQL',
];

/**
 * Les fichiers qui ne portent aucun texte d'interface, avec leur raison.
 *
 * @var array<string, string>
 */
const FICHIERS_EXEMPTS = [
    'neofrag/helpers/string.php'     => 'tables de translittération (« é » → « e ») pour fabriquer les adresses',
    'neofrag/helpers/countries.php'  => 'table source des pays, en français ; traduite par ICU (intl), ou par les lang() qui la suivent',
    'neofrag/helpers/user_agent.php' => 'noms de robots et de navigateurs',
    'neofrag/install/alpha.0.2.php'  => 'migration historique : elle écrit une DONNÉE, et ne tourne plus',
];

/** Le texte est-il exempté, pour ce fichier ? */
function exempte(string $relatif, string $texte): bool
{
    foreach (EXEMPTIONS as $cle => $raison)
    {
        [$chemin, $exempt] = explode('|', $cle, 2);

        if ($exempt === $texte && ($chemin === $relatif || fnmatch($chemin, $relatif)))
        {
            return TRUE;
        }
    }

    return FALSE;
}

// ── Le relevé ──────────────────────────────────────────────────────────────────────────────
// `js/flatpickr/l10n/` : les traductions du sélecteur de dates, livrées par la bibliothèque, une par langue.
$exclus  = array_merge(NF_EXCLUS, ['/langs/', '/js/flatpickr/']);
$sources = nf_fichiers(array_merge(NF_DOSSIERS_PRODUIT, ['js', 'install']), ['php', 'js'], $exclus);

if ($cibles)
{
    $cibles  = array_map(static fn (string $c): string => trim(str_replace('\\', '/', $c), '/'), $cibles);
    $sources = array_filter($sources, static function (string $relatif) use ($cibles): bool {
        foreach ($cibles as $c)
        {
            if ($relatif === $c || str_starts_with($relatif, $c.'/'))
            {
                return TRUE;
            }
        }

        return FALSE;
    }, ARRAY_FILTER_USE_KEY);
}

$releve = [];
$total  = 0;

foreach (array_diff_key($sources, FICHIERS_EXEMPTS) as $relatif => $fichier)
{
    $source = (string) file_get_contents($fichier);

    if (str_ends_with($relatif, '.js'))
    {
        $textes = array_map(static fn (array $t): array => [$t[0] + 1, $t[1]], textes_js($source));
    }
    else
    {
        $textes = textes_php($source);
    }

    foreach ($textes as [$ligne, $texte])
    {
        if (exempte($relatif, $texte))
        {
            continue;
        }

        $releve[$relatif][] = [$ligne, $texte];
        $total++;
    }
}

if (!$releve)
{
    nf_ok(sprintf('aucun texte français écrit en dur dans %d fichier(s) — tout passe par les traductions', count($sources)));
}

uasort($releve, static fn (array $a, array $b): int => count($b) <=> count($a));

foreach ($releve as $relatif => $textes)
{
    if ($o['resume'])
    {
        printf("  %4d  %s\n", count($textes), $relatif);
        continue;
    }

    printf("\n  %s (%d)\n", $relatif, count($textes));

    foreach ($textes as [$ligne, $texte])
    {
        printf("    %5d  %s\n", $ligne, mb_strimwidth($texte, 0, 110, '…'));
    }
}

echo "\n";
nf_echec(sprintf("%d texte(s) français écrit(s) en dur dans %d fichier(s) — les passer par lang() et traduire dans les six langues (php tools/fill-langs.php --dictionnaire=…)", $total, count($releve)));
