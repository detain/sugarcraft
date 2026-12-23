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

    private function __construct()
    {
    }

    /** $text as $sender wrote it, under the line that says so. */
    public static function over(Principal $sender, string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        return \sprintf("[%s (account %s) wrote:]\n", self::plain($sender->label), self::plain($sender->account))
            . (preg_replace(self::LOOKS_LIKE_IT, '($1)', $text) ?? throw new \RuntimeException('a message could not be read'));
    }

    /** $content without the line, for whoever reads what a row is by how it opens. */
    public static function without(string $content): string
    {
        return preg_replace(self::LINE, '', $content) ?? $content;
    }

    /** Nothing in a name closes the brackets it stands in, passes for the account behind it, or opens a tag the host speaks in. */
    public static function plain(string $name): string
    {
        return PromptFence::escape(trim((string) preg_replace('/[\s\p{C}()\[\]［］【】〔〕⟦⟧（）]+/u', ' ', mb_scrub($name, 'UTF-8'))) ?: '?');
    }
}
