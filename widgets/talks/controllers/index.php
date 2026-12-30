<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 *
 * Widget Talks (Phase Option 3 — refonte 2026-05-04)
 * Le widget devient un BADGE de notifications cliquable qui pointe vers /talks.
 * Plus de duplication avec la page module /talks.
 */

namespace NF\Widgets\Talks\Controllers;

use NF\NeoFrag\Loadables\Controllers\Widget as Controller_Widget;

class Index extends Controller_Widget
{
	public function index($settings = [])
	{
		if (!$this->user())
		{
			// Visiteur anonyme : invitation à se connecter
			return $this	->panel()
							->heading($this->lang('Discussions'), 'far fa-comments')
							->body('<div class="text-center">'
								. '<small>'.$this->lang('Connecte-toi pour accéder aux discussions.').'</small>'
								. '</div>');
		}

		// Mes conversations et les salons à rejoindre, par le modèle de la messagerie : le widget refaisait ces requêtes à sa
		// manière, et comptait le salon de l'équipe et les messages d'un membre masqué (2026-12-29).
		$modele        = $this->_messagerie();
		$conversations = $modele ? $modele->get_my_conversations((int) $this->user->id, FALSE) : [];
		$publics       = $modele ? $modele->get_public_channels((int) $this->user->id, (bool) $this->access->effective_admin(), FALSE) : [];

		$nb_conversations = count($conversations);
		$total_unread     = (int) array_sum(array_column($conversations, 'unread_count'));
		$public_count     = count(array_filter($publics, static fn (array $salon): bool => empty($salon['is_joined'])));

		$body = '<div class="text-center">';

		if ($total_unread > 0)
		{
			$body .= '<a href="'.url('talks').'" class="btn btn-primary d-block w-100">'
				   . icon('fas fa-bell').' '
				   . $this->lang('%d message non lu|%d messages non lus', $total_unread, $total_unread)
				   . ' <span class="badge text-bg-light ms-2">'.$total_unread.'</span>'
				   . '</a>';
		}
		else if ($nb_conversations > 0)
		{
			$body .= '<a href="'.url('talks').'" class="btn btn-light d-block w-100">'
				   . icon('far fa-comments').' '
				   . $this->lang('%d conversation|%d conversations', $nb_conversations, $nb_conversations)
				   . '</a>';
		}
		else
		{
			$body .= '<a href="'.url('talks').'" class="btn btn-light d-block w-100">'
				   . icon('far fa-comment-dots').' '
				   . $this->lang('Mes discussions')
				   . '</a>';
		}

		if ($public_count > 0)
		{
			$body .= '<small class="text-muted d-block mt-2">'
				   . $this->lang('%d salon public à découvrir|%d salons publics à découvrir', $public_count, $public_count)
				   . '</small>';
		}

		if ($this->access('talks', 'create_conversation'))
		{
			$body .= '<a href="'.url('talks/new').'" class="btn btn-sm btn-outline-primary mt-2">'
				   . icon('fas fa-plus').' '.$this->lang('Nouvelle discussion')
				   . '</a>';
		}

		$body .= '</div>';

		return $this	->panel()
						->heading($this->lang('Discussions'), 'far fa-comments')
						->body($body);
	}

	/**
	 * Un salon public : ses quatre derniers messages, et le lien pour le rejoindre (écrit pour le panneau de droite
	 * d'Extend 2.0.0, utilisable partout). Les messages d'un salon ne se lisent que connecté, comme dans la
	 * messagerie elle-même (Talks::user_can_access()) : un visiteur reçoit l'invitation à se connecter, jamais le
	 * texte. Seul un salon ouvert à tous les membres s'affiche (celui du staff, jamais).
	 */
	public function salon($settings = [])
	{
		$this->css('salon');

		$salon = $this->db	->select('t.talk_id', 'COALESCE(tl.name, t.name) AS name')
							->from('nf_talks t')
							->join_lang('nf_talks_lang tl', 'talk_id', 't.talk_id', NULL, 'LEFT')
							->where('t.talk_id', (int) ($settings['talk_id'] ?? 0))
							->where('t.type', 'public')
							->where('t.audience', 'all')
							->where('t.deleted_at', NULL)
							->row();
		$modele = $this->_messagerie();

		// Un membre à qui le salon est fermé (droit « Lire ») ne le voit pas plus ici que dans la messagerie.
		if (!$salon || ($this->user() && (!$modele || !$modele->user_can_access((int) $salon['talk_id'], (int) $this->user->id, (bool) $this->access->effective_admin()))))
		{
			return $this	->panel()
							->heading($this->lang('Discussion'), 'far fa-comments')
							->body('<p class="nf-salon-vide">'.$this->lang('Aucun salon public pour le moment.').'</p>');
		}

		$lien  = url('talks/'.(int) $salon['talk_id'].'/'.url_title($salon['name']));
		$titre = nf_texte(html_entity_decode((string) $salon['name'], ENT_QUOTES, 'UTF-8'));

		if (!$this->user())
		{
			return $this	->panel()
							->heading($titre, 'far fa-comments')
							->body($this->view('salon', ['messages' => NULL, 'lien' => $lien]));
		}

		$this->db	->select('m.message_id', 'm.user_id', 'm.message', 'm.date', 'u.username')
					->from('nf_talks_messages m')
					->join('nf_user u', 'u.id = m.user_id AND u.deleted = "0"', 'INNER')
					->where('m.talk_id', (int) $salon['talk_id'])
					->where('m.deleted_at', NULL)
					->order_by('m.message_id DESC')
					->limit(4);

		// Les messages d'un membre sous shadow ban ne se montrent qu'à lui et aux modérateurs, comme dans la conversation.
		if ($sans_masques = $this->moderation->condition_sans_masques('m.user_id'))
		{
			$this->db->where($sans_masques);
		}

		$messages = array_reverse($this->db->get());

		return $this	->panel()
						->heading($titre, 'far fa-comments')
						->body($this->view('salon', ['messages' => $messages, 'lien' => $lien]));
	}

	/** Le modèle de la messagerie : lui seul dit qui lit quoi. */
	private function _messagerie(): ?\NF\Modules\Talks\Models\Talks
	{
		$module = $this->module('talks');
		$modele = $module ? $module->model('talks') : NULL;

		return $modele instanceof \NF\Modules\Talks\Models\Talks ? $modele : NULL;
	}
}
