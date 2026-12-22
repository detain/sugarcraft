<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Role;
use SugarCraft\Code\Skills\SkillMentions;
use SugarCraft\Code\ToolResult;

/**
 * The one grouping law for transcript activity: which rows fold into a
 * `▸ 💭 3 thoughts, 🔧 5 tool calls (Bash ×3, Read ×2)` summary row.
 *
 * Three callers must agree on it — the transcript painter
 * ({@see Renderer}), Chat's `Ctrl+O` (the newest group is its target) and
 * the shell's row walk / `Ctrl+F` cursor (a folded group is one unit) — so
 * the law lives here, once, as pure functions of the history. Grouping is a
 * view concern only: history, persistence and the provider wire never see it.
 *
 * A run is a maximal sequence of consecutive PAINTED rows
 * ({@see StepNarration::paintedRows()}) where each row is a tool-result row,
 * a running placeholder, or a thought-only assistant turn. Everything else
 * ends it — user rows, steers, error turns, notices, background-delivery
 * rows, compaction boundaries, compressed-section markers, a question the
 * user answered ({@see AnsweredQuestion}) and the model's prose. That includes the prose it writes between tool calls (a turn's step
 * narration, settled or still live): it is always painted in full and never
 * folded, so it splits the run around it. A turn with a thought AND prose
 * keeps its thought inline with its prose.
 *
 * `expandToolOutput` (Alt+O, "verbose") turns grouping off entirely, so the
 * one existing switch is also the opt-out.
 */
final class ActivityRuns
{
    /** Prefix of every group's expansion key, collapsed by default. */
    public const KEY_PREFIX = 'group.';

    private function __construct()
    {
    }

    /**
     * The grouped runs the screen shows right now: none while verbose output
     * is on, otherwise {@see runs()}.
     *
     * @param array<int, Message> $history       keyed by history index
     * @param list<int>           $sectionStarts history indices a compressed-section marker opens at
     *
     * @return list<ActivityRun>
     */
    public static function forDisplay(array $history, array $sectionStarts = []): array
    {
        if (UiSettings::bool('expandToolOutput')) {
            return [];
        }

        return self::runs($history, $sectionStarts);
    }

    /**
     * Every run of at least two settled items ({@see ActivityRun::grouped()}).
     * Rows the person does not read (hidden harness rows, see
     * {@see StepNarration::paintedRows()}) are skipped — they neither join nor
     * break a run, because the reader never sees them between two members.
     *
     * @param array<int, Message> $history       keyed by history index
     * @param list<int>           $sectionStarts history indices a compressed-section marker opens at
     *
     * @return list<ActivityRun>
     */
    public static function runs(array $history, array $sectionStarts = []): array
    {
        sort($sectionStarts);
        $runs = [];
        $current = [];
        $previous = null;

        foreach (StepNarration::paintedRows($history) as $index => $msg) {
            // A section marker painted above this row separates it from the
            // row before, whichever hidden row the section actually opens at.
            foreach ($sectionStarts as $start) {
                if ($start <= $index && ($previous === null || $start > $previous)) {
                    $current = self::closeRun($current, $history, $runs);

                    break;
                }
            }
            $previous = $index;

            if (!self::isMember($msg)) {
                $current = self::closeRun($current, $history, $runs);

                continue;
            }
            $current[] = $index;
        }
        self::closeRun($current, $history, $runs);

        return $runs;
    }

    /**
     * Index every member row of $runs to its run, for the per-row lookups
     * the painter and the walk make.
     *
     * @param list<ActivityRun> $runs
     *
     * @return array<int, ActivityRun>
     */
    public static function byMember(array $runs): array
    {
        $map = [];
        foreach ($runs as $run) {
            foreach ($run->members as $index) {
                $map[$index] = $run;
            }
        }

        return $map;
    }

    /**
     * The grouped run holding the newest tool-result row of $history — what
     * `Ctrl+O` opens first — or null when that row is not folded.
     *
     * @param array<int, Message> $history
     * @param list<ActivityRun>   $runs    as {@see forDisplay()} returned them for $history
     */
    public static function newestResultRun(array $history, array $runs): ?ActivityRun
    {
        if ($runs === []) {
            return null;
        }
        $newest = null;
        foreach ($history as $index => $msg) {
            if ($msg instanceof Message && $msg->toolResults !== []) {
                $newest = $index;
            }
        }

        return $newest === null ? null : (self::byMember($runs)[$newest] ?? null);
    }

    /**
     * `Ctrl+O`'s ids when the newest result row sits in a COLLAPSED group:
     * the group key, plus the in-flight thought when one is being written
     * (it is painted after history and never folds). Null when the newest
     * row is not folded — the caller keeps its per-row behavior.
     *
     * @return list<string>|null
     */
    public static function ctrlOTargets(Chat $chat): ?array
    {
        $run = self::newestResultRun($chat->history, self::forChat($chat));
        if ($run === null || $chat->isToolOutputExpanded($run->key)) {
            return null;
        }

        $live = $chat->latestThoughtKey();

        return $live === Renderer::THOUGHT_LIVE_KEY ? [$run->key, $live] : [$run->key];
    }

    /**
     * {@see forDisplay()} over a chat's own transcript, with the
     * compressed-section breaks its ledger implies — the form Chat and the
     * shell's walk read, so they fold exactly what the painter folds.
     *
     * @return list<ActivityRun>
     */
    public static function forChat(Chat $chat): array
    {
        $ledger = $chat->contextLedgerView();

        return self::forDisplay(
            $chat->history,
            $ledger === null ? [] : array_keys(Renderer::compressedSectionStarts($chat->history, $ledger)),
        );
    }

    /** Whether $msg can sit inside a run (see the class docblock). */
    public static function isMember(Message $msg): bool
    {
        if (Chat::isCompactionBoundary($msg)) {
            return false;
        }
        if ($msg->toolResults !== []) {
            foreach ($msg->toolResults as $result) {
                if (AnsweredQuestion::isOne($result)) {
                    return false;
                }
            }

            return true;
        }
        if ($msg->pendingToolCallId !== null) {
            return true;
        }

        return $msg->role === Role::Assistant
            && !$msg->error
            && !$msg->uiOnly
            && trim($msg->content) === ''
            && self::hasThought($msg);
    }

    /**
     * The expansion key of a member row's first painted line: its thought
     * (painted above the call) when it has one, else its first call id.
     */
    public static function memberKey(Message $msg): string
    {
        if (self::hasThought($msg)) {
            return Renderer::messageThoughtKey($msg);
        }
        if ($msg->pendingToolCallId !== null) {
            return $msg->pendingToolCallId;
        }
        $first = $msg->toolResults[0] ?? null;

        return $first instanceof ToolResult ? ($first->id ?? $first->name) : '';
    }

    private static function hasThought(Message $msg): bool
    {
        return $msg->reasoning !== null && trim($msg->reasoning) !== '';
    }

    /**
     * Turn the open member list into a run (kept only when grouped) and
     * start a fresh one.
     *
     * @param list<int>           $members
     * @param array<int, Message> $history
     * @param list<ActivityRun>   $runs
     *
     * @return list<int>
     */
    private static function closeRun(array $members, array $history, array &$runs): array
    {
        if ($members === []) {
            return [];
        }

        $running = [];
        $thoughts = 0;
        $calls = 0;
        $errors = 0;
        $stopped = 0;
        $tools = [];
        foreach ($members as $index) {
            $msg = $history[$index];
            if (self::hasThought($msg)) {
                $thoughts++;
            }
            if ($msg->pendingToolCallId !== null && $msg->toolResults === []) {
                $running[] = $index;

                continue;
            }
            foreach ($msg->toolResults as $result) {
                if (!$result instanceof ToolResult) {
                    continue;
                }
                $calls++;
                $never = Chat::isDeniedResult($result)
                    || Chat::isInterruptedResult($result)
                    || $result->error === \SugarCraft\Code\Backend\TurnInbox::SKIPPED;
                if ($never) {
                    $stopped++;
                } elseif ($result->isError()) {
                    $errors++;
                }
                $skill = SkillMentions::invokedSkillName($result);
                $name = $skill === null ? $result->name : \SugarCraft\Code\Lang::t('tui.skills.row_label') . ' ' . $skill;
                $tools[$name] = ($tools[$name] ?? 0) + 1;
            }
        }

        $run = new ActivityRun(
            self::KEY_PREFIX . self::memberKey($history[$members[0]]),
            $members,
            $running,
            $thoughts,
            $calls,
            $errors,
            $stopped,
            $tools,
        );
        if ($run->grouped()) {
            $runs[] = $run;
        }

        return [];
    }
}
