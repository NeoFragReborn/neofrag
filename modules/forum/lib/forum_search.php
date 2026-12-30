<?php
declare(strict_types=1);

namespace NF\Modules\Forum\Lib;

/**
 * Logique PURE de la recherche full-text du forum (aucune dépendance au service locator).
 * Extraite du modèle (modules/forum/models/forum.php::_to_boolean_query/_quote) pour être
 * unit-testable directement : le modèle garde ses requêtes DB et délègue ici la construction
 * de la requête booléenne MySQL et l'échappement.
 */
final class Forum_Search
{
	/**
	 * Convertit une saisie utilisateur en requête MATCH ... AGAINST (...) IN BOOLEAN MODE.
	 * "foo bar" → "+foo* +bar*" (AND + stemming) ; garde les "phrases entre guillemets" ;
	 * "-mot" → exclusion ; un mot de moins de 3 lettres est ignoré, l'index n'en garde pas.
	 *
	 * L'apostrophe et le trait d'union SÉPARENT, comme dans l'index : « l'équipe » cherchait « léquipe », qu'aucun message
	 * ne contient (2026-12-29). La messagerie en a sa copie (Talks::requete_booleenne()) : un module ne dépend pas de l'autre.
	 */
	public static function to_boolean_query(string $query): string
	{
		$out = [];

		foreach (preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tok)
		{
			// Seuls restent lettres, chiffres et « _ » : ni guillemet ni antislash n'arrive dans la requête (audit du 2026-10-09).
			$mots  = preg_split('/[^\p{L}\p{N}_]+/u', $tok, -1, PREG_SPLIT_NO_EMPTY) ?: [];
			$longs = array_values(array_filter($mots, static fn (string $mot): bool => mb_strlen($mot) >= 3));

			if ($tok[0] === '-')
			{
				// « -aujourd'hui » écarte ce qui porte les DEUX morceaux, pas l'un ou l'autre.
				$mots  = $longs ?: $mots;
				$out[] = count($mots) > 1 ? '-(+'.implode(' +', $mots).')' : ($mots ? '-'.$mots[0] : '');
			}
			else if (strlen($tok) > 1 && $tok[0] === '"' && substr($tok, -1) === '"')
			{
				$out[] = $longs ? '+'.implode(' +', $longs) : '';
			}
			else
			{
				$out[] = implode(' ', array_map(static fn (string $mot): string => '+'.$mot.'*', $longs));
			}
		}

		return implode(' ', array_filter($out, 'strlen'));
	}

	/**
	 * Échappe une valeur pour une chaîne SQL, sans connexion : l'antislash doublé, puis l'apostrophe. Le modèle emploie
	 * l'échappement de la base elle-même (`Db::escape_string()`), qui connaît son jeu de caractères et son sql_mode ;
	 * celle-ci reste pour la logique pure et ses tests. Elle ne doublait que l'apostrophe : « \' » refermait la chaîne.
	 */
	public static function quote(string $s): string
	{
		return "'".str_replace(['\\', "'"], ['\\\\', "''"], $s)."'";
	}
}
