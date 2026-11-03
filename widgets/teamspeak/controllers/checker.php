<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Widgets\Teamspeak\Controllers;

use NF\NeoFrag\Loadables\Controller;
use NF\Widgets\Teamspeak\Lib\Secrets;

class Checker extends Controller
{
	public function index($settings = [])
	{
		$host = trim($settings['host'] ?? '');
		if ($host !== '' && !preg_match('/^[a-zA-Z0-9.\-]{3,253}$/', $host)) $host = '';

		// Le site se connecte LUI-MÊME au ServerQuery de cet hôte : `localhost`, `127.0.0.1`, `169.254.169.254` ou une
		// adresse privée en faisaient une sonde du réseau interne. L'hôte doit résoudre vers une adresse publique (règle
		// de `nf_resolve_public_ip()`) ; le rendu la revérifie avant chaque connexion (audit du 2026-11-02).
		if ($host !== '' && nf_resolve_public_ip($host) === NULL) $host = '';

		$voice_port = (int)($settings['voice_port'] ?? 9987);
		if ($voice_port < 1 || $voice_port > 65535) $voice_port = 9987;

		$query_port = (int)($settings['query_port'] ?? 10011);
		if ($query_port < 1 || $query_port > 65535) $query_port = 10011;

		$label = trim($settings['label'] ?? '');
		if (mb_strlen($label) > 60) $label = mb_substr($label, 0, 60);

		$query_user = trim((string) ($settings['query_user'] ?? ''));

		// Le mot de passe ServerQuery est chiffré au repos, et un champ laissé vide garde celui qui est enregistré
		// (lib/secrets.php, audit du 2026-11-02).
		$query_pass = Secrets::a_enregistrer($this, (array) $settings, ['query_pass' => trim((string) ($settings['query_pass'] ?? ''))])['query_pass'];

		return [
			'mode'       => in_array($settings['mode'] ?? 'simple', ['simple', 'tree'], TRUE) ? ($settings['mode'] ?? 'simple') : 'simple',
			'host'       => $host,
			'voice_port' => (string)$voice_port,
			'query_port' => (string)$query_port,
			'query_user' => $query_user,
			'query_pass' => $query_pass,
			'label'      => $label
		];
	}
}
