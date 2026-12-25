<?php

namespace App\Shared\Security\Sanitization;

/**
 * People mentioned in a typed text. The text holds the id of the person, @{0198a1c2-…}, and never the name, so a new name
 * shows everywhere. SafeMarkdown leaves the mark as it is, wherever it stands; the name goes into the HTML after that (and
 * after any cache of it). Here because it makes HTML.
 */
final class Mentions
{
    /** Follows the @, which the sanitizer writes as &#64; in HTML. */
    private const ID = '\{([0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12})\}';

    /**
     * The people a text mentions, in the order it does, each once.
     *
     * @return list<string> user ids in small letters
     */
    public static function in(string $markdown): array
    {
        preg_match_all('/@'.self::ID.'/i', $markdown, $found);

        return array_values(array_unique(array_map(strtolower(...), $found[1])));
    }

    /**
     * The HTML of SafeMarkdown with the names of people in the place of their marks, in an element nobody can type. Only
     * the people given: whose name the reader may see is the caller's question, and another mark stays as it was typed.
     *
     * @param  array<string, string>  $names  user id (small letters) => name, as it is stored
     */
    public static function fill(string $safeHtml, array $names): string
    {
        // Between the tags only, never inside one. bdi keeps a name with letters from right to left to itself.
        return (string) preg_replace_callback('/<[^>]*+>(*SKIP)(*FAIL)|(?:@|&#64;)'.self::ID.'/i', function (array $mark) use ($names): string {
            $id = strtolower($mark[1]);

            return isset($names[$id])
                ? '<bdi class="mention" data-user-id="'.$id.'">@'.htmlspecialchars($names[$id], ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8').'</bdi>'
                : $mark[0];
        }, $safeHtml);
    }
}
