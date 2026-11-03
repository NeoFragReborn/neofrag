<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Widgets\Teamspeak\Controllers;

use NF\NeoFrag\Loadables\Controller;
use NF\Widgets\Teamspeak\Lib\Secrets;

class Admin extends Controller
{
	public function index($settings = [])
	{
		return $this->view('admin', [
			'mode'       => $settings['mode']       ?? 'simple',
			'host'       => $settings['host']       ?? '',
			'voice_port' => $settings['voice_port'] ?? '9987',
			'query_port' => $settings['query_port'] ?? '10011',
			'query_user' => $settings['query_user'] ?? '',
			// Le mot de passe n'est jamais rendu au formulaire : seulement s'il est enregistré, et le numéro du widget
			// où le checker le relira si le champ reste vide (lib/secrets.php, audit du 2026-11-02).
			'query_pass_enregistre' => Secrets::present($settings['query_pass'] ?? ''),
			'secrets_de' => Secrets::source(),
			'label'      => $settings['label']      ?? ''
		]);
	}
}
