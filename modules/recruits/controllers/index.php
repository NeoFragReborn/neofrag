<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Modules\Recruits\Controllers;

use NF\Modules\Recruits\Lib\Offre;
use NF\NeoFrag\Loadables\Controllers\Module as Controller_Module;

class Index extends Controller_Module
{
	public function index($recruits)
	{
		$panels = $this->array;

		foreach ($recruits as $recruit)
		{
			if (Offre::indisponible($recruit) && !$this->config->recruits_hide_unavailable)
			{
				$panels->append($this	->panel()
										->heading($this->no_translate(nf_texte($recruit['title'])), $recruit['icon'] ?: 'fas fa-bullhorn') // titre saisi en base, échappé (audit du 2026-11-02)
										->body($this->lang('Cette offre n\'est plus disponible actuellement.'))
										->color('info'));
			}
			else
			{
				if ($candidacy = $this->model()->postulated($this->user->id, $recruit['recruit_id'], $recruit['title']))
				{
					$footer = '<a href="'.url('recruits/candidacy/'.$candidacy['candidacy_id'].'/'.url_title($recruit['title'])).'" class="btn btn-primary">'.icon('fas fa-briefcase').' '.$this->lang('Voir ma candidature').'</a>';
				}
				else
				{
					// « Postuler » seulement pour qui en a la permission : le checker de `postulate` la
					// vérifie, et le bouton menait sinon à un refus.
					$footer = '<a href="'.url('recruits/'.$recruit['recruit_id'].'/'.url_title($recruit['title'])).'" class="btn btn-light">'.icon('far fa-eye').' '.$this->lang('En savoir plus').'</a>'
							.($this->access('recruits', 'recruit_postulate', $recruit['recruit_id']) ? ' <a href="'.url('recruits/postulate/'.$recruit['recruit_id'].'/'.url_title($recruit['title'])).'" class="btn btn-primary">'.icon('fas fa-briefcase').' '.$this->lang('Postuler').'</a>' : '');
				}

				$panels->append($this	->panel()
										->heading($this->no_translate($candidacy ? nf_texte($recruit['title']).'<div class="float-end"><span class="badge text-bg-dark">'.$this->lang('J\'ai postulé !').'</span></div>' : nf_texte($recruit['title'])), $recruit['icon'] ?: 'fas fa-bullhorn', 'recruits/'.$recruit['recruit_id'].'/'.url_title($recruit['title'])) // titre saisi en base, échappé (audit du 2026-11-02)
										->body($this->view('index', [
											'recruit_id'   => $recruit['recruit_id'],
											'title'        => $recruit['title'],
											'image_id'     => $recruit['image_id'],
											'date'         => $recruit['date'],
											'team_id'      => $recruit['team_id'],
											'team_name'    => $recruit['team_name'],
											'role'         => $recruit['role'],
											'size'         => $recruit['size'] - $recruit['candidacies_accepted'],
											'date_end'     => $recruit['date_end'],
											'introduction' => bbcode($recruit['introduction'])
										]))
										->footer_if($footer, $footer, 'right'));
			}
		}

		if ($panels->empty())
		{
			$panels->append($this	->panel()
									->heading($this->lang('Recrutement'), 'fas fa-bullhorn')
									->body('<div class="text-center">'.$this->lang('Aucune offre n\'a été publiée pour le moment').'</div>')
									->color('info'));
		}
		else
		{
			$panels->append($this->module->pagination->panel());
		}

		return $panels;
	}

	public function _recruit($recruit_id, $title, $introduction, $description, $requierments, $date, $user_id, $size, $role, $icon, $date_end, $closed, $team_id, $image_id, $username, $avatar, $sex, $candidacies, $candidacies_pending, $candidacies_accepted, $candidacies_declined, $team_name)
	{
		// Annoncée dans les langues où elle est écrite, chacune à l'adresse de son titre (m33).
		nf_seo_traduit_contenu('nf_recruits_lang', 'recruit_id', (int) $recruit_id);

		$this->title($title);

		if (($this->access('recruits', 'recruit_postulate', $recruit_id)) && !Offre::expiree($date_end))
		{
			if ($candidacy = $this->model()->postulated($this->user->id, $recruit_id, $title))
			{
				$href                  = '<a href="'.url('recruits/candidacy/'.$candidacy['candidacy_id'].'/'.url_title($candidacy['title'])).'" class="btn btn-success">'.icon('far fa-eye').' '.$this->lang('Voir ma candidature').'</a>';
				$recruit['postulated'] = TRUE;
			}
			else
			{
				// Les mêmes conditions que le checker de `postulate` : une offre fermée ou complète
				// affichait « Postuler », et le clic menait à un refus (403, trouvé par check-liens le
				// 2026-09-22). La permission et la date sont déjà vérifiées au-dessus.
				if (!$closed && $candidacies_accepted < $size)
				{
					$href = '<a href="'.url('recruits/postulate/'.$recruit_id.'/'.url_title($title)).'" class="btn btn-primary d-block w-100">'.icon('fas fa-briefcase').' '.$this->lang('Postuler').'</a>';
				}
				else
				{
					$href = NULL;
				}

				$recruit['postulated'] = FALSE;
			}

			$postulate_panel = $this->panel()
									->heading($recruit['postulated'] ? $this->lang('J\'ai postulé') : $this->lang('Postuler'), $recruit['postulated'] ? 'fas fa-check' : 'fab fa-black-tie')
									->body($recruit['postulated'] ? $this->view('recruit-postulate', [
														'postulated' => $recruit['postulated'],
														'status'     => $candidacy['status']
													]) : $this->lang('Vous n\'avez pas encore déposé de candidature pour cette offre de recrutement.'))
									->footer($href);
		}
		else
		{
			$postulate_panel = $this->panel()
									->heading($this->lang('Postuler'), 'fab fa-black-tie')
									->body($this->lang('Vous n\'êtes pas autorisé à déposer de candidature pour cette offre...'))
									->color('info');
		}

		return $this->array
					->append(
						$this->row(
							$this->col(
								$this	->panel()
										// Le titre saisi, échappé et hors traduction (audit du 2026-11-02).
										->heading($this->no_translate(nf_texte($title)), ($icon ? $icon : 'fas fa-bullhorn'))
										->body($this->view('recruit', [
											'recruit_id'   => $recruit_id,
											'title'        => $title,
											'introduction' => bbcode($introduction),
											'description'  => bbcode($description),
											'requierments' => bbcode($requierments),
											'date'         => $date,
											'user_id'      => $user_id,
											'size'         => $size - $candidacies_accepted,
											'role'         => $role,
											'icon'         => $icon,
											'date_end'     => $date_end,
											'closed'       => $closed,
											'team_id'      => $team_id,
											'image_id'     => $image_id
										]))
							)
						)
					)
					->append(
						$this->row(
							$this	->col(
										$this	->panel()
												->heading('Informations', 'fas fa-info')
												->body($this->view('recruit-infos', [
																			'role'      => $role,
																			'size'      => $size,
																			'date_end'  => $date_end,
																			'team_id'   => $team_id,
																			'team_name' => $team_name
																		]))
									)
									->size('col-12 col-lg-6'),
							$this	->col($postulate_panel)
									->size('col-12 col-lg-6')
						)
					);
	}

	public function _postulate($recruit_id, $title, $introduction, $description, $requierments, $date, $recruit_user_id, $size, $role, $icon, $date_end, $closed, $team_id, $image_id, $username, $avatar, $sex, $candidacies, $candidacies_pending, $candidacies_accepted, $candidacies_declined, $team_name)
	{
		if ($bloque = $this->moderation->is_blocked_for((int) $this->user->id, 'recruits.recruit_postulate'))
		{
			return $this->moderation->panneau($bloque, (string) $this->lang('Déposer ma candidature'), 'fab fa-black-tie');
		}

		if ($candidacy = $this->model()->postulated($this->user->id, $recruit_id, $title))
		{
			return $this->panel()
						->heading($this->lang('Déposer ma candidature'), 'fab fa-black-tie')
						->body($this->lang('Vous avez déjà déposé votre candidature pour cette offre le <b>%s</b> !', timetostr($this->lang('j M Y'), $candidacy['date'])))
						->footer('<a href="'.url('recruits/candidacy/'.$candidacy['candidacy_id'].'/'.url_title($candidacy['title'])).'" class="btn btn-primary">'.icon('far fa-eye').' '.$this->lang('Voir ma candidature').'</a>')
						->color('info');
		}
		else
		{
			if ($candidacies_accepted < $size && $closed == FALSE && !Offre::expiree($date_end))
			{
				$custom_fields = $this->model()->get_fields($recruit_id);
				$custom_rules  = [];
				foreach ($custom_fields as $cf)
				{
					$custom_rules['custom_'.$cf['field_id']] = [
						'label' => $cf['label'],
						'type'  => $cf['type'] === 'textarea' ? 'textarea' : 'text',
						'rules' => $cf['required'] ? 'required' : ''
					];
				}

				// La base refuse un texte plus long que sa colonne, mesuré comme il s'enregistre : « & » y compte cinq caractères.
				$au_plus = fn (int $maximum): \Closure => fn ($valeur) => mb_strlen((string) $valeur) <= $maximum ? TRUE : $this->lang('Ce texte est trop long : il faut le raccourcir.');

				$this	->form()
						->add_rules($rules = [
							'pseudo' => [
								'label' => $this->lang('Votre pseudo'),
								'value' => mb_substr((string) $this->user->username, 0, 60),
								'type'  => 'text',
								'rules' => 'required',
								'check' => $au_plus(60)
							],
							'email' => [
								'label' => $this->lang('Adresse email'),
								'value' => $this->user->email,
								'type'  => 'email',
								'rules' => 'required',
								'check' => $au_plus(100)
							],
							'date_of_birth' => [
								'label' => $this->lang('Date de naissance'),
								'value' => $this->user() ? (string) $this->user->profile()->date_of_birth?->sql() : '', // sur le profil, pas sur le compte
								'type'  => 'date',
								'check' => function($value){
									if ($value && strtotime($value) > strtotime(date('Y-m-d')))
									{
										return $this->lang('Vraiment ?! 2.1 Gigowatt !');
									}
								},
								'rules' => 'required'
							],
							'presentation' => [
								'label' => $this->lang('Présentez-vous'),
								'type'  => 'editor'
							],
							'motivations' => [
								'label' => $this->lang('Vos motivations'),
								'type'  => 'editor'
							],
							'experiences' => [
								'label' => $this->lang('Expériences'),
								'type'  => 'editor'
							]
						])
						->add_rules($custom_rules)
						->add_captcha()
						->add_submit($this->lang('Envoyer ma candidature'), 'fas fa-paper-plane');

				$refus        = NULL;
				$candidacy_id = FALSE;

				if ($this->form()->is_valid($post) && !($refus = $this->moderation->lien_refuse((int) $this->user->id, $post['presentation'] ?? NULL, $post['motivations'] ?? NULL, $post['experiences'] ?? NULL)))
				{
					$custom_answers = [];
					foreach ($custom_fields as $cf)
					{
						$custom_answers[] = ['label' => $cf['label'], 'value' => $post['custom_'.$cf['field_id']] ?? ''];
					}

					$candidacy_id = $this->model()->send_candidacy(	$recruit_id,
																	(int) $this->user->id ?: NULL, // un visiteur n'a pas de compte : 0 est refusé par la base
																	mb_substr((string) $this->user->username, 0, 60) ?: $post['pseudo'],
																	$this->user->email    ?: $post['email'],
																	$post['date_of_birth'],
																	$post['presentation'],
																	$post['motivations'],
																	$post['experiences'],
																	$custom_answers ? json_encode($custom_answers) : NULL);
				}

				// Refusée par la base, elle était annoncée envoyée : ni décideurs prévenus ni départ, la saisie reste.
				if ($candidacy_id === NULL)
				{
					$this->form()->error($this->lang('Votre candidature n’a pas pu être enregistrée : réessayez.'), 'presentation');
				}
				else if ($candidacy_id)
				{
					if ($this->config->recruits_alert)
					{
						$users =  $this->db	->select('*')
											->from('nf_user')
											->where('deleted', FALSE)
											->get();

						$recipients = [];
						foreach ($users as $user)
						{
							if ($this->access('recruits', 'candidacy_vote', 0, NULL, $user['id']) || $this->access('recruits', 'candidacy_reply', 0, NULL, $user['id']))
							{
								$recipients[] = $user;
							}
						}

						$this->_prevenir_les_decideurs(array_map(static fn (array $user): int => (int) $user['id'], $recipients), (int) $candidacy_id, $title, nf_texte_brut($this->user->username ?: $post['pseudo']));
					}

					notify($this->lang('Candidature envoyée avec succès'));

					if ($this->user())
					{
						redirect('recruits/candidacy/'.$candidacy_id.'/'.url_title($title));
					}
					else
					{
						redirect('recruits');
					}
				}
				else if ($refus)
				{
					$this->form()->error($refus['message'], 'presentation');
				}

				return $this->panel()
							->heading($this->lang('Déposer ma candidature'), 'fab fa-black-tie')
							->body($this->view('postulate', [
													'recruit_id'   => $recruit_id,
													'title'        => $title,
													'role'         => $role,
													'icon'         => $icon,
													'date_end'     => $date_end,
													'form'         => $this->form()->display()
												]));
			}
			else
			{
				return $this->panel()
							->heading($this->lang('Déposer ma candidature'), 'fab fa-black-tie')
							->body($this->lang('Oops... L\'offre <b>%s</b> n\'est plus disponible...', $title))
							->color('danger');
			}
		}
	}

	public function _candidacy($candidacy_id, $recruit_id, $date, $user_id, $pseudo, $email, $date_of_birth, $presentation, $motivations, $experiences, $status, $reply_text, $title, $icon, $role, $team_id, $team_name, $username, $avatar, $sex)
	{
		return $this->array
					->append($this	->panel()
									->heading($this->lang('Statut de ma candidature'), 'fas fa-reply')
									->body($this->view('candidacy-status', [
										'status'     => $status,
										'reply_text' => bbcode($reply_text)
									]))
					)
					->append($this	->panel()
									->heading($this->lang('Ma candidature'), 'fab fa-black-tie')
									->body($this->view('candidacy', [
										'candidacy_id'  => $candidacy_id,
										'custom'        => $this->model()->get_candidacy_custom($candidacy_id),
										'recruit_id'    => $recruit_id,
										'date'          => $date,
										'user_id'       => $user_id,
										'pseudo'        => $pseudo,
										'email'         => $email,
										'role'          => $role,
										'date_of_birth' => $date_of_birth,
										'presentation'  => bbcode($presentation),
										'motivations'   => bbcode($motivations),
										'experiences'   => bbcode($experiences),
										'reply'         => bbcode($reply_text),
										'title'         => $title,
										'icon'          => $icon,
										'username'      => $username,
										'avatar'        => $avatar,
										'sex'           => $sex,
										'team_id'       => $team_id,
										'team_name'     => $team_name
									]))
					)
					->append($this->panel_back());
	}

	/**
	 * Une candidature vient d'arriver : ceux qui en décident reçoivent un message du candidat dans la messagerie, ou, s'il n'a
	 * pas le droit d'y écrire (rôle, sanction) ou qu'elle est absente, un avis du site. Postuler ouvrait autant de
	 * conversations privées que de décideurs à un membre qui ne pouvait pas en créer (2026-12-29). Un visiteur n'a pas de
	 * messagerie : toujours un avis du site.
	 *
	 * @param list<int> $decideurs
	 */
	private function _prevenir_les_decideurs(array $decideurs, int $candidacy_id, string $title, string $nom): void
	{
		$candidat = (int) $this->user->id;
		$adresse  = 'admin/recruits/candidacy/'.$candidacy_id.'/'.url_title($title);
		$talks    = $this->module('talks');
		$modele   = $candidat && $talks instanceof \NF\NeoFrag\Addons\Module && $talks->is_enabled()
			&& $this->access('talks', 'create_conversation') && !$this->moderation->is_blocked_for($candidat, 'talks.create_conversation')
			? $talks->model('talks')
			: NULL;

		foreach ($decideurs as $decideur)
		{
			if ($decideur === $candidat)
			{
				continue;
			}

			try
			{
				if ($modele instanceof \NF\Modules\Talks\Models\Talks)
				{
					$talk_id = $modele->create_conversation($candidat, 'direct', (string) $this->lang('Candidature : %s', $title), '', [$decideur]);

					$envoye = $modele->send_message($talk_id, $candidat, nf_texte_depuis_html(
						'<p>'.$this->lang('Message automatique.').'</p><p>'
						.$this->lang('Une nouvelle candidature vient d\'être déposée par %s.', nf_texte($nom)).'</p><p>'
						.$this->lang('Pour la visualiser, <a href="%s">cliquer ici</a>.', nf_texte(absolute_url($adresse))).'</p>'
					));

					if (!$envoye)
					{
						nf_journaliser_erreur('recruits', 'décideur non prévenu : la messagerie a refusé le message');
					}
				}
				else if (($notifications = $this->module('notifications')) instanceof \NF\Modules\Notifications\Notifications)
				{
					$notifications->push($decideur, 'recruits-candidacy', (string) $this->lang('Une nouvelle candidature vient d\'être déposée par %s.', $nom), $adresse, $candidat ?: NULL);
				}
			}
			catch (\Throwable $e)
			{
				nf_journaliser_erreur('recruits', 'décideur non prévenu : '.$e->getMessage(), $e->getFile().':'.$e->getLine());
			}
		}
	}
}
