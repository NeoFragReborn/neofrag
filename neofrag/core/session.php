<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\NeoFrag\Core;

use NF\NeoFrag\Core;

/**
 * Les données de session passent par __call vers leur tableau (NF\NeoFrag\Libraries\Array_) : l'analyse
 * statique ne voyait pas ses méthodes.
 *
 * @method mixed destroy(mixed ...$args)
 */
class Session extends Core
{
	/** En dessous, en secondes, une nouvelle page ne repousse pas l'heure de la dernière activité. */
	private const MEME_VISITE = 60;

	protected $_session;
	protected $_data;

	public function __construct($config = [])
	{
		if ($this->url->cli || is_crawler() || self::adresse_sans_session((string) $this->url->request) || (isset($config['avoid']) && is_a($config['avoid'], 'closure') && $config['avoid']()))
		{
			$this->_session = $this->model2('session');
			$this->_data    = $this->array;
		}
		else
		{
			if ($this->config->nf_cookie_expire)
			{
				$expiration_date = $this->date()->sub($this->config->nf_cookie_expire);

				$this->db	->where('remember', FALSE)
							->where('last_activity <', $expiration_date->sql())
							->delete('nf_session');

				// Les sessions « Se souvenir de moi » et l'historique des connexions se purgent une fois par jour, au ménage :
				// à chaque page, treize mois d'historique étaient relus en entier pour ne rien effacer (audit du 2026-12-29).
			}

			// Le ménage du jour : une fois par jour, à la première visite.
			if (($jour = date('Y-m-d')) !== (string) $this->config->nf_menage_jour)
			{
				$this->config('nf_menage_jour', $jour);
				$this->db->a_part(fn () => $this->_menage_du_jour());
			}

			$cookie_name = $this->nom_du_cookie();

			$this->_session = $this->model2('session', isset($_COOKIE[$cookie_name]) && is_string($_COOKIE[$cookie_name]) ? self::empreinte($_COOKIE[$cookie_name]) : NULL);

			$this->_data = $this->_session->data->__extends($this);

			if ($this->_session())
			{
				// Anti-détournement de session : si le user-agent diffère fortement de celui
				// enregistré à la création (cookie probablement rejoué depuis un autre appareil),
				// on déconnecte le membre. Tolérant aux mises à jour mineures du navigateur.
				if (($logged = $this->_session->user) && $logged() && $this->_fingerprint_changed())
				{
					$this->_session->set('user', NULL)->update();
				}

				if (isset($expiration_date) && $this->_session->last_activity->timestamp() < $expiration_date->timestamp())
				{
					$this->_renew_id();
				}

				// À la minute près : la présence se lit sur cinq minutes, et chaque page, chaque image servie par le site
				// écrivait dans la base (audit du 2026-12-29).
				if ($this->_session->last_activity->timestamp() < time() - self::MEME_VISITE)
				{
					$this->_session->set('last_activity', NeoFrag()->date())->update();
				}
			}
			else
			{
				$this->_renew_id();

				// L'adresse du client : celle de la connexion, ou celle qu'un relais de confiance transmet
				// (Rate_Limit::client_ip()). X-Real-IP était lu tel quel : n'importe quel navigateur l'envoie, et
				// l'historique des connexions montrait l'adresse de son choix (audit du 2026-10-09).
				$this->set('session', [
					'date'       => NeoFrag()->date(),
					'ip_address' => (string) \NF\NeoFrag\Libraries\Rate_Limit::client_ip(),
					'referer'    => isset($_SERVER['HTTP_REFERER'])                 ? utf8_htmlentities($_SERVER['HTTP_REFERER'])    : '',
					'user_agent' => isset($_SERVER['HTTP_USER_AGENT'])              ? utf8_htmlentities($_SERVER['HTTP_USER_AGENT']) : ''
				]);
			}

			statistics('nf_sessions_max_simultaneous', $this->db->select('COUNT(DISTINCT IFNULL(user_id, id))')->from('nf_session')->where('last_activity > DATE_SUB(NOW(), INTERVAL 5 MINUTE)')->row(), function($a, $b){ return $a > $b; });

			$this->on('output_loaded', function(){
				// Rien de neuf depuis la lecture : rien à écrire.
				if ($this->_session->brut('data') !== (new \NF\NeoFrag\Fields\Serialized)->raw($this->_data))
				{
					$this->_session->set('data', $this->_data)->update();
				}
			});
		}

		NeoFrag()->user = $user = $this->_session->user;

		if ($user())
		{
			if (!$user->last_activity_date || $user->last_activity_date->timestamp() < time() - self::MEME_VISITE)
			{
				$user->set('last_activity_date', NeoFrag()->date())->update();
			}

			// Le fuseau horaire choisi dans son profil, pour l'affichage des dates (cf. nf_fuseau(),
			// helpers/time.php). Ici et non dans le module user : son __init() ne s'exécute que sur
			// ses propres pages, et le choix du membre restait sans effet partout ailleurs.
			if (($profil = $user->profile()) && $profil() && (string) $profil->timezone !== '')
			{
				nf_fuseau_membre((string) $profil->timezone, TRUE);
			}
		}

		$this	->trigger('session_init', $this)
				->debug->bar('session', function(){
					return $this->_data->__toArray();
				});
	}

	/**
	 * Les adresses qu'un programme appelle, et qui n'ont pas de session. L'API (`api/…`) s'authentifie par clé, à chaque
	 * requête : chaque appel créait une session, avec son cookie — un bot à 120 requêtes par minute en aurait laissé quelque
	 * 170 000 par jour (mesuré le 2026-10-01). Les notifications de paiement et de don se vérifient de même, par leur
	 * signature ou leur jeton (2026-12-29).
	 */
	public static function adresse_sans_session(string $adresse): bool
	{
		return (bool) preg_match('_^([a-z]{2}/)?(api/|(payments|donations)/webhook(/|$))_', $adresse);
	}

	/**
	 * Empreinte de session : le user-agent courant a-t-il trop changé depuis la création ?
	 * On se limite au user-agent (l'IP est trop volatile — wifi/4G, IP dynamiques — et
	 * déconnecterait des membres légitimes). Tolérant : une mise à jour de navigateur ne
	 * change que le numéro de version (faible distance), un autre appareil change tout.
	 */
	private function _fingerprint_changed()
	{
		$stored  = (string)$this('session', 'user_agent');
		$current = isset($_SERVER['HTTP_USER_AGENT']) ? utf8_htmlentities($_SERVER['HTTP_USER_AGENT']) : '';

		// Empreinte ou UA absent (vieille session, client exotique) : on ne peut pas conclure.
		if ($stored === '' || $current === '' || $stored === $current)
		{
			return FALSE;
		}

		// levenshtein() est plafonné à 255 caractères (renvoie -1 au-delà).
		return levenshtein(substr($stored, 0, 255), substr($current, 0, 255)) > 25;
	}

	public function __invoke()
	{
		return call_user_func_array([$this->_data, 'get'], func_get_args());
	}

	public function __get($name)
	{
		if (isset($this->_session->$name))
		{
			return $this->_session->$name;
		}

		return parent::__get($name);
	}

	public function __call($name, $args)
	{
		if ($this->_data && !isset($this->$name))
		{
			return call_user_func_array([$this->_data, $name], $args);
		}
		else
		{
			return parent::__call($name, $args);
		}
	}

	// Régénère l'ID de session (+ cookie). Appelé à la création/expiration et surtout à
	// l'élévation de privilège (login). Sur une session existante, l'UPDATE renomme l'ID en
	// place (WHERE = ancien ID, SET = nouveau) → l'ID fixé avant le login n'existe plus en
	// base : neutralise la fixation de session.
	//
	// La boucle de tirage est BORNÉE depuis le 2026-09-16, et c'est un correctif de fond.
	//
	// Elle s'écrivait `do { nouvel ID } while (!commit());` — sans limite. Elle était pensée pour
	// rattraper une collision d'identifiant, dont la probabilité est négligeable. Mais `commit()`
	// échoue aussi pour des raisons qu'un nouvel identifiant ne corrige PAS : si la ligne ne peut
	// pas être écrite, aucun tirage ne la fera passer, et la boucle tourne jusqu'à ce que PHP tue
	// la requête au bout de `max_execution_time`.
	//
	// Le cas réel, constaté sur le site de démonstration : une session « se souvenir de moi » dont
	// le compte a été supprimé. Elle échappe au nettoyage des sessions expirées (réservé aux
	// sessions sans `remember`), déclenche donc ce renouvellement, et sa clé étrangère vers un
	// utilisateur absent fait échouer l'écriture indéfiniment. Mesuré : **60 s sans réponse**, pour
	// 0,16 s avec une session saine. Le visiteur n'a aucun moyen de s'en sortir — vider le cookie
	// ou passer en navigation privée, et c'est tout.
	private function _renew_id()
	{
		$cookie_name = $this->nom_du_cookie();

		// Deux passes. La première couvre la collision d'identifiant. Si elle échoue, la cause la
		// plus probable est la référence à un utilisateur qui n'existe plus : on la détache et on
		// retente, ce qui rend au visiteur une session anonyme utilisable plutôt qu'une page morte.
		foreach ([FALSE, TRUE] as $detacher_utilisateur)
		{
			if ($detacher_utilisateur)
			{
				$this->_session->set('user', NULL);
			}

			for ($essai = 0; $essai < 5; $essai++)
			{
				$jeton = unique_id();
				$this->_session->set('id', self::empreinte($jeton));

				if ($this->_session->commit())
				{
					// Jusqu'à la fermeture du navigateur ; un an pour « Se souvenir de moi » (2026-10-08). Le
					// cookie vivait un an pour tout le monde, visiteurs compris, alors que le site oubliait la
					// session au bout de `nf_cookie_expire` sans activité : il durait onze mois de trop.
					setcookie($cookie_name, $jeton, $this->_attributs_du_cookie($this->_session->remember ? strtotime('+1 year') : 0));

					return;
				}
			}
		}

		// Dix tentatives infructueuses : la session est inécrivable. On l'abandonne franchement —
		// cookie effacé, modèle vide — plutôt que de boucler. La requête en cours se termine sans
		// session, et la suivante en ouvre une neuve. Un refus explicite vaut mieux qu'une page qui
		// ne répond jamais.
		trigger_error('Session inécrivable après dix tentatives : session abandonnée.', E_USER_WARNING);

		setcookie($cookie_name, '', $this->_attributs_du_cookie(1));

		$this->_session = $this->model2('session');
		$this->_data    = $this->_session->data->__extends($this);
	}

	/**
	 * Les durées de conservation (2026-10-08). Ces tables gardaient tout, pour toujours : le journal d'audit
	 * (adresse IP et navigateur de chaque action d'administration et de chaque connexion), les compteurs
	 * anti-abus (une adresse IP dans leur clé), la file d'envoi des lettres d'information (une adresse
	 * électronique par destinataire et par lettre), les inscriptions jamais confirmées, l'adresse IP de qui
	 * signale un contenu et la copie du contenu signalé. Le RGPD veut une durée limitée à ce que la finalité
	 * exige (art. 5.1.e) ; la politique de confidentialité du site les annonce, elles doivent donc être vraies.
	 *
	 *   - journal d'audit : un an ;
	 *   - historique des connexions (adresse IP, hôte, référent, navigateur) : treize mois, réglable par
	 *     `nf_session_history_days` ; `0` ne purge rien, pour l'exploitant que son propre cadre oblige à garder plus ;
	 *   - session « Se souvenir de moi » sans activité depuis un an, la vie de son cookie ;
	 *   - compteurs anti-abus : un jour après la dernière tentative, une fois le blocage levé ;
	 *   - traces du consentement : treize mois (un choix vaut six mois ; la trace le survit, pour la preuve) ;
	 *   - file d'envoi des lettres : quatre-vingt-dix jours après l'envoi ;
	 *   - inscription à la lettre jamais confirmée : trente jours ;
	 *   - nouvelle adresse e-mail jamais confirmée : deux jours, la vie de son lien (User::ADRESSE_DUREE) ;
	 *   - signalement traité depuis un an : l'adresse IP de qui l'a fait, la copie du contenu et des
	 *     pièces jointes s'en vont ; le signalement, lui, reste (qui a décidé quoi).
	 *   - lien Discord d'un élément supprimé : sept jours après la suppression.
	 *   - sanction de modération : trois ans après sa fin (échue, levée ; un avertissement, après avoir été donné).
	 *
	 * Une table absente (son module n'est pas installé) est passée en silence.
	 */
	private function _menage_du_jour(): void
	{
		$an = $this->date()->sub('1 year')->sql();

		$purges = [
			fn() => $this->db->where('created_at <', $an)->delete('nf_audit_log'),
			fn() => ($jours = (int) $this->config->nf_session_history_days) && $this->db->where('date <', $this->date()->sub($jours.' days')->sql())->delete('nf_session_history'),
			// Sans durée de session réglée, aucune session ne s'efface.
			fn() => $this->config->nf_cookie_expire && $this->db->where('remember', TRUE)->where('last_activity <', $an)->delete('nf_session'),
			fn() => $this->db	->where('first_attempt_at <', $this->date()->sub('1 day')->sql())
								->where('(locked_until IS NULL OR locked_until < NOW())')
								->delete('nf_rate_limit'),
			fn() => $this->db->where('created_at <', $this->date()->sub('395 days')->sql())->delete('nf_cookie_consent'),
			// Les tables viennent avec le module Newsletter, facultatif : sans lui, un refus de la base se notait chaque jour.
			fn() => $this->db->table_exists('nf_newsletter_queue') && $this->db	->where('status <>', 'pending')
																				->where('created_at <', $this->date()->sub('90 days')->sql())
																				->delete('nf_newsletter_queue'),
			fn() => $this->db->table_exists('nf_newsletter_subscribers') && $this->db	->where('confirmed', 0)
																						->where('created_at <', $this->date()->sub('30 days')->sql())
																						->delete('nf_newsletter_subscribers'),
			fn() => $this->db->where('created_at <', $this->date()->sub('2 days')->sql())->delete('nf_user_email_change'),
			// Le relevé des pages introuvables (nf_noter_introuvable()) : une adresse qu'on ne demande plus depuis 90 jours
			// s'oublie, et pas plus de 2 000 en tout — un robot qui en essaie des milliers ne remplit pas la base.
			fn() => $this->db->where('derniere_fois <', $this->date()->sub('90 days')->sql())->delete('nf_pages_introuvables'),
			function() {
				$limite = $this->db->select('derniere_fois')->from('nf_pages_introuvables')->order_by('derniere_fois DESC')->limit(1999, 1)->get();

				if ($limite)
				{
					$this->db->where('derniere_fois <', (string) current($limite))->delete('nf_pages_introuvables');
				}
			},
			// Les sanctions de modération (ligne 0.51, 2026-10-10) : effacées trois ans après leur fin — échue, levée, donnée
			// pour un avertissement, jamais approuvée pour une sanction qui attendait l'accord d'un supérieur. Une sanction
			// permanente qui court reste. Trois ans suffisent à juger une récidive : l'escalade ne regarde que trente jours.
			function() {
				$avant = $this->db->escape_string($this->date()->sub('3 years')->sql());

				$this->db->execute("DELETE FROM nf_sanctions WHERE (revoked_at IS NOT NULL AND revoked_at < '{$avant}')"
					." OR (revoked_at IS NULL AND expires_at IS NOT NULL AND expires_at < '{$avant}')"
					." OR (type = 'warning' AND expires_at IS NULL AND created_at < '{$avant}')"
					." OR (requires_approval = 1 AND approved_at IS NULL AND revoked_at IS NULL AND created_at < '{$avant}')");
			},
			// Les liens Discord d'un élément supprimé (m21, 2026-10-10) : un ticket, un sujet, un message ou un commentaire
			// effacé laissait son lien. Le lien qui a perdu son élément est noté ; il part sept jours plus tard — le bot, qui le
			// lit pour effacer le fil sur Discord, a eu le temps de le faire. Un élément restauré entre-temps garde le sien.
			function() {
				// La colonne vient avec la migration du module (2026_10_10_liens_orphelins) : rien avant elle.
				if (!$this->db->table_exists('nf_discord_links') || !array_key_exists('orphelin_depuis', (array) $this->db->table_columns('nf_discord_links')))
				{
					return;
				}

				foreach (['ticket' => ['nf_bug_tickets', 'id'], 'comment' => ['nf_bug_comments', 'id'], 'topic' => ['nf_forum_topics', 'topic_id'], 'message' => ['nf_forum_messages', 'message_id']] as $type => [$table, $cle])
				{
					if ($this->db->table_exists($table))
					{
						$this->db->execute("UPDATE nf_discord_links l LEFT JOIN `{$table}` e ON e.`{$cle}` = l.site_id SET l.orphelin_depuis = IF(e.`{$cle}` IS NULL, COALESCE(l.orphelin_depuis, NOW()), NULL) WHERE l.type = '{$type}'");
					}
				}

				$this->db->where('orphelin_depuis <', $this->date()->sub('7 days')->sql())->delete('nf_discord_links');
			},
			// Les comptes restés sans visite : prévenus un mois avant, puis effacés (User::menage_des_comptes_inactifs()). En FIN
			// de requête : les e-mails se rédigent dans la langue du membre, et la langue du site n'est pas encore chargée ici.
			// Sous PHP-FPM, la réponse part d'abord : le visiteur n'attend pas les envois.
			fn() => register_shutdown_function(function () {
				if (function_exists('fastcgi_finish_request'))
				{
					fastcgi_finish_request();
				}

				try
				{
					if (($membres = $this->module('user')) instanceof \NF\Modules\User\User)
					{
						$membres->menage_des_comptes_inactifs();
					}
				}
				catch (\Throwable $e)
				{
					error_log('[menage] '.$e->getMessage().' — '.$e->getFile().':'.$e->getLine());
				}

				try
				{
					$this->_nommer_les_hotes();
				}
				catch (\Throwable $e)
				{
					error_log('[menage] '.$e->getMessage().' — '.$e->getFile().':'.$e->getLine());
				}
			}),
			function() use ($an) {
				$anciens = array_map('intval', $this->db	->select('id')
															->from('nf_reports')
															->where('status <>', 'pending')
															->where('handled_at <', $an)
															->where('(reporter_ip <> \'\' OR content_snapshot IS NOT NULL)')
															->get());

				foreach ($anciens as $id)
				{
					foreach (glob(NEOFRAG_CMS.'/backups/moderation/reports/'.$id.'/*') ?: [] as $fichier)
					{
						@unlink($fichier);
					}

					@rmdir(NEOFRAG_CMS.'/backups/moderation/reports/'.$id);

					$this->db->where('report_id', $id)->delete('nf_reports_attachments_snapshot');
					$this->db->where('id', $id)->update('nf_reports', ['reporter_ip' => '', 'content_snapshot' => NULL]);
				}
			},
		];

		foreach ($purges as $purge)
		{
			try
			{
				$purge();
			}
			// Une purge qui échoue n'arrête pas les autres, mais se dit au journal : elle échouait sans un mot.
			catch (\Throwable $e)
			{
				error_log('[menage] '.$e->getMessage().' — '.$e->getFile().':'.$e->getLine());
			}
		}
	}

	/**
	 * Le nom d'hôte des connexions récentes, que l'historique montre au survol de l'adresse. Il se demandait à chaque visite
	 * et à chaque connexion : un serveur de noms lent — celui de l'adresse, donc du visiteur — tenait la page en attente, et
	 * un processus avec elle (audit du 2026-12-29). Une fois par jour, une fois la réponse partie, vingt secondes au plus :
	 * sans PHP-FPM le visiteur attendrait encore, et le nom reste vide. Une adresse sans nom garde l'adresse elle-même,
	 * comme avant : elle ne se redemande pas.
	 */
	private function _nommer_les_hotes(): void
	{
		if (!function_exists('fastcgi_finish_request'))
		{
			return;
		}

		$fin = time() + 20;

		foreach ((array) $this->db	->select('ip_address')
									->from('nf_session_history')
									->where('host_name', '')
									->group_by('ip_address')
									->order_by('MAX(date) DESC')
									->limit(50)
									->get() as $adresse)
		{
			if (time() >= $fin)
			{
				return;
			}

			$nom = filter_var($adresse, FILTER_VALIDATE_IP) !== FALSE ? (string) @gethostbyaddr((string) $adresse) : '';

			// Cent caractères, la largeur de la colonne : un nom plus long ferait refuser l'écriture.
			$this->db	->where('ip_address', (string) $adresse)
						->where('host_name', '')
						->update('nf_session_history', ['host_name' => mb_substr(utf8_string($nom !== '' ? $nom : (string) $adresse), 0, 100)]);
		}
	}

	/**
	 * Le nom du cookie de session. En HTTPS, pour un site à la racine de son domaine : `__Host-` devant (audit du
	 * 2026-10-09). Le navigateur n'accepte un tel cookie que posé par CE site, en HTTPS, pour tout le site, et ne l'envoie
	 * qu'à lui : un sous-domaine (une démo, un webmail) ne peut ni le recevoir ni en poser un à sa place pour imposer une
	 * session. Ailleurs — en HTTP, ou pour un site dans un sous-dossier, que ce préfixe n'admet pas —, le nom d'avant.
	 */
	/**
	 * Ce que la base garde d'un cookie de session : son empreinte, jamais le jeton lui-même. Une copie de `nf_session` —
	 * une sauvegarde qui traîne, une injection SQL en lecture — donnait de quoi ouvrir la session de chacun (audit du
	 * 2026-11-02). 128 bits de SHA-256 tiennent dans la colonne de 32 caractères.
	 */
	public static function empreinte(string $jeton): string
	{
		return substr(hash('sha256', $jeton), 0, 32);
	}

	public function nom_du_cookie(): string
	{
		$nom = (string) $this->config->nf_cookie_name;

		if (!$this->url->https)
		{
			return $nom;
		}

		return $this->url->base === '/' ? '__Host-'.$nom : $nom.'_https';
	}

	/** Les attributs du cookie de session ; un cookie `__Host-` n'a jamais de domaine (le navigateur le refuserait). */
	private function _attributs_du_cookie(int $expire): array
	{
		return [
			'expires'  => $expire,
			'path'     => $this->url->base,
			'domain'   => str_starts_with($this->nom_du_cookie(), '__Host-') ? '' : $this->url->domain,
			'secure'   => (bool) $this->url->https,
			'httponly' => TRUE,
			'samesite' => 'Lax'
		];
	}

	public function login($user, $remember = NULL)
	{
		$this->_session	->set('user', $user)
						->set_if($remember !== NULL, 'remember', $remember);

		// Anti-fixation de session : nouvel ID à l'élévation de privilège (le commit du nouvel
		// ID persiste aussi l'utilisateur qu'on vient de poser).
		$this->_renew_id();

		// La même adresse qu'à la création de session : jamais un en-tête que le navigateur choisit. Le nom d'hôte vient plus
		// tard (_nommer_les_hotes()). Le référent et le navigateur se coupent à la largeur de leur colonne : plus longs, la
		// base refusait la ligne, et la connexion manquait à l'historique.
		$this	->model2('session_history')
				->set('user',       $user)
				->set('ip_address', (string) \NF\NeoFrag\Libraries\Rate_Limit::client_ip())
				->set('host_name',  '')
				->set('referer',    mb_substr((string)$this('session', 'referer'), 0, 100))
				->set('user_agent', isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr(utf8_htmlentities($_SERVER['HTTP_USER_AGENT']), 0, 250) : '')
				->set('auth',       $this('session', 'auth'))
				->create();

		return $this;
	}

	public function logout()
	{
		// Nouvel identifiant à la sortie comme à l'entrée : l'ancien cookie, s'il a été copié, ne désigne plus rien
		// (audit du 2026-11-02). Le commit du nouvel identifiant persiste aussi l'utilisateur retiré.
		$this->_session->set('user', NULL);
		$this->_renew_id();

		return $this;
	}

	public function current_sessions()
	{
		return NeoFrag()->collection('session')
						->where('_.last_activity > DATE_SUB(NOW(), INTERVAL 5 MINUTE)');
	}
}
