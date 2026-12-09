<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

use InvalidArgumentException;

/**
 * The OSC 52 selection parameter: which clipboard the sequence addresses.
 *
 * xterm's grammar is a comma-separated list drawn from {p, s, c, 0-7} —
 * lowercase only, each element a single character. Validating against that
 * grammar BEFORE any framing is load-bearing: the selection string flows
 * straight into the escape sequence, so an unchecked "c;?" would forge a
 * clipboard read request inside a write frame (the sugar-core-060 class).
 *
 * The three letters are the classic X11 selections; 0-7 address the numbered
 * cut buffers. 'c' is the clipboard every modern terminal means.
 */
final class Selection
{
    public const CLIPBOARD = 'c';

    public const PRIMARY = 'p';

    public const SECONDARY = 's';

    /**
     * One element is p|s|c|0-7; a list is elements joined by single commas.
     * \A..\z (not ^..$) so a trailing newline cannot smuggle itself through
     * the anchor — the $-metacharacter matches before a final line break.
     */
    private const GRAMMAR = '#\A(?:[cps]|[0-7])(?:,(?:[cps]|[0-7]))*\z#';

    private function __construct()
    {
    }

    /**
     * Return the selection unchanged when the grammar accepts it, throw otherwise.
     *
     * No case folding and no trimming: the grammar is exact, and silently
     * rewriting 'C' to 'c' would hide a caller bug behind a guess.
     *
     * @throws InvalidArgumentException when $selection violates the grammar
     */
    public static function normalize(string $selection): string
    {
        if (preg_match(self::GRAMMAR, $selection) !== 1) {
            throw new InvalidArgumentException(
                sprintf('clipboard selection "%s" is not a comma-separated list of p, s, c or 0-7', $selection)
            );
        }

        return $selection;
    }

    public static function isValid(string $selection): bool
    {
        return preg_match(self::GRAMMAR, $selection) === 1;
    }
}
