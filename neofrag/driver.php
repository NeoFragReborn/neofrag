<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\NeoFrag;

// `__debug` est posé sur chaque pilote par index.php quand un outil de diagnostic est allumé.
#[\AllowDynamicProperties]
abstract class Driver
{
	protected $info;

	public function __construct($hostname, $username, $password, $database, $port = 3306)
	{
		$this->info = (object)[
			'hostname' => $hostname,
			'username' => $username,
			'password' => $password,
			'database' => $database,
			'port'     => (int) $port
		];
	}

	abstract public function connect();
	abstract public function execute($request);
	abstract public function get_info();
	abstract public function get_size();
	abstract public function escape_string($string);
	abstract public function check_foreign_keys($check);
	abstract public function fetch($check, $type = 'assoc');
	abstract public function free($check);
	abstract public function abandonner($request);
	abstract public function transaction();
	abstract public function commit();
	abstract public function rollback();
	abstract public function savepoint($nom);
	abstract public function valider_savepoint($nom);
	abstract public function annuler_savepoint($nom);
	abstract public function interblocage($request): bool;
	abstract public function lock($tables);
	abstract public function unlock($tables);
	abstract public function tables();
	abstract public function table_create($table);
	abstract public function table_columns($table);

	public function query($request)
	{
		static $check_foreign_keys;

		$request = new driver_query($this, $request);

		if (!$check_foreign_keys && empty($request->ignore_foreign_keys))
		{
			$this->check_foreign_keys($check_foreign_keys = TRUE);
		}
		else if ($check_foreign_keys !== FALSE && !empty($request->ignore_foreign_keys))
		{
			$this->check_foreign_keys($check_foreign_keys = FALSE);
		}

		if ($debug = nf_debogage_actif() || nf_trace_active())
		{
			$time = microtime(TRUE);
		}

		$this->execute($request->build_sql());

		if ($debug)
		{
			$request->time = microtime(TRUE) - $time;
		}

		if ($debug || !empty($request->error))
		{
			$backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 5);

			if (isset($backtrace[4]['file']))
			{
				$request->file = relative_path($backtrace[4]['file']);
				$request->line = $backtrace[4]['line'];
			}

			if ($debug)
			{
				NeoFrag()->debug('DB_QUERY', sprintf('%.3f', $request->time * 1000).'ms', $request->sql.(!empty($request->bind) ? ' '.json_encode($request->bind) : ''));
			}

			// Une requête refusée s'écrit au journal dans tous les cas. Outils de diagnostic allumés, elle n'allait qu'à la
			// barre de débogage : la recette, jouée sur un site ainsi réglé, ne voyait aucune erreur SQL (2026-12-29).
			if (!empty($request->error))
			{
				trigger_error($request->error.' ['.$request->sql.']'.(!empty($request->bind) ? ' '.json_encode($request->bind) : '').' in '.$request->file.' on line '.$request->line, E_USER_WARNING);
			}
		}

		return $request;
	}
}
