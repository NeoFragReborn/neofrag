<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

use NF\Modules\User\Effacement;
use NF\NeoFrag\Erreur_SQL;

/**
 * L'effacement d'un compte se fait en entier ou pas du tout, et une sanction que la base refuse n'existe pas : ni pour le
 * journal d'audit, ni pour celui qui l'a prononcée (audit du 2026-12-29).
 */
final class CompteToutOuRienTest extends HeadlessTestCase
{
	/** L'effacement du produit, ses fichiers supprimés pour de vrai ou refusés par la base. */
	private function effaceur(bool $refus): object
	{
		return new class($refus) {
			use Effacement;

			public mixed $db;
			public mixed $events;

			public function __construct(private readonly bool $refus)
			{
				$this->db     = \NeoFrag()->db;
				$this->events = \NeoFrag()->events;
			}

			public function model2(string $nom, int $id): object
			{
				if ($this->refus)
				{
					throw new Erreur_SQL('refus de l\'essai');
				}

				return \NeoFrag()->model2($nom, $id);
			}

			public function effacer(int $membre): void
			{
				$this->_effacer_donnees($membre);
			}
		};
	}

	/** @return array{int, string} le membre et le chemin de son avatar */
	private function membre_avec_avatar(): array
	{
		$db     = $this->db();
		$membre = $this->createUser('effacement');
		$chemin = sys_get_temp_dir().'/avatar-'.bin2hex(random_bytes(6)).'.png';
		file_put_contents($chemin, 'image');
		$fichier = (int) $db->insert('nf_file', ['user_id' => $membre, 'name' => 'avatar.png', 'path' => $chemin]);

		$db->insert('nf_user_profile', ['id' => $membre, 'avatar' => $fichier] + array_fill_keys(['first_name', 'last_name', 'signature', 'country', 'location', 'quote', 'website', 'linkedin', 'github', 'instagram', 'twitch'], 'avant'));

		return [$membre, $chemin];
	}

	public function test_un_refus_au_milieu_laisse_le_compte_entier(): void
	{
		[$membre, $chemin] = $this->membre_avec_avatar();
		$pseudo            = $this->db()->select('username')->from('nf_user')->where('id', $membre)->row();

		try
		{
			$this->effaceur(TRUE)->effacer($membre);
			self::fail('le refus doit remonter');
		}
		catch (Erreur_SQL)
		{
			self::assertSame('avant', $this->db()->select('first_name')->from('nf_user_profile')->where('id', $membre)->row(), 'le profil déjà vidé revient');
			self::assertSame($pseudo, $this->db()->select('username')->from('nf_user')->where('id', $membre)->row());
			self::assertFileExists($chemin);
		}
		finally
		{
			@unlink($chemin);
		}
	}

	public function test_un_effacement_reussi_efface_tout(): void
	{
		[$membre, $chemin] = $this->membre_avec_avatar();

		try
		{
			$this->effaceur(FALSE)->effacer($membre);

			self::assertSame('supprime-'.$membre, $this->db()->select('username')->from('nf_user')->where('id', $membre)->row());
			self::assertSame('', $this->db()->select('first_name')->from('nf_user_profile')->where('id', $membre)->row());
			self::assertFileExists($chemin, 'l\'avatar attend la validation de la transaction de l\'essai');
		}
		finally
		{
			@unlink($chemin);
		}
	}

	public function test_une_sanction_refusee_par_la_base_ne_laisse_aucune_trace(): void
	{
		// Hors transaction, comme dans une vraie requête : la ligne refusée ne s'écrit pas, il n'y a rien à remettre.
		while ($this->db()->transactions())
		{
			$this->db()->rollback();
		}

		// Un numéro négatif ne tient pas dans la colonne : la base refuse la ligne. (nf_sanctions n'a pas de clé étrangère.)
		$inconnu = -1;
		$traces  = fn (): int => (int) $this->db()->from('nf_audit_log')->where('action', 'moderation.sanction.created')->where('target_id', (string) $inconnu)->count();
		$avant   = $traces();

		self::assertNull(@\NeoFrag()->moderation->sanction($inconnu, 'warning', ['reason' => 'essai', 'issued_by' => 0]), 'NULL : la base a refusé, ce n\'est pas une question de rang');
		self::assertSame($avant, $traces(), 'le journal d\'audit n\'annonce pas une sanction inexistante');
	}
}
