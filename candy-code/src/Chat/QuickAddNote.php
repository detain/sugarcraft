<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat;

/**
 * The `#` quick-add classifier (C-CTX-3.b): which drafts carry a note for
 * the personal instruction file, and how the confirm row quotes one.
 *
 * Kept apart from {@see \SugarCraft\Code\Chat} because it is pure text
 * policy with no state — the submit arm asks, the file write stays there.
 */
final class QuickAddNote
{
    /**
     * How many characters of a note the confirm row quotes; see
     * {@see preview()}.
     */
    public const PREVIEW_CHARS = 120;

    private function __construct()
    {
    }

    /**
     * The note $text carries, or null when it is an ordinary prompt. Only a
     * SINGLE line starting with `#` followed by something other than `#`
     * qualifies: a multi-line draft is a pasted block, and `## heading` is
     * markdown — both must reach the model untouched. A bare `#` offers
     * nothing, so it prompts as before.
     *
     * "Single line" means no line break of ANY kind (C-paste): a terminal
     * sends a pasted newline as CR, and a test for LF alone once took a
     * CR-delimited 32 KB markdown prompt for a one-line note. VT, FF, NEL
     * and the Unicode line/paragraph separators count too.
     */
    public static function of(string $text): ?string
    {
        if (!str_starts_with($text, '#') || self::hasLineBreak($text)) {
            return null;
        }

        if (strlen($text) < 2 || $text[1] === '#') {
            return null;
        }

        $note = ltrim(substr($text, 1));

        return $note === '' ? null : $note;
    }

    /**
     * $note as the confirm row quotes it: at most {@see PREVIEW_CHARS}
     * characters, then `…`. The row is a QUESTION, and a note long enough to
     * fill the frame scrolled the question off it (C-paste) — the full note
     * still goes to the file.
     */
    public static function preview(string $note): string
    {
        if (mb_strlen($note, 'UTF-8') <= self::PREVIEW_CHARS) {
            return $note;
        }

        return rtrim(mb_substr($note, 0, self::PREVIEW_CHARS, 'UTF-8')) . '…';
    }

    private static function hasLineBreak(string $text): bool
    {
        return strpbrk($text, "\n\r\v\f") !== false
            || str_contains($text, "\u{0085}")
            || str_contains($text, "\u{2028}")
            || str_contains($text, "\u{2029}");
    }
}
