<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use NF\Modules\Forum\Lib\Forum_Adresse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Un lien vers un message du forum mène à sa page : l'adresse dit quel message elle vise, et la page se déduit des messages
 * que voit celui qui regarde. Dès la seizième réponse, l'ancre seule ouvrait la page 1 (2026-12-30).
 */
final class ForumAdresseTest extends TestCase
{
	private const RACINE = __DIR__.'/../..';

	/** L'ouverture (10), puis des réponses 11, 12, 13… @return list<array{message_id: int|string}> */
	private function messages(int $reponses): array
	{
		return array_map(static fn (int $i): array => ['message_id' => 10 + $i], range(0, $reponses));
	}

	public function test_l_adresse_dit_quel_message(): void
	{
		$this->assertSame('forum/topic/4/un-sujet?message=57#57', Forum_Adresse::message(4, 'Un sujet', 57));
	}

	/** @return array<string, array{int, int, ?int}> message, par page, page attendue */
	public static function places(): array
	{
		return [
			'l\'ouverture, montrée sur chaque page' => [10, 15, 1],
			'la première réponse'                   => [11, 15, 1],
			'la dernière de la page 1'              => [25, 15, 1],
			'la première de la page 2'              => [26, 15, 2],
			'la dernière de la page 2'              => [40, 15, 2],
			'la première de la page 3'              => [41, 15, 3],
			'sans découpage'                        => [41, 0, 1],
			'un message qui n\'y est pas'           => [9, 15, NULL],
		];
	}

	#[DataProvider('places')]
	public function test_la_page_du_message(int $message, int $par_page, ?int $attendue): void
	{
		$this->assertSame($attendue, Forum_Adresse::page($this->messages(35), $message, $par_page));
	}

	public function test_un_message_masque_decale_les_suivants(): void
	{
		// 26 ouvre la page 2 ; pour qui ne voit pas 12, il ferme la page 1.
		$sans = array_values(array_filter($this->messages(35), static fn (array $m): bool => $m['message_id'] !== 12));

		$this->assertSame(1, Forum_Adresse::page($sans, 26, 15));
		$this->assertNull(Forum_Adresse::page($sans, 12, 15));
		$this->assertNull(Forum_Adresse::page([], 12, 15));
	}

	/** Les identifiants rendus en texte par la base se reconnaissent aussi. */
	public function test_un_identifiant_en_texte(): void
	{
		$this->assertSame(1, Forum_Adresse::page([['message_id' => '10'], ['message_id' => '11']], 11, 15));
	}

	/**
	 * La famille : aucune vue, aucun contrôleur du forum n'écrit lui-même « le sujet, puis l'ancre du message ». Une
	 * page calculée là ne vaut pas mieux : elle compte des réponses que celui qui regarde ne voit pas.
	 */
	public function test_aucun_lien_vers_un_message_sans_sa_page(): void
	{
		$fautes = [];

		foreach (['modules/forum', 'widgets/forum'] as $dossier)
		{
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::RACINE.'/'.$dossier, \FilesystemIterator::SKIP_DOTS)) as $fichier)
			{
				if ($fichier->getExtension() !== 'php')
				{
					continue;
				}

				foreach (file($fichier->getPathname()) ?: [] as $i => $ligne)
				{
					if (preg_match('#forum/topic/.*[\'">]\#(?!reply)#', $ligne) && !str_contains($ligne, '?message=') && !str_contains($ligne, '$ou > 1'))   // `$ou` : la page que Forum_Adresse::page() vient de rendre
					{
						$fautes[] = substr($fichier->getPathname(), strlen(self::RACINE) + 1).':'.($i + 1);
					}
				}
			}
		}

		$this->assertSame([], $fautes, 'passer par Forum_Adresse::message()');
	}
}
