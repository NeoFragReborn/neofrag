<?php
declare(strict_types=1);

namespace NF\Modules\Forum\Lib;

/**
 * L'adresse d'un message dans son sujet : la seule façon d'en écrire une.
 *
 * Un sujet est découpé en pages, et le numéro de page change avec celui qui regarde et avec les messages retirés. Chaque lien
 * s'écrivait `…#MESSAGE`, sans la page : dès la seizième réponse, la cloche, le courriel d'une mention et la recherche
 * ouvraient la page 1, où le message n'était pas (2026-12-30). Le lien dit donc QUEL message il vise, et le sujet mène à
 * la bonne page en s'ouvrant (Checker::_topic()).
 */
final class Forum_Adresse
{
	/** À donner à `url()`, `absolute_url()` ou `redirect()`. */
	public static function message(int $topic_id, string $titre, int $message_id): string
	{
		return 'forum/topic/'.$topic_id.'/'.url_title($titre).'?message='.$message_id.'#'.$message_id;
	}

	/**
	 * La page du sujet où ce message se lit, parmi ceux que voit celui qui regarde. NULL : il n'y est pas.
	 *
	 * @param list<array<string, mixed>> $messages tous ceux du sujet, dans l'ordre, l'ouverture en tête (elle est sur chaque page)
	 */
	public static function page(array $messages, int $message_id, int $par_page): ?int
	{
		$place = array_search($message_id, array_map('intval', array_column($messages, 'message_id')), TRUE);

		if ($place === FALSE)
		{
			return NULL;
		}

		return $par_page > 0 ? max(1, (int) ceil($place / $par_page)) : 1;
	}
}
