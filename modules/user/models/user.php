<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\NeoFrag\Models;

use NF\NeoFrag\Loadables\Model2;

/**
 * @property int|string $id  la clé du membre
 */
class User extends Model2
{
	static public $icon = 'fas fa-user';

	static public function __schema()
	{
		return [
			'id'                 => self::field()->primary(),
			'username'           => self::field()->text(100),
			'password'           => self::field()->text(255),
			'salt'               => self::field()->text(32),
			'totp_secret'        => self::field()->text(255)->null(),
			'totp_enabled'       => self::field()->bool(),
			'email'              => self::field()->text(100),
			'registration_date'  => self::field()->datetime(),
			'last_activity_date' => self::field()->datetime()->null(),
			'admin'              => self::field()->bool(),
			'language'           => self::field()->depends('addon', '')->null(),
			'data'               => self::field()->serialized(),
			'deleted'            => self::field()->bool()
		];
	}

	static public function __title($model)
	{
		return $model->username;
	}

	public $__table = 'user';

	public function profile()
	{
		// Un membre sans fiche : la même, vide, tant que personne ne l'enregistre, au lieu d'une requête à chaque question.
		if ($this->_fiche_vide && !($this->_fiche_vide)())
		{
			return $this->_fiche_vide;
		}

		$profile = $this->model2('profile', $this->id);

		if (!$profile())
		{
			$this->_fiche_vide = $profile->set('id', $this->id);
		}

		return $profile;
	}

	private ?Model2 $_fiche_vide = NULL;

	public function __clone()
	{
		parent::__clone();

		$this->_fiche_vide = NULL;
	}

	/**
	 * Les membres d'une liste, avec leur profil, leur photo et leur présence, en quatre requêtes : chaque avatar en demandait
	 * trois ou quatre à lui seul (audit du 2026-12-29).
	 */
	public function precharger(array $ids): void
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

		parent::precharger($ids);

		$fiches = $this->model2('profile');
		$fiches->precharger($ids);

		// Ceux que la base ne connaît pas n'ont pas d'objet ; ceux dont la présence est déjà connue la gardent.
		$sans_presence = array_filter($ids, fn (int $id): bool => isset($this->_objects[$id]) && !property_exists($this->_objects[$id], 'online'));
		$presents      = [];

		foreach (array_chunk($sans_presence, 500) as $lot)
		{
			$presents += array_flip(array_map('intval', (array) $this->_db()	->select('DISTINCT user_id')
																				->from('nf_session')
																				->where('user_id', $lot)
																				->where('last_activity > DATE_SUB(NOW(), INTERVAL 5 MINUTE)')
																				->get()));
		}

		foreach ($sans_presence as $id)
		{
			if (!isset($fiches->_objects[$id]))
			{
				$this->_objects[$id]->_fiche_vide = $this->model2('profile')->set('id', $id);
			}

			$this->_objects[$id]->online = isset($presents[$id]) || (int) $this->user->id === $id;
		}

		NeoFrag()->model2('file')->precharger(array_map(fn (int $id) => isset($this->_objects[$id]) ? $this->_objects[$id]->profile()->brut('avatar') : NULL, $ids));
	}

	public function is_online()
	{
		if (!property_exists($this, 'online'))
		{
			if ($this->user->id == $this->id)
			{
				$this->online = TRUE;
			}
			else if ($this->id)
			{
				$this->online = $this->db	->select('MAX(last_activity) > DATE_SUB(NOW(), INTERVAL 5 MINUTE)')
											->from('nf_session')
											->where('user_id', $this->id)
											->row();
			}
			else
			{
				$this->online = FALSE;
			}
		}

		return $this->online;
	}

	public function groups()
	{
		return $this->groups->user_groups($this->id);
	}

	public function link($user_id = 0, $username = '', $prefix = '')
	{
		if (!$user_id)
		{
			$user_id  = $this->id;
			$username = $this->username;
		}

		if (!$username)
		{
			$username = $this->db->select('username')->from('nf_user')->where('id', $user_id)->row();
		}

		if (!$user_id || !$username)
		{
			return '';
		}

		$this->js('popover');

		return '<a data-popover-ajax="'.url('ajax/user/'.$user_id.'/'.url_title($username)).'" href="'.url('///user/'.$user_id.'/'.url_title($username)).'">'.$prefix.nf_texte($username).'</a>'; // échappé à la sortie (audit du 2026-11-02)
	}

	/**
	 * Ce que le membre montre aux autres, s'il n'a rien choisi (chantier A, étape A2, 2026-10-05) : ses points,
	 * son karma et ses jours de VIP lui sont réservés ; son âge et sa présence en ligne (`statut`, avec sa
	 * dernière visite) sont montrés, comme avant. Il en décide dans « Confidentialité et données ».
	 */
	public const MONTRE_PAR_DEFAUT = ['points' => FALSE, 'karma' => FALSE, 'vip' => FALSE, 'age' => TRUE, 'statut' => TRUE];

	/** Le membre montre-t-il `$quoi` (une clé de MONTRE_PAR_DEFAUT) aux autres ? */
	public function montre_aux_autres(string $quoi): bool
	{
		$profil = $this->profile();

		return $profil() ? (bool) $profil->{'montrer_'.$quoi} : self::MONTRE_PAR_DEFAUT[$quoi];
	}

	/** Celui qui regarde voit-il `$quoi` de ce membre ? Le membre voit toujours le sien ; les autres, ce qu'il montre. */
	public function montre(string $quoi): bool
	{
		return ($this->id && (int) $this->user->id === (int) $this->id) || $this->montre_aux_autres($quoi);
	}

	public function avatar()
	{
		// Un membre qui cache sa présence n'a ni pastille « en ligne » ni pastille « hors ligne ».
		$presence = $this->montre('statut');

		return $this->html()
					->attr('class', 'avatar')
					->append_attr_if($presence && $this->is_online(),  'class', 'online')
					->append_attr_if($presence && !$this->is_online(), 'class', 'offline')
					->content($this->view('avatar'));
	}

	/**
	 * Un lien envoyé par e-mail : `mot_de_passe` (mot de passe oublié) ou `validation` (inscription). Il ne vaut que pour
	 * son usage (checker.php).
	 */
	public function token(string $type)
	{
		// Un seul token actif par compte : une nouvelle demande invalide les précédentes
		// (sinon chaque email de reset laisse un lien valable derrière lui).
		NeoFrag()->db->where('user_id', $this->id)->delete('nf_user_token');

		$token = $this->module('user')->model2('token')->set('user', $this)->set('type', $type);

		// Cinq tirages, pour le cas d'un identifiant déjà pris : une base qui refuse la ligne la refusera toujours, et la
		// boucle sans fin occupait un processus jusqu'au délai de PHP (même cause que Session::_renew_id()).
		for ($essai = 0; $essai < 5; $essai++)
		{
			if ($token->set('id', unique_id())->create())
			{
				return $token->id;
			}
		}

		throw new \RuntimeException('Le lien envoyé par e-mail n\'a pas pu être enregistré.');
	}

	public function password($password)
	{
		// Format moderne : argon2id ou bcrypt via password_hash() / password_verify()
		if (str_starts_with($this->password, '$argon2') || str_starts_with($this->password, '$2y$') || str_starts_with($this->password, '$2a$') || str_starts_with($this->password, '$2b$'))
		{
			if (password_verify($password, $this->password))
			{
				if (password_needs_rehash($this->password, PASSWORD_ARGON2ID))
				{
					$this	->set('password', password_hash($password, PASSWORD_ARGON2ID))
							->update();
				}

				return TRUE;
			}

			return FALSE;
		}

		// Format legacy PHPass — vérifier puis migrer vers argon2id
		if (NeoFrag()->password->is_valid($password.$this->salt, $this->password, $salt = $this->salt !== ''))
		{
			$this	->set('password', password_hash($password, PASSWORD_ARGON2ID))
					->set('salt', '')
					->update();

			return TRUE;
		}

		return FALSE;
	}

	public function set_password($password)
	{
		$this	->set('password', password_hash($password, PASSWORD_ARGON2ID))
				->set('salt', '');

		if ($this())
		{
			$this	->sessions()
					->where_if(NeoFrag()->user() && NeoFrag()->user->id == $this->id, 'id <>', NeoFrag()->session->id)
					->update([
						'user_id' => NULL
					]);

			// Les liens en attente tombent avec l'ancien mot de passe (audit du 2026-10-09) : une nouvelle adresse pas
			// encore confirmée, un lien « mot de passe oublié ». Un intrus qui avait demandé à mettre SA boîte sur le
			// compte gardait sinon la main après que le membre avait repris son compte.
			NeoFrag()->db->where('user_id', $this->id)->delete('nf_user_email_change');
			NeoFrag()->db->where('user_id', $this->id)->delete('nf_user_token');
		}

		return $this;
	}

	public function sessions()
	{
		return NeoFrag()->collection('session')
						->where('_.user_id', $this->id);
	}

	public function name()
	{
		return $this->profile()->first_name.' '.$this->profile()->last_name;
	}

	public function delete()
	{
		$this	->set('deleted', TRUE)
				->update()
				->sessions()
				->update([
					'user_id' => NULL
				]);

		return $this;
	}
}
