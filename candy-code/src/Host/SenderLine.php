<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Context\PromptFence;
use SugarCraft\Plugins\Authorization\Principal;

/**
 * The line over a message that says to the model who wrote it, where several
 * people talk in one session.
 *
 * It is part of the row's text and not a field beside it: a compaction, a
 * fork, a recall and a resumed transcript all copy the text, and a name that
 * one of them left behind would turn the words into anybody's. It is written
 * once, so the same row is the same bytes in every request.
 *
 * The display name is whatever its owner chose, hence the account beside it.
 * Text that looks like the line is made to look like something else, so what
 * stands in the line is the host's and never the sender's.
 */
final class SenderLine
{
    private const LINE = '/\A\[[^\[\]\n]+ \(account [^\[\]\n]+\) wrote:\]\n/u';

    /** Anything in square brackets, of whatever script, that ends as the line does. */
    private const LOOKS_LIKE_IT = '/[\[［【〔⟦]([^\[\]［］【】〔〕⟦⟧\n]*\bwrote[\s\p{Cf}]*[:：][\s\p{Cf}]*)[\]］】〕⟧]/iu';

    /** What stands between the letters of a word and is not seen. */
    private const UNSEEN = '[\p{Cf}\p{Mn}]*';

    /** Letters of other scripts, or of full width, that pass for the ones of the line's two words. */
    private const LETTERS = ['a' => 'aаɑａ', 'c' => 'cсϲｃ', 'e' => 'eеｅ', 'n' => 'nｎ', 'o' => 'oоοｏ', 'r' => 'rｒ', 't' => 'tтｔ', 'u' => 'uυｕ', 'w' => 'wԝｗ'];

    /** How far behind `(account` its `wrote` may stand and still be read as one line with it. */
    private const NEAR = 300;

    private function __construct()
    {
    }

    /** $text as $sender wrote it, under the line that says so. */
    public static function over(Principal $sender, string $text): string
    {
        return \sprintf("[%s (account %s) wrote:]\n", self::plain($sender->label), self::plain($sender->account))
            . self::harmless($text);
    }

    /**
     * $text without anything that reads as the host's own voice: no tag it
     * speaks in, and no copy of the line. For words of a person that the host
     * repeats, and more than once does no harm.
     *
     * A copy can be written in endless ways, so what is looked for is what each
     * of them needs, an account in brackets and `wrote` after it, and there the
     * brackets go. An account in brackets alone stays as it was typed.
     */
    public static function harmless(string $text): string
    {
        $words = [];
        foreach (['account', 'wrote'] as $word) {
            $words[] = implode(self::UNSEEN, array_map(static fn (string $letter): string => '[' . self::LETTERS[$letter] . ']', str_split($word)));
        }
        $copy = '/\p{Ps}[\s\p{Cf}\p{Mn}]*' . $words[0] . '(?![\p{L}\p{N}]).{0,' . self::NEAR . '}?' . $words[1] . '/isu';
        // Escaped first, which takes out characters nobody sees, and last,
        // since a tag can come together where a bracket went.
        $text = PromptFence::escape(mb_scrub($text, 'UTF-8'));
        $text = preg_replace_callback($copy, static fn (array $found): string => (string) preg_replace('/[\p{Ps}\p{Pe}]/u', '', $found[0]), $text);
        $text = $text === null ? null : preg_replace(self::LOOKS_LIKE_IT, '($1)', $text);

        return PromptFence::escape($text ?? throw new \RuntimeException('a message could not be read'));
    }

    /** $content without the line, for whoever reads what a row is by how it opens. */
    public static function without(string $content): string
    {
        return preg_replace(self::LINE, '', $content) ?? $content;
    }

    /**
     * {@see harmless()} for a name that somebody chose, of a file or of
     * themselves: it is put into a line of the host's, and starts none.
     */
    public static function name(string $name): string
    {
        $name = trim(self::harmless((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', mb_scrub($name, 'UTF-8'))));

        return $name === '' ? '?' : $name;
    }

    /** {@see name()} for the line itself: nothing in it closes the brackets it stands in, or passes for the account behind it. */
    public static function plain(string $name): string
    {
        return self::name((string) preg_replace('/[\s\p{C}()\[\]［］【】〔〕⟦⟧（）]+/u', ' ', mb_scrub($name, 'UTF-8')));
    }
}
