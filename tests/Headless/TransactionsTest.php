<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

use NF\NeoFrag\Erreur_SQL;

/**
 * Une transaction s'annule en entier dès qu'une requête est refusée.
 *
 * Une erreur SQL ne levait rien : la suite s'exécutait, commit() validait, et l'opération restait à moitié faite — des
 * points débités sans achat, un sujet sans message (audit du 2026-12-29). Et une transaction ouverte dans une autre
 * validait la première sans le dire.
 */
final class TransactionsTest extends HeadlessTestCase
{
	private function solde(int $membre): ?int
	{
		$total = \NeoFrag()->db->select('total')->from('nf_user_points')->where('user_id', $membre)->row();

		return is_array($total) || $total === NULL ? NULL : (int) $total;
	}

	private function membre(): int
	{
		$pseudo = 'transaction-'.bin2hex(random_bytes(4));

		return (int) \NeoFrag()->db->insert('nf_user', ['username' => $pseudo, 'password' => '', 'salt' => '', 'email' => $pseudo.'@exemple.test', 'data' => '']);
	}

	public function test_une_requete_refusee_annule_ce_qui_la_precede(): void
	{
		$db     = \NeoFrag()->db;
		$membre = $this->membre();
		$db->insert('nf_user_points', ['user_id' => $membre, 'total' => 50]);
		$levee = FALSE;

		// La transaction du produit s'ouvre dans celle de l'essai : un point de reprise.
		$db->transaction();

		try
		{
			$db->where('user_id', $membre)->update('nf_user_points', 'total = total - 40');
			self::assertSame(10, $this->solde($membre));
			@$db->insert('nf_table_absente', ['user_id' => $membre]);
			$db->commit();
		}
		catch (Erreur_SQL $e)
		{
			$levee = TRUE;
			self::assertStringContainsString('nf_table_absente', $e->getMessage());
			$db->rollback();
		}

		self::assertTrue($levee, 'la requête refusée a levé');
		self::assertSame(50, $this->solde($membre), 'le débit est annulé, et lui seul');
	}

	public function test_une_transaction_dans_une_autre_ne_la_valide_pas(): void
	{
		$db     = \NeoFrag()->db;
		$membre = $this->membre();

		$db->transaction();
		$db->insert('nf_user_points', ['user_id' => $membre, 'total' => 5]);
		$db->transaction();
		$db->where('user_id', $membre)->update('nf_user_points', ['total' => 9]);
		$db->commit();
		self::assertSame(9, $this->solde($membre));
		$db->rollback();
		self::assertNull($this->solde($membre), 'la première s\'annule, la seconde comprise');
	}

	/** Le ménage du jour, un doublon attendu : leur refus faisait passer l'enregistrement du visiteur pour un échec. */
	public function test_un_refus_a_part_ne_change_pas_la_reponse(): void
	{
		$drapeau = new \ReflectionProperty(\NF\NeoFrag\Core\Db::class, '_refus');
		$db      = \NeoFrag()->db;
		$membre  = $this->membre();
		$ouvertes = new \ReflectionProperty(\NF\NeoFrag\Core\Db::class, '_transactions');
		$avant    = $ouvertes->getValue();

		// Hors transaction, un refus ne lève rien et se note : celle de l'essai s'oublie le temps de deux requêtes refusées.
		$ouvertes->setValue(NULL, []);
		$drapeau->setValue(NULL, FALSE);

		try
		{
			self::assertNull($db->a_part(fn () => @$db->insert('nf_table_absente', ['user_id' => $membre])));
			self::assertFalse($db->refus());
			self::assertNull(@$db->insert('nf_table_absente', ['user_id' => $membre]));
			self::assertTrue($db->refus());
		}
		finally
		{
			$ouvertes->setValue(NULL, $avant);
			$drapeau->setValue(NULL, FALSE);
		}
	}

	public function test_un_numero_refuse_ne_laisse_pas_la_base_bloquee(): void
	{
		$db     = \NeoFrag()->db;
		$membre = $this->membre();
		$db->transaction();

		try
		{
			@$db->insert('nf_user_points', ['user_id' => $membre, 'colonne_absente' => 1]);
			self::fail('la requête refusée doit lever');
		}
		catch (Erreur_SQL)
		{
			$db->rollback();
		}

		self::assertSame($membre, (int) $db->select('id')->from('nf_user')->where('id', $membre)->for_update()->row(), 'la requête suivante passe');
	}

	/** Gardé, le refus de la première rendait la seconde muette : elle passait pour réussie. */
	public function test_la_meme_requete_impossible_leve_a_chaque_fois(): void
	{
		$db     = \NeoFrag()->db;
		$levees = 0;

		foreach ([1, 2] as $fois)
		{
			$db->transaction();

			try
			{
				@$db->insert('nf_table_absente', ['user_id' => 1]);
				$db->commit();
			}
			catch (Erreur_SQL)
			{
				$db->rollback();
				$levees++;
			}

			self::assertGreaterThan(0, (int) $db->from('nf_user')->count(), 'une requête réussie entre les deux');
		}

		self::assertSame(2, $levees);
	}

	public function test_un_geste_attend_la_validation(): void
	{
		$db    = \NeoFrag()->db;
		$faits = [];

		while ($db->transactions())
		{
			$db->rollback();
		}

		$db->transaction();
		$db->apres_validation(function () use (&$faits): void { $faits[] = 'dehors'; });
		$db->transaction();
		$db->apres_validation(function () use (&$faits): void { $faits[] = 'annulé'; });
		$db->rollback();
		$db->transaction();
		$db->apres_validation(function () use (&$faits): void { $faits[] = 'dedans'; });
		$db->commit();
		self::assertSame([], $faits, 'rien avant la validation de la première');
		$db->commit();
		self::assertSame(['dehors', 'dedans'], $faits);

		$db->apres_validation(function () use (&$faits): void { $faits[] = 'tout de suite'; });
		self::assertSame('tout de suite', end($faits), 'sans transaction, le geste se fait aussitôt');
	}

	/** Rangés `&eacute;`, cent « é » faisaient huit cents caractères : la base refusait un titre qui respectait la limite. */
	public function test_un_texte_accentue_tient_dans_sa_colonne(): void
	{
		$id = (int) $this->db()->insert('nf_file', ['name' => str_repeat('&eacute;', 100), 'path' => 'upload/essai-accents.png']);

		self::assertSame(str_repeat('é', 100), $this->db()->select('name')->from('nf_file')->where('id', $id)->row());

		$this->expectException(\NF\NeoFrag\Erreur_SQL::class);
		$this->db()->insert('nf_file', ['name' => str_repeat('&eacute;', 101), 'path' => 'upload/essai-accents.png']);
	}
}
