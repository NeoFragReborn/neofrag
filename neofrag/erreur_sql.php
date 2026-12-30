<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\NeoFrag;

/**
 * Une requête refusée par la base pendant une transaction.
 *
 * Hors transaction, une erreur SQL s'écrit au journal et la requête rend NULL : la page continue sans ce morceau. Dans une
 * transaction, continuer validait une opération à moitié faite — des points débités, et pas d'achat (audit du 2026-12-29).
 * Levée par Core\Db, à rattraper par un rollback().
 */
class Erreur_SQL extends \RuntimeException
{
}
