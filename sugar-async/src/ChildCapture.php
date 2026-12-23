<?php

declare(strict_types=1);

namespace SugarCraft\Async;

/**
 * The per-slot byte ledger shared by the select arm, the Windows poll arm and
 * the loop-driven {@see ChildRun::launch()}: keeps the HEAD of each retained
 * slot up to a ceiling, counts what the ceiling refused, and offers every
 * chunk to the live feed before any of that.
 *
 * Not a result type: {@see result()} is the only thing a caller reads.
 *
 * @internal  Library plumbing — not part of the public API (dated 2026-12-23, sa-S31):
 *            the ledger is built only by ChildPump and ChildRunLaunch; a consumer
 *            reads the ChildResult, never this.
 */
final class ChildCapture
{
    /** @var array<int|string, string> */
    private array $buffers = [];

    /** @var array<int|string, int> */
    private array $dropped = [];

    /** A live feed that threw into a sink is not offered another chunk. */
    private bool $feedClosed = false;

    /**
     * @param list<int|string> $slots every slot the pump reads
     * @param list<int|string> $discard slots drained but never retained
     * @param null|\Closure(int|string, string): void $onChunk  live feed, offered
     *        every chunk of every slot (retained or discarded), before retention
     * @param null|\Closure(\Throwable): void $onFeedFailure  what the live feed threw,
     *        for the one pump whose caller cannot take a throw: the loop-driven launch,
     *        whose caller is a loop callback. Null, as the blocking pump has it, lets the
     *        throw reach its caller, which already kills and reaps around the pump.
     */
    public function __construct(
        array $slots,
        array $discard,
        private readonly int $maxBytes,
        private readonly ?\Closure $onChunk = null,
        private readonly ?\Closure $onFeedFailure = null,
    ) {
        foreach ($slots as $slot) {
            if (!in_array($slot, $discard, true)) {
                $this->buffers[$slot] = '';
                $this->dropped[$slot] = 0;
            }
        }
    }

    /**
     * The one choke every read chunk passes, on every arm of every pump. A live feed
     * that throws must not escape it onto its caller's stack: on the loop-driven launch
     * that stack is a loop callback, and a throw out of it strands the child, its timers
     * and its promise. There the sink takes the throwable and the feed closes; without a
     * sink the throw travels on to the caller, which is what the blocking pump's
     * kill-and-reap wrapper waits for.
     */
    public function offer(int|string $slot, string $chunk): void
    {
        if ($this->feedClosed) {
            return;
        }

        if ($this->onChunk !== null) {
            try {
                ($this->onChunk)($slot, $chunk);
            } catch (\Throwable $e) {
                if ($this->onFeedFailure === null) {
                    throw $e;
                }
                // Closed before it reports: the sink ends the run, and a second chunk
                // must not reach a handler while that end is on the way.
                $this->feedClosed = true;
                ($this->onFeedFailure)($e);

                return;
            }
        }

        if (!isset($this->buffers[$slot])) {
            return;
        }

        $room = $this->maxBytes - strlen($this->buffers[$slot]);
        if ($room > 0) {
            $this->buffers[$slot] .= substr($chunk, 0, $room);
        }
        $this->dropped[$slot] += strlen($chunk) - max(0, min($room, strlen($chunk)));
    }

    /**
     * Records that bytes were left unread on $slot. The count is a floor, not a
     * measurement: one byte, so {@see DrainResult::truncated()} reports the loss
     * without claiming to know its size. A discarded slot is never retained, so
     * it has no count to raise and nothing to report.
     */
    public function unread(int|string $slot): void
    {
        if (isset($this->dropped[$slot])) {
            $this->dropped[$slot]++;
        }
    }

    /** Whether any retained slot has reached the ceiling. */
    public function anyFull(): bool
    {
        foreach ($this->buffers as $kept) {
            if (strlen($kept) >= $this->maxBytes) {
                return true;
            }
        }

        return false;
    }

    public function result(string $reason, bool $abandonedAfterExit = false): DrainResult
    {
        return new DrainResult($this->buffers, $this->dropped, $reason, $abandonedAfterExit);
    }
}
