<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Forum\Models;

use NF\NeoFrag\Erreur_SQL;
use NF\NeoFrag\Loadables\Model;

class Forum extends Model
{
	use Forum_Subscriptions; // abonnements aux sujets (forum_subscriptions.php)
	use Forum_Mentions;      // mentions @user (forum_mentions.php)
	use Forum_Moderation;    // split / merge / trash (forum_moderation.php)
	use Forum_Fulltext;      // recherche FULLTEXT + son administration (forum_fulltext.php)
	use Forum_Threading_Db;  // validation du parent d'une réponse (forum_threading_db.php)
	use Forum_Attachments;   // pièces jointes + leur administration (forum_attachments.php)

	/*
	 * Les titres traduits (2026-10-01). Une catégorie et un forum gardent leur titre par défaut —
	 * `title`, `description` — et peuvent en recevoir un par langue (`nf_forum_lang`,
	 * `nf_forum_categories_lang`). L'affichage prend celui de la langue du visiteur, sinon le titre
	 * par défaut : un forum jamais traduit s'affiche comme avant, partout.
	 */

	/** L'expression SQL du titre (ou de la description) d'un forum, dans la langue affichée. */
	public function titre_forum(string $alias, string $colonne = 'title'): string
	{
		$colonne = $colonne === 'description' ? 'description' : 'title';

		return 'COALESCE((SELECT NULLIF(tf.'.$colonne.', "") FROM nf_forum_lang tf WHERE tf.forum_id = '.$alias.'.forum_id AND tf.lang = "'.$this->_langue_forum().'"), '.$alias.'.'.$colonne.')';
	}

	/** L'expression SQL du titre d'une catégorie du forum, dans la langue affichée. */
	public function titre_categorie(string $alias): string
	{
		return 'COALESCE((SELECT NULLIF(tc.title, "") FROM nf_forum_categories_lang tc WHERE tc.category_id = '.$alias.'.category_id AND tc.lang = "'.$this->_langue_forum().'"), '.$alias.'.title)';
	}

	/** Les traductions d'un forum ou d'une catégorie : [lang => ['title' => …, 'description' => …]]. */
	public function traductions(string $type, int $id): array
	{
		[$table, $cle, $colonnes] = match ($type) {
			'category' => ['nf_forum_categories_lang', 'category_id', ['lang', 'title']],
			'prefix'   => ['nf_forum_prefixes_lang', 'prefix_id', ['lang', 'title']],
			default    => ['nf_forum_lang', 'forum_id', ['lang', 'title', 'description']],
		};

		$traductions = [];

		foreach ($this->db->select(...$colonnes)->from($table)->where($cle, $id)->get() as $ligne)
		{
			$traductions[$ligne['lang']] = $ligne;
		}

		return $traductions;
	}

	/** Enregistre les traductions saisies : un champ vide retire la traduction de cette langue. */
	public function enregistrer_traductions(string $type, int $id, array $saisies): void
	{
		[$table, $cle] = match ($type) {
			'category' => ['nf_forum_categories_lang', 'category_id'],
			'prefix'   => ['nf_forum_prefixes_lang', 'prefix_id'],
			default    => ['nf_forum_lang', 'forum_id'],
		};

		foreach ($saisies as $langue => $valeurs)
		{
			if (!preg_match('/^[a-z]{2}$/', (string) $langue))
			{
				continue;
			}

			$this->db->where($cle, $id)->where('lang', $langue)->delete($table);

			$titre       = trim((string) ($valeurs['title'] ?? ''));
			$description = trim((string) ($valeurs['description'] ?? ''));

			if ($titre !== '' || $description !== '')
			{
				$this->db->insert($table, array_merge([$cle => $id, 'lang' => $langue, 'title' => $titre], $type === 'forum' ? ['description' => $description] : []));
			}
		}
	}

	/*
	 * Les préfixes d'un sujet (2026-10-01) : « Question », « Tutoriel », « Important »… Une
	 * liste commune au forum, réglée en administration, chaque préfixe avec sa couleur et ses
	 * traductions. L'auteur d'un sujet ou un modérateur le pose ; la liste d'un forum se filtre dessus.
	 * Les étiquettes des salons Forum de Discord s'y relieront.
	 */

	/** L'expression SQL du titre d'un préfixe, dans la langue affichée. */
	public function titre_prefixe(string $alias): string
	{
		return 'COALESCE((SELECT NULLIF(tp.title, "") FROM nf_forum_prefixes_lang tp WHERE tp.prefix_id = '.$alias.'.prefix_id AND tp.lang = "'.$this->_langue_forum().'"), '.$alias.'.title)';
	}

	/** @return array<int, array{prefix_id: int, title: string, color: string, order: int}> */
	public function prefixes(): array
	{
		$prefixes = [];

		foreach ($this->db->select('p.prefix_id', $this->titre_prefixe('p').' AS title', 'p.color', 'p.order')->from('nf_forum_prefixes p')->order_by('p.order', 'p.prefix_id')->get() as $p)
		{
			$prefixes[(int) $p['prefix_id']] = ['prefix_id' => (int) $p['prefix_id'], 'title' => (string) $p['title'], 'color' => (string) $p['color'], 'order' => (int) $p['order']];
		}

		return $prefixes;
	}

	/** La pastille d'un préfixe, ou une chaîne vide. */
	public static function pastille_prefixe(?array $prefixe): string
	{
		if (!$prefixe)
		{
			return '';
		}

		return '<span class="forum-prefixe badge '.badge_class((string) $prefixe['color']).'">'.nf_texte($prefixe['title']).'</span>';
	}

	public function add_prefix(string $title, string $color, int $order): int
	{
		return (int) $this->db->insert('nf_forum_prefixes', ['title' => $title, 'color' => $color, 'order' => $order]);
	}

	public function edit_prefix(int $prefix_id, string $title, string $color, int $order): void
	{
		$this->db->where('prefix_id', $prefix_id)->update('nf_forum_prefixes', ['title' => $title, 'color' => $color, 'order' => $order]);
	}

	/** Supprime un préfixe : les sujets qui le portaient n'en ont plus, ils ne disparaissent pas. */
	public function delete_prefix(int $prefix_id): void
	{
		$this->db->transaction();

		try
		{
			$this->db->where('prefix_id', $prefix_id)->update('nf_forum_topics', ['prefix_id' => NULL]);
			$this->db->where('prefix_id', $prefix_id)->delete('nf_forum_prefixes');
			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}
	}

	/**
	 * Le préfixe d'un sujet : un identifiant inconnu vaut « aucun ». Un vrai changement émet
	 * `forum.topic.prefixed` : le bot Discord reporte le préfixe en étiquette sur le fil du sujet.
	 */
	public function set_prefix(int $topic_id, ?int $prefix_id): void
	{
		if ($prefix_id && !isset($this->prefixes()[$prefix_id]))
		{
			$prefix_id = NULL;
		}

		$sujet = $this->db->select('forum_id', 'prefix_id')->from('nf_forum_topics')->where('topic_id', $topic_id)->row();

		$this->db->where('topic_id', $topic_id)->update('nf_forum_topics', ['prefix_id' => $prefix_id ?: NULL]);

		if (is_array($sujet) && $sujet && (int) $sujet['prefix_id'] !== (int) $prefix_id)
		{
			$this->db->apres_validation(fn () => $this->events->fire('forum.topic.prefixed', ['topic_id' => $topic_id, 'forum_id' => (int) $sujet['forum_id'], 'prefix_id' => $prefix_id ?: NULL]));
		}
	}

	/**
	 * La réponse qui résout un sujet, ou NULL pour la retirer. Elle doit être une RÉPONSE de ce sujet,
	 * encore là : ni le premier message (la question), ni un message supprimé.
	 */
	public function set_solution(int $topic_id, ?int $message_id): bool
	{
		if ($message_id)
		{
			$valide = $this->db	->select('m.message_id')
								->from('nf_forum_messages m')
								->where('m.message_id', $message_id)
								->where('m.topic_id', $topic_id)
								->where('m.deleted_at', NULL)
								->row();

			if (!$valide || (int) $this->db->select('message_id')->from('nf_forum_topics')->where('topic_id', $topic_id)->row() === $message_id)
			{
				return FALSE;
			}
		}

		$this->db->where('topic_id', $topic_id)->update('nf_forum_topics', ['solution_message_id' => $message_id ?: NULL]);

		return TRUE;
	}

	/**
	 * L'identité externe (un compte Discord qui n'est lié à aucun membre) pour ce fournisseur et cet
	 * identifiant : créée au premier message, et son pseudo et son avatar tenus à jour ensuite.
	 */
	public function identite_externe(string $fournisseur, string $id_externe, string $pseudo, ?string $avatar = NULL): int
	{
		$this->db->execute('INSERT INTO nf_forum_identities (provider, external_id, username, avatar) VALUES ("'
			.$this->db->escape_string($fournisseur).'", "'.$this->db->escape_string($id_externe).'", "'
			.$this->db->escape_string(mb_substr($pseudo, 0, 100)).'", '.($avatar !== NULL ? '"'.$this->db->escape_string(mb_substr($avatar, 0, 255)).'"' : 'NULL')
			.') ON DUPLICATE KEY UPDATE username = VALUES(username), avatar = VALUES(avatar)');

		return (int) $this->db->select('identity_id')->from('nf_forum_identities')->where('provider', $fournisseur)->where('external_id', $id_externe)->row();
	}

	/**
	 * Le nom AFFICHÉ d'une identité externe, selon son mode : son pseudo (public), un nom anonyme et
	 * stable (invité), ou le pseudo qu'elle a choisi (personnalisé). Calculé à chaque lecture : changer
	 * de mode change tous ses messages sans les réécrire.
	 *
	 * @param array{provider?: string, external_id?: string, username?: string, mode?: string, custom_name?: ?string} $identite
	 */
	public function nom_identite(array $identite): string
	{
		$mode = (string) ($identite['mode'] ?? 'public');

		if ($mode === 'custom' && trim((string) ($identite['custom_name'] ?? '')) !== '')
		{
			return (string) $identite['custom_name'];
		}

		if ($mode === 'guest')
		{
			return (string) $this->lang('Invité %s', strtoupper(substr(hash('sha256', ($identite['provider'] ?? '').':'.($identite['external_id'] ?? '')), 0, 4)));
		}

		return (string) ($identite['username'] ?? '');
	}

	/** Jours entre deux changements du pseudo choisi d'une identité externe. */
	const DELAI_PSEUDO_CHOISI = 7;

	/**
	 * L'état d'une identité externe : son mode, son pseudo choisi, le nom affiché, et quand son pseudo
	 * choisi pourra de nouveau changer. NULL si cette personne n'a jamais rien publié ni réglé.
	 *
	 * @return array{mode: string, custom_name: ?string, name: string, custom_change_at: ?int}|null
	 */
	public function etat_identite(string $fournisseur, string $id_externe): ?array
	{
		$identite = $this->db->select('provider', 'external_id', 'username', 'mode', 'custom_name', 'custom_changed_at')->from('nf_forum_identities')->where('provider', $fournisseur)->where('external_id', $id_externe)->row();

		if (!is_array($identite) || !$identite)
		{
			return NULL;
		}

		$prochain = $identite['custom_changed_at'] ? (int) strtotime((string) $identite['custom_changed_at']) + self::DELAI_PSEUDO_CHOISI * 86400 : NULL;

		return [
			'mode'             => (string) $identite['mode'],
			'custom_name'      => $identite['custom_name'] !== NULL ? (string) $identite['custom_name'] : NULL,
			'name'             => $this->nom_identite($identite),
			'custom_change_at' => $prochain !== NULL && $prochain > time() ? $prochain : NULL,
		];
	}

	/**
	 * Choisir comment une identité externe paraît sur le forum (`/forum visibility`) :
	 * son pseudo (public), un nom anonyme et stable (invité), ou un pseudo choisi (personnalisé). Tous
	 * ses messages suivent, anciens compris, puisque le nom se calcule à l'affichage.
	 *
	 * Le pseudo choisi : de 2 à 32 caractères, pas le pseudo d'un membre du site (personne ne se fait
	 * passer pour un autre), et il ne change qu'une fois tous les sept jours — reprendre le même, ou
	 * changer seulement de mode, ne compte pas.
	 *
	 * @return array{ok: bool, erreur?: string}
	 */
	public function regler_identite(string $fournisseur, string $id_externe, string $pseudo, ?string $avatar, string $mode, ?string $nom_choisi = NULL): array
	{
		if (!in_array($mode, ['public', 'guest', 'custom'], TRUE))
		{
			return ['ok' => FALSE, 'erreur' => 'invalid_mode'];
		}

		$identite = $this->identite_externe($fournisseur, $id_externe, $pseudo, $avatar);
		$actuel   = (array) $this->db->select('custom_name', 'custom_changed_at')->from('nf_forum_identities')->where('identity_id', $identite)->row();

		if ($mode !== 'custom')
		{
			$this->db->where('identity_id', $identite)->update('nf_forum_identities', ['mode' => $mode]);

			return ['ok' => TRUE];
		}

		$nom = trim((string) preg_replace('/\s+/u', ' ', (string) $nom_choisi));

		if (mb_strlen($nom) < 2 || mb_strlen($nom) > 32)
		{
			return ['ok' => FALSE, 'erreur' => 'invalid_name'];
		}

		// La comparaison ignore la casse : la colonne est en interclassement *_ci.
		if ($this->db->select('id')->from('nf_user')->where('username', nf_ecritures($nom))->where('deleted', FALSE)->row())
		{
			return ['ok' => FALSE, 'erreur' => 'name_taken'];
		}

		$change = mb_strtolower($nom) !== mb_strtolower((string) ($actuel['custom_name'] ?? ''));

		if ($change && !empty($actuel['custom_changed_at']) && (int) strtotime((string) $actuel['custom_changed_at']) + self::DELAI_PSEUDO_CHOISI * 86400 > time())
		{
			return ['ok' => FALSE, 'erreur' => 'too_soon'];
		}

		$this->db->where('identity_id', $identite)->update('nf_forum_identities', ['mode' => 'custom', 'custom_name' => $nom] + ($change ? ['custom_changed_at' => date('Y-m-d H:i:s')] : []));

		return ['ok' => TRUE];
	}

	/**
	 * Rattache à un membre ce qu'une identité externe a publié sur le forum — quand la personne lie
	 * enfin son compte et choisit de reprendre ses messages. Rend le nombre de messages rattachés.
	 */
	public function rattacher_identite(string $fournisseur, string $id_externe, int $user_id): int
	{
		$identite = $this->db->select('identity_id')->from('nf_forum_identities')->where('provider', $fournisseur)->where('external_id', $id_externe)->row();

		if (!$identite)
		{
			return 0;
		}

		$nombre = (int) $this->db->select('COUNT(*)')->from('nf_forum_messages')->where('identity_id', (int) $identite)->row();

		$this->db->where('identity_id', (int) $identite)->update('nf_forum_messages', ['user_id' => $user_id, 'identity_id' => NULL]);

		return $nombre;
	}

	/** Le nombre de messages du forum publiés sous une identité externe. */
	public function messages_identite(string $fournisseur, string $id_externe): int
	{
		$identite = $this->db->select('identity_id')->from('nf_forum_identities')->where('provider', $fournisseur)->where('external_id', $id_externe)->row();

		return $identite ? (int) $this->db->select('COUNT(*)')->from('nf_forum_messages')->where('identity_id', (int) $identite)->row() : 0;
	}

	/**
	 * Les identités externes de ces identifiants, prêtes à afficher : `nom`, `avatar`, `provider`.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{nom: string, avatar: ?string, provider: string}>
	 */
	public function identites(array $ids): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

		if (!$ids)
		{
			return [];
		}

		$identites = [];

		foreach ($this->db->select('identity_id', 'provider', 'external_id', 'username', 'avatar', 'mode', 'custom_name')->from('nf_forum_identities')->where('identity_id', $ids)->get() as $i)
		{
			$identites[(int) $i['identity_id']] = [
				'nom'      => $this->nom_identite($i),
				// L'avatar n'est montré qu'en mode public : les autres modes sont faits pour ne pas reconnaître la personne.
				'avatar'   => ($i['mode'] ?? 'public') === 'public' && !empty($i['avatar']) ? (string) $i['avatar'] : NULL,
				'provider' => (string) $i['provider'],
			];
		}

		return $identites;
	}

	/**
	 * La solution d'un sujet telle qu'on l'affiche : la réponse marquée, si elle est encore là et
	 * encore dans ce sujet. Une réponse supprimée, mise à la corbeille ou déplacée par une scission
	 * ne laisse pas un sujet « Résolu » ; restaurée, elle redevient la solution sans rien resynchroniser.
	 */
	public function solution_vivante(string $alias): string
	{
		return '(SELECT s.message_id FROM nf_forum_messages s WHERE s.message_id = '.$alias.'.solution_message_id AND s.topic_id = '.$alias.'.topic_id AND s.deleted_at IS NULL)';
	}

	/** Une adresse reste valable avec le titre par défaut ET avec chacune de ses traductions. */
	private function _titre_d_adresse(string $type, int $id, string $slug, string $titre_par_defaut): bool
	{
		if ($slug === url_title($titre_par_defaut))
		{
			return TRUE;
		}

		foreach ($this->traductions($type, $id) as $traduction)
		{
			if ($traduction['title'] !== '' && $slug === url_title($traduction['title']))
			{
				return TRUE;
			}
		}

		return FALSE;
	}

	private function _langue_forum(): string
	{
		// L'administration édite le titre PAR DÉFAUT ; les traductions ont leurs propres champs.
		if ($this->url->admin)
		{
			return 'xx';
		}

		$langue = $this->config->lang;
		$code   = is_object($langue) ? (string) $langue->info()->name : '';

		return preg_match('/^[a-z]{2}$/', $code) ? $code : 'xx';
	}

	public function get_categories_list($forum_id = NULL)
	{
		$categories = [];

		foreach ($this->db	->select('c.category_id', $this->titre_categorie('c').' AS title', 'f.forum_id', $this->titre_forum('f').' AS forum_title')
							->from('nf_forum_categories c')
							->join('nf_forum f', 'c.category_id = f.parent_id AND f.is_subforum = "0"')
							->order_by('c.order', 'f.order')
							->get() as $category)
		{
			if (!isset($categories[$category['category_id']]))
			{
				$categories[$category['category_id']] = $category['title'];
			}

			if ($category['forum_id'] && (!$forum_id || $category['forum_id'] != $forum_id))
			{
				$categories['f'.$category['forum_id']] = str_repeat('&nbsp;', 10).$category['forum_title'];
			}
		}

		return $categories;
	}

	public function get_categories()
	{
		$categories = [];
		$forums     = $this->get_forums();
		$count_read = $i = 0;

		foreach ($this->db	->select('c.category_id', $this->titre_categorie('c').' AS title', 'c.image_id')
							->from('nf_forum_categories c')
							->order_by('c.order', 'c.category_id')
							->get() as $category)
		{
			if ($this->access('forum', 'category_read', $category['category_id']) && !$this->_vip_locked($category['category_id']))
			{
				$category['forums'] = [];

				foreach ($forums as $forum)
				{
					if ($forum['parent_id'] == $category['category_id'])
					{
						$category['forums'][] = $forum;

						$count_read += !$forum['has_unread'];
						$i++;
					}
				}

				$categories[] = $category;
			}
		}

		// Rien à ranger quand la marque générale est déjà la seule : ces trois écritures partaient à chaque visite d'un membre à jour.
		if ($count_read == $i && $this->user()
			&& ($this->db->select('topic_id')->from('nf_forum_topics_read')->where('user_id', $this->user->id)->limit(1)->get()
				|| $this->db->select('forum_id')->from('nf_forum_read')->where('user_id', $this->user->id)->where('forum_id <>', 0)->limit(1)->get()))
		{
			$this->mark_all_as_read();
		}

		return $categories;
	}

	public function get_forums_tree()
	{
		$tree = [];

		foreach ($this->db	->select('c.category_id', $this->titre_categorie('c').' AS title')
							->from('nf_forum_categories c')
							->order_by('c.order', 'c.category_id')
							->get() as $category)
		{
			if ($this->access('forum', 'category_read', $category['category_id']) && !$this->_vip_locked($category['category_id']))
			{
				$forums = [];

				foreach ($this->db	->select('f.forum_id', $this->titre_forum('f').' AS title')
									->from('nf_forum f')
									->join('nf_forum_url u', 'u.forum_id = f.forum_id')
									->where('f.parent_id', $category['category_id'])
									->where('f.is_subforum', FALSE)
									->where('u.forum_id', NULL)
									->order_by('f.order', 'f.forum_id')
									->get() as $forum)
				{
					$subforums = [];

					foreach ($this->db	->select('f.forum_id', $this->titre_forum('f').' AS title')
										->from('nf_forum f')
										->join('nf_forum_url u', 'u.forum_id = f.forum_id')
										->where('f.parent_id', $forum['forum_id'])
										->where('f.is_subforum', TRUE)
										->where('u.forum_id', NULL)
										->order_by('f.order', 'f.forum_id')
										->get() as $subforum)
					{
						$subforums[$subforum['forum_id']] = $subforum['title'];
					}

					$forums[$forum['forum_id']] = [
						'title'     => $forum['title'],
						'subforums' => $subforums
					];
				}

				if ($forums)
				{
					$tree[$category['category_id']] = [
						'title'  => $category['title'],
						'forums' => $forums
					];
				}
			}
		}

		return $tree;
	}

	public function get_forums($forum_id = NULL, $mini = FALSE)
	{
		if ($forum_id)
		{
			$this->db	->where('f.parent_id', $forum_id)
						->where('f.is_subforum', TRUE);
		}
		else
		{
			$this->db	->join('nf_forum f2', 'f2.parent_id = f.forum_id AND f2.is_subforum = "1"')
						->where('f.is_subforum', FALSE);
		}

		$forums = $this->db	->select(	'f.forum_id',
										'f.parent_id',
										$this->titre_forum('f').' AS title',
										$this->titre_forum('f', 'description').' AS description',
										'f.icon AS icon_class',
										!$forum_id ? 'f.count_messages + SUM(IFNULL(f2.count_messages, 0)) as count_messages' : 'f.count_messages',
										!$forum_id ? 'f.count_topics   + SUM(IFNULL(f2.count_topics, 0))   as count_topics'   : 'f.count_topics',
										'f.last_message_id',
										'u.id as user_id',
										'u.username',
										'm.identity_id',
										't.topic_id',
										't.title as last_title',
										'm.date as last_message_date',
										't.count_messages as last_count_messages',
										'u2.url',
										'u2.redirects',
										(!$forum_id ? 'COUNT(f2.forum_id)' : 0).' as subforums'
									)
									->from('nf_forum f')
									// LEFT sur les trois : elles ne servent qu'a afficher le DERNIER MESSAGE du
									// forum. En stricte, un forum qui n'a encore aucun message disparaissait de
									// la liste — un forum tout juste cree etait donc invisible.
									->join('nf_forum_messages m', 'm.message_id = f.last_message_id', 'LEFT')
									->join('nf_forum_topics t',   't.topic_id = m.topic_id', 'LEFT')
									->join('nf_user u',           'u.id = m.user_id AND u.deleted = "0"', 'LEFT')
									->join('nf_forum_url u2',     'u2.forum_id = f.forum_id')
									->group_by('f.forum_id')
									->order_by('f.order', 'f.forum_id')
									->get();

		// L'auteur du dernier message, s'il vient de Discord sans compte lié (cf. get_messages).
		$identites = $this->identites(array_column($forums, 'identity_id'));
		$masques   = $this->moderation->auteurs_masques();

		foreach ($forums as &$forum)
		{
			// Le dernier message d'un auteur sous shadow ban ne se montre pas (audit du 2026-10-09).
			if ($forum['user_id'] && in_array((int) $forum['user_id'], $masques, TRUE))
			{
				$forum = ['last_message_id' => 0, 'user_id' => NULL, 'username' => NULL, 'identity_id' => NULL, 'topic_id' => NULL, 'last_title' => NULL, 'last_message_date' => NULL, 'last_count_messages' => NULL] + $forum;
			}

			$forum['identity_name'] = !$forum['user_id'] && $forum['identity_id'] ? ($identites[(int) $forum['identity_id']]['nom'] ?? NULL) : NULL;
			$forum['has_unread']    = $forum['url'] ? FALSE : $this->_has_unread($forum);

			if ($forum['subforums'])
			{
				foreach ($forum['subforums'] = $this->get_forums($forum['forum_id'], TRUE) as $subforum)
				{
					if (!$forum['has_unread'] && $subforum['has_unread'])
					{
						$forum['has_unread'] = TRUE;
					}

					if ($subforum['last_message_id'] > $forum['last_message_id'])
					{
						foreach (['last_message_id', 'user_id', 'username', 'identity_name', 'topic_id', 'last_title', 'last_message_date', 'last_count_messages'] as $var)
						{
							$forum[$var] = $subforum[$var];
						}
					}
				}
			}
			else
			{
				$forum['subforums'] = [];
			}

			// L'icône choisie en administration l'emporte, forum-lien compris ; à défaut, le globe pour un
			// lien, la bulle sinon. Un forum non lu se distingue par la couleur d'accent (classe
			// `forum-non-lu`), quelle que soit l'icône.
			$classe              = !empty($forum['icon_class']) ? (string) $forum['icon_class'] : ($forum['url'] ? 'fas fa-globe' : ($forum['has_unread'] ? 'fas fa-comments' : 'far fa-comments'));
			$forum['icon']       = '<span class="forum-icone'.($forum['has_unread'] ? ' forum-non-lu' : '').'">'.icon($classe.($mini ? '' : ' fa-2x')).'</span>';
		}

		return $forums;
	}

	/** Commence la requête : les sujets d'un forum que celui qui regarde peut voir. `$annonces` : elles seules, les autres seuls, ou tout. */
	private function _sujets($forum_id, int $prefixe, ?bool $annonces): void
	{
		// Les sujets ouverts par un membre sous shadow ban ne se montrent qu'à lui et aux modérateurs (audit du 2026-10-09).
		$sans_masques = $this->moderation->condition_sans_masques('m1.user_id');

		$this->db	->from('nf_forum_topics   t')
					->join('nf_forum_messages m1', 't.message_id = m1.message_id')
					->where('t.forum_id', $forum_id)
					->where_if($prefixe, 't.prefix_id', $prefixe)
					->where_if($sans_masques, $sans_masques);

		if ($annonces !== NULL)
		{
			$this->db->where('t.status '.($annonces ? 'IN' : 'NOT IN').' ("-2", "1")');
		}
	}

	/** Combien get_topics() en rendrait. */
	public function count_topics($forum_id, int $prefixe = 0, ?bool $annonces = NULL): int
	{
		$this->_sujets($forum_id, $prefixe, $annonces);

		return (int) $this->db->count();
	}

	/** Les sujets d'un forum, le dernier actif en tête. `$nombre` : pas plus, à partir de `$debut` ; 0, tous. */
	public function get_topics($forum_id, int $prefixe = 0, ?bool $annonces = NULL, int $debut = 0, int $nombre = 0)
	{
		$this->_sujets($forum_id, $prefixe, $annonces);

		if ($nombre)
		{
			$this->db->limit($debut, $nombre);
		}

		$topics = $this->db->select('t.topic_id',
									't.prefix_id',
									$this->solution_vivante('t').' AS solution_message_id',
									't.title',
									't.views',
									't.count_messages',
									't.last_message_id',
									't.message_id AS first_message_id',
									'u1.id as user_id',
									'u1.username',
									'm1.identity_id',
									'm1.date',
									'u2.id as last_user_id',
									'u2.username as last_username',
									'm2.identity_id as last_identity_id',
									'm2.date as last_message_date',
									'm2.message',
									't.status IN ("-2", "1") as announce',
									't.status IN ("-2", "-1") as locked'
								)
						->join('nf_forum_messages m2', 't.last_message_id = m2.message_id')
						->join('nf_user u1',           'u1.id = m1.user_id AND u1.deleted = "0"')
						->join('nf_user u2',           'u2.id = m2.user_id AND u2.deleted = "0"')
						->order_by('IFNULL(m2.date, m1.date) DESC', 't.topic_id DESC')
						->get();

		// L'inscription compte comme une lecture, comme dans la liste des forums (_has_unread()).
		$forum_read = $topics && $this->user() ? $this->_tout_lu_jusqu_a((int) $forum_id) : 0;

		if ($topics && $this->user())
		{
			$topics_read = [];

			foreach ($this->db->select('topic_id', 'date')
									->from('nf_forum_topics_read')
									->where('topic_id', array_column($topics, 'topic_id'))
									->where('user_id', $this->user->id)
									->get() as $read)
			{
				$topics_read[$read['topic_id']] = strtotime($read['date']);
			}
		}

		// Les auteurs venus de Discord sans compte lié : le nom de leur identité (cf. get_messages).
		$identites = $this->identites(array_merge(array_column($topics, 'identity_id'), array_column($topics, 'last_identity_id')));

		$masques = $this->moderation->auteurs_masques();

		foreach ($topics as &$topic)
		{
			// Une dernière réponse d'un auteur masqué : le sujet se présente par son premier message.
			if ($topic['last_user_id'] && in_array((int) $topic['last_user_id'], $masques, TRUE))
			{
				$topic = ['last_message_id' => $topic['first_message_id'], 'last_user_id' => $topic['user_id'], 'last_username' => $topic['username'], 'last_identity_id' => $topic['identity_id'], 'last_message_date' => $topic['date'], 'message' => ''] + $topic;
			}

			$topic['identity_name']      = !$topic['user_id'] && $topic['identity_id'] ? ($identites[(int) $topic['identity_id']]['nom'] ?? NULL) : NULL;
			$topic['last_identity_name'] = !$topic['last_user_id'] && $topic['last_identity_id'] ? ($identites[(int) $topic['last_identity_id']]['nom'] ?? NULL) : NULL;

			$last_message_date = strtotime($topic['last_message_date'] ?: $topic['date']);
			$unread = $this->user() && $forum_read < $last_message_date && (!isset($topics_read[$topic['topic_id']]) || $topics_read[$topic['topic_id']] < $last_message_date);
			$topic['icon'] = '	<span class="topic-icon">
								'.icon(($unread ? 'fas' : 'far').' fa-'.($topic['announce'] ? 'flag' : 'comments').' fa-2x').'
								'.($topic['locked'] ? icon('fas fa-lock fa-2x') : '').'
							</span>';
		}

		return $topics;
	}

	/** Jusqu'à quand tout ce forum est lu par le membre : son inscription, ou la dernière fois qu'il l'a marqué comme lu. */
	private function _tout_lu_jusqu_a(int $forum_id): int
	{
		return max($this->inscrit_le(), (int) $this->db	->select('MAX(UNIX_TIMESTAMP(date))')
														->from('nf_forum_read')
														->where('user_id', $this->user->id)
														->where('forum_id', [0, $forum_id])
														->row());
	}

	/**
	 * Le membre n'a plus rien à lire dans ce forum : une seule marque remplace celles de ses sujets. Un sujet non lu suffit à
	 * répondre ; chaque réponse et chaque sujet ouvert lisaient toute la liste pour cela (audit du 2026-12-29).
	 */
	public function marquer_lu_si_tout_lu(int $forum_id): void
	{
		if (!$this->user())
		{
			return;
		}

		$membre  = (int) $this->user->id;
		$masques = implode(', ', array_map('intval', $this->moderation->auteurs_masques()) ?: [0]);
		$lu      = $this->_tout_lu_jusqu_a($forum_id);

		// Aucune marque de sujet à remplacer, et rien de plus récent : la marque du forum, ou l'inscription, dit déjà tout. Un
		// message plus récent peut être dans un sujet que ce membre ne voit pas : le forum lui restait annoncé non lu.
		$dernier = (int) $this->db	->select('UNIX_TIMESTAMP(m.date)')
									->from('nf_forum f')
									->join('nf_forum_messages m', 'm.message_id = f.last_message_id', 'INNER')
									->where('f.forum_id', $forum_id)
									->row();

		if ($dernier <= $lu && !$this->db	->select('r.topic_id')
						->from('nf_forum_topics_read r')
						->join('nf_forum_topics t', 't.topic_id = r.topic_id', 'INNER')
						->where('r.user_id', $membre)
						->where('t.forum_id', $forum_id)
						->limit(1)
						->get())
		{
			return;
		}

		// Un sujet se présente par sa dernière réponse, ou par son ouverture si l'auteur de cette réponse est masqué (cf. get_topics()).
		$date = 'IF(m2.message_id IS NULL OR IFNULL(m2.user_id, 0) IN ('.$masques.'), m1.date, m2.date)';

		$this->_sujets($forum_id, 0, NULL);

		if (!$this->db	->select('t.topic_id')
						->join('nf_forum_messages m2', 't.last_message_id = m2.message_id')
						->join('nf_forum_topics_read r', 'r.topic_id = t.topic_id AND r.user_id = '.$membre)
						->where('UNIX_TIMESTAMP('.$date.') > '.$lu)
						->where('(r.date IS NULL OR r.date < '.$date.')')
						->limit(1)
						->get())
		{
			$this->mark_all_as_read($forum_id);
		}
	}

	/** Tous les messages d'un sujet, avec leur texte. */
	public function get_messages($topic_id, $forum_id)
	{
		return $this->lire_messages((int) $topic_id, $this->get_fil((int) $topic_id));
	}

	/**
	 * Le fil d'un sujet, sans les textes : qui répond à qui, dans l'ordre, pour celui qui regarde. De quoi compter, trouver une
	 * page et ranger les réponses ; lire_messages() lit ensuite ceux que la page montre. Un sujet de deux mille réponses les
	 * lisait toutes à chaque page, et cherchait un par un les pseudos des auteurs cités (audit du 2026-12-29).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function get_fil(int $topic_id): array
	{
		// Les réponses d'un membre sous shadow ban ne se montrent qu'à lui et aux modérateurs (audit du 2026-10-09).
		$fil = $this->moderation->sans_masques((array) $this->db	->select('message_id', 'parent_id', 'user_id', 'identity_id', 'UNIX_TIMESTAMP(date) as date')
																	->from('nf_forum_messages')
																	->where('topic_id', $topic_id)
																	->order_by('message_id')
																	->get());

		return array_values(\NF\Modules\Forum\Lib\Forum_Threading::assign_depths($fil));
	}

	/**
	 * Ces messages d'un fil, au complet : leur texte, l'identité d'un auteur sans compte, et le message auquel ils répondent.
	 *
	 * @param array<array<string, mixed>> $messages des lignes de get_fil()
	 * @return list<array<string, mixed>>
	 */
	public function lire_messages(int $topic_id, array $messages): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', array_merge(array_column($messages, 'message_id'), array_column($messages, 'parent_id'))))));

		if (!$ids)
		{
			return [];
		}

		$lus = array_column($this->moderation->sans_masques((array) $this->db	->select('message_id', 'user_id', 'identity_id', 'message')
																				->from('nf_forum_messages')
																				->where('topic_id', $topic_id)
																				->where('message_id', $ids)
																				->get()), NULL, 'message_id');

		// Les auteurs venus de Discord sans compte lié : leur identité, prête à afficher.
		$identites = $this->identites(array_column($lus, 'identity_id'));
		$identite  = static fn (array $m): ?array => !$m['user_id'] && $m['identity_id'] ? ($identites[(int) $m['identity_id']] ?? NULL) : NULL;

		// Les pseudos des auteurs auxquels on répond, pour le bandeau « En réponse à ».
		$cites   = array_intersect_key($lus, array_flip(array_filter(array_column($messages, 'parent_id'))));
		$auteurs = array_values(array_unique(array_filter(array_map('intval', array_column($cites, 'user_id')))));
		$pseudos = $auteurs ? array_column((array) $this->db->select('id', 'username')->from('nf_user')->where('id', $auteurs)->get(), 'username', 'id') : [];

		foreach ($messages as &$m)
		{
			$parent = $lus[(int) $m['parent_id']] ?? NULL;

			$m['message']         = $lus[(int) $m['message_id']]['message'] ?? NULL;
			$m['identite']        = $identite($m);
			$m['parent_username'] = $parent ? (string) ($identite($parent)['nom'] ?? $pseudos[(int) $parent['user_id']] ?? '') : '';
			$m['parent_excerpt']  = $parent ? trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], ' ', (string) $parent['message']))) : '';
		}

		unset($m);

		return array_values($messages);
	}

	public function check_category($category_id, $title)
	{
		$category = $this->db	->select('c.category_id', 'c.title AS titre_par_defaut', $this->titre_categorie('c').' AS title')
								->from('nf_forum_categories c')
								->where('c.category_id', $category_id)
								->row();

		if ($category && $this->_titre_d_adresse('category', (int) $category_id, (string) $title, (string) $category['titre_par_defaut']))
		{
			return $category;
		}
		else
		{
			return FALSE;
		}
	}

	/**
	 * La catégorie d'un forum — celle de son forum parent pour un sous-forum —, dont il tient ses droits, et si elle est
	 * réservée aux VIP. NULL : forum inconnu. Pour qui juge des droits d'un autre que le membre courant : l'API, quand le
	 * bot Discord écrit au nom d'un auteur, et les permissions des salons Discord reliés (2026-10-09).
	 *
	 * @return array{category_id: int, vip_only: bool}|null
	 */
	public function categorie_du_forum(int $forum_id): ?array
	{
		$ligne = $this->db	->select('IFNULL(f3.parent_id, f.parent_id) AS category_id', 'c.vip_only')
							->from('nf_forum f')
							->join('nf_forum f3', 'f3.forum_id = f.parent_id AND f.is_subforum = "1"', 'LEFT')
							->join('nf_forum_categories c', 'c.category_id = IFNULL(f3.parent_id, f.parent_id)', 'LEFT')
							->where('f.forum_id', $forum_id)
							->row(FALSE);

		return is_array($ligne) && $ligne ? ['category_id' => (int) $ligne['category_id'], 'vip_only' => (bool) (int) $ligne['vip_only']] : NULL;
	}

	/** Un visiteur lit-il ce forum ? Ce qui s'annonce hors du site (webhooks, salons Discord) le demande. */
	public function ouvert_aux_visiteurs(int $forum_id): bool
	{
		$categorie = $this->categorie_du_forum($forum_id);

		return $categorie !== NULL && !$categorie['vip_only']
			&& $this->access->en_visiteur(fn (): bool => (bool) $this->access('forum', 'category_read', $categorie['category_id']));
	}

	/**
	 * Catégorie verrouillée pour le membre courant ? (VIP requis et non satisfait).
	 * Les administrateurs effectifs voient tout.
	 */
	private function _vip_locked($category_id)
	{
		if ($this->access->effective_admin())
		{
			return FALSE;
		}

		if (!(int) $this->db->select('vip_only')->from('nf_forum_categories')->where('category_id', (int) $category_id)->row())
		{
			return FALSE;
		}

		$uid = $this->user() ? (int) $this->user->id : 0;
		$gam = \NF\NeoFrag\Addons\Module::__load(\NeoFrag(), ['gamification']);

		return !($uid && $gam && $gam->is_vip($uid));
	}

	/**
	 * Un AUTRE membre que celui qui regarde peut-il lire cette catégorie ? Comme la lecture d'un sujet : le droit
	 * `category_read` jugé pour lui, et la réserve VIP — un administrateur passe, un membre doit être VIP. Pour ne
	 * notifier une mention qu'à qui peut lire le message (audit du 2026-11-02) : la cloche et le courriel livraient
	 * le titre d'un sujet d'une catégorie privée à n'importe quel membre cité.
	 *
	 * @param array{category_id: int, vip_only: bool} $categorie  cf. categorie_du_forum()
	 */
	public function membre_peut_lire(int $user_id, array $categorie): bool
	{
		if ($user_id <= 0 || !$this->access->can('forum.category_read', $categorie['category_id'], $user_id))
		{
			return FALSE;
		}

		if (!$categorie['vip_only'] || (string) ($this->db->select('admin')->from('nf_user')->where('id', $user_id)->row() ?: '') === '1')
		{
			return TRUE;
		}

		$vip = \NF\NeoFrag\Addons\Module::__load(\NeoFrag(), ['gamification']);

		return $vip instanceof \NF\Modules\Gamification\Gamification && $vip->is_vip($user_id); // couplage: gamification — sans lui, personne n'est VIP
	}

	/**
	 * Les catégories que celui qui regarde peut lire : le droit de lecture, et pas de réserve VIP qui l'en écarte. La
	 * recherche, l'onglet « Forum » d'un profil et l'activité d'un membre ne testaient que le droit : les messages d'une
	 * catégorie réservée au VIP s'y lisaient, en visiteur comme en membre (audit du 2026-10-09).
	 *
	 * @return list<int>
	 */
	public function categories_lisibles(): array
	{
		$categories = [];

		// Une requête à UNE colonne rend des scalaires, pas des lignes (`Db::get()`).
		foreach ($this->db->select('category_id')->from('nf_forum_categories')->get() as $category_id)
		{
			if ($this->access('forum', 'category_read', $category_id) && !$this->_vip_locked((int) $category_id))
			{
				$categories[] = (int) $category_id;
			}
		}

		return $categories;
	}

	/**
	 * Les forums que celui qui regarde peut lire : ceux des catégories qu'il a le droit de lire et qui ne lui sont
	 * pas réservées au VIP, sous-forums compris. Pour qui montre le forum ailleurs que dans ses pages — le widget
	 * « Forum », la frise de la saison — sans en recopier la règle (2026-10-06 ; elle vivait dans le widget).
	 *
	 * @return list<int>
	 */
	public function forums_lisibles(): array
	{
		if (!($categories = $this->categories_lisibles()))
		{
			return [];
		}

		return array_map('intval', $this->db	->select('f.forum_id')
												->from('nf_forum f')
												->join('nf_forum f2', 'f2.forum_id = f.parent_id AND f.is_subforum = "1"')
												->where('IFNULL(f2.parent_id, f.parent_id)', $categories)
												->get());
	}

	public function check_forum($forum_id, &$title)
	{
		$forum = $this->db	->select('f.forum_id', 'f.title AS titre_par_defaut', $this->titre_forum('f').' AS title', $this->titre_forum('f', 'description').' AS description', 'f.parent_id', 'f.is_subforum', 'u.url', 'IFNULL(f3.parent_id, f.parent_id) as category_id', 'COUNT(f2.forum_id) as subforums')
							->from('nf_forum f')
							// LEFT sur les deux : `f2` ne sert qu'a COMPTER les sous-forums, et `f3` a
							// retrouver le parent QUAND il y en a un. En stricte, un forum sans sous-forum
							// — ou un forum de premier niveau — devenait introuvable.
							->join('nf_forum f2', 'f2.parent_id = f.forum_id  AND f2.is_subforum = "1"', 'LEFT')
							->join('nf_forum f3', 'f3.forum_id  = f.parent_id AND f.is_subforum  = "1"', 'LEFT')
							->join('nf_forum_url u', 'u.forum_id = f.forum_id')
							->where('f.forum_id', $forum_id)
							->row();

		if ($forum && $this->_titre_d_adresse('forum', (int) $forum_id, (string) $title, (string) $forum['titre_par_defaut']))
		{
			if ($this->_vip_locked($forum['category_id']))
			{
				return FALSE;
			}

			$title = $forum['title'];
			return $forum;
		}
		else
		{
			return FALSE;
		}
	}

	public function check_topic($topic_id, &$title)
	{
		$topic = $this->db	->select('t.title as topic_title', 't.forum_id', 't.message_id AS first_message_id', 't.prefix_id', $this->solution_vivante('t').' AS solution_message_id', 'mt.user_id AS topic_user_id', $this->titre_forum('f').' AS title', 'IFNULL(f2.parent_id, f.parent_id) as category_id', 't.views', 't.status IN ("-2", "1") as announce', 't.status IN ("-2", "-1") as locked')
							->from('nf_forum_topics t')
							->join('nf_forum        f',  't.forum_id  = f.forum_id')
							->join('nf_forum        f2', 'f2.forum_id = f.parent_id AND f.is_subforum = "1"')
							->join('nf_forum_messages mt', 'mt.message_id = t.message_id')
							->where('t.topic_id', $topic_id)
							->row();

		if ($topic && $title == url_title($topic['topic_title']))
		{
			if ($this->_vip_locked($topic['category_id']))
			{
				return FALSE;
			}

			// Ouvert par un membre sous shadow ban : introuvable pour les autres (audit du 2026-10-09).
			if ($topic['topic_user_id'] && in_array((int) $topic['topic_user_id'], $this->moderation->auteurs_masques(), TRUE))
			{
				return FALSE;
			}

			$title = $topic['topic_title'];
			return $topic;
		}
		else
		{
			return FALSE;
		}
	}

	public function check_message($message_id, $title)
	{
		$message = $this->db	->select('m.message_id', 't.topic_id', 't.title', 't.message_id = m.message_id as is_topic', 'm.message', 'IFNULL(f2.parent_id, f.parent_id) as category_id', 't.forum_id', 'm.user_id', 'm.deleted_at', 't.status IN ("-2", "-1") as locked')
								->from('nf_forum_messages m')
								->join('nf_forum_topics   t',  'm.topic_id = t.topic_id')
								->join('nf_forum          f',  't.forum_id = f.forum_id')
								->join('nf_forum          f2', 'f2.forum_id = f.parent_id AND f.is_subforum = "1"')
								->where('m.message_id', $message_id)
								->row();

		if ($message && $title == url_title($message['title']))
		{
			if ($this->_vip_locked($message['category_id']))
			{
				return FALSE;
			}

			return $message;
		}
		else
		{
			return FALSE;
		}
	}

	/**
	 * L'auteur d'une écriture : celui qu'on donne (l'API écrit au nom d'un membre, ou d'une identité
	 * externe, sans session), sinon le membre connecté.
	 *
	 * @param array{user_id?: ?int, identity_id?: ?int, name?: string}|null $auteur
	 * @return array{user_id: ?int, identity_id: ?int, name: string}
	 */
	private function _auteur(?array $auteur): array
	{
		if ($auteur === NULL)
		{
			return ['user_id' => $this->user() ? (int) $this->user->id : NULL, 'identity_id' => NULL, 'name' => ''];
		}

		return [
			'user_id'     => !empty($auteur['user_id']) ? (int) $auteur['user_id'] : NULL,
			'identity_id' => empty($auteur['user_id']) && !empty($auteur['identity_id']) ? (int) $auteur['identity_id'] : NULL,
			'name'        => (string) ($auteur['name'] ?? ''),
		];
	}

	/**
	 * @param array{user_id?: ?int, identity_id?: ?int, name?: string}|null $auteur  l'auteur, si ce n'est pas le membre connecté
	 * @return int|false  le numéro du sujet, FALSE si la base a refusé l'écriture : rien n'est alors publié ni compté
	 */
	public function add_topic($forum_id, $title, $message, $announce, ?array $auteur = NULL)
	{
		$auteur = $this->_auteur($auteur);
		$uid    = $auteur['user_id'];

		$this->db->transaction();

		try
		{
			$topic_id = $this->db	->ignore_foreign_keys()
									->insert('nf_forum_topics', [
										'forum_id' => (int)$forum_id,
										'title'    => $title,
										'status'   => $announce
									]);

			$message_id = $this->db->insert('nf_forum_messages', [
				'topic_id'    => $topic_id,
				'user_id'     => $uid,
				'identity_id' => $auteur['identity_id'],
				'message'     => $message
			]);

			// Le compteur s'augmente dans la requête : lu puis réécrit, deux sujets simultanés n'en comptaient qu'un.
			$this->db	->where('forum_id', $forum_id)
						->update('nf_forum', sprintf('last_message_id = %d, count_topics = count_topics + 1', $message_id));

			$this->db	->where('topic_id', $topic_id)
						->update('nf_forum_topics', [
							'message_id' => $message_id
						]);

			if ($uid)
			{
				$this->db	->insert('nf_forum_topics_read', [
								'topic_id' => $topic_id,
								'user_id'  => $uid
							]);
			}

			$this->db->commit();
		}
		catch (Erreur_SQL $e)
		{
			$this->db->rollback();
			return FALSE;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		// Auto-subscribe le créateur du topic ; les @mentions, seulement d'un membre (une identité
		// externe n'a ni abonnement ni nom de membre à citer).
		$mentioned_users = [];

		if ($uid)
		{
			$this->subscribe($topic_id, $uid);
			$mentioned_users = $this->record_mentions($message_id, $uid, $message);
		}

		$this->events->fire('forum.topic.created', [
			'topic_id'    => $topic_id,
			'message_id'  => $message_id,
			'forum_id'    => (int)$forum_id,
			'user_id'     => $uid,
			'identity_id' => $auteur['identity_id'],
			'author_name' => $auteur['name'],
			'title'       => $title,
			'message'     => $message
		]);

		$this->events->fire('forum.post.created', [
			'message_id'      => $message_id,
			'topic_id'        => $topic_id,
			'forum_id'        => (int)$forum_id,
			'user_id'         => $uid,
			'identity_id'     => $auteur['identity_id'],
			'author_name'     => $auteur['name'],
			'message'         => $message,
			'is_starter'      => TRUE,
			'mentioned_users' => $mentioned_users
		]);

		// Le sujet d'un auteur sous shadow ban ne part pas aux webhooks, pas plus qu'aux événements (Events::PUBLICATIONS ;
		// audit du 2026-11-02). Celui d'une catégorie fermée aux visiteurs, ou réservée aux VIP, non plus : son titre
		// s'affichait dans le salon Discord relié (2026-12-29).
		if (($wh = $this->module('webhooks')) && !($uid && $this->moderation->est_masque((int) $uid)) && $this->ouvert_aux_visiteurs((int) $forum_id))
		{
			$wh->trigger('forum.topic', [
				'topic_id' => $topic_id,
				'forum_id' => (int)$forum_id,
				'title'    => $title,
				'user_id'  => (int)$uid,
				'url'      => url('forum/topic/'.$topic_id.'/'.url_title($title))
			]);
		}

		$this->marquer_lu_si_tout_lu((int) $forum_id);

		return $topic_id;
	}

	/**
	 * @param array{user_id?: ?int, identity_id?: ?int, name?: string}|null $auteur  l'auteur, si ce n'est pas le membre connecté
	 * @return int|false  le numéro du message, FALSE si la base a refusé l'écriture : rien n'est alors publié ni compté
	 */
	public function add_message($topic_id, $message, $parent_id = NULL, ?array $auteur = NULL)
	{
		$auteur = $this->_auteur($auteur);
		$uid    = $auteur['user_id'];
		$forum_id = (int) $this->db->select('forum_id')->from('nf_forum_topics')->where('topic_id', $topic_id)->row();

		$parent_id = $this->_validate_parent($parent_id, $topic_id);

		$this->db->transaction();

		try
		{
			// Le sujet vient d'être supprimé ou déplacé : l'auteur réessaie.
			if (!$this->_retenir([(int)$topic_id => $forum_id]))
			{
				$this->db->rollback();
				return FALSE;
			}

			$insert = [
				'topic_id'    => (int)$topic_id,
				'user_id'     => $uid,
				'identity_id' => $auteur['identity_id'],
				'message'     => $message
			];

			if ($parent_id)
			{
				$insert['parent_id'] = $parent_id;
			}

			$message_id = $this->db->insert('nf_forum_messages', $insert);
			$compte     = sprintf('last_message_id = %d, count_messages = count_messages + 1', $message_id);

			$this->db	->where('forum_id', $forum_id)
						->update('nf_forum', $compte);

			$this->db	->where('topic_id', $topic_id)
						->update('nf_forum_topics', $compte);

			$this->db->commit();
		}
		catch (Erreur_SQL $e)
		{
			$this->db->rollback();
			return FALSE;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		// Après la validation : une marque de lecture refusée, parce que la page du sujet s'ouvrait au même instant, annulait
		// la réponse avec elle.
		if ($uid)
		{
			$this->db->replace('nf_forum_topics_read', [
				'topic_id' => $topic_id,
				'user_id'  => $uid
			]);
		}

		// Enregistrer les @mentions — d'un membre seulement (cf. add_topic)
		$mentioned_users = $uid ? $this->record_mentions($message_id, $uid, $message) : [];

		$this->events->fire('forum.post.created', [
			'message_id'      => $message_id,
			'topic_id'        => (int)$topic_id,
			'forum_id'        => $forum_id,
			'user_id'         => $uid,
			'identity_id'     => $auteur['identity_id'],
			'author_name'     => $auteur['name'],
			'message'         => $message,
			'is_starter'      => FALSE,
			'mentioned_users' => $mentioned_users
		]);

		$this->marquer_lu_si_tout_lu((int) $forum_id);

		return $message_id;
	}

	/**
	 * Réécrit un message ; celui qui ouvre le sujet en change aussi le titre et le préfixe. FALSE si la base a refusé : rien
	 * n'a changé.
	 *
	 * @param string|null $title  le titre du sujet, NULL pour une réponse
	 */
	public function edit_message(int $message_id, int $topic_id, string $message, ?string $title = NULL, ?int $prefix_id = NULL): bool
	{
		$this->db->transaction();

		try
		{
			if ($title !== NULL)
			{
				$this->db	->where('topic_id', $topic_id)
							->update('nf_forum_topics', ['title' => $title]);

				$this->set_prefix($topic_id, $prefix_id);
			}

			$this->db	->where('message_id', $message_id)
						->update('nf_forum_messages', ['message' => $message]);

			$this->db->commit();
		}
		catch (Erreur_SQL $e)
		{
			$this->db->rollback();
			return FALSE;
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		return TRUE;
	}

	public function add_category($title, $image_id = NULL, $vip_only = FALSE)
	{
		$this->db->transaction();

		try
		{
			$category_id = $this->db->insert('nf_forum_categories', [
				'title'    => $title,
				'image_id' => $image_id ?: NULL,
				'vip_only' => $vip_only ? 1 : 0
			]);

			$this->access->init('forum', 'category', $category_id);

			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		return $category_id;
	}

	public function add_forum($title, $category_id, $description, $url)
	{
		$this->db->transaction();

		try
		{
			$forum_id = $this->db->insert('nf_forum', [
				'title'       => $title,
				'parent_id'   => $this->get_parent_id($category_id, $is_subforum),
				'is_subforum' => $is_subforum,
				'description' => $description
			]);

			if ($url)
			{
				$this->db->insert('nf_forum_url', [
					'forum_id' => $forum_id,
					'url'      => $url
				]);
			}

			$this->db->commit();
		}
		catch (\Throwable $e)
		{
			$this->db->rollback();
			throw $e;
		}

		return $forum_id;
	}

	public function edit_category($category_id, $title, $image_id = NULL, $vip_only = FALSE)
	{
		$this->db	->where('category_id', $category_id)
					->update('nf_forum_categories', [
						'title'    => $title,
						'image_id' => $image_id ?: NULL,
						'vip_only' => $vip_only ? 1 : 0
					]);
	}

	public function delete_category($category_id, $skip_transaction = FALSE)
	{
		if (!$skip_transaction) $this->db->transaction();

		try
		{
			$image_id = (int) $this->db->select('image_id')->from('nf_forum_categories')->where('category_id', $category_id)->row();

			$this->db	->where('category_id', $category_id)
						->delete('nf_forum_categories');

			if ($image_id)
			{
				NeoFrag()->model2('file', $image_id)->delete();
			}

			foreach ($this->db->select('forum_id')->from('nf_forum')->where('parent_id', $category_id)->where('is_subforum', FALSE)->get() as $forum_id)
			{
				$this->delete_forum($forum_id, TRUE);
			}

			$this->access->delete('forum', $category_id);

			if (!$skip_transaction) $this->db->commit();
		}
		catch (\Throwable $e)
		{
			if (!$skip_transaction) $this->db->rollback();
			throw $e;
		}
	}

	public function delete_forum($forum_id, $skip_transaction = FALSE)
	{
		if (!$skip_transaction) $this->db->transaction();

		try
		{
			foreach ($this->db->select('forum_id')->from('nf_forum')->where('parent_id', $forum_id)->where('is_subforum', TRUE)->get() as $subforum_id)
			{
				$this->delete_forum($subforum_id, TRUE);
			}

			$this->db	->where('forum_id', $forum_id)
						->delete('nf_forum');

			$this->db	->where('forum_id', $forum_id)
						->delete('nf_forum_read');

			if (!$skip_transaction) $this->db->commit();
		}
		catch (\Throwable $e)
		{
			if (!$skip_transaction) $this->db->rollback();
			throw $e;
		}
	}

	public function mark_all_as_read($forum_id = 0)
	{
		if (!$this->user())
		{
			return;
		}

		if ($forum_id)
		{
			$this->db	->where('r.user_id', $this->user->id)
						->where('t.topic_id = r.topic_id')
						->where('t.forum_id', $forum_id)
						->delete('r', 'nf_forum_topics_read as r, nf_forum_topics as t');

			$this->db	->where('user_id', $this->user->id)
						->where('forum_id', $forum_id)
						->delete('nf_forum_read');
		}
		else
		{
			$this->db	->where('user_id', $this->user->id)
						->delete('nf_forum_topics_read');

			$this->db	->where('user_id', $this->user->id)
						->delete('nf_forum_read');
		}

		// Remplacée, et non ajoutée : deux pages ouvertes au même instant écrivaient la même ligne, et la base en refusait une.
		$this->db->replace('nf_forum_read', [
			'user_id'  => $this->user->id,
			'forum_id' => $forum_id
		]);
	}

	public function increment_redirect($forum_id)
	{
		$this->db	->where('forum_id', $forum_id)
					->update('nf_forum_url', 'redirects = redirects + 1');
	}

	public function get_parent_id($parent_id, &$is_subforum)
	{
		$is_subforum = FALSE;

		if (strpos($parent_id, 'f') === 0)
		{
			$parent_id   = substr($parent_id, 1);
			$is_subforum = TRUE;
		}

		return $parent_id;
	}

	public function get_last_message_id($forum_id)
	{
		$message_id = $this->db	->select('m.message_id')
								->from('nf_forum_messages m')
								->join('nf_forum_topics t', 't.topic_id = m.topic_id')
								->where('t.forum_id', $forum_id)
								->order_by('message_id DESC')
								->row();

		return $message_id ?: NULL;
	}

	public function count_messages($topic_id)
	{
		return $this->db->from('nf_forum_messages')
						->where('topic_id', $topic_id)
						->count() - 1;
	}

	// =================================================================
	// Abonnements aux sujets → trait Forum_Subscriptions (forum_subscriptions.php)

	// =================================================================
	// Mentions @user → trait Forum_Mentions (forum_mentions.php).
	// render_mentions vit dans le module class (forum.php) pour être accessible
	// depuis les vues via $this->output->module()->render_mentions(...)

	// Modération avancée (split / merge / trash) → trait Forum_Moderation (forum_moderation.php)

	/**
	 * L'instant de l'inscription du membre connecté : ce qui est plus ancien n'est pas « non lu » pour lui. 0 : inconnu.
	 *
	 * `registration_date` est un objet `Date`, dont le texte est une balise `<time>` : `strtotime()` n'y lisait rien, et tout
	 * le forum était non lu pour un nouveau membre (2026-12-30).
	 */
	public function inscrit_le(): int
	{
		$date = $this->user() ? $this->user->registration_date : NULL;

		return $date instanceof \NF\NeoFrag\Libraries\Date ? $date->timestamp() : 0;
	}

	public function _has_unread($forum)
	{
		/*
		 * Sans message à lui, un forum n'a rien de non lu. Ses compteurs peuvent pourtant ajouter ceux
		 * de ses sous-forums : « Annonces de l'équipe », qui n'a de sujets que dans son sous-forum
		 * « Changelog », arrivait ici sans date de dernier message, et `strtotime(NULL)` faisait tomber
		 * la liste du forum pour tout membre connecté (2026-10-01). Le non-lu d'un sous-forum remonte
		 * à son parent dans `get_forums()`.
		 */
		if (!$forum['count_topics'] || empty($forum['last_message_date']) || !$this->user())
		{
			return FALSE;
		}

		// Rangées par membre : deux membres jugés dans la même requête ne partagent pas leurs lectures.
		static $lectures = [];
		$membre = (int) $this->user->id;

		if (!isset($lectures[$membre]))
		{
			$lectures[$membre] = [];

			foreach ($this->db	->select('forum_id', 'date')
								->from('nf_forum_read')
								->where('user_id', $membre)
								->get() as $read)
			{
				$lectures[$membre][(int) $read['forum_id']] = (int) strtotime($read['date']);
			}

			$lectures[$membre][0] = max($lectures[$membre][0] ?? 0, $this->inscrit_le());
		}

		return max($lectures[$membre][0], $lectures[$membre][(int) $forum['forum_id']] ?? 0) < strtotime($forum['last_message_date']);
	}
}
