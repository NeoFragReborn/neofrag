<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

// La base refuse un texte plus long que sa colonne, mesuré comme il s'enregistre : « & » y compte cinq caractères.
$au_plus = fn (int $maximum, bool $titre = FALSE): \Closure => fn ($valeur) => mb_strlen((string) $valeur) <= $maximum ? TRUE
	: ($titre ? $this->lang('Ce titre est trop long : raccourcis-le.') : $this->lang('Ce texte est trop long : il faut le raccourcir.'));

$rules = [
	'title' => [
		'label'       => $this->lang('Titre'),
		'value'       => $this->form()->value('title'),
		'type'        => 'text',
		'rules'       => 'required',
		'check'       => $au_plus(100, TRUE),
		'description' => $this->lang('Affiché dans toutes les langues qui n’ont pas leur traduction ci-dessous.')
	],
	'category' => [
		'label'  => $this->lang('Catégorie'),
		'value'  => $this->form()->value('category_id'),
		'values' => $this->form()->value('categories'),
		'type'   => 'select',
		'rules'  => 'required'
	],
	'description' => [
		'label' => $this->lang('Description'),
		'value' => $this->form()->value('description'),
		'type'  => 'text',
		'check' => $au_plus(255)
	],
	'icon' => [
		'label'       => $this->lang('Icône'),
		'value'       => $this->form()->value('icon'),
		'type'        => 'iconpicker',
		'check'       => $au_plus(60),
		'description' => $this->lang('Laisser vide pour l’icône par défaut.')
	],
	'url' => [
		'label' => $this->lang('Rediriger vers'),
		'value' => $this->form()->value('url'),
		'type'  => 'url',
		'check' => $au_plus(500)
	]
];

// Une traduction par langue active, facultative : sans elle, le titre ci-dessus s'affiche (2026-10-01).
foreach (is_iterable($this->config->langs ?? NULL) ? $this->config->langs : [] as $langue)
{
	if (!is_object($langue) || !method_exists($langue, 'info'))
	{
		continue;
	}

	$code        = (string) $langue->info()->name;
	$traduction  = ((array) $this->form()->value('traductions'))[$code] ?? [];

	$rules['title_'.$code] = [
		'label' => $this->lang('Titre — %s', $langue->info()->title),
		'value' => $traduction['title'] ?? '',
		'type'  => 'text',
		'check' => $au_plus(100, TRUE)
	];

	$rules['description_'.$code] = [
		'label' => $this->lang('Description — %s', $langue->info()->title),
		'value' => $traduction['description'] ?? '',
		'type'  => 'text',
		'check' => $au_plus(255)
	];
}
