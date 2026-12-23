<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context;

use SugarCraft\Code\Backend\BackgroundResultInbox;
use SugarCraft\Code\Backend\SocketSteerInbox;
use SugarCraft\Code\Background\ActiveSubagentsBlock;
use SugarCraft\Code\Commands\BangShell;
use SugarCraft\Code\Context\Compaction\StateSummaryTemplate;
use SugarCraft\Code\Context\Pruning\BackgroundResultRow;
use SugarCraft\Code\Context\Pruning\CompressionBlock;
use SugarCraft\Code\Goal\GoalJudge;
use SugarCraft\Code\Host\SenderLine;
use SugarCraft\Code\Message;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Role;
use SugarCraft\Code\Todo\TodoReminder;

/**
 * The one answer to "did the user write this row, or did the harness?".
 *
 * WHY ONE CLASS. The compaction state block, the step summary's carried
 * prompts, the exchange index and the memory recall query all need the user's
 * own words. Each used to decide for itself what a user row was, so a turn-state
 * row became the "latest user request" and a finished run's notice became the
 * recall query of nearly every turn.
 *
 * THE ORIGIN DECIDES, NOT THE TEXT. A row says who wrote it
 * ({@see RowOrigin}), recorded where it is made and kept through the engine
 * seam and the saved transcript. Only a row with no record (saved by an older
 * release, or built by a caller that states none) is judged by its shape:
 * a row hidden from the transcript is the harness's unless it is a steer, and
 * the harness's own fences and notice headers are recognised by their owners.
 *
 * Both row shapes count: the host's {@see Message} and the engine's typed
 * {@see UserMessage}.
 */
final class HarnessRow
{
    /** How a notice text opens, whichever door it takes ({@see opensAsNotice()}). */
    private const NOTICE_OPENING = '/\A(?:\[Background session \S+ \(\'|\[Background shell \S+|<child-message from="|<session-message from=")/';

    private function __construct()
    {
    }

    /** Whether $row is a user-role row the harness wrote. */
    public static function is(mixed $row): bool
    {
        $origin = self::originOf($row);

        return $origin !== null && $origin !== RowOrigin::Person;
    }

    /** Whether $row is something the user asked for: a prompt or a steer. */
    public static function isPrompt(mixed $row): bool
    {
        return self::originOf($row) === RowOrigin::Person;
    }

    /** Whether $row reports work that finished, or mail that arrived, on its own. */
    public static function isNotice(mixed $row): bool
    {
        return self::originOf($row) === RowOrigin::Notice;
    }

    /**
     * Who wrote $row, or null when it is not a user-role row the model reads
     * (a UI-only row is a command echo or a note to the user).
     */
    public static function originOf(mixed $row): ?RowOrigin
    {
        if ($row instanceof UserMessage) {
            return $row->origin() ?? self::originByShape($row->content(), false);
        }
        if (!$row instanceof Message || $row->role !== Role::User || $row->uiOnly) {
            return null;
        }

        return $row->origin ?? self::originByShape($row->content, !$row->userVisible);
    }

    /**
     * The user's words in a prompt row, without the marker a mid-turn steer
     * travels under; null for any other row.
     */
    public static function promptWords(mixed $row): ?string
    {
        if (!self::isPrompt($row)) {
            return null;
        }
        $text = $row instanceof UserMessage ? $row->content() : $row->content;

        return str_starts_with($text, SocketSteerInbox::PREFIX) ? substr($text, \strlen(SocketSteerInbox::PREFIX)) : $text;
    }

    /** {@see promptWords()}, naming the files attached to the prompt. */
    public static function promptText(mixed $row): ?string
    {
        $text = self::promptWords($row);
        if ($text === null) {
            return null;
        }
        $attached = [];
        foreach ($row instanceof UserMessage ? $row->attachments() : $row->attachments as $attachment) {
            $attached[] = $attachment->path;
        }

        return $attached === [] ? $text : rtrim($text) . "\n[Attached: " . implode(', ', $attached) . ']';
    }

    /**
     * Whether $text opens the way the harness's own notices do. For the doors
     * that take a notice as plain text and already know no person typed it; on
     * its own this is no proof, since a user can paste a notice.
     */
    public static function opensAsNotice(string $text): bool
    {
        return preg_match(self::NOTICE_OPENING, ltrim($text)) === 1;
    }

    /**
     * What a notice is about, for a search: the name of each background
     * session or shell it reports, and a session's task line, once each. ''
     * when the text names none.
     */
    public static function noticeSubject(string $content): string
    {
        $found = preg_match_all("/^\\[Background (?:session|shell) \\S+ \\('([^\\n]*?)'\\) [^\\]\\n]+\\](?:\\nTask: ([^\\n]*))?/m", $content, $m, PREG_SET_ORDER);
        $parts = [];
        foreach ($found === false ? [] : $m as $match) {
            $parts[] = $match[1];
            $parts[] = $match[2] ?? '';
        }

        return implode("\n", array_values(array_unique(array_filter(array_map('trim', $parts), static fn (string $p): bool => $p !== ''))));
    }

    /** The judgement for a row that carries no record of who wrote it. */
    private static function originByShape(string $content, bool $hidden): RowOrigin
    {
        // Whose words a row is stands above all else in it.
        $steered = str_starts_with($content, SocketSteerInbox::PREFIX) ? SocketSteerInbox::PREFIX : '';
        $content = $steered . SenderLine::without(substr($content, \strlen($steered)));
        if (str_starts_with($content, SocketSteerInbox::PREFIX)) {
            // A steer saved without a record. One that opens as a notice may be
            // several results in one message, or a user's paste of one; taking
            // a report for the user's words is the worse mistake.
            return self::opensAsNotice(substr($content, \strlen(SocketSteerInbox::PREFIX))) ? RowOrigin::Notice : RowOrigin::Person;
        }
        if (str_starts_with($content, '<user-message via="')) {
            return RowOrigin::Person;
        }
        if (str_starts_with($content, BackgroundResultInbox::PREFIX) || BackgroundResultRow::isOne($content) || GoalJudge::isFollowup($content) || self::isOtherNotice($content)) {
            return RowOrigin::Notice;
        }
        $row = new UserMessage($content);

        return $hidden
            || TurnContextBlock::isTurnContext($row)
            || ActiveSubagentsBlock::isBlock($row)
            || TodoReminder::isReminder($row)
            || CompressionBlock::isSummaryRow($row)
            || str_starts_with($content, StateSummaryTemplate::ROW_PREFIX)
            || BangShell::isRow($content)
                ? RowOrigin::Harness
                : RowOrigin::Person;
    }

    /**
     * A whole batch of shell-end notices (session ones may be among them), or
     * a whole framed message from another agent or session. Whole, as
     * {@see BackgroundResultRow::isOne()} is: a prompt that quotes a notice and
     * goes on with a question is a prompt.
     */
    private static function isOtherNotice(string $content): bool
    {
        $text = trim($content);

        return preg_match('/\A\[Background (?:shell \S+|session \S+ \(\').*\n(?:Read its whole output with ShellOutput \{shell_id: "[^"\n]*", cursor: "0\.0"\}\.|Stats: [^\n]*|Background agents still running for this conversation: \d+\.)\z/s', $text) === 1
            || preg_match('~\A<(child-message|session-message) from="[^"\n]*"[^>\n]*>\n.*\n</\1>\n[^\n]*\z~s', $text) === 1;
    }
}
