<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\Widgets\About\Controllers;

use NF\NeoFrag\Loadables\Controller;

class Checker extends Controller
{
	public function index($settings = [])
	{
		// Reglages absents : un widget peut etre pose sans passer par son formulaire (install()
		// d'un theme, ajout en Live Editor, disposition ancienne). Cf. tools/check-widget-reglages.php.
		$settings = (array) $settings + ['biographie_align' => '', 'display_biographie' => '', 'display_date' => '', 'display_logo' => '', 'display_panel' => '', 'display_teamname' => '', 'display_type' => '', 'logo_align' => '', 'logo_width' => '', 'margin_bottom' => '', 'margin_left' => '', 'margin_right' => '', 'margin_top' => '', 'padding_bottom' => '', 'padding_left' => '', 'padding_right' => '', 'padding_top' => '', 'style_text' => '', 'style_title' => '', 'teamname_align' => ''];

		return [
			'display_panel'      => in_array($settings['display_panel'], ['oui', 'non']) ? $settings['display_panel'] : 'oui',
			'display_teamname'   => in_array($settings['display_teamname'], ['oui', 'non']) ? $settings['display_teamname'] : 'oui',
			'display_logo'       => in_array($settings['display_logo'], ['oui', 'non']) ? $settings['display_logo'] : 'oui',
			'display_type'       => in_array($settings['display_type'], ['oui', 'non']) ? $settings['display_type'] : 'oui',
			'display_date'       => in_array($settings['display_date'], ['oui', 'non']) ? $settings['display_date'] : 'oui',
			'display_biographie' => in_array($settings['display_biographie'], ['oui', 'non']) ? $settings['display_biographie'] : 'oui',
			'biographie_align'   => in_array($settings['biographie_align'], ['text-start', 'text-center', 'text-end']) ? $settings['biographie_align'] : 'text-start',
			'teamname_align'     => in_array($settings['teamname_align'], ['text-start', 'text-center', 'text-end']) ? $settings['teamname_align'] : 'text-start',
			'logo_align'         => in_array($settings['logo_align'], ['text-start', 'text-center', 'text-end']) ? $settings['logo_align'] : 'text-start',
			'logo_width'         => max(0, (int)$settings['logo_width']) ?: 200, // des entiers : ces réglages s'écrivent dans un <style> (audit du 2026-11-02)
			'padding_top'        => max(0, (int)$settings['padding_top']),
			'padding_right'      => max(0, (int)$settings['padding_right']),
			'padding_bottom'     => max(0, (int)$settings['padding_bottom']),
			'padding_left'       => max(0, (int)$settings['padding_left']),
			'margin_top'         => max(0, (int)$settings['margin_top']),
			'margin_right'       => max(0, (int)$settings['margin_right']),
			'margin_bottom'      => max(0, (int)$settings['margin_bottom']),
			'margin_left'        => max(0, (int)$settings['margin_left']),
			'style_title'        => preg_match($regex = '/^#([a-f0-9]{3}){1,2}$/i', $settings['style_title']) ? $settings['style_title'] : '',
			'style_text'         => preg_match($regex,                              $settings['style_text'])  ? $settings['style_text']  : ''
		];
	}
}
