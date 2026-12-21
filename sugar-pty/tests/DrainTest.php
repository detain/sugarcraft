<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Drain;
use SugarCraft\Pty\DrainOutcome;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Tests\Support\PtyCapability;

/**
 * Bounded-drain pins for {@see Drain::untilEof()}: the three honest stop
 * reasons (Quiet = confirmed EOF, Deadline = budget lapsed, Capped = byte
 * ceiling hit) on a synthetic stream seat that always runs and on a real
 * pty seat gated on PTY capability. The read taxonomy the helper rides —
 * `''` is EOF and ONLY EOF, null is "nothing this instant" — is pinned at
 * the source in Posix/PosixMasterPtyReadTaxonomyTest.
 */
final class DrainTest extends TestCase
{
    // ---- synthetic-stream seat (always runs) ----

    public function testQuietOnEofArrival(): void
    {
        $master = new FixtureMaster('hello', [' world', '']);

        $bytes = 'smuggled-tail';
        $outcome = Drain::untilEof($master, 4096, 5.0, $bytes);

        self::assertSame(DrainOutcome::Quiet, $outcome);
        self::assertSame('hello world', $bytes, 'the out-param is reset and carries every pre-EOF chunk');
    }

    public function testDeadlineOnBudgetExpiry(): void
    {
        // Script exhausted: every read reports "nothing this instant"
        // (null, after honouring its timeout) — quiet, never gone.
        $master = new FixtureMaster('', []);

        $start = \microtime(true);
        $bytes = '';
        $outcome = Drain::untilEof($master, 4096, 0.1, $bytes);
        $elapsed = \microtime(true) - $start;

        self::assertSame(DrainOutcome::Deadline, $outcome);
        self::assertSame('', $bytes);
        self::assertGreaterThanOrEqual(0.09, $elapsed, 'the budget must actually bound the wait, not short-circuit it');
        self::assertLessThan(1.0, $elapsed, 'the loop must return promptly once the deadline lapses');
    }

    public function testZeroBudgetReportsDeadlineWithoutPolling(): void
    {
        $master = new FixtureMaster('unseen', ['']);

        $bytes = '';
        $outcome = Drain::untilEof($master, 4096, 0.0, $bytes);

        self::assertSame(DrainOutcome::Deadline, $outcome);
        self::assertSame('', $bytes, 'an already-lapsed deadline never reads the master');
    }

    public function testCappedOnCapHitWithHardCeiling(): void
    {
        // Each scripted chunk (3 bytes) is under the cap (7); the third
        // append crosses it, so the helper slices to exactly 7 and stops
        // without probing for an EOF it never needs.
        $master = new FixtureMaster('abc', ['def', 'ghi']);

        $bytes = '';
        $outcome = Drain::untilEof($master, 7, 5.0, $bytes);

        self::assertSame(DrainOutcome::Capped, $outcome);
        self::assertSame('abcdefg', $bytes, 'the cap is a hard ceiling, not a soft poll interval');
    }

    /**
     * @return array<string,array{0:int,1:float}>
     */
    public static function invalidBounds(): array
    {
        return [
            'zero cap' => [0, 1.0],
            'negative cap' => [-1, 1.0],
            'negative budget' => [10, -0.1],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidBounds')]
    public function testInvalidBoundsRefuseInsteadOfSilentlyDraining(int $capBytes, float $budgetSec): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Drain::untilEof(new FixtureMaster('', []), $capBytes, $budgetSec);
    }

    // ---- real pty seat (gated) ----

    public function testQuietOnRealPtyEof(): void
    {
        $this->requirePty();

        $pair = (new PosixPtySystem())->open();
        $master = $pair->master();
        $marker = 'drain-' . \uniqid('', true);
        try {
            $pair->slave()->spawn(['/bin/echo', $marker])->wait();

            $bytes = '';
            $outcome = Drain::untilEof($master, 65536, 5.0, $bytes);

            self::assertSame(DrainOutcome::Quiet, $outcome, "'' must arrive once every slave is closed");
            self::assertStringContainsString($marker, $bytes);
        } finally {
            $master->close();
        }
    }

    public function testDeadlineOnRealPtyBudgetExpiry(): void
    {
        $this->requirePty();

        $pair = (new PosixPtySystem())->open();
        $master = $pair->master();
        $child = null;
        try {
            $child = $pair->slave()->spawn(['/bin/sleep', '30']);

            $start = \microtime(true);
            $bytes = '';
            $outcome = Drain::untilEof($master, 65536, 0.2, $bytes);
            $elapsed = \microtime(true) - $start;

            self::assertSame(DrainOutcome::Deadline, $outcome, 'a live child holding the slave open never EOFs');
            self::assertSame('', $bytes);
            self::assertGreaterThanOrEqual(0.2, $elapsed, 'the real select arm must honour the budget');
            self::assertLessThan(2.0, $elapsed, 'the drain must stop at the deadline, not spin on');
        } finally {
            if ($child !== null && !$child->exited()) {
                $child->kill(9); // SIGKILL: sleep takes no nicer signal
                $child->wait();
            }
            $master->close();
        }
    }

    public function testCappedOnRealPtyCapHit(): void
    {
        $this->requirePty();

        $pair = (new PosixPtySystem())->open();
        $master = $pair->master();
        $child = null;
        try {
            $child = $pair->slave()->spawn(['/bin/sh', '-c', 'head -c 4096 /dev/zero']);

            $bytes = '';
            $outcome = Drain::untilEof($master, 256, 5.0, $bytes);

            self::assertSame(DrainOutcome::Capped, $outcome);
            self::assertSame(256, \strlen($bytes), 'the ceiling holds against a real master that still has 3.8 KiB queued');
        } finally {
            if ($child !== null && !$child->exited()) {
                $child->kill(9);
            }
            $master->close();
        }
    }

    private function requirePty(): void
    {
        if (!PtyCapability::ptySyscallsUsable()) {
            $this->markTestSkipped('a usable PTY (readable/writable /dev/ptmx via working FFI) is required.');
        }
    }
}
