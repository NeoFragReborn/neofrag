<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

// La base refuse un texte plus long que sa colonne, mesuré comme il s'enregistre : « & » y compte cinq caractères.
$au_plus = fn (int $maximum): \Closure => fn ($valeur) => mb_strlen((string) $valeur) <= $maximum ? TRUE : $this->lang('Ce texte est trop long : il faut le raccourcir.');

$rules = [
	'title' => [
		'label'       => $this->lang('Titre'),
		'value'       => $this->form()->value('title'),
		'type'        => 'text',
		'rules'       => 'required',
		'check'       => $au_plus(150),
		'description' => $this->lang('Écrit pour %s. Change la langue de l\'administration pour traduire ce salon ; les autres langues gardent leur texte.', $this->config->lang->info()->title)
	],
	'description' => [
		'label' => $this->lang('Description'),
		'value' => $this->form()->value('description'),
		'type'  => 'textarea',
		'check' => $au_plus(500)
	]
];
