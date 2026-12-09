<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Diff\Myers;

/**
 * The backtrack reads the previous pass's frontier snapshot twice: once for
 * the tie-break comparison, once for the entry point. On a well-formed trace
 * every read is in range by construction (parity plus the boundary
 * short-circuits), but a corrupt snapshot must fail LOUD — an undefined key
 * comparison would silently steer the walk onto the wrong diagonal, and a
 * stored x beyond the grid (a "future write" that the forward pass could
 * never have produced) would reconstruct a path that does not exist.
 *
 * These cases inject each violation class directly, which is the only way to
 * reach the guards: the public walk can never generate them.
 */
final class MyersTraceIntegrityTest extends TestCase
{
    private const K_EQUAL = "\x00";
    private const K_DELETE = "\x01";

    /** @param list<array<int,int>> $trace */
    private function backtrack(int $d, int $n, int $m, array $trace): string
    {
        $method = new ReflectionMethod(Myers::class, 'backtrack');

        return $method->invoke(null, $d, $n, $m, $trace);
    }

    public function testAMissingDiagonalAtTheEntryReadIsRefused(): void
    {
        // d=1, k=+1 hits the $k === $d boundary, so the entry read is
        // diagonal 0 — absent from the snapshot entirely.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('frontier snapshot is missing diagonal 0');

        $this->backtrack(1, 1, 0, [[]]);
    }

    public function testAMissingDiagonalAtTheTieBreakReadIsRefused(): void
    {
        // d=2, start (3,2) -> k=1 is interior: the tie comparison reads
        // diagonals 0 and 2. The snapshot carries 0 (a live value) but not 2,
        // so the guard fires on the tie-read leg, not just the entry-read leg.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('frontier snapshot is missing diagonal 2');

        $this->backtrack(2, 3, 2, [[0 => 0], [0 => 0]]);
    }

    public function testAFutureWriteBeyondTheOldSideIsRefused(): void
    {
        // Diagonal 0 with x = 5 cannot exist for a 1-row old side: the snake
        // loop caps every stored x at n. This is the out-of-range VALUE class
        // the key-presence check alone would let through.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('diagonal 0 holds an impossible x (5)');

        $this->backtrack(1, 1, 0, [[0 => 5]]);
    }

    public function testAFutureWriteWithNegativeYIsRefused(): void
    {
        // x = 0 on diagonal +2 means y = -2: below the grid. A forward pass
        // only ever stores y >= 0 (x starts at 0 and k <= the snake start),
        // so this too can only come from a corrupt snapshot.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('diagonal 2 holds an impossible y (-2)');

        $this->backtrack(2, 3, 2, [[0 => 0], [0 => 0, 2 => 0]]);
    }

    /** @param array<int,string> $aKeys @param array<int,string> $bKeys @return array{0:int,1:list<array<int,int>>} */
    private function frontiers(array $aKeys, array $bKeys): array
    {
        $method = new ReflectionMethod(Myers::class, 'frontiers');

        return $method->invoke(null, $aKeys, $bKeys, count($aKeys), count($bKeys));
    }

    public function testAWellFormedMinimalTraceStillReconstructsAfterTheGuards(): void
    {
        // Positive control for the same shape leg one corrupts: the REAL
        // snapshot frontiers() records for one delete -> reconstruction
        // succeeds, proving the guards police only violations.
        [$d, $trace] = $this->frontiers(['a'], []);

        $this->assertSame(self::K_DELETE, $this->backtrack($d, 1, 0, $trace));
    }

    public function testGuardsDoNotFireOnInteriorTieBreaksOfValidTraces(): void
    {
        // ["a","b"] vs ["b","a"]: d=2 completion sits at k=0, so the last
        // backtrack step reads BOTH interior neighbors of the tie comparison.
        // Driving the genuine trace (not a hand-typed one) keeps the control
        // honest against any change to what frontiers() records.
        [$d, $trace] = $this->frontiers(['a', 'b'], ['b', 'a']);

        $this->assertSame(2, $d);
        $this->assertSame(self::K_DELETE . self::K_EQUAL . "\x02", $this->backtrack($d, 2, 2, $trace));
    }
}
