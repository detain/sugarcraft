<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;

/**
 * The launch warnings as the transcript shows them: one summary row that
 * counts them and names `/notices`, plus each blocking error in full.
 *
 * WHY ONE ROW. A launch over a busy config raised a wall of warning rows ahead
 * of the first prompt — skill files it could not read, a skill listing over
 * its budget, foreign agent presets whose permissions collapsed, hook files
 * it refused — and a wall is what a user scrolls past. Each warning is still
 * written whole to stderr, and `/notices` lists every one of them in full, so
 * the transcript only has to say how many there are and where to read them.
 *
 * WHAT STAYS WHOLE. A warning that blocks the user — the configured provider
 * could not start, so the session fell back to the offline echo backend —
 * is the one thing on the list that explains why the app does not answer.
 * Hiding it behind a count would make the user go looking for the reason
 * their first prompt failed, so such rows (named by the caller) keep their
 * own row.
 *
 * TWO PASSES, ONE ROW. The launch seeds the transcript twice: once when the
 * Chat is built and once with the delta its second scan raised. A second pass
 * finds the first pass's summary row by its wording and raises its count in
 * place, so one launch never adds two of them.
 *
 * ONE ROW PER LAUNCH, THE NEWEST ONE SHOWN. A resumed session holds the row of
 * an earlier launch too. Raising that one counted the old warnings again, at
 * the top of the transcript where nobody saw it, and rewrote the first row of
 * the history, which made the next save work through all of it. So a stored
 * row is left as it is, this launch adds its own at the end, and the transcript
 * paints only the newest ({@see recognizer()},
 * {@see \SugarCraft\Code\Tui\Transcript\StepNarration::paintedRows()}).
 */
final class LaunchWarningSummary
{
    /** The summary row's lang keys, by plural form. */
    public const KEY_ONE = 'chat.launch.warnings_summary_one';
    public const KEY_OTHER = 'chat.launch.warnings_summary_other';

    /** The overflow row the launch shelf appends past its cap, by plural form. */
    private const OVERFLOW_KEYS = ['cli.noticerow.overflow_one', 'cli.noticerow.overflow_other'];

    private function __construct()
    {
    }

    /**
     * $history with $notices folded in: blocking ones appended whole, the
     * rest counted into the summary row — raised in place when this launch
     * already added one to $history, appended otherwise. Returns $history itself when
     * there is nothing to add.
     *
     * @param list<Message> $history
     * @param list<string>  $notices  this pass's warnings, in raise order
     * @param list<string>  $blocking the warnings among them that keep a row of their own
     * @param list<string>  $notes    rows that are no warnings: appended whole, last, uncounted
     *
     * @return list<Message>
     */
    public static function fold(array $history, array $notices, array $blocking = [], array $notes = []): array
    {
        $blockingSet = [];
        foreach ($blocking as $notice) {
            $blockingSet[trim($notice)] = true;
        }

        $whole = [];
        $count = 0;
        foreach ($notices as $notice) {
            $notice = trim($notice);
            if ($notice === '') {
                continue;
            }
            if (isset($blockingSet[$notice])) {
                $whole[] = Message::notice($notice);

                continue;
            }
            // The shelf's "and N more" row stands for N warnings, not one.
            $count += self::countIn($notice, self::OVERFLOW_KEYS) ?? 1;
        }

        if ($count > 0) {
            $existing = self::summaryIndex($history);
            if ($existing !== null) {
                [$index, $previous] = $existing;
                $history[$index] = $history[$index]->withContent(self::summaryText($previous + $count));
            } else {
                $history[] = Message::notice(self::summaryText($count));
            }
        }

        foreach ($notes as $note) {
            $whole[] = Message::notice($note);
        }

        return $whole === [] ? $history : [...$history, ...$whole];
    }

    /** The summary row's text for $count warnings. */
    public static function summaryText(int $count): string
    {
        return Lang::t($count === 1 ? self::KEY_ONE : self::KEY_OTHER, ['count' => $count]);
    }

    /**
     * Answers whether a row is a summary row, of this launch or an earlier
     * one. For one pass over a history, which may hold thousands of notices:
     * the sentences are looked up once, at the first of them.
     *
     * @return \Closure(Message): bool
     */
    public static function recognizer(): \Closure
    {
        $pattern = null;

        return static function (Message $row) use (&$pattern): bool {
            if ($row->role !== Role::System || !$row->uiOnly) {
                return false;
            }
            $pattern ??= self::pattern([self::KEY_ONE, self::KEY_OTHER]);

            return self::countBy($row->content, $pattern) !== null;
        };
    }

    /**
     * The index and count of the summary row this launch added to $history,
     * or null. A row that carries an id was read from the session store, so
     * another launch wrote it; a row added in memory has none
     * ({@see Message::$id}).
     *
     * @param list<Message> $history
     *
     * @return array{0: int, 1: int}|null
     */
    private static function summaryIndex(array $history): ?array
    {
        $pattern = self::pattern([self::KEY_ONE, self::KEY_OTHER]);
        for ($i = \count($history) - 1; $i >= 0; $i--) {
            $row = $history[$i];
            if ($row->role !== Role::System || !$row->uiOnly || $row->id !== null) {
                continue;
            }
            $count = self::countBy($row->content, $pattern);
            if ($count !== null) {
                return [$i, $count];
            }
        }

        return null;
    }

    /**
     * The `{count}` of $text when it is one of $keys' sentences in the active
     * locale, or null when it is none of them.
     *
     * @param list<string> $keys
     */
    private static function countIn(string $text, array $keys): ?int
    {
        return self::countBy($text, self::pattern($keys));
    }

    /** @param string $pattern {@see pattern()} */
    private static function countBy(string $text, string $pattern): ?int
    {
        return preg_match($pattern, $text, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * Matches the sentences of $keys in the active locale, their `{count}`
     * captured. By bytes: the sentences are literal, and validating a long
     * notice as UTF-8 costs more than the match.
     *
     * @param list<string> $keys
     */
    private static function pattern(array $keys): string
    {
        $marker = "\0count\0";
        $sentences = [];
        foreach ($keys as $key) {
            $template = Lang::t($key, ['count' => $marker]);
            if ($template === $key || !str_contains($template, $marker)) {
                continue;
            }
            $sentences[] = implode('(\d+)', array_map(
                static fn (string $part): string => preg_quote($part, '/'),
                explode($marker, $template),
            ));
        }

        // `(*FAIL)` where the catalog has none of them.
        return '/\A(?|' . ($sentences === [] ? '(*FAIL)' : implode('|', $sentences)) . ')\z/';
    }
}
