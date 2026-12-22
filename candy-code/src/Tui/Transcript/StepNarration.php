<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Support\LaunchWarningSummary;

/**
 * The one law for the model's prose between tool calls (a turn's step
 * narration) and which rows of a history the person reads.
 *
 * An engine turn settles each tool-calling step as a hidden row
 * ({@see Message::$userVisible} false): the model's record of the step, which
 * the next request replays as calls and results. That row also holds the
 * words the person watched stream before the step's calls. While the screen
 * skipped every hidden row, each of those sentences vanished once its call
 * started, and the tool rows on either side folded into one activity group as
 * if nothing had been said between them. Read through {@see paintedRows()},
 * the narration is painted in full and splits the runs around it, as user
 * rows, steers, notices and background-delivery rows do. The painter,
 * {@see ActivityRuns}, the shell's row walk, the exports, the session
 * picker's preview, the protocol export and ACP replay all read it the same
 * way, so no surface shows a different conversation.
 *
 * Mid-turn no settled row holds those words yet. Chat keeps each step's
 * streamed prose as a {@see liveRow()} when the step's first call starts: a
 * display-only row (UI-only, so the model never reads the words twice; the
 * settled step row carries them to it) marked with the reserved
 * {@see LIVE_STEP_ID}. {@see settle()} drops a turn's live rows when its
 * settled step rows arrive to replace them. A turn that settles without a
 * transcript (a failure, a cancel, another backend) keeps them: they are then
 * the only record of what the person read.
 *
 * A narration is painted without its thought. The same thought is parked on
 * the step's first tool row, where the activity group counts it, and painting
 * it twice would show one thought as two.
 *
 * A turn the spend cap or the step ceiling stopped ends with a UI-only copy
 * of its last tool-calling step's prose as the reply ({@see settle()} stamps
 * it with that step's id). That step's narration then gives way to the copy,
 * so the words are painted once, as the turn's reply.
 */
final class StepNarration
{
    /**
     * The step id that marks a live narration row. Engine step ids are
     * `s_<turn>_<n>`, so no settled row ever carries this one.
     */
    public const LIVE_STEP_ID = 'live';

    private function __construct()
    {
    }

    /**
     * Whether $msg is a settled step's narration: the hidden record of a
     * tool-calling step, carrying prose the person read while it streamed.
     * UI-only is deliberately allowed: compaction marks the rows it condensed
     * UI-only, and the person still reads the conversation as it happened.
     * A compaction summary has no step id, so it stays hidden.
     */
    public static function isSettled(Message $msg): bool
    {
        return $msg->role === Role::Assistant
            && !$msg->userVisible
            && $msg->stepId !== null
            && $msg->stepId !== self::LIVE_STEP_ID
            && $msg->toolResults === []
            && $msg->pendingToolCallId === null
            && !$msg->error
            && trim($msg->content) !== '';
    }

    /** Whether $msg is a running turn's live narration row ({@see liveRow()}). */
    public static function isLive(Message $msg): bool
    {
        return $msg->role === Role::Assistant
            && $msg->uiOnly
            && $msg->stepId === self::LIVE_STEP_ID
            && $msg->toolResults === []
            && $msg->pendingToolCallId === null;
    }

    /**
     * Whether $msg is a UI-only assistant row the model wrote, not the app:
     * a live narration, a stopped turn's reply copy or a compacted reply.
     * Each carries a step id, which no app-written row does, so it wears the
     * assistant label rather than `local`.
     *
     * A reply copy saved before this stamp existed carries no step id, and the
     * loaders deliberately do not re-derive one: an app-written echo shares
     * this exact unstamped shape, so nothing at load can mint the mark for the
     * copy without also relabelling the echo. Such a copy keeps painting under
     * `local`, the same deliberate stored-row compat by which
     * {@see TranscriptBlockRecord} lets a stop saved under the old law stay a
     * plain row. It is pinned as an expectation of record, not a defect.
     */
    public static function isModelWords(Message $msg): bool
    {
        return $msg->role === Role::Assistant
            && $msg->uiOnly
            && $msg->userVisible
            && !$msg->error
            && $msg->stepId !== null
            && $msg->toolResults === []
            && $msg->pendingToolCallId === null;
    }

    /**
     * Whether the person reads $msg on its own terms: a shown row or a
     * settled narration. Row by row only: {@see paintedRows()} also settles
     * which of two rows holding the same words is painted, so a caller with
     * the whole history uses that.
     */
    public static function painted(Message $msg): bool
    {
        return $msg->userVisible || self::isSettled($msg);
    }

    /**
     * The rows of $history the person reads, keyed by history index, in
     * order: every {@see painted()} row, except a narration whose words
     * another painted row already holds. Those are a step whose narration
     * the next reader-visible row repeats as the stopped turn's reply, and
     * the context-overflow rescue's shortened copy of a narration, which
     * sits after the full original it was cut from. Of the startup-warning
     * rows a session has collected, one per launch, only the newest is kept:
     * the older ones count warnings that launch had and `/notices` no longer
     * lists.
     *
     * @param array<int, mixed> $history
     *
     * @return array<int, Message>
     */
    public static function paintedRows(array $history): array
    {
        $out = [];
        $narrated = [];
        $open = null;
        $launchRow = null;
        $isSummary = LaunchWarningSummary::recognizer();
        foreach ($history as $index => $msg) {
            if (!$msg instanceof Message || !self::painted($msg)) {
                continue;
            }
            if ($msg->role === Role::System && $isSummary($msg)) {
                if ($launchRow !== null) {
                    unset($out[$launchRow]);
                }
                $launchRow = $index;
            }
            $narration = self::isSettled($msg);
            if ($narration && isset($narrated[$msg->stepId])) {
                continue;
            }
            if ($open !== null && !ActivityRuns::isMember($msg)) {
                if (self::echoes($msg, $out[$open])) {
                    unset($out[$open]);
                }
                $open = null;
            }
            if ($narration) {
                $narrated[$msg->stepId] = true;
                $open = $index;
            }
            $out[$index] = $msg;
        }

        return $out;
    }

    /**
     * The display-only row that keeps a step's streamed prose on screen once
     * the step's first call starts.
     */
    public static function liveRow(string $text): Message
    {
        return Message::assistant($text)->withUiOnly()->withStepId(self::LIVE_STEP_ID);
    }

    /**
     * $history with a live narration row added for $streamed, the prose the
     * model wrote before the call that is now starting; unchanged when it
     * wrote none.
     *
     * @param array<int, Message> $history
     *
     * @return list<Message>
     */
    public static function withLive(array $history, string $streamed): array
    {
        $history = array_values($history);
        if (trim($streamed) !== '') {
            $history[] = self::liveRow($streamed);
        }

        return $history;
    }

    /**
     * $history without the live narration rows at or after index $from.
     *
     * @param array<int, Message> $history
     *
     * @return list<Message>
     */
    public static function withoutLive(array $history, int $from): array
    {
        $out = [];
        foreach (array_values($history) as $index => $msg) {
            if ($index >= $from && self::isLive($msg)) {
                continue;
            }
            $out[] = $msg;
        }

        return $out;
    }

    /**
     * {@see Message::settleTurnTranscript()} for a turn whose prose may have
     * been kept live. A reply carrying the turn's transcript replaces the
     * turn's live rows with its settled step rows; any other reply leaves
     * them, as the only record of what the person read. A reply that copies
     * the last tool-calling step's prose (a turn the spend cap or the step
     * ceiling stopped) is stamped with that step's id, which marks it as the
     * model's words and lets {@see paintedRows()} paint them once.
     *
     * @param array<int, Message> $history
     *
     * @return array{0: list<Message>, 1: Message}
     */
    public static function settle(array $history, Message $reply): array
    {
        $rows = $reply->turnTranscript;
        if ($rows !== []) {
            $history = self::withoutLive($history, self::turnStart($history));
        }
        [$history, $settled] = Message::settleTurnTranscript($history, $reply);
        if ($rows !== [] && $reply->stepId === null && $settled->uiOnly) {
            $settled = $settled->withStepId(self::echoedStep($rows, $settled));
        }

        return [$history, $settled];
    }

    /**
     * Whether $row repeats narration $narration as a stopped turn's reply:
     * a UI-only reply with the same words, carrying that step's id or (a copy
     * settled before the stamp existed) none.
     */
    private static function echoes(Message $row, Message $narration): bool
    {
        return $row->role === Role::Assistant
            && $row->uiOnly
            && $row->userVisible
            && !$row->error
            && $row->toolResults === []
            && $row->pendingToolCallId === null
            && ($row->stepId === null || $row->stepId === $narration->stepId)
            && trim($row->content) === trim($narration->content);
    }

    /**
     * The id of the step whose narration $reply copies: the turn's last
     * step row, when its words are the reply's.
     *
     * @param array<int, Message> $rows the turn's transcript
     */
    private static function echoedStep(array $rows, Message $reply): ?string
    {
        for ($i = \count($rows) - 1; $i >= 0; $i--) {
            $row = $rows[$i] ?? null;
            if ($row instanceof Message && $row->role === Role::Assistant && !$row->userVisible
                && $row->stepId !== null && $row->toolResults === []
            ) {
                return self::isSettled($row) && trim($row->content) === trim($reply->content) ? $row->stepId : null;
            }
        }

        return null;
    }

    /**
     * Where the running turn's rows start: after the newest prompt the user
     * typed and the model was sent, the same window
     * {@see Message::settleTurnTranscript()} folds the turn into.
     *
     * @param array<int, Message> $history
     */
    private static function turnStart(array $history): int
    {
        $history = array_values($history);
        for ($i = \count($history) - 1; $i >= 0; $i--) {
            $row = $history[$i];
            if ($row->role === Role::User && !$row->uiOnly && $row->userVisible && $row->stepId === null) {
                return $i + 1;
            }
        }

        return 0;
    }
}
