<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

$this	->col(function($session){
			return user_agent($session->data->session?->user_agent);
		})
		->col($this->lang('Adresse IP'), function($session){
			// Plus de drapeau devant l'adresse : pour l'obtenir, le navigateur de l'administrateur envoyait les adresses IP des membres à un service tiers
			// (neofr.ag), sans que personne ne l'ait demandé — retiré le 2026-10-08.
			// Sur une démonstration, chacun est administrateur : les adresses des autres visiteurs ne se montrent pas
			// (audit du 2026-10-09 — toutes les sessions, anonymes comprises, étaient lisibles).
			if (nf_demo())
			{
				return '—';
			}

			// Sans nom d'hôte : il ne se demande plus à chaque visite, mais une fois par jour, pour l'historique des connexions.
			return nf_texte($session->data->session?->ip_address);
		})
		->col($this->lang('Site référent'), function($session){
			return nf_demo() ? '—' : (($referer = $session->data->session?->referer) ? urltolink($referer) : $this->lang('Aucun'));
		})
		->col($this->lang('Date'), 'last_activity');
