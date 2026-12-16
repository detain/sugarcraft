<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context\Pruning;

use SugarCraft\Code\Context\TurnContextBlock;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Messages\UserMessage;

/**
 * Caps how many turns the request sends, counted in user turns rather than
 * messages (`history.maxUserTurns`, 0 = no cap). Mirrors OpenClaw's
 * `limitHistoryTurns` (src/agents/embedded-agent-runner/history.ts).
 *
 * BATCH EVICTION, and why. The history is allowed to grow to
 * `ceil(limit * 1.5)` user turns before anything is dropped; then the oldest
 * turns are evicted in one batch so the history lands back at `limit`. The cut
 * point the batch leaves behind then stays where it is for every turn until the
 * history reaches the threshold again. A trim on every turn would move the cut
 * one turn forward each request, so the provider's cached prompt prefix would
 * change on every request. With batches it changes once per batch, and the
 * bytes between two batches are the bytes the previous request sent.
 *
 * The cut is a pure function of the turn count, so no state is kept between
 * requests: {@see dropCount()} gives the same answer for the same count.
 *
 * WHAT IS NEVER CUT. A turn is one real user prompt and every row up to the
 * next turn start, so a tool call is never separated from its result and the
 * active turn (the last one) is always kept. Rows before the first turn start
 * are the session prelude and are kept. A conversation summary
 * ({@see CompressionBlock::isSummaryRow()}) stands in for rows already gone, so
 * it is pinned: it starts a unit of its own but is never dropped and does not
 * count as a turn. A `<turn-context>` row belongs to the turn it follows and is
 * not a turn start.
 *
 * The rows passed in are never modified: this is a projection, and the stored
 * transcript keeps every turn.
 */
final class HistoryTurnLimiter
{
    private function __construct(public readonly int $maxUserTurns)
    {
    }

    /**
     * @param int $maxUserTurns 0 for no cap, otherwise the number of user turns kept
     *
     * @throws \InvalidArgumentException when negative
     */
    public static function new(int $maxUserTurns = 0): self
    {
        if ($maxUserTurns < 0) {
            throw new \InvalidArgumentException(sprintf('maxUserTurns must be 0 (no cap) or more; got %d.', $maxUserTurns));
        }

        return new self($maxUserTurns);
    }

    /** Whether a cap is in force at all. */
    public function enabled(): bool
    {
        return $this->maxUserTurns > 0;
    }

    /**
     * The most turns the history may hold before a batch is evicted:
     * `ceil(limit * 1.5)`, in integer arithmetic.
     */
    public function threshold(): int
    {
        return intdiv(3 * $this->maxUserTurns + 1, 2);
    }

    /**
     * How many of the oldest turns the request leaves out, given that the
     * conversation holds $turns user turns.
     *
     * Zero until the count passes {@see threshold()}. After that the cut
     * happens in batches: each batch is as large as the room the cap leaves
     * between the threshold and the limit, so every cut lands the history at
     * exactly `limit` turns and the cut then holds until the count has grown by
     * one batch. The result is always a whole multiple of that batch.
     */
    public function dropCount(int $turns): int
    {
        $threshold = $this->threshold();
        if (!$this->enabled() || $turns <= $threshold) {
            return 0;
        }

        $batch = $threshold + 1 - $this->maxUserTurns;

        return $batch * (intdiv($turns - $threshold - 1, $batch) + 1);
    }

    /**
     * The rows the request sends: $messages with its oldest whole turns
     * removed once the count passes the threshold. Returns $messages
     * re-indexed as a list, the same object contents, when nothing is cut.
     *
     * @param list<TypedMessage>|array<array-key, TypedMessage> $messages
     * @return list<TypedMessage>
     */
    public function project(array $messages): array
    {
        $messages = array_values($messages);
        if (!$this->enabled()) {
            return $messages;
        }

        // Unit starts: every real prompt and every pinned summary. Index 0 of
        // $units is the first start; rows before it are the prelude.
        $units = [];
        foreach ($messages as $index => $message) {
            if (!$message instanceof UserMessage || TurnContextBlock::isTurnContext($message)) {
                continue;
            }
            $units[] = ['index' => $index, 'turn' => !CompressionBlock::isSummaryRow($message)];
        }

        $turnUnits = [];
        foreach ($units as $position => $unit) {
            if ($unit['turn']) {
                $turnUnits[] = $position;
            }
        }

        $drop = $this->dropCount(count($turnUnits));
        if ($drop === 0) {
            return $messages;
        }

        $gone = [];
        for ($i = 0; $i < $drop; $i++) {
            $position = $turnUnits[$i];
            $end = $units[$position + 1]['index'] ?? count($messages);
            for ($row = $units[$position]['index']; $row < $end; $row++) {
                $gone[$row] = true;
            }
        }

        $kept = [];
        foreach ($messages as $index => $message) {
            if (!isset($gone[$index])) {
                $kept[] = $message;
            }
        }

        return $kept;
    }
}
