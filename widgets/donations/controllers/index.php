<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 */

namespace NF\Widgets\Donations\Controllers;

use NF\NeoFrag\Loadables\Controllers\Widget as Controller_Widget;

class Index extends Controller_Widget
{
	public function index($config = [])
	{
		return $this->progress($config);
	}

	public function progress($settings = [])
	{
		$campaign = $this->_campaign($settings);
		if (!$campaign) return $this->_no_config();

		$top   = $this->_modele()->get_top_donors($campaign['id'], 1);
		$donate = $this->_modele()->adresse_paypal($campaign);
		$show_top   = ($settings['show_top']   ?? '1') === '1';
		$show_recent = ($settings['show_recent'] ?? '1') === '1';
		$recent = $show_recent ? $this->_modele()->get_donations($campaign['id'], TRUE) : [];

		$this->css('donations');

		return $this->panel()
					->heading($this->no_translate($campaign['title']), 'fas fa-hand-holding-heart') // titre saisi en base
					->body($this->view('progress', [
						'c'           => $campaign,
						'top_donor'   => $show_top && !empty($top) ? $top[0] : NULL,
						'recent'      => array_slice($recent, 0, 3),
						'donate_url'  => $donate,
						'campaign_url'=> url('donations/'.$campaign['name'])
					]), FALSE);
	}

	public function top($settings = [])
	{
		$campaign = $this->_campaign($settings);
		if (!$campaign) return $this->_no_config();

		$limit = max(1, min(20, (int)($settings['limit'] ?? 5)));
		$top   = $this->_modele()->get_top_donors($campaign['id'], $limit);

		$this->css('donations');

		return $this->panel()
					->heading($this->lang('Top donateurs'), 'fas fa-trophy')
					->body($this->view('top', [
						'top'         => $top,
						'campaign'    => $campaign,
						'campaign_url'=> url('donations/'.$campaign['name'])
					]), FALSE);
	}

	private function _campaign($settings)
	{
		$model = $this->_modele();
		$cid = (int)($settings['campaign_id'] ?? 0);
		$c   = $cid ? $model->get_campaign($cid) : NULL;
		if (!$c)
		{
			// Fallback: pick the first active campaign
			$active = $model->get_active_campaigns();
			$c = $active[0] ?? NULL;
		}
		if (!$c) return NULL;

		return $model->avec_total($c);
	}

	private function _no_config()
	{
		return $this->panel()
					->heading($this->lang('Dons'), 'fas fa-hand-holding-heart')
					->body('<div class="text-center text-muted py-3"><small>'.$this->lang('Aucune campagne configurée.').'</small></div>', FALSE);
	}

	private function _modele(): \NF\Modules\Donations\Models\Donations
	{
		$modele = $this->module('donations')?->model();

		return $modele instanceof \NF\Modules\Donations\Models\Donations ? $modele : throw new \RuntimeException('Le modèle du module Dons est introuvable.');
	}
}
