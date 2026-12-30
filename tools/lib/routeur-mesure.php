<?php
/*
 * routeur-mesure — le routeur des outils, qui note en plus ce que chaque page a coûté à la base.
 *
 * Diffusion : publique
 *
 * Il tourne en SAPI `cli-server`, comme `routeur-outil.php` qu'il appelle. `NF_MESURE` donne le fichier où chaque page ajoute
 * une ligne JSON : son adresse, ses requêtes, les lignes que la base a parcourues, son temps et sa mémoire. Le compte vient de
 * la base elle-même (`SHOW SESSION STATUS`) : le site ouvre une connexion par page, et rien n'est à changer dans son code.
 */

if (PHP_SAPI !== 'cli-server')
{
    http_response_code(404);
    exit;
}

$nf_mesure_debut = microtime(TRUE);

register_shutdown_function(static function () use ($nf_mesure_debut): void {
    $temps = microtime(TRUE) - $nf_mesure_debut;

    if (!($fichier = getenv('NF_MESURE')) || !function_exists('NeoFrag'))
    {
        return;   // un fichier du disque, ou une page morte avant le cœur
    }

    $etat = [];

    foreach ((array) NeoFrag()->db->query("SHOW SESSION STATUS WHERE Variable_name = 'Questions' OR Variable_name LIKE 'Handler_read%'")->get() as $ligne)
    {
        $etat[(string) $ligne['Variable_name']] = (int) $ligne['Value'];
    }

    file_put_contents($fichier, json_encode([
        'adresse'  => (string) ($_SERVER['REQUEST_URI'] ?? ''),
        'code'     => http_response_code(),
        'requetes' => ($etat['Questions'] ?? 1) - 1,   // moins celle qui compte
        'lignes'   => array_sum(array_diff_key($etat, ['Questions' => 0])),
        'ms'       => round($temps * 1000, 1),
        'mo'       => round(memory_get_peak_usage() / 1048576, 1),
    ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
});

return require __DIR__.'/routeur-outil.php';
