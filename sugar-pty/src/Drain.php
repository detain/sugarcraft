<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

use SugarCraft\Pty\Contract\MasterPty;

/**
 * Bounded drain-to-EOF helper: the one honest shape of the loop the
 * README teaches as raw material (read until `''`, never until
 * `exited()` flips), so production consumers stop hand-rolling variants
 * with different budgets and different lies about why they stopped.
 *
 * The stop reason is the return value, not a guess:
 * {@see DrainOutcome::Quiet()} means the master confirmed EOF
 * (`''` — every slave closed, buffer drained); {@see DrainOutcome::Deadline()}
 * means the wall-clock budget lapsed first; {@see DrainOutcome::Capped()}
 * means the byte cap was collected first. A `null` read is "nothing this
 * instant" per the read taxonomy — quiet, not gone — so the loop keeps
 * polling until one of the three honest reasons fires.
 *
 * Unlike {@see Expect::expectEof()} (test-oriented, throws on timeout)
 * this helper never throws for a merely slow child; it reports.
 *
 * No charmbracelet upstream: original work for sugar-pty's own drain
 * case, mirroring nothing outside this package's read contract.
 */
final class Drain
{
    /** Bytes requested per read pass; matches the contract's default read window. */
    private const READ_CHUNK_BYTES = 8192;

    /**
     * Per-read poll tick. Short enough that a late EOF is noticed within
     * a tick, long enough that an idle master costs twenty wakeups per
     * second; the same 0.05 s the bare read() default carries.
     */
    private const POLL_SECONDS = 0.05;

    /** Static helper — the class is a namespace for the operation, not a value. */
    private function __construct() {}

    /**
     * Drain $master until confirmed EOF, bounded by a byte cap and a
     * wall-clock budget.
     *
     * Collected bytes land in the $bytes out-param (reset here, so a
     * reused variable cannot smuggle a previous drain's tail). The cap is
     * a hard ceiling: the final read asks for no more than what remains,
     * and a master that over-delivers anyway is sliced, so
     * `strlen($bytes) <= $capBytes` holds for every outcome. The cap is
     * checked before any further poll: a master that closed at exactly
     * the cap still reports Capped, and Quiet is reserved for an EOF
     * that arrives while the cap is unmet.
     *
     * A zero budget never polls: the deadline is already lapsed at entry,
     * so the answer is Deadline with an empty $bytes.
     *
     * @param int          $capBytes  hard ceiling on collected bytes (>= 1)
     * @param float        $budgetSec wall-clock bound on the wait (>= 0)
     * @param-out string   $bytes     everything collected before the stop
     *
     * @throws \InvalidArgumentException when $capBytes < 1 or $budgetSec < 0
     * @throws PtyException from the master itself (closed handle, read failure)
     */
    public static function untilEof(MasterPty $master, int $capBytes, float $budgetSec, string &$bytes = ''): DrainOutcome
    {
        if ($capBytes < 1) {
            throw new \InvalidArgumentException("capBytes must be >= 1, got {$capBytes}");
        }
        if ($budgetSec < 0) {
            throw new \InvalidArgumentException("budgetSec must be >= 0, got {$budgetSec}");
        }

        $bytes = '';
        $deadline = \microtime(true) + $budgetSec;

        while (true) {
            $remaining = $deadline - \microtime(true);
            if ($remaining <= 0) {
                return DrainOutcome::Deadline;
            }

            $len = \min(self::READ_CHUNK_BYTES, $capBytes - \strlen($bytes));
            $chunk = $master->read($len, \min($remaining, self::POLL_SECONDS));
            if ($chunk === null) {
                continue; // nothing this instant — quiet, not gone
            }
            if ($chunk === '') {
                return DrainOutcome::Quiet; // '' is EOF and ONLY EOF
            }

            $bytes .= $chunk;
            if (\strlen($bytes) >= $capBytes) {
                if (\strlen($bytes) > $capBytes) {
                    $bytes = \substr($bytes, 0, $capBytes);
                }

                return DrainOutcome::Capped;
            }
        }
    }
}
