<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Support;

use SugarCraft\AnsiParser\Parser\CsiHandler;
use SugarCraft\AnsiParser\Parser\GridAwareCsiHandler;

/**
 * A recording {@see CsiHandler} test double that ships in `src/` so any
 * consumer can autoload it (finding sugar-ansi-parser-006) — the house
 * published-shape precedent is sugar-testing, which ships `ProgramSimulator`
 * and friends under its own `src/` for exactly this reason.
 *
 * Every public call logs a row under the shared row-vocabulary contract
 * owned by {@see \SugarCraft\AnsiParser\Parser\DebugHandler}:
 * `['type' => method, 'detail' => payload]`, so a consumer that already
 * speaks that log learns ONE shape, not two. Query methods
 * (`gridRows`/`gridCols`) are recorded too: this is a spy, and "which
 * geometry did the adapter fall back to" is part of the observable truth.
 *
 * Being `final implements GridAwareCsiHandler` is the acceptance story:
 * interface growth breaks this class AT COMPILE TIME, which is precisely how the
 * hand-rolled anonymous doubles used to drift silently — a consumer double
 * that never learned a new interface method simply returned its default
 * while tests stayed green.
 *
 * Bounded by default: the log keeps the MOST RECENT rows as a ring, dropping
 * the oldest in batches (the recent tail is what an overrun diagnostic wants)
 * and counting every evicted row in the public `$dropped` counter — cap drops
 * are signalable, the same law `stringOverflowed()` serves on the parser.
 * Eviction is batched on purpose, mirroring
 * {@see \SugarCraft\AnsiParser\Parser\DebugHandler::push()}: between drops the
 * log may transiently hold up to `maxRows + min(EVICT_GRACE_ROWS, maxRows)`
 * rows, because trimming exactly one row per append would reindex the whole
 * list on every append — quadratic under a hostile feed (finding
 * sugar-ansi-parser-017). The residency ceiling is that sum, not `maxRows`
 * alone. Pass `maxRows: null` to opt back into the explicit unbounded shape
 * for a finite fixture.
 *
 * Lib-original — charmbracelet ships no recording handler; upstream tests
 * hand-roll per-case function fields.
 */
final class RecordingCsiHandler implements GridAwareCsiHandler
{
    /** Retention ceiling vterm's ring docs; the recommended `maxRows:` value. */
    public const MAX_ROWS = 100_000;

    /**
     * Headroom evicted in one splice (vterm's batch size, the same shape as
     * {@see \SugarCraft\AnsiParser\Parser\DebugHandler::EVICT_GRACE_ROWS}).
     * A configured smaller cap scales the grace down to the cap itself, so
     * the ring transient never exceeds 2x its retention target.
     */
    public const EVICT_GRACE_ROWS = 4096;

    /** @var list<array{type: string, detail: mixed}> */
    public array $log = [];

    /** Rows discarded by the `$maxRows` cap since the last {@see resetLog()}; 0 while unbounded. */
    public int $dropped = 0;

    /**
     * @param int|null $maxRows null opts back into the explicit unbounded
     *                          shape (finite fixtures only); any positive
     *                          value installs the batched ring, and the
     *                          default is {@see self::MAX_ROWS} — bounded
     *                          posture (sugar-ansi-parser-STEP-19)
     */
    public function __construct(
        private readonly int $rows = 25,
        private readonly int $cols = 80,
        private readonly ?int $maxRows = self::MAX_ROWS,
    ) {
    }

    /**
     * Read-only door on the log (finding 033): the array crosses by value,
     * so mutating the returned list never mutates the sink. The public
     * `$log` prop stays for back-compat. Row shape and filter predicate
     * follow the shared contract owned by
     * {@see \SugarCraft\AnsiParser\Parser\DebugHandler::log()}.
     *
     * @return list<array{type: string, detail: mixed}>
     */
    public function log(): array
    {
        return $this->log;
    }

    /** Read-only door on the eviction counter; see {@see self::$dropped}. */
    public function dropped(): int
    {
        return $this->dropped;
    }

    /**
     * Snapshot-style rows: `filter('cuu')` returns the matching subset, the
     * same helper vocabulary as {@see \SugarCraft\AnsiParser\Parser\DebugHandler::filter()}.
     *
     * @return list<array{type: string, detail: mixed}>
     */
    public function filter(string $type): array
    {
        return array_values(array_filter($this->log, static fn ($e) => $e['type'] === $type));
    }

    /** Empties the log and the drop counter (not the grid geometry). */
    public function resetLog(): void
    {
        $this->log = [];
        $this->dropped = 0;
    }

    public function printable(string $rune): void
    {
        $this->record('printable', $rune);
    }

    public function cuu(int $count): void
    {
        $this->record('cuu', $count);
    }

    public function cud(int $count): void
    {
        $this->record('cud', $count);
    }

    public function cuf(int $count): void
    {
        $this->record('cuf', $count);
    }

    public function cub(int $count): void
    {
        $this->record('cub', $count);
    }

    public function cup(int $row, int $col): void
    {
        $this->record('cup', ['row' => $row, 'col' => $col]);
    }

    public function hvp(int $row, int $col): void
    {
        $this->record('hvp', ['row' => $row, 'col' => $col]);
    }

    /**
     * @param list<int> $params
     */
    public function sgr(array $params): void
    {
        $this->record('sgr', $params);
    }

    public function ed(int $mode): void
    {
        $this->record('ed', $mode);
    }

    public function el(int $mode): void
    {
        $this->record('el', $mode);
    }

    public function decset(int $mode, int $prefix): void
    {
        $this->record('decset', ['mode' => $mode, 'prefix' => $prefix]);
    }

    public function decrst(int $mode, int $prefix): void
    {
        $this->record('decrst', ['mode' => $mode, 'prefix' => $prefix]);
    }

    public function decstbm(int $top, int $bottom): void
    {
        $this->record('decstbm', ['top' => $top, 'bottom' => $bottom]);
    }

    public function tbc(int $mode): void
    {
        $this->record('tbc', $mode);
    }

    public function cht(int $count = 1): void
    {
        $this->record('cht', $count);
    }

    public function cbt(int $count = 1): void
    {
        $this->record('cbt', $count);
    }

    public function cr(): void
    {
        $this->record('cr');
    }

    public function lf(): void
    {
        $this->record('lf');
    }

    public function su(int $count = 1): void
    {
        $this->record('su', $count);
    }

    public function sd(int $count = 1): void
    {
        $this->record('sd', $count);
    }

    public function il(int $count = 1): void
    {
        $this->record('il', $count);
    }

    public function dl(int $count = 1): void
    {
        $this->record('dl', $count);
    }

    public function ich(int $count = 1): void
    {
        $this->record('ich', $count);
    }

    public function dch(int $count = 1): void
    {
        $this->record('dch', $count);
    }

    public function rep(int $count = 1): void
    {
        $this->record('rep', $count);
    }

    public function scosc(): void
    {
        $this->record('scosc');
    }

    public function scorc(): void
    {
        $this->record('scorc');
    }

    public function gridRows(): int
    {
        $this->record('gridRows');

        return $this->rows;
    }

    public function gridCols(): int
    {
        $this->record('gridCols');

        return $this->cols;
    }

    /**
     * Append one row, evicting the oldest batch when the ring runs past its
     * transient ceiling (DebugHandler's batched shape; finding 017).
     *
     * @param mixed $detail
     */
    private function record(string $type, mixed $detail = null): void
    {
        $this->log[] = ['type' => $type, 'detail' => $detail];
        $cap = $this->maxRows;
        if ($cap === null) {
            return;
        }
        $ceiling = $cap + min(self::EVICT_GRACE_ROWS, $cap);
        if (\count($this->log) > $ceiling) {
            $surplus = \count($this->log) - $cap;
            array_splice($this->log, 0, $surplus);
            $this->dropped += $surplus;
        }
    }
}
