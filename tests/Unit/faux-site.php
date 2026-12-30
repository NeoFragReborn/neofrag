<?php
declare(strict_types=1);

/**
 * Le strict nécessaire de `NeoFrag()` pour éprouver SANS BASE une aide qui le demande : les textes et les scripts chargés. À
 * inclure dans un processus à part (`#[RunTestsInSeparateProcesses]`) : la fonction `NeoFrag()` y resterait définie, et les
 * essais headless la prendraient pour la vraie.
 */
final class FauxSite
{
	/** @var list<string> les scripts demandés par `->js('…')` */
	public array $scripts = [];

	/** @var array<string, string> les traductions données par l'essai ; un texte absent reste en français */
	public array $traductions = [];

	public function lang(string $texte): string
	{
		return $this->traductions[$texte] ?? $texte;
	}

	public function js(string $script): self
	{
		$this->scripts[] = $script;

		return $this;
	}
}

function NeoFrag(): FauxSite
{
	static $site;

	return $site ??= new FauxSite();
}
