<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\NeoFrag\Drivers;

use NF\NeoFrag\Driver;

class Mysqli extends Driver
{
	protected $db;
	/** L'erreur de MySQL : « Data too long for column ». */
	private const TROP_LONG = 1406;

	protected $stmt = [];

	public function connect()
	{
		// PHP 8.1+ active MYSQLI_REPORT_ERROR|STRICT par défaut : toute erreur SQL devient
		// une exception fatale et court-circuite le contrat d'erreur du framework
		// ($request->error, page 503 lisible). On restaure le mode dégradé conçu.
		mysqli_report(MYSQLI_REPORT_OFF);

		$this->db = @new \mysqli($this->info->hostname, $this->info->username, $this->info->password, $this->info->database, (int) ($this->info->port ?? 3306));

		if (!$this->db->connect_error)
		{
			// utf8mb4 : 'utf8' (= utf8mb3) rejetait tout caractère 4 octets — un emoji
			// dans un message forum/chat provoquait une erreur 1366.
			$this->db->set_charset('utf8mb4');

			$this->db->query('SET sql_mode  = "'.trim(str_replace('ONLY_FULL_GROUP_BY', '', $this->db->query('SELECT @@sql_mode')->fetch_row()[0]), ',').'"');
			$this->db->query('SET time_zone = "+00:00"');
			$this->db->query('SET time_zone = "'.($this->info->time_zone = date_create($this->db->query('SELECT NOW()')->fetch_row()[0])->diff(date_create())->format('%R%H:%I')).'"');

			return $this->db;
		}
	}

	public function get_info()
	{
		$server  = 'MySQL';
		$version = $this->db->server_info;

		if (preg_match('/-([0-9.]+?)-(MariaDB)/', $version, $match))
		{
			list(, $version, $server) = $match;
		}
		else
		{
			$version = preg_replace('/-.*$/', '', $version);
		}

		return [
			'name'      => $this->info->database,
			'time_zone' => $this->info->time_zone,
			'server'    => $server,
			'version'   => $version,
			'innodb'    => ($result = $this->db->query('SELECT SUPPORT FROM INFORMATION_SCHEMA.ENGINES WHERE ENGINE = "InnoDB"')->fetch_row()) && in_array($result[0], ['DEFAULT', 'YES'])
		];
	}

	public function get_size()
	{
		$total = 0;

		$sql = $this->db->query('SHOW TABLE STATUS LIKE "nf\_%"');
		while ($table = $sql->fetch_object())
		{
			$total += $table->Data_length + $table->Index_length;
		}

		return $total;
	}

	public function escape_keywords($string)
	{
		if (in_array(strtolower($string), ['key', 'read', 'order', 'primary']))
		{
			return '`'.$string.'`';
		}
		else
		{
			return $string;
		}
	}

	public function escape_string($string)
	{
		return $this->db->real_escape_string($string);
	}

	public function check_foreign_keys($check)
	{
		return $this->db->query('SET FOREIGN_KEY_CHECKS = '.(int)$check);
	}

	public function fetch($results, $type = 'assoc')
	{
		if ($results[1]->fetch())
		{
			return $this->_row($results[0]);
		}
	}

	public function free($results)
	{
		$results[1]->free_result();
	}

	/** Rend le jeu de résultats d'une requête que personne ne lira ; sans effet sur une écriture, qui n'en a pas. */
	public function abandonner($request)
	{
		if ($request->stmt->field_count)
		{
			$request->stmt->free_result();
		}
	}

	// Contrôle transactionnel via l'API mysqli, hors prepared statements :
	// MySQL 8 refuse PREPARE 'START TRANSACTION' (erreur 1295), MariaDB l'accepte —
	// router ces ordres vers prepare() cassait toutes les transactions sur MySQL 8.
	public function transaction()
	{
		return $this->db->begin_transaction();
	}

	public function commit()
	{
		return $this->db->commit();
	}

	public function rollback()
	{
		return $this->db->rollback();
	}

	/** Une transaction dans une autre : un point où revenir, sans rien valider de la première. */
	public function savepoint($nom)
	{
		return $this->db->query('SAVEPOINT `'.$nom.'`');
	}

	public function valider_savepoint($nom)
	{
		return $this->db->query('RELEASE SAVEPOINT `'.$nom.'`');
	}

	public function annuler_savepoint($nom)
	{
		return $this->db->query('ROLLBACK TO SAVEPOINT `'.$nom.'`');
	}

	/**
	 * La requête refusée l'a-t-elle été par un conflit entre deux transactions ? La base annule alors TOUTE la transaction,
	 * pas la seule requête : 1213 (interblocage), et 1020 (la ligne a changé depuis la lecture ; MariaDB 11).
	 */
	public function interblocage($request): bool
	{
		return in_array($request->errno ?? 0, [1213, 1020], TRUE);
	}

	public function lock($tables)
	{
		// Bug fix : Mysqldump passe un array associatif [table_name => action_bitmask].
		// Sans ce fix, array_map prenait les valeurs (les bitmasks 1/2/3) au lieu
		// des noms de tables → SQL invalide "LOCK TABLES 3 WRITE, 3 WRITE..." → mysqldump
		// se coupait silencieusement après le header SQL, sans créer de zip.
		$tables = (array)$tables;
		$names = [];
		foreach ($tables as $key => $value)
		{
			$names[] = is_string($key) ? $key : (string)$value;
		}
		if (!$names)
		{
			return;
		}
		$this->db->query('LOCK TABLES '.implode(', ', array_map(function($a){
			return $a.' WRITE';
		}, $names)));
	}

	public function unlock($tables)
	{
		$this->db->query('UNLOCK TABLES');
	}

	public function tables()
	{
		$tables = [];

		// Les noms seuls : SHOW TABLE STATUS ouvre chaque table pour en lire les statistiques, à chaque page.
		$sql = $this->db->query('SHOW TABLES LIKE "nf\_%"');
		while ($table = $sql->fetch_row())
		{
			$tables[] = $table[0];
		}

		return $tables;
	}

	public function table_create($table)
	{
		$result = '';

		$sql = $this->db->query('SHOW CREATE TABLE `'.$table.'`');
		if ($row = $sql->fetch_object())
		{
			$result = $row->{'Create Table'};
		}

		return $result;
	}

	public function table_columns($table)
	{
		$columns = [];

		$sql = $this->db->query('SHOW COLUMNS FROM `'.$table.'`');
		while ($column = $sql->fetch_object())
		{
			$columns[$column->Field] = $column->Type;
		}

		return $columns;
	}

	public function execute($request)
	{
		// Seule une préparation réussie se garde : un refus gardé ne se représentait plus à la base, et la requête suivante,
		// la même, passait pour réussie (audit du 2026-12-29).
		if ($request->stmt = $this->stmt[$request->sql] ?? $this->db->prepare($request->sql))
		{
			$this->stmt[$request->sql] = $request->stmt;

			if (!empty($request->bind))
			{
				$args = [];
				$bind = $request->bind;

				foreach ($bind as $i => $value)
				{
					if ($i)
					{
						$args[] = &$bind[$i];
					}
					else
					{
						$args[] = $bind[$i];
					}
				}

				call_user_func_array([$request->stmt, 'bind_param'], $args);
			}

			if ($request->stmt->execute())
			{
				return;
			}

			// « Trop long » : les formulaires rangent « é » en `&eacute;`, et un titre français de soixante lettres débordait d'une
			// colonne de cent. On représente alors la ligne avec ses accents tels quels ; vraiment trop longue, elle est refusée.
			if ($request->stmt->errno === self::TROP_LONG && !empty($bind))
			{
				$raccourci = FALSE;

				foreach ($request->bind as $i => $value)
				{
					if ($i && is_string($value) && ($compact = nf_texte_compact($value)) !== $value)
					{
						$bind[$i]  = $compact; // lié par référence : la requête préparée lit cette valeur
						$raccourci = TRUE;
					}
				}

				if ($raccourci && $request->stmt->execute())
				{
					return;
				}
			}
		}

		$this->_refusee($request);
	}

	/** Note le refus sur la requête, avec sa cause : celle de la requête préparée d'abord, la connexion ne la porte pas toujours. */
	private function _refusee($request)
	{
		$request->errno = ($request->stmt ? $request->stmt->errno : 0) ?: $this->db->errno;
		$request->error = ($request->stmt ? $request->stmt->error : '') ?: ($this->db->error ?: 'requête refusée par la base');
	}

	// Exécute un fichier SQL multi-statements (DDL d'install/désinstall d'addon).
	// Les prepared statements du driver ne gèrent qu'un statement : on passe par
	// multi_query sur le lien brut + drain des résultats (cf. tools/migrate.php).
	// Retourne TRUE si OK, sinon le message d'erreur (string).
	public function import($sql)
	{
		if (trim((string)$sql) === '')
		{
			return TRUE;
		}

		if (!$this->db->multi_query($sql))
		{
			return $this->db->error;
		}

		$error = NULL;
		do
		{
			// Erreur du statement courant : on la capture mais on continue à drainer les résultats
			// restants, sinon la connexion reste « Commands out of sync » pour les requêtes suivantes.
			if ($error === NULL && $this->db->errno)
			{
				$error = $this->db->error;
			}

			if ($result = $this->db->store_result())
			{
				$result->free();
			}
		}
		while ($this->db->more_results() && $this->db->next_result());

		// next_result() renvoie FALSE quand le statement SUIVANT a échoué → la boucle sort sans avoir
		// vérifié son errno. Sans cette revérification, import() retournerait TRUE sur un import
		// partiellement échoué (échec silencieux). cf. audit pré-public.
		if ($error === NULL && $this->db->errno)
		{
			$error = $this->db->error;
		}

		return $error ?? TRUE;
	}

	public function bind($request, $value)
	{
		if ($value === NULL)
		{
			return 'NULL';
		}

		if (empty($request->bind))
		{
			$request->bind = [''];
		}

		if (is_bool($value))
		{
			$value = (int)$value;

			$request->bind[0] .= 's';
		}
		else if (is_integer($value))
		{
			$request->bind[0] .= 'i';
		}
		else if (is_float($value))
		{
			$request->bind[0] .= 'd';
		}
		else
		{
			$request->bind[0] .= 's';
		}

		$request->bind[] = $value;

		return '?';
	}

	public function get($request)
	{
		return $this->_get_results($request, function($request, &$row){
			$results = [];

			while ($request->stmt->fetch())
			{
				$results[] = $this->_row($row);
			}

			return $results;
		});
	}

	public function row($request)
	{
		return $this->_get_results($request, function($request, &$row){
			if ($request->stmt->fetch())
			{
				return $row;
			}
		});
	}

	public function results($request)
	{
		return $this->_get_results($request, function($request, &$row){
			return [$row, $request->stmt];
		}, FALSE);
	}

	public function last_id($request)
	{
		return $request->stmt->insert_id;
	}

	public function affected_rows($request)
	{
		return $request->stmt->affected_rows;
	}

	private function _row($row)
	{
		return array_map(function($a){
			return $a;
		}, $row);
	}

	private function _get_results($request, $callback, $free_results = TRUE)
	{
		$result = $params = [];
		$md = $request->stmt->result_metadata();

		// Une requête sans jeu de résultats — une écriture lue par get() ou row(), ou une requête que
		// la base a refusée (déjà notée au journal par le pilote) : il n'y a rien à lire.
		// `result_metadata()` rend alors FALSE, et lire ses champs faisait tomber la page sur
		// « fetch_field() on false », sans dire quelle requête (relevé le 2026-10-02).
		if ($md === FALSE)
		{
			return [];
		}

		while ($field = $md->fetch_field())
		{
			$params[] = &$result[$field->name];
		}

		call_user_func_array([$request->stmt, 'bind_result'], $params);

		$return = $callback($request, $result);

		// L'attente d'un verrou peut échouer pendant la LECTURE des lignes, après une exécution réussie : prise pour la fin
		// des lignes, elle faisait croire la place libre. Core\Db la note et la fait lever.
		if ($request->stmt->errno)
		{
			$this->_refusee($request);
		}

		if ($free_results)
		{
			$request->stmt->free_result();
		}

		return $return ?: [];
	}
}
