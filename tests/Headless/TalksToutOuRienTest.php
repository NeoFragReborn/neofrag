<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

use NF\Modules\Talks\Models\Talks;
use NF\NeoFrag\Erreur_SQL;

/** Une conversation s'ouvre en entier ou pas du tout, et un message que la base refuse n'est annoncé à personne (audit du 2026-12-29). */
final class TalksToutOuRienTest extends HeadlessTestCase
{
	private function modele(): Talks
	{
		$modele = \NeoFrag()->module('talks')->model();
		self::assertInstanceOf(Talks::class, $modele);

		return $modele;
	}

	private function conversations(int $membre): int
	{
		return (int) $this->db()->from('nf_talks')->where('creator_id', $membre)->count();
	}

	public function test_une_description_trop_longue_ne_laisse_aucune_conversation(): void
	{
		$membre = $this->createUser('talks');
		$levee  = FALSE;

		try
		{
			@$this->modele()->create_conversation($membre, 'group', 'Équipe', str_repeat('a', 600));
		}
		catch (Erreur_SQL)
		{
			$levee = TRUE;
		}

		self::assertTrue($levee);
		self::assertSame(0, $this->conversations($membre));
	}

	public function test_le_nom_trop_long_que_pose_le_site_est_raccourci(): void
	{
		$membre = $this->createUser('talks');

		self::assertGreaterThan(0, (int) $this->modele()->create_conversation($membre, 'direct', 'Invitation à l\'événement : '.str_repeat('é', 200)));
		self::assertSame(1, $this->conversations($membre));
	}

	public function test_un_message_refuse_rend_faux_sans_exister(): void
	{
		// Hors transaction, la base qui refuse ne lève rien : on referme celle du socle le temps du geste. Un texte qui
		// n'est pas de l'UTF-8 est refusé.
		$this->db()->rollback();

		try
		{
			self::assertFalse(@$this->modele()->send_message(999999999, NULL, "Bonjour \xC3\x28"));
			self::assertTrue($this->db()->from('nf_talks_messages')->where('talk_id', 999999999)->empty());
		}
		finally
		{
			$this->db()->where('talk_id', 999999999)->delete('nf_talks_messages');
		}
	}
}
