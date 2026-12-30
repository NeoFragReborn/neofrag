<?php
declare(strict_types=1);

namespace NF\Tests\Headless;

/**
 * Un sujet, une réponse, un déplacement ou une suppression du forum se fait en entier ou pas du tout, et les compteurs
 * suivent : la base qui refuse ne laisse ni sujet sans message ni compteur gonflé, et un compteur déjà faux ne bloque
 * plus la suppression (audit du 2026-12-29).
 */
final class ForumToutOuRienTest extends HeadlessTestCase
{
	private function modele(): \NF\Modules\Forum\Models\Forum
	{
		$modele = \NeoFrag()->module('forum')->model();
		self::assertInstanceOf(\NF\Modules\Forum\Models\Forum::class, $modele);

		return $modele;
	}

	private function forum(): int
	{
		$categorie = (int) $this->db()->insert('nf_forum_categories', ['title' => 'Tout ou rien', 'order' => 99]);

		return (int) $this->db()->insert('nf_forum', ['parent_id' => $categorie, 'is_subforum' => '0', 'title' => 'Tout ou rien', 'description' => '', 'order' => 99]);
	}

	/** Un sujet et ses réponses, posés comme le produit les laisse. @return array{int, list<int>} le sujet, ses messages */
	private function sujet(int $forum, int $reponses): array
	{
		$sujet    = (int) $this->db()->insert('nf_forum_topics', ['forum_id' => $forum, 'title' => 'Un sujet', 'count_messages' => $reponses]);
		$messages = [];

		for ($i = 0; $i <= $reponses; $i++)
		{
			$messages[] = (int) $this->db()->insert('nf_forum_messages', ['topic_id' => $sujet, 'message' => 'Message '.$i]);
		}

		$this->db()->where('topic_id', $sujet)->update('nf_forum_topics', ['message_id' => $messages[0], 'last_message_id' => $reponses ? end($messages) : NULL]);

		return [$sujet, $messages];
	}

	/** @return array{int, int, int} sujets, réponses, dernier message */
	private function compteurs(int $forum): array
	{
		$ligne = $this->db()->select('count_topics', 'count_messages', 'last_message_id')->from('nf_forum')->where('forum_id', $forum)->row();

		return [(int) $ligne['count_topics'], (int) $ligne['count_messages'], (int) $ligne['last_message_id']];
	}

	private function compter(int $forum, int $sujets, int $reponses): void
	{
		$this->db()->where('forum_id', $forum)->update('nf_forum', ['count_topics' => $sujets, 'count_messages' => $reponses]);
	}

	public function test_un_sujet_refuse_ne_laisse_rien(): void
	{
		$forum = $this->forum();

		self::assertFalse(@$this->modele()->add_topic($forum, str_repeat('a', 300), 'Bonjour', FALSE));
		self::assertSame([0, 0, 0], $this->compteurs($forum));
		self::assertTrue($this->db()->from('nf_forum_topics')->where('forum_id', $forum)->empty(), 'aucun sujet à moitié écrit');
	}

	public function test_un_titre_refuse_laisse_le_message_tel_quel(): void
	{
		[$sujet, $messages] = $this->sujet($this->forum(), 0);

		self::assertFalse(@$this->modele()->edit_message($messages[0], $sujet, 'Réécrit', str_repeat('a', 300)));
		self::assertSame('Message 0', $this->db()->select('message')->from('nf_forum_messages')->where('message_id', $messages[0])->row());

		self::assertTrue($this->modele()->edit_message($messages[0], $sujet, 'Réécrit', 'Nouveau titre'));
		self::assertSame('Réécrit', $this->db()->select('message')->from('nf_forum_messages')->where('message_id', $messages[0])->row());
		self::assertSame('Nouveau titre', $this->db()->select('title')->from('nf_forum_topics')->where('topic_id', $sujet)->row());
	}

	public function test_deplacer_un_sujet_deplace_ses_comptes(): void
	{
		$de                 = $this->forum();
		$vers               = $this->forum();
		[$sujet, $messages] = $this->sujet($de, 2);
		$this->compter($de, 1, 2);

		self::assertFalse($this->modele()->move_topic($sujet, $vers, $de), 'le sujet n\'est pas dans ce forum');
		self::assertTrue($this->modele()->move_topic($sujet, $de, $vers));
		self::assertSame([0, 0, 0], $this->compteurs($de));
		self::assertSame([1, 2, end($messages)], $this->compteurs($vers));
	}

	public function test_un_compteur_deja_faux_ne_bloque_pas_la_suppression(): void
	{
		$forum   = $this->forum();
		[$sujet] = $this->sujet($forum, 2);

		// Le forum se croit vide : retirer ses réponses passait sous zéro, et la base refusait.
		self::assertTrue($this->modele()->delete_topic($sujet, $forum));
		self::assertSame([0, 0, 0], $this->compteurs($forum));
		self::assertTrue($this->db()->from('nf_forum_topics')->where('topic_id', $sujet)->empty());
	}

	public function test_la_derniere_reponse_disparait_une_autre_garde_sa_place(): void
	{
		$forum              = $this->forum();
		[$sujet, $messages] = $this->sujet($forum, 2);
		$this->compter($forum, 1, 2);

		self::assertFalse($this->modele()->delete_reply($messages[1], $sujet, $forum, 0, 'moderation'));
		self::assertSame([1, 2], array_slice($this->compteurs($forum), 0, 2), 'elle garde sa place');
		self::assertTrue($this->modele()->delete_reply($messages[2], $sujet, $forum, 0, 'moderation'));
		self::assertSame([1, 1, $messages[1]], $this->compteurs($forum));
	}

	public function test_vider_la_corbeille_compte_aussi_pour_le_forum(): void
	{
		$forum              = $this->forum();
		[$sujet, $messages] = $this->sujet($forum, 2);
		$this->compter($forum, 1, 2);

		self::assertFalse($this->modele()->hard_delete_message($messages[0]), 'l\'ouverture emporterait le sujet');
		self::assertTrue($this->modele()->hard_delete_message($messages[1]));
		self::assertSame([1, 1, $messages[2]], $this->compteurs($forum));
		self::assertSame(1, (int) $this->db()->select('count_messages')->from('nf_forum_topics')->where('topic_id', $sujet)->row());
		self::assertFalse($this->modele()->hard_delete_message($messages[1]), 'déjà parti');
	}
}
