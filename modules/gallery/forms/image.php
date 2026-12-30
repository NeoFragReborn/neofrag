<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

$rules = [
	'title' => [
		'label' => $this->lang('Titre'),
		'type'  => 'text',
		'value' => $this->form()->value('title'),
		'check' => static fn ($texte) => mb_strlen(nf_texte_compact((string) $texte)) > 100 ? NeoFrag()->lang('Ce texte est trop long : %d caractères au plus.', 100) : NULL,
		'rules' => 'required'
	],
	'description' => [
		'label' => $this->lang('Description'),
		'type'  => 'textarea',
		'value' => $this->form()->value('description')
	]
];
