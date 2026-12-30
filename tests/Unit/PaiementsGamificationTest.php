<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\TestCase;
use NF\Modules\Payments\Payments;

/**
 * Le module Paiements vend des points et des jours de VIP, que seul le module Gamification sait
 * créditer. Sans lui, `fulfill()` enregistrait le paiement comme traité puis ne créditait rien :
 * l'argent était encaissé, le membre ne recevait rien (2026-10-04). Paiements a d'abord requis
 * Gamification ; depuis les cotisations (m16), il ne la requiert plus — une association n'a pas à
 * installer des points pour encaisser —, et ce sont les lots de points et de VIP qui ne se vendent pas
 * sans elle.
 */
final class PaiementsGamificationTest extends TestCase
{
	public function test_sans_gamification_seules_les_cotisations_se_vendent(): void
	{
		$paiements = (new \ReflectionClass(PaiementsSansGamification::class))->newInstanceWithoutConstructor();

		self::assertFalse($paiements->vente_possible('points'));
		self::assertFalse($paiements->vente_possible('vip'));
		self::assertTrue($paiements->vente_possible('adhesion'));
	}

	/**
	 * Sans Gamification, `fulfill()` refuse AVANT d'écrire la ligne d'idempotence : le paiement
	 * n'est pas marqué traité, et Stripe le représentera. L'objet est construit sans le cœur — s'il
	 * touchait la base, l'épreuve échouerait sur l'absence de `NeoFrag()`.
	 */
	public function test_sans_gamification_rien_n_est_marque_traite(): void
	{
		$paiements = (new \ReflectionClass(PaiementsSansGamification::class))->newInstanceWithoutConstructor();

		self::assertFalse($paiements->fulfill('evt_test', 'cs_test', 7, 'points', 100));
		self::assertFalse($paiements->fulfill('evt_test', 'cs_test', 7, 'vip', 30));
	}

	public function test_la_vente_et_le_webhook_consultent_la_garde(): void
	{
		$racine = __DIR__.'/../../modules/payments';

		self::assertStringContainsString('vente_possible()', (string) file_get_contents($racine.'/controllers/index.php'), 'la page publique');
		self::assertStringContainsString("vente_possible(\$pack['kind'])", (string) file_get_contents($racine.'/controllers/ajax.php'), 'la création de la session Stripe');
		self::assertStringContainsString('->gamification()', (string) file_get_contents($racine.'/controllers/index.php'), 'le webhook');
		self::assertStringContainsString('http_response_code(503)', (string) file_get_contents($racine.'/controllers/index.php'), 'Stripe représentera l\'événement');
	}

	/** Pendant que Stripe remplace un secret, il signe avec les deux : la bonne signature suffit, où qu'elle soit. */
	public function test_la_signature_de_stripe(): void
	{
		$paiements = (new \ReflectionClass(\NF\Modules\Payments\Payments::class))->newInstanceWithoutConstructor();
		$t         = time();
		$bonne     = hash_hmac('sha256', $t.'.corps', 'whsec_essai');

		self::assertTrue($paiements->verify_signature('corps', "t={$t},v1={$bonne}", 'whsec_essai'));
		self::assertTrue($paiements->verify_signature('corps', "t={$t},v1={$bonne},v1=autre", 'whsec_essai'));
		self::assertTrue($paiements->verify_signature('corps', "t={$t},v1=autre,v1={$bonne}", 'whsec_essai'));
		self::assertFalse($paiements->verify_signature('corps', "t={$t},v1=autre", 'whsec_essai'));
		self::assertFalse($paiements->verify_signature('corps', "t={$t}", 'whsec_essai'));
		self::assertFalse($paiements->verify_signature('corps', "t={$t},v1={$bonne}", ''));
		$vieux = $t - 3600;
		self::assertFalse($paiements->verify_signature('corps', "t={$vieux},v1=".hash_hmac('sha256', $vieux.'.corps', 'whsec_essai'), 'whsec_essai'));
	}
}

/** Le module Paiements, Stripe configuré, sur un site où Gamification manque. */
final class PaiementsSansGamification extends Payments
{
	public function gamification()
	{
		return NULL;
	}

	public function is_configured()
	{
		return TRUE;
	}
}
