<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

$rules = [
	'title' => [
		'label' => $this->lang('Nom'),
		'value' => $this->form()->value('title'),
		'check' => static fn ($texte) => mb_strlen(nf_texte_compact((string) $texte)) > 100 ? NeoFrag()->lang('Ce texte est trop long : %d caractères au plus.', 100) : NULL,
		'rules' => 'required'.($this->form()->value('auto') ? '|disabled' : '')
	],
	'color' => [
		'label' => $this->lang('Couleur'),
		'value' => $this->form()->value('color'),
		'type'  => 'colorpicker'
	],
	'icon' => [
		'label'   => $this->lang('Icône'),
		'value'   => $this->form()->value('icon'),
		'default' => 'fas fa-user',
		'type'    => 'iconpicker'
	],
	'hidden' => [
		'checked' => ['on' => $this->form()->value('hidden')],
		'values'  => ['on' => $this->lang('Groupe caché')],
		'type'    => 'checkbox'
	]
];
