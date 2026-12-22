<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * When a live map stage's progress goes to the run record.
 *
 * The whole record is rewritten each time, so a map of small steps cannot
 * write on every one. What may wait is only what a resume can redo cheaply:
 *
 * - {@see now()} for a fact another file or process already depends on (a
 *   claim, an item's outcome) and for a review-fix round, which is many agents'
 *   work: written before the caller goes on.
 * - {@see soon()} for a step's credit: written at once when the last write is
 *   {@see INTERVAL_NS} old, else owed, and paid by the next write or by the
 *   first {@see tick()} after the interval. A step settled just after another
 *   write is therefore on the record a second later, not only when the item's
 *   next step ends, which can be an hour.
 *
 * Best effort: a write that fails is ignored here, and the next one, the pause
 * or the stage's own settle writes the same state again.
 */
final class LedgerWriter
{
    private const INTERVAL_NS = 1_000_000_000;

    private ?int $writtenAt = null;

    private bool $owed = false;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param \Closure(): void $write rewrites the run record
     * @param ?\Closure(): int $clock monotonic nanoseconds
     */
    public function __construct(private readonly \Closure $write, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => hrtime(true);
    }

    public function now(): void
    {
        $this->writtenAt = ($this->clock)();
        $this->owed = false;
        try {
            ($this->write)();
        } catch (\Throwable) {
            $this->owed = true;
        }
    }

    public function soon(): void
    {
        $this->owed = true;
        $this->tick();
    }

    /** Pay an owed write once the interval has passed. */
    public function tick(): void
    {
        if ($this->owed && ($this->writtenAt === null || ($this->clock)() - $this->writtenAt >= self::INTERVAL_NS)) {
            $this->now();
        }
    }
}
