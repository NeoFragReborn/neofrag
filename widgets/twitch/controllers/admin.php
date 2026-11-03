<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Widgets\Twitch\Controllers;

use NF\NeoFrag\Loadables\Controller;
use NF\Widgets\Twitch\Lib\Secrets;

class Admin extends Controller
{
	public function index($settings = [])
	{
		// Rétro-compat : ancien réglage mono-chaîne `username` → pré-remplit la liste de chaînes.
		$channels = $settings['channels'] ?? '';
		if ($channels === '' && !empty($settings['username']))
		{
			$channels = 'twitch:'.$settings['username'];
		}

		return $this->view('admin', [
			'channels'      => $channels,
			'client_id'     => $settings['client_id']     ?? '',
			// Les secrets ne sont jamais rendus au formulaire : seulement s'ils sont enregistrés, et le numéro du widget
			// où le checker les relira si leur champ reste vide (lib/secrets.php, audit du 2026-11-02).
			'client_secret_enregistre' => Secrets::present($settings['client_secret'] ?? ''),
			'api_key_enregistre'       => Secrets::present($settings['api_key'] ?? ''),
			'secrets_de'    => Secrets::source(),
			'open_mode'     => $settings['open_mode']      ?? 'popup',
			'show_offline'  => $settings['show_offline']   ?? '1'
		]);
	}
}
