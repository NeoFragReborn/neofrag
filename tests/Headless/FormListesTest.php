<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

/**
 * Une liste ou un bouton radio n'accepte que ses choix. Seules les cases à cocher étaient contrôlées : un envoi fabriqué
 * enregistrait n'importe quelle valeur (2026-12-29).
 */
final class FormListesTest extends HeadlessTestCase
{
	/**
	 * @param array<int|string, mixed> $choix
	 * @param array<string, mixed>     $de_plus
	 */
	private function erreur(string $type, array $choix, mixed $valeur, array $de_plus = []): bool
	{
		$form    = new \NF\NeoFrag\Libraries\Form(\NeoFrag());
		$valider = new \ReflectionMethod($form, '_check_text');

		return $valider->invoke($form, ['champ' => $valeur], 'champ', ['type' => $type, 'values' => $choix] + $de_plus) !== TRUE;
	}

	public function test_une_valeur_hors_des_choix_est_refusee(): void
	{
		foreach (['radio', 'select'] as $type)
		{
			self::assertFalse($this->erreur($type, ['a' => 'A', 'b' => 'B'], 'a'), $type);
			self::assertFalse($this->erreur($type, [0 => 'Zéro', 1 => 'Un'], '0'), $type.' : clé numérique');
			self::assertFalse($this->erreur($type, ['a' => 'A'], ''), $type.' : rien de choisi');
			self::assertTrue($this->erreur($type, ['a' => 'A', 'b' => 'B'], 'c'), $type);
			self::assertTrue($this->erreur($type, [1 => 'Un'], '1abc'), $type.' : pas de comparaison lâche');
		}
	}

	public function test_un_groupe_d_options_et_une_cle_a_caracteres_speciaux(): void
	{
		$fuseaux = ['Europe' => ['Europe/Paris' => 'Paris'], 'Asie' => ['Asia/Tokyo' => 'Tokyo']];

		self::assertFalse($this->erreur('select', $fuseaux, 'Asia/Tokyo'));
		self::assertTrue($this->erreur('select', $fuseaux, 'Europe'), 'le titre du groupe n\'est pas un choix');
		self::assertFalse($this->erreur('select', ['été & "co"' => 'x'], utf8_htmlentities('été & "co"')), 'la valeur envoyée est déjà échappée');
	}

	public function test_un_tableau_ou_une_liste_vide_ne_contournent_pas_le_controle(): void
	{
		$groupes = ['Europe' => ['Europe/Paris' => 'Paris']];

		foreach (['radio', 'select'] as $type)
		{
			self::assertTrue($this->erreur($type, ['1' => 'Un'], [''], ['rules' => ['required']]), $type.' : un tableau vide sur un champ requis');
			self::assertTrue($this->erreur($type, ['1' => 'Un'], ['1']), $type.' : un tableau, là où une seule valeur est attendue');
			self::assertTrue($this->erreur($type, $groupes, ['Europe']), $type.' : le titre du groupe, dans un tableau');
			self::assertTrue($this->erreur($type, [], '999'), $type.' : aucun choix proposé');
			self::assertFalse($this->erreur($type, [], ''), $type.' : aucun choix, rien d\'envoyé');
		}

		self::assertFalse($this->erreur('select', ['1' => 'Un', '2' => 'Deux'], ['', '2'], ['multiple' => TRUE]), 'une liste à choix multiples');
		self::assertTrue($this->erreur('select', ['1' => 'Un'], ['1', '3'], ['multiple' => TRUE]));
		self::assertTrue($this->erreur('select', ['1' => 'Un'], [''], ['multiple' => TRUE, 'rules' => ['required']]));
	}

	public function test_les_autres_champs_ne_changent_pas(): void
	{
		self::assertFalse($this->erreur('text', ['a' => 'A'], 'saisie libre'), 'un texte avec suggestions reste libre');
	}
}
