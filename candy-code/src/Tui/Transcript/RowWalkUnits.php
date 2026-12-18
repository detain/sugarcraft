<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\ToolResult;

/**
 * The transcript's expandable row units, newest first — the list the shell's
 * `Ctrl+O` burst and `Ctrl+F` row cursor walk.
 *
 * One unit per history message carrying a settled thought, a running
 * placeholder, or tool results. The keys are the same ones `Chat::$expanded`
 * is keyed by ({@see Renderer::messageThoughtKey()} and Chat's
 * `latestToolResultIds()` — the identical `$result->id ?? $result->name`
 * ladder), so the click zones, Chat's own `Ctrl+O` and this walk drive ONE
 * expansion state.
 *
 * An activity group ({@see ActivityRuns}) is a unit of its own, ahead of its
 * members: folded, it stands for every settled member (only its
 * still-running calls stay separate units, as they stay painted); open, its
 * members follow it, so a `Ctrl+O` burst walks into the group before it
 * reaches the older one.
 *
 * The walk covers only the rows the transcript paints — a settled narration
 * hidden behind its step's tool row is skipped, and a painted narration
 * carries no thought unit, exactly as {@see StepNarration} rules the paint.
 * It reads those rows in full, and the shell asks on every frame a row cursor
 * is settled, so its recent answers are kept while their inputs hold: the
 * history's messages (compared by identity, a cheap C loop, as
 * {@see Renderer}'s history plan does — {@see StepNarration::paintedRows()}
 * reads only those same rows, so the memo key stays sound), the expansion
 * map, the ledger's active compression blocks and the `expandToolOutput`
 * setting. The section starts are a pure function of the history and those
 * blocks, so the kept answer compares the blocks — a list of a handful of
 * objects — instead of recomputing the very history scan they are made from.
 * Those are everything the grouping law and the expansion test read; a
 * {@see Message} is immutable, so a row that changes is a new object and
 * misses the memo.
 */
final class RowWalkUnits
{
    /** Walks {@see $kept} keeps: a few tabs' worth, so switching between them does not walk again. */
    private const KEPT_MAX = 4;

    /**
     * The last walks and the inputs each was made from, oldest first. More
     * than one, so two sessions asked in turn (tabs switched back and forth
     * on a settled cursor) each keep theirs.
     *
     * @var list<array{history: array<int, Message>, expanded: array<string, bool>, ranges: list<\SugarCraft\Code\Context\Pruning\CompressionBlock>, expand: bool, units: list<list<string>>}>
     */
    private static array $kept = [];

    /** @var (\Closure(): void)|null fired once per walk that reads the history */
    private static ?\Closure $walkObserver = null;

    private function __construct()
    {
    }

    /**
     * @return list<list<string>>
     */
    public static function of(Chat $chat): array
    {
        $history = $chat->history;
        $expanded = $chat->expanded();
        $ledger = $chat->contextLedgerView();
        $ranges = $ledger === null ? [] : $ledger->activeRangeBlocks();
        $expand = Renderer::toolOutputExpandedByDefault();

        foreach (self::$kept as $kept) {
            if ($kept['expand'] === $expand && $kept['expanded'] === $expanded
                && $kept['history'] === $history && $kept['ranges'] === $ranges) {
                return $kept['units'];
            }
        }

        $sectionStarts = $ranges === [] ? [] : array_keys(Renderer::compressedSectionStarts($history, $ledger));
        $units = self::walk($chat, $history, $sectionStarts);
        self::$kept[] = [
            'history' => $history,
            'expanded' => $expanded,
            'ranges' => $ranges,
            'expand' => $expand,
            'units' => $units,
        ];
        if (\count(self::$kept) > self::KEPT_MAX) {
            array_shift(self::$kept);
        }

        return $units;
    }

    /**
     * Test seam: arm (or disarm with null) an observer fired once per walk
     * that actually reads the history — a memo hit fires nothing. Tests only.
     */
    public static function observeWalksForTesting(?\Closure $observer): void
    {
        self::$walkObserver = $observer;
    }

    /** Drop the kept walk, so the next {@see of()} reads the history. Tests only. */
    public static function forgetForTesting(): void
    {
        self::$kept = [];
    }

    /**
     * @param array<int, Message> $history
     * @param list<int>           $sectionStarts
     *
     * @return list<list<string>>
     */
    private static function walk(Chat $chat, array $history, array $sectionStarts): array
    {
        $observer = self::$walkObserver;
        if ($observer !== null) {
            $observer();
        }

        $units = [];
        $runOf = ActivityRuns::byMember(ActivityRuns::forDisplay($history, $sectionStarts));
        $seen = [];

        // Only the rows the transcript paints: a hidden narration's thought
        // is already folded on its step's tool row.
        foreach (array_reverse(StepNarration::paintedRows($history), true) as $index => $message) {
            $run = $runOf[$index] ?? null;
            if ($run !== null) {
                if (!isset($seen[$run->key])) {
                    $seen[$run->key] = true;
                    $units[] = [$run->key];
                }
                if (!$chat->isToolOutputExpanded($run->key)) {
                    if (\in_array($index, $run->running, true)) {
                        $units[] = [(string) $message->pendingToolCallId];
                    }

                    continue;
                }
            }
            $keys = [];
            // A narration is painted without its thought (see StepNarration).
            if ($message->reasoning !== null && trim($message->reasoning) !== '' && !StepNarration::isSettled($message)) {
                $keys[] = Renderer::messageThoughtKey($message);
            }
            if ($message->pendingToolCallId !== null) {
                $keys[] = $message->pendingToolCallId;
            }
            foreach ($message->toolResults as $result) {
                if ($result instanceof ToolResult) {
                    $keys[] = $result->id ?? $result->name;
                }
            }
            if ($keys !== []) {
                $units[] = $keys;
            }
        }

        return $units;
    }
}
