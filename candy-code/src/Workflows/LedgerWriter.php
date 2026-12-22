<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * How the progress of a live map or parallel stage reaches the disk: before the
 * caller goes on, always, and at the cost of what is new.
 *
 * - {@see item()} for one item's row: a line in the {@see ItemJournal}, or the
 *   whole record when the journal asks for it.
 * - {@see spent()} for what the run has used, when the items are on no record.
 * - {@see now()} for anything else on the record, such as the rows a queue map
 *   is about to claim: the whole record.
 *
 * Best effort: a write that fails is owed, and paid by the next one or by the
 * first {@see tick()} after {@see INTERVAL_NS}, so a full disk is not hammered.
 */
final class LedgerWriter
{
    private const INTERVAL_NS = 1_000_000_000;

    private ?int $owedSince = null;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param \Closure(): void $write rewrites the run record, and has $journal continue it
     * @param ?\Closure(): int $clock monotonic nanoseconds
     * @param string $claim whose items {@see item()} is told of when it does not say, as for {@see ItemJournal::append()}
     */
    public function __construct(private readonly \Closure $write, private readonly ItemJournal $journal, ?\Closure $clock = null, private readonly string $claim = '')
    {
        $this->clock = $clock ?? static fn (): int => hrtime(true);
    }

    /**
     * One for the items of a map or parallel stage inside the `uses:` stage
     * this one writes for. What the journal knows of the stage before it is
     * forgotten: its lines must not be continued.
     */
    public function ofIncluded(): self
    {
        $this->journal->detach();

        return new self($this->write, $this->journal, $this->clock, ItemJournal::INCLUDED);
    }

    public function now(): void
    {
        try {
            ($this->write)();
            $this->owedSince = null;
        } catch (\Throwable) {
            $this->owedSince = ($this->clock)();
        }
    }

    /**
     * @param array<string, mixed> $row the item's ledger row, already in the ledger the record is written from
     * @param array{dispatched: int, tokens: int, cost: float} $spent the run's agent count and spend so far
     * @param string $claim as for {@see ItemJournal::append()}
     */
    public function item(int $index, array $row, array $spent, string $claim = ''): void
    {
        if ($this->owedSince !== null || !$this->journal->append($index, $row, $spent, $claim === '' ? $this->claim : $claim)) {
            $this->now();
        }
    }

    /** @param array{dispatched: int, tokens: int, cost: float} $spent the run's agent count and spend so far */
    public function spent(array $spent): void
    {
        if ($this->owedSince !== null || !$this->journal->spent($spent)) {
            $this->now();
        }
    }

    /** Pay an owed write once the interval has passed. */
    public function tick(): void
    {
        if ($this->owedSince !== null && ($this->clock)() - $this->owedSince >= self::INTERVAL_NS) {
            $this->now();
        }
    }
}
