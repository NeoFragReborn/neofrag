<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use NF\Modules\User\User;

/**
 * La règle d'un NOUVEAU mot de passe (ligne 0.33, chantier A, 2026-10-05) : ni l'inscription, ni le changement,
 * ni la réinitialisation n'en avaient — « a » passait. User::mot_de_passe_refuse() dit « court », « facile » ou
 * rien ; les formulaires password_required et new_password en font un message.
 */
final class MotDePasseTest extends TestCase
{
	public function test_trop_court(): void
	{
		$this->assertSame('court', User::mot_de_passe_refuse('a'));
		$this->assertSame('court', User::mot_de_passe_refuse(str_repeat('x', User::MOT_DE_PASSE_MIN - 1)));
	}

	public function test_longueur_comptee_en_caracteres_et_non_en_octets(): void
	{
		// Neuf caractères accentués font dix-huit octets : toujours trop court.
		$this->assertSame('court', User::mot_de_passe_refuse('éàüçèêëïô'));

		// Le formulaire remet la saisie CODÉE : « éé » faisait seize caractères, et passait (2026-12-30).
		$this->assertSame('court', User::mot_de_passe_refuse(utf8_htmlentities('éé')));
		$this->assertSame('facile', User::mot_de_passe_refuse(utf8_htmlentities('éééééééééééé')));
		$this->assertSame('facile', User::mot_de_passe_refuse(utf8_htmlentities('Éléonore-Été'), 'éléonore-été'), 'le pseudo, quelle que soit son écriture');
		$this->assertNull(User::mot_de_passe_refuse(utf8_htmlentities('café-agrafe-pile')));
	}

	public function test_trop_facile(): void
	{
		$this->assertSame('facile', User::mot_de_passe_refuse('aaaaaaaaaaaa'), 'moins de trois caractères différents');
		$this->assertSame('facile', User::mot_de_passe_refuse('ababababab'), 'deux caractères seulement');
		$this->assertSame('facile', User::mot_de_passe_refuse('AzertyUIOP'), 'les plus courants, sans égard à la casse');
		$this->assertSame('facile', User::mot_de_passe_refuse('NovaStrike99', 'novastrike99'), 'le pseudo lui-même');
	}

	public function test_un_bon_mot_de_passe_passe(): void
	{
		$this->assertNull(User::mot_de_passe_refuse('cheval-agrafe-batterie'));
		$this->assertNull(User::mot_de_passe_refuse('Epreuve-2026!x', 'epreuve-externe'));
	}

	/** On se connecte par son pseudo ou son adresse : l'adresse d'un autre prise pour pseudo les confondait (2026-12-29). */
	public function test_un_pseudo_ne_peut_pas_etre_une_adresse(): void
	{
		$this->assertTrue(User::pseudo_est_une_adresse('alice@exemple.example'));
		$this->assertTrue(User::pseudo_est_une_adresse(' alice@exemple.example '), 'espaces autour');
		$this->assertTrue(User::pseudo_est_une_adresse('alice&commat;exemple.example'), 'le formulaire encode la saisie');
		$this->assertTrue(User::pseudo_est_une_adresse('alice@exemple.example', 'alice'));
		$this->assertFalse(User::pseudo_est_une_adresse('alice@exemple.example', 'alice@exemple.example'), 'celui que le compte porte déjà');
		$this->assertFalse(User::pseudo_est_une_adresse('al@ice'));
		$this->assertFalse(User::pseudo_est_une_adresse('Alice'));
	}
}
