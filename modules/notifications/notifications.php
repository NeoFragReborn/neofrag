<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * Module Notifications — centre de notifications in-site (cloche + non-lus).
 * Alimenté par appels directs depuis les modules émetteurs :
 *   $this->module('notifications')->push_to_content_owner('news', $id, 'comment', $title, $url, $actor_id);
 * Rendu dans la navbar via bell() (thème).
 */

namespace NF\Modules\Notifications;

use NF\NeoFrag\Addons\Module;

class Notifications extends Module
{
	// Plus de registre en dur ici : le proprietaire d'un contenu, ses abonnements et son URL
	// viennent des descripteurs declares par les modules eux-memes (cf. Module::content_types(),
	// inversion du 2026-09-15). Ce module ne nomme donc plus news, articles ni forum.

	protected function __info()
	{
		return [
			'title'       => $this->lang('Notifications'),
			'description' => $this->lang('Centre de notifications in-site (commentaires, réactions…).'),
			'icon'        => 'far fa-bell',
			'link'        => 'https://neofrag-reborn.xyz',
			'author'      => 'NeoFrag Reborn',
			'license'     => 'LGPLv3 <https://www.gnu.org/licenses/lgpl-3.0.html>',
			// Decouplage du paquet : cf. tools/check-addon-declarations.php.
			'core'        => TRUE,
			'presets'     => [],
			'requires'    => [],
			'version'     => '1.0',
			'depends'     => ['neofrag' => '1.0.0'],
			'routes'      => [
				'{pages}'                          => 'index',
				'ajax/read/{id}'                   => '_read',
				'ajax/read-all'                    => '_read_all',
				'ajax/subscribe/{url_title}/{id}'  => '_subscribe',
				'ajax/push/abonner'                => '_push_abonner',
				'ajax/push/desabonner'             => '_push_desabonner',
				'ajax/push/essai'                  => '_push_essai',
			]
		];
	}

	/**
	 * Les TYPES de notifications que le site envoie (chantier A, étape A4) : chaque module installé déclare les
	 * siens par une méthode types_de_notification() de sa classe — `type` (celui de `nf_notifications.type`),
	 * `titre` (ce que le membre lit dans ses préférences), `email` (TRUE si le module sait aussi l'envoyer par
	 * e-mail) et `ordre`. C'est la liste que montrent les préférences.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function types(): array
	{
		if ($this->_types !== NULL)
		{
			return $this->_types;
		}

		$types = [];

		foreach (NeoFrag()->model2('addon')->get('module') as $module)
		{
			if ($module instanceof Module && method_exists($module, 'types_de_notification'))
			{
				foreach ((array) $module->types_de_notification() as $type)
				{
					if (is_array($type) && !empty($type['type']) && !empty($type['titre']))
					{
						$types[(string) $type['type']] = $type + ['email' => FALSE, 'ordre' => 50];
					}
				}
			}
		}

		usort($types, fn ($a, $b) => (int) $a['ordre'] <=> (int) $b['ordre']);

		return $this->_types = $types;
	}

	/** @var list<array<string, mixed>>|null les types déjà rassemblés */
	private ?array $_types = NULL;

	/**
	 * Le membre veut-il recevoir ce type de notification, sur ce canal (`site` : la cloche, `email`, `push` : son
	 * navigateur, d11) ? Sans réglage de sa part, oui : il reçoit tout, comme avant les préférences — et pour le push,
	 * rien ne part de toute façon tant qu'il ne l'a pas activé sur un appareil.
	 */
	public function veut(int $user_id, string $type, string $canal = 'site'): bool
	{
		static $preferences = [];

		if (!isset($preferences[$user_id]))
		{
			$preferences[$user_id] = [];

			if ($user_id && $this->db->table_exists('nf_notifications_preferences'))
			{
				foreach ((array) $this->db->select('*')->from('nf_notifications_preferences')->where('user_id', $user_id)->get() as $ligne)
				{
					$preferences[$user_id][(string) $ligne['type']] = ['site' => (bool) $ligne['site'], 'email' => (bool) $ligne['email'], 'push' => (bool) ($ligne['push'] ?? TRUE)];
				}
			}
		}

		return $preferences[$user_id][$type][$canal] ?? TRUE;
	}

	/** Crée une notification. Ignore l'auto-notification (acteur == destinataire). @return int|null */
	public function push($user_id, $type, $title, $url = '', $actor_id = NULL)
	{
		$user_id  = (int)$user_id;
		$actor_id = $actor_id !== NULL ? (int)$actor_id : NULL;

		if (!$user_id || ($actor_id !== NULL && $actor_id === $user_id))
		{
			return NULL;
		}

		// Le push part à la fin de la requête, la page déjà rendue (d11) : un message pour chaque navigateur où le
		// membre l'a activé, s'il veut ce type-là sur ce canal.
		if ($this->veut($user_id, (string) $type, 'push'))
		{
			$this->mettre_en_file($user_id, (string) $type, (string) $title, (string) $url);
		}

		// Ce que le membre a choisi de ne plus recevoir sur le site (préférences, chantier A, étape A4).
		if (!$this->veut($user_id, (string) $type, 'site'))
		{
			return NULL;
		}

		return $this->db->insert('nf_notifications', [
			'user_id'  => $user_id,
			'actor_id' => $actor_id,
			'type'     => mb_substr((string)$type, 0, 50),
			'title'    => mb_substr((string)$title, 0, 255),
			'url'      => mb_substr((string)$url, 0, 255)
		]);
	}

	/* ------------------------------------------------------------------ Le push (d11, 2026-10-16) */

	/** Le push est-il ouvert sur ce site : le réglage, et un serveur qui sait chiffrer et envoyer. */
	public function push_actif(): bool
	{
		if (!$this->config->nf_push || !$this->db->table_exists('nf_push_abonnements'))
		{
			return FALSE;
		}

		require_once NEOFRAG_CMS.'/neofrag/helpers/push.php';

		return nf_push_possible();
	}

	/** Les navigateurs où un membre a activé le push. @return list<array<string, mixed>> */
	public function abonnements(int $user_id): array
	{
		return $user_id && $this->db->table_exists('nf_push_abonnements')
			? (array) $this->db->select('id', 'endpoint', 'p256dh', 'auth', 'appareil', 'created_at', 'used_at')->from('nf_push_abonnements')->where('user_id', $user_id)->order_by('created_at DESC')->get(FALSE)
			: [];
	}

	/**
	 * Retient (ou rafraîchit) l'abonnement d'un navigateur. L'adresse n'est reçue que si elle désigne un service de push
	 * connu (nf_push_adresse_recue()) : le serveur y écrira. Un même navigateur ne s'abonne qu'une fois ; s'il passe
	 * d'un compte à l'autre, l'abonnement suit le dernier.
	 */
	public function abonner(int $user_id, string $adresse, string $p256dh, string $auth, string $appareil = ''): bool
	{
		if (!$this->push_actif() || !$user_id || !nf_push_adresse_recue($adresse)
			|| strlen(nf_push_b64u_decoder($p256dh)) !== 65 || strlen(nf_push_b64u_decoder($auth)) !== 16)
		{
			return FALSE;
		}

		$empreinte = hash('sha256', $adresse);

		$this->db->where('empreinte', $empreinte)->delete('nf_push_abonnements');
		$this->db->insert('nf_push_abonnements', [
			'user_id'   => $user_id,
			'endpoint'  => mb_substr($adresse, 0, 1000),
			'empreinte' => $empreinte,
			'p256dh'    => $p256dh,
			'auth'      => $auth,
			'appareil'  => mb_substr($appareil, 0, 190)
		]);

		return TRUE;
	}

	public function desabonner(int $user_id, string $adresse): void
	{
		$this->db	->where('user_id', $user_id)
					->where('empreinte', hash('sha256', $adresse))
					->delete('nf_push_abonnements');
	}

	/** @var list<array{user_id: int, type: string, titre: string, adresse: string}> les messages de cette requête */
	private static array $_file = [];

	private function mettre_en_file(int $user_id, string $type, string $titre, string $adresse): void
	{
		if (!$this->push_actif() || !$this->db->select('id')->from('nf_push_abonnements')->where('user_id', $user_id)->row())
		{
			return;
		}

		if (!self::$_file)
		{
			register_shutdown_function([$this, 'envoyer_la_file']);
		}

		self::$_file[] = ['user_id' => $user_id, 'type' => $type, 'titre' => $titre, 'adresse' => $adresse];
	}

	/**
	 * Envoie les messages de la requête, une fois la page partie : le membre qui a écrit n'attend pas les services de
	 * push des autres. Bornée : cinquante envois au plus par requête. Un abonnement que le service déclare disparu
	 * (404, 410) est oublié.
	 */
	public function envoyer_la_file(): void
	{
		$file        = self::$_file;
		self::$_file = [];

		if (!$file)
		{
			return;
		}

		if (function_exists('fastcgi_finish_request'))
		{
			fastcgi_finish_request();
		}

		$envois = 0;

		foreach ($file as $message)
		{
			foreach ($this->abonnements($message['user_id']) as $abonnement)
			{
				if (++$envois > 50)
				{
					return;
				}

				$this->envoyer($abonnement, $this->message($message['type'], $message['titre'], $message['adresse']));
			}
		}
	}

	/** Le message d'une notification, tel que le navigateur l'affiche : le nom du site, la phrase, l'adresse. */
	public function message(string $type, string $titre, string $adresse): array
	{
		$adresse = preg_match('#^https?://#i', $adresse) ? $adresse : absolute_url(ltrim($adresse, '/'));
		$icone   = favicon_url();
		$icone   = preg_match('#^https?://#i', $icone) ? $icone : site_origin().'/'.ltrim($icone, '/');

		return [
			'title' => html_entity_decode((string) ($this->config->nf_name ?: 'NeoFrag'), ENT_QUOTES, 'UTF-8'),
			'body'  => html_entity_decode(strip_tags($titre), ENT_QUOTES, 'UTF-8'),
			'url'   => $adresse,
			'icon'  => $icone,
			'tag'   => mb_substr($type.':'.$adresse, 0, 120)
		];
	}

	/** Un envoi, et ce qu'il apprend sur l'abonnement. Rend le code du service de push. */
	public function envoyer(array $abonnement, array $message): int
	{
		$code = nf_push_envoyer($abonnement, $message);

		if (in_array($code, [404, 410], TRUE))
		{
			$this->db->where('id', (int) $abonnement['id'])->delete('nf_push_abonnements');
		}
		else if ($code >= 200 && $code < 300)
		{
			$this->db->where('id', (int) $abonnement['id'])->update('nf_push_abonnements', 'used_at = CURRENT_TIMESTAMP');
		}

		return $code;
	}

	/**
	 * Comme push() mais ignore si une notif non-lue identique (user, type, url) existe déjà (anti-spam). `$page` : l'adresse
	 * sans son « ? » — une seule par page, même quand chaque avis en vise un endroit différent (les réponses d'un sujet).
	 */
	public function push_unique($user_id, $type, $title, $url = '', $actor_id = NULL, $page = '')
	{
		$user_id = (int)$user_id;
		$deja    = $page !== '' ? ["SUBSTRING_INDEX(url, '?', 1) = '".$this->db->escape_string((string)$page)."'"] : ['url', (string)$url];

		if ($user_id && !$this->db	->from('nf_notifications')
									->where('user_id', $user_id)
									->where('type', (string)$type)
									->where(...$deja)
									->where('is_read', 0)
									->empty())
		{
			return NULL;
		}

		return $this->push($user_id, $type, $title, $url, $actor_id);
	}

	/** Notifie le propriétaire d'un contenu (propriétaire + URL résolus via OWNER_MAP / content_url). */
	public function push_to_content_owner($content, $content_id, $type, $title, $actor_id = NULL)
	{
		$types = self::content_types();

		if (!isset($types[$content]) || empty($types[$content]['table']))
		{
			return NULL;
		}

		$table = $types[$content]['table'];
		$pk     = $types[$content]['pk'];

		// Module non installe : sa table n'existe pas — rien a notifier, pas de fatale.
		if (!$this->db->table_exists($table))
		{
			return NULL;
		}

		$owner = $this->db	->select('user_id')
							->from($table)
							->where($pk, (int)$content_id)
							->row();

		// push_unique : 1 seule notif non-lue par (destinataire, type, contenu) — anti-spam.
		return $owner ? $this->push_unique((int)$owner, $type, $title, $this->content_url($content, $content_id), $actor_id) : NULL;
	}

	/**
	 * URL publique d'un contenu, pour le lien de la notification.
	 *
	 * Ne construit plus rien elle-meme : elle delegue au module qui declare le contenu
	 * (cf. Module::content_url_of()). Ce module portait auparavant la logique d'URL de news,
	 * articles, forum et commentaires — il les nommait donc tous en dur.
	 *
	 * Conserve comme point d'entree public : `comments` et le widget `latest_comments` l'appellent.
	 */
	public function content_url($content, $content_id)
	{
		return self::content_url_of($content, (int) $content_id);
	}

	// --- Abonnements -------------------------------------------------------

	public static function is_subscribable($type)
	{
		$types = self::content_types();

		return !empty($types[$type]['subscribable']);
	}

	public function is_subscribed($type, $id, $user_id = NULL)
	{
		$user_id = $user_id !== NULL ? (int)$user_id : ($this->user() ? (int)$this->user->id : 0);

		if (!$user_id)
		{
			return FALSE;
		}

		return !$this->db	->from('nf_subscriptions')
							->where('user_id', $user_id)
							->where('content_type', $type)
							->where('content_id', (int)$id)
							->empty();
	}

	/** Bascule l'abonnement du user courant. @return bool nouvel état (TRUE = abonné). */
	public function toggle_subscription($type, $id)
	{
		if (!$this->user() || !self::is_subscribable($type))
		{
			return FALSE;
		}

		$user_id = (int)$this->user->id;
		$id      = (int)$id;

		if ($this->is_subscribed($type, $id, $user_id))
		{
			$this->db	->where('user_id', $user_id)
						->where('content_type', $type)
						->where('content_id', $id)
						->delete('nf_subscriptions');

			return FALSE;
		}

		$this->db->insert('nf_subscriptions', [
			'user_id'      => $user_id,
			'content_type' => $type,
			'content_id'   => $id
		]);

		return TRUE;
	}

	/** IDs des abonnés à une cible (optionnellement hors un user). */
	public function subscribers($type, $id, $exclude_user_id = NULL)
	{
		$this->db	->select('user_id')
					->from('nf_subscriptions')
					->where('content_type', $type)
					->where('content_id', (int)$id);

		if ($exclude_user_id !== NULL)
		{
			$this->db->where('user_id !=', (int)$exclude_user_id);
		}

		return array_map('intval', $this->db->get());
	}

	/** Bouton « Suivre / Suivi » (toggle AJAX). À appeler depuis une vue. */
	public function follow_button($type, $id)
	{
		if (!$this->user() || !self::is_subscribable($type))
		{
			return '';
		}

		$this->css('notifications')->js('notifications');

		$subscribed = $this->is_subscribed($type, $id);
		// `lang()` rend un objet de traduction differee. On le fige ici, parce que ces deux
		// valeurs partent ensuite dans `htmlspecialchars((string) ())`, qui n'accepte que des chaines.
		$follow     = (string) $this->lang('Suivre');
		$following  = (string) $this->lang('Suivi');

		return '<button type="button" class="btn btn-sm nf-follow-btn'.($subscribed ? ' following btn-secondary' : ' btn-outline-secondary').'"'
			.' data-follow-toggle data-follow-type="'.nf_texte($type).'" data-follow-id="'.(int)$id.'"'
			.' data-label-follow="'.nf_texte($follow).'" data-label-following="'.nf_texte($following).'">'
			.'<i class="'.($subscribed ? 'fas' : 'far').' fa-bell"></i> <span class="nf-follow-label">'.($subscribed ? $following : $follow).'</span>'
			.'</button>';
	}

	public function unread_count($user_id = NULL)
	{
		$user_id = $user_id !== NULL ? (int)$user_id : ($this->user() ? (int)$this->user->id : 0);

		if (!$user_id)
		{
			return 0;
		}

		return (int)$this->db	->select('COUNT(*)')
								->from('nf_notifications')
								->where('user_id', $user_id)
								->where('is_read', 0)
								->row();
	}

	/** Notifications récentes du user courant (avec pseudo de l'acteur). */
	public function recent($limit = 10)
	{
		if (!$this->user())
		{
			return [];
		}

		return $this->db	->select('n.id', 'n.type', 'n.title', 'n.url', 'n.is_read', 'n.created_at', 'a.username AS actor')
							->from('nf_notifications n')
							->join('nf_user a', 'a.id = n.actor_id', 'LEFT')
							->where('n.user_id', (int)$this->user->id)
							->order_by('n.id DESC')
							->limit((int)$limit)
							->get(FALSE);
	}

	public function mark_read($id)
	{
		if (!$this->user())
		{
			return;
		}

		$this->db	->where('id', (int)$id)
					->where('user_id', (int)$this->user->id)
					->update('nf_notifications', ['is_read' => 1]);
	}

	public function mark_all_read()
	{
		if (!$this->user())
		{
			return;
		}

		$this->db	->where('user_id', (int)$this->user->id)
					->where('is_read', 0)
					->update('nf_notifications', ['is_read' => 1]);
	}

	/** Rend l'item <li> de cloche pour la navbar (compteur + dropdown des récentes). */
	public function bell()
	{
		if (!$this->user())
		{
			return '';
		}

		$this->css('notifications')->js('notifications');

		$count = $this->unread_count();
		$items = $this->recent(8);

		$list = '';
		if (!$items)
		{
			$list = '<span class="dropdown-item-text text-muted">'.$this->lang('Aucune notification').'</span>';
		}
		else
		{
			foreach ($items as $n)
			{
				$list .= '<a class="dropdown-item nf-notif-item'.(empty($n['is_read']) ? ' unread' : '').'" href="'.url($n['url'] ?: 'user/notifications').'" data-notif-id="'.(int)$n['id'].'">'
					.'<span class="nf-notif-title">'.nf_texte($n['title']).'</span>'
					// Dans le fuseau du visiteur et le format de sa langue, comme la page « Mes notifications » : la liste
					// montrait l'horodatage brut de la base (« 2026-10-08 14:57:19 », signalé sur la démo le 2026-10-08).
					.'<small class="text-muted d-block">'.nf_date_heure($n['created_at']).'</small>'
					.'</a>';
			}
		}

		$badge = $count > 0 ? '<span class="badge text-bg-danger nf-notif-badge">'.($count > 99 ? '99+' : $count).'</span>' : '';

		return '<li class="nav-item dropdown nf-notif">'
			.'<a class="nav-link" href="#" data-bs-toggle="dropdown" role="button" aria-haspopup="true" aria-expanded="false" title="'.nf_texte($this->lang('Notifications')).'">'
			.icon('far fa-bell').$badge
			.'</a>'
			.'<div class="dropdown-menu dropdown-menu-end nf-notif-menu">'
			.'<div class="dropdown-header d-flex justify-content-between align-items-center">'
			.'<span>'.$this->lang('Notifications').'</span>'
			.($count > 0 ? '<a href="#" data-notif-read-all class="small">'.$this->lang('Tout marquer comme lu').'</a>' : '')
			.'</div>'
			.'<div class="dropdown-divider"></div>'
			.$list
			.'<div class="dropdown-divider"></div>'
			.'<a class="dropdown-item text-center small" href="'.url('user/notifications').'">'.$this->lang('Voir tout').'</a>'
			.'</div>'
			.'</li>';
	}

	/**
	 * Les notifications dans le menu de l'espace membre (User::menu_espace(), chantier A), avec le nombre de
	 * non lues. La page n'était dans aucun menu : on n'y arrivait que par la cloche.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function espace_membre($user): array
	{
		return [['url' => 'user/notifications', 'titre' => (string) $this->lang('Notifications'), 'icone' => 'far fa-bell', 'badge' => (int) $this->unread_count((int) $user->id), 'ordre' => 20]];
	}
}
