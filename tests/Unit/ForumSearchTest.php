<?php
declare(strict_types=1);

namespace NF\Tests\Unit;

use PHPUnit\Framework\TestCase;
use NF\Modules\Forum\Lib\Forum_Search;
use NF\Modules\Talks\Models\Talks;

/**
 * Tests unitaires de la logique PURE de recherche forum (extraite du god-object
 * modules/forum/models/forum.php). Pin le contrat EXACT de _to_boolean_query() : tokens
 * AND avec stemming, phrases mono-token, exclusions, min 3 car., découpe des mots comme l'index.
 */
final class ForumSearchTest extends TestCase
{
	public function test_words_become_and_prefix_wildcards(): void
	{
		$this->assertSame('+foo* +bar*', Forum_Search::to_boolean_query('foo bar'));
	}

	public function test_token_shorter_than_three_chars_is_dropped(): void
	{
		$this->assertSame('', Forum_Search::to_boolean_query('a'));
		$this->assertSame('', Forum_Search::to_boolean_query('ab'));
		$this->assertSame('+abc*', Forum_Search::to_boolean_query('abc'));
		// Un token court est ignoré mais les autres restent.
		$this->assertSame('+foo*', Forum_Search::to_boolean_query('foo ab'));
	}

	public function test_single_quoted_token_is_preserved_as_phrase(): void
	{
		// La branche phrase ne matche qu'un token qui commence ET finit par " (donc sans espace interne).
		$this->assertSame('+hello', Forum_Search::to_boolean_query('"hello"'));
		// Une "phrase à espaces" est splitée par \s+ → guillemets retirés, chaque mot devient +mot*.
		$this->assertSame('+hello* +world*', Forum_Search::to_boolean_query('"hello world"'));
	}

	public function test_exclusion_is_cleaned_and_has_no_min_length(): void
	{
		$this->assertSame('-spam', Forum_Search::to_boolean_query('-spam'));
		$this->assertSame('-spam', Forum_Search::to_boolean_query('-spam!')); // la ponctuation part
		$this->assertSame('-x', Forum_Search::to_boolean_query('-x'));        // pas de min 3 sur les exclusions
	}

	public function test_unicode_letters_are_kept(): void
	{
		$this->assertSame('+café*', Forum_Search::to_boolean_query('café'));
	}

	/** « l'équipe » cherchait « léquipe » : l'index, lui, coupe à l'apostrophe et au trait d'union (2026-12-30). */
	public function test_punctuation_separates_words_as_the_index_does(): void
	{
		$this->assertSame('+équipe*', Forum_Search::to_boolean_query("l'équipe"));
		$this->assertSame('+équipe*', Forum_Search::to_boolean_query('l’équipe'));
		$this->assertSame('+peut* +être*', Forum_Search::to_boolean_query('peut-être'));
		$this->assertSame('+équipe', Forum_Search::to_boolean_query('"l\'équipe"'));
		$this->assertSame('+rock +roll', Forum_Search::to_boolean_query('"rock\'n\'roll"'));
		$this->assertSame('-équipe', Forum_Search::to_boolean_query("-l'équipe"));
		$this->assertSame('-(+aujourd +hui)', Forum_Search::to_boolean_query("-aujourd'hui"), 'les deux morceaux ensemble');
		$this->assertSame('', Forum_Search::to_boolean_query('- \' "'));
	}

	public function test_length_is_counted_in_letters_not_bytes(): void
	{
		$this->assertSame('', Forum_Search::to_boolean_query('ét'));
		$this->assertSame('+été*', Forum_Search::to_boolean_query('été'));
	}

	/** La messagerie a sa copie, pour ne pas dépendre du forum : les deux disent la même chose. */
	public function test_the_messaging_copy_agrees(): void
	{
		foreach (["l'équipe -aujourd'hui", 'foo "bar" -baz x', '"rock\'n\'roll"', "\"a\\')/**/OR/**/1=1#b\"", 'ét', '', "- ' \""] as $saisie)
		{
			$this->assertSame(Forum_Search::to_boolean_query($saisie), Talks::requete_booleenne($saisie), $saisie);
		}
	}

	public function test_empty_and_whitespace_yield_empty(): void
	{
		$this->assertSame('', Forum_Search::to_boolean_query(''));
		$this->assertSame('', Forum_Search::to_boolean_query('   '));
	}

	public function test_mixed_query_combines_branches(): void
	{
		$this->assertSame('+foo* +bar -baz', Forum_Search::to_boolean_query('foo "bar" -baz x'));
	}

	public function test_quote_doubles_single_quotes(): void
	{
		$this->assertSame("'x'", Forum_Search::quote('x'));
		$this->assertSame("'a''b'", Forum_Search::quote("a'b"));
		$this->assertSame("''''", Forum_Search::quote("'"));
	}

	/**
	 * L'injection relevée par l'audit du 2026-10-09 : un mot entre guillemets passait tel quel, et l'antislash n'était
	 * pas échappé — `"\')…"` refermait la chaîne SQL. Rien d'autre qu'une lettre, un chiffre ou `_` ne reste dans un
	 * mot entre guillemets, et l'antislash est doublé.
	 */
	public function test_a_quoted_token_cannot_carry_sql(): void
	{
		$this->assertSame('+abc', Forum_Search::to_boolean_query("\"abc\\')/**/OR/**/1=1#b\""));
		$this->assertSame('+UNION +SELECT', Forum_Search::to_boolean_query("\"\\')UNION(SELECT)--\""));
		$this->assertSame('', Forum_Search::to_boolean_query("\"\\'\""));
		$this->assertSame("'a\\\\''b'", Forum_Search::quote("a\\'b"));

		foreach (["\"x\\'y\"", "\"'\"", "\"x\\\"", "-\\'x", "\\'abc"] as $saisie)
		{
			$this->assertDoesNotMatchRegularExpression("/['\\\\]/", Forum_Search::to_boolean_query($saisie), $saisie);
		}
	}
}
