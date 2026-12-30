<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

use NF\Modules\Donations\Models\Donations;
use NF\Modules\Payments\Payments;

/**
 * Deux remboursements de 5 € sur un don de 10 € laissaient le don compter en entier : chacun, « partiel », ne faisait
 * qu'une ligne au journal. Et une échéance d'adhésion rendue ne se voyait nulle part (audit du 2026-12-29).
 */
final class DonsRendusEnPartieTest extends HeadlessTestCase
{
	private int $campagne;

	protected function setUp(): void
	{
		parent::setUp();
		$this->campagne = (int) $this->db()->insert('nf_donations_campaigns', ['name' => 'essai-'.bin2hex(random_bytes(6)), 'goal_amount' => 100, 'currency' => 'EUR', 'status' => 'active']);
	}

	private function dons(): Donations
	{
		$modele = \NeoFrag()->module('donations')->model('donations');
		self::assertInstanceOf(Donations::class, $modele);

		return $modele;
	}

	private function numero(): string
	{
		return 'ESSAI-'.bin2hex(random_bytes(6));
	}

	private function don(string $source, string $numero, float $montant, array $en_plus = []): int
	{
		return (int) $this->db()->insert('nf_donations', $en_plus + ['campaign_id' => $this->campagne, 'donor_name' => 'Essai', 'amount' => $montant, 'currency' => 'EUR', 'source' => $source,
			'external_id' => $numero, 'paypal_txn_id' => $source === 'paypal' ? $numero : NULL, 'status' => 'completed']);
	}

	private function avis(string $origine, float $montant, string $numero, bool $rendu = TRUE): void
	{
		$this->dons()->rendu_paypal(['origine' => $origine, 'numero' => $numero, 'montant' => $montant, 'rendu' => $rendu]);
	}

	/** @return array{string, float, float} l'état du don, ce qui en est rendu, et ce que compte la campagne */
	private function lu(int $id): array
	{
		$don = $this->db()->select('status', 'refunded_amount')->from('nf_donations')->where('id', $id)->row();

		return [(string) $don['status'], (float) $don['refunded_amount'], $this->dons()->get_total($this->campagne)['total']];
	}

	public function test_deux_remboursements_partiels_rendent_tout_le_don(): void
	{
		$id = $this->don('paypal', $txn = $this->numero(), 10);

		$this->avis($txn, 5, $premier = $this->numero());
		self::assertSame(['completed', 5.0, 5.0], $this->lu($id));
		self::assertSame(5.0, (float) $this->dons()->get_donations($this->campagne)[0]['net']);

		$this->avis($txn, 5, $premier);
		self::assertSame(['completed', 5.0, 5.0], $this->lu($id), 'le même avis, reçu deux fois, ne compte qu’une');

		$this->avis($txn, 5, $this->numero());
		self::assertSame(['refunded', 10.0, 0.0], $this->lu($id));

		// La banque rend 4 € après une contestation gagnée.
		$this->avis($txn, 4, $this->numero(), FALSE);
		self::assertSame(['completed', 6.0, 4.0], $this->lu($id));
	}

	public function test_un_avis_ne_rend_jamais_plus_que_le_don(): void
	{
		$id = $this->don('paypal', $txn = $this->numero(), 10);

		foreach ([4, 4, 4] as $montant)
		{
			$this->avis($txn, $montant, $this->numero());
		}

		self::assertSame(['refunded', 10.0, 0.0], $this->lu($id));

		$sans_montant = $this->don('paypal', $txn = $this->numero(), 7);
		$this->avis($txn, 0, $this->numero());
		self::assertSame(['refunded', 7.0, 0.0], $this->lu($sans_montant), 'sans montant, tout est rendu');
		$this->avis($txn, 0, $this->numero(), FALSE);
		self::assertSame(['completed', 0.0, 7.0], $this->lu($sans_montant), '… et tout revient');
	}

	public function test_le_choix_de_l_association_et_un_don_supprime_restent(): void
	{
		$choisi   = $this->don('paypal', $a = $this->numero(), 10, ['status' => 'refunded', 'provider_refund' => 0]);
		$supprime = $this->don('paypal', $b = $this->numero(), 10);
		$this->dons()->delete_donation($supprime);

		$this->avis($a, 3, $this->numero());
		$this->avis($a, 3, $this->numero(), FALSE);
		$this->avis($b, 3, $this->numero());
		$this->avis($b, 3, $this->numero(), FALSE);

		self::assertSame('refunded', $this->lu($choisi)[0], 'remboursé par l’association, il le reste');
		self::assertSame(['deleted', 0.0, 0.0], $this->lu($supprime));
	}

	/** PayPal ne promet pas l'ordre de ses avis : le remboursement attend son don au registre. */
	public function test_un_remboursement_arrive_avant_le_don(): void
	{
		$this->avis($txn = $this->numero(), 4, $this->numero());

		self::assertTrue($this->dons()->enregistrer_externe('paypal', $this->campagne, ['external_id' => $txn, 'donor_name' => 'Tôt', 'email' => '', 'amount' => 10.0, 'currency' => 'EUR', 'message' => '', 'is_public' => FALSE]));
		$id = (int) $this->db()->select('id')->from('nf_donations')->where('external_id', $txn)->row();
		self::assertSame(['completed', 4.0, 6.0], $this->lu($id));
	}

	/** HelloAsso dit ce qui est rendu en tout : le montant se pose, il ne s'ajoute pas. */
	public function test_les_echeances_helloasso_rendues(): void
	{
		$id = $this->don('helloasso', $numero = (string) random_int(10 ** 8, 10 ** 9), 9);
		self::assertFalse($this->dons()->helloasso_a_rendu($numero));

		$this->dons()->rendu_helloasso($numero, 3.0);
		$this->dons()->rendu_helloasso($numero, 3.0);
		self::assertSame(['completed', 3.0, 6.0], $this->lu($id));
		self::assertTrue($this->dons()->helloasso_a_rendu($numero));

		$this->dons()->rendu_helloasso($numero, NULL);
		self::assertSame(['refunded', 9.0, 0.0], $this->lu($id));

		$this->dons()->rendu_helloasso($numero, 0.0);
		self::assertSame(['completed', 0.0, 9.0], $this->lu($id));
	}

	/** @return array{string, bool} l'état du paiement, et s'il attend l'administration */
	private function paiement(Payments $paiements, string $evenement): array
	{
		return [(string) $paiements->etat($evenement), in_array($evenement, array_column($paiements->a_verifier(), 'event_id'), TRUE)];
	}

	public function test_une_echeance_d_adhesion_rendue_attend_l_administration(): void
	{
		$paiements = \NeoFrag()->module('payments');
		self::assertInstanceOf(Payments::class, $paiements);

		// Personne à prévenir : l'envoi d'une notification n'est pas ce qu'on éprouve ici.
		$this->db()->where('admin', '1')->update('nf_user', ['admin' => '0']);
		$evenement = 'helloasso:'.$this->numero();
		$id        = (int) $this->db()->insert('nf_payments', ['event_id' => $evenement, 'source' => 'helloasso', 'user_id' => $this->createUser('adherent'), 'kind' => 'adhesion', 'units' => 365, 'amount_cents' => 1500, 'currency' => 'eur']);

		$paiements->signaler_echeance($evenement, 500);
		self::assertSame(['partial', TRUE], $this->paiement($paiements, $evenement));

		$paiements->classer($id);
		$paiements->signaler_echeance($evenement, 500);
		self::assertSame(['partial', FALSE], $this->paiement($paiements, $evenement), 'classé, il ne revient pas quand l’échéance suivante redit la même chose');

		$paiements->signaler_echeance($evenement, 1000);
		self::assertSame(['partial', TRUE], $this->paiement($paiements, $evenement), 'une autre échéance rendue le fait revenir');

		$paiements->signaler('event_id', $evenement, 'refunded');
		self::assertSame(['refunded', TRUE], $this->paiement($paiements, $evenement));

		$paiements->retablir('event_id', $evenement, ['refunded', 'disputed', 'partial']);
		self::assertSame(['completed', FALSE], $this->paiement($paiements, $evenement));
		self::assertSame(0, (int) $this->db()->select('refunded_cents')->from('nf_payments')->where('id', $id)->row());
	}
}
