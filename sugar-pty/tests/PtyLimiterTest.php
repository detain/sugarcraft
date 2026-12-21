<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Contract\PtyPair;
use SugarCraft\Pty\Contract\PtySystem;
use SugarCraft\Pty\Exception\LimiterExhaustedException;
use SugarCraft\Pty\Exception\UnsupportedPlatformException;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\PtyException;
use SugarCraft\Pty\PtyLimiter;

/**
 * Structural + behavioural tests for {@see PtyLimiter}. The exhaustion /
 * validation paths run unconditionally with a fake PtySystem; the
 * real-PTY round-trip skips cleanly on FFI-less / sandboxed CI.
 */
final class PtyLimiterTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    public function testConstructorRejectsNonPositiveMaxSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PtyLimiter(maxSize: 0);
    }

    public function testConstructorRejectsNegativeMaxSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PtyLimiter(maxSize: -1);
    }

    public function testDefaultsToPosixPtySystemWhenSystemOmitted(): void
    {
        $pool = new PtyLimiter();
        $this->assertSame(PtyLimiter::DEFAULT_MAX_SIZE, $pool->maxSize);
        $this->assertSame(0, $pool->inFlight());
        $this->assertSame(PtyLimiter::DEFAULT_MAX_SIZE, $pool->available());
        $this->assertSame(0, $pool->totalAcquired());
    }

    /**
     * m13 (docs-reviews-1104, S36): a null `$system` must resolve through
     * `PtySystemFactory::new()` — the platform default, env selection and
     * refusal semantics included. Before the fix the constructor hard-wired
     * `new PosixPtySystem()`: dead on arrival on Windows and deaf to
     * `SUGARCRAFT_PTY_BACKEND`.
     */
    public function testNullSystemResolvesThroughTheFactoryPlatformDefault(): void
    {
        $system = (new \ReflectionProperty(PtyLimiter::class, 'system'))
            ->getValue(new PtyLimiter());

        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertInstanceOf(\SugarCraft\Pty\Windows\ConPtySystem::class, $system);

            return;
        }

        $this->assertInstanceOf(PosixPtySystem::class, $system);
    }

    public function testNullSystemHonoursBackendSelectionEnv(): void
    {
        \putenv('SUGARCRAFT_PTY_BACKEND=junk-value');
        try {
            new PtyLimiter();
            $this->fail('null $system must route through PtySystemFactory, which rejects unknown SUGARCRAFT_PTY_BACKEND values');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('SUGARCRAFT_PTY_BACKEND', $e->getMessage());
        } finally {
            \putenv('SUGARCRAFT_PTY_BACKEND');
        }
    }

    public function testNullSystemAppliesConptyRefusalOnPosixHosts(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('conpty is a valid resolution on Windows; the refusal is the POSIX-side behaviour');
        }
        \putenv('SUGARCRAFT_PTY_BACKEND=conpty');
        try {
            new PtyLimiter();
            $this->fail('selecting conpty through the pool ctor on a POSIX host must raise the factory refusal, not build a silent POSIX system');
        } catch (UnsupportedPlatformException $e) {
            $this->assertStringContainsString('ConPTY', $e->getMessage());
        } finally {
            \putenv('SUGARCRAFT_PTY_BACKEND');
        }
    }

    public function testExplicitSystemBypassesTheFactoryEntirely(): void
    {
        $fake = $this->fakeSystem(opens: 0);
        \putenv('SUGARCRAFT_PTY_BACKEND=junk-value');
        try {
            $pool = new PtyLimiter(system: $fake);
        } finally {
            \putenv('SUGARCRAFT_PTY_BACKEND');
        }

        $this->assertSame($fake, (new \ReflectionProperty(PtyLimiter::class, 'system'))->getValue($pool));
    }

    public function testAcquireThrowsAtCapacityWithFakeSystem(): void
    {
        $system = $this->fakeSystem(opens: 2);
        $pool = new PtyLimiter(system: $system, maxSize: 2);

        $a = $pool->acquire();
        $b = $pool->acquire();

        $this->assertSame(2, $pool->inFlight());
        $this->assertSame(0, $pool->available());

        try {
            $pool->acquire();
            $this->fail('third acquire should have thrown');
        } catch (LimiterExhaustedException $e) {
            $this->assertStringContainsString('PtyLimiter exhausted', $e->getMessage());
            $this->assertStringContainsString('2 sessions', $e->getMessage());
        }

        // After releasing one, the next acquire should succeed.
        $system->reload(1);
        $pool->release($a);
        $this->assertSame(1, $pool->inFlight());
        $this->assertSame(1, $pool->available());

        $c = $pool->acquire();
        $this->assertNotSame($a, $c);

        $pool->release($b);
        $pool->release($c);
    }

    public function testReleaseIsIdempotent(): void
    {
        $system = $this->fakeSystem(opens: 1);
        $pool = new PtyLimiter(system: $system, maxSize: 4);

        $pair = $pool->acquire();
        $pool->release($pair);
        $pool->release($pair); // second release is a no-op

        $this->assertSame(0, $pool->inFlight());
    }

    public function testReleaseOfUnknownPairIsNoOp(): void
    {
        $system = $this->fakeSystem(opens: 1);
        $pool = new PtyLimiter(system: $system, maxSize: 4);

        $stranger = $system->open();
        $pool->release($stranger);
        $this->assertSame(0, $pool->inFlight());
    }

    public function testTotalAcquiredMonotonicallyIncreases(): void
    {
        $system = $this->fakeSystem(opens: 5);
        $pool = new PtyLimiter(system: $system, maxSize: 3);

        for ($i = 0; $i < 5; $i++) {
            $p = $pool->acquire();
            $pool->release($p);
            $system->reload(1);
        }

        $this->assertSame(5, $pool->totalAcquired());
        $this->assertSame(0, $pool->inFlight());
    }

    public function testDrainClosesEveryInFlightPair(): void
    {
        $system = $this->fakeSystem(opens: 3);
        $pool = new PtyLimiter(system: $system, maxSize: 4);

        $a = $pool->acquire();
        $b = $pool->acquire();
        $c = $pool->acquire();

        $this->assertSame(3, $pool->inFlight());
        $pool->drain();
        $this->assertSame(0, $pool->inFlight());

        foreach ([$a, $b, $c] as $pair) {
            $this->assertTrue($pair->master()->isClosed(), 'drain must close every in-flight master');
        }
    }

    /**
     * sugar-pty-029 (sp-S26): one throwing `close()` must not abort the
     * sweep. The throw is the real POSIX behaviour, not a hypothetical —
     * {@see \SugarCraft\Pty\Posix\PosixMasterPty::close()} raises
     * PtyException when the libc `close()` of the master fd fails.
     *
     * Measured before the fix: the first throw aborted the loop, the two
     * later sessions were never closed, and `$this->inFlight = []` —
     * which sat AFTER the loop — never ran, so the pool kept counting all
     * three slots and every later `acquire()` answered
     * LimiterExhaustedException for the life of the process.
     *
     * Pinned cure: throw AFTER the sweep, as one combined PtyException.
     * Logging instead was refused and the reason is pinned in the drain()
     * docblock — sugar-pty ships no logger, and a drain that swallowed a
     * failed close would report a clean shutdown with a descriptor open.
     */
    public function testDrainSweepsPastAThrowingCloseAndUnpoisonsThePool(): void
    {
        $system = new FakePtySystem(opens: 3, throwOnClose: [0]);
        $pool = new PtyLimiter(system: $system, maxSize: 3);

        $a = $pool->acquire();
        $b = $pool->acquire();
        $c = $pool->acquire();
        $this->assertSame(3, $pool->inFlight());

        try {
            $pool->drain();
            $this->fail('a failed master close must be surfaced, not swallowed');
        } catch (PtyException $e) {
            $this->assertStringContainsString('1 master close(s) failed', $e->getMessage());
            $this->assertStringContainsString('FakeMasterPty close refused', $e->getMessage());
            $this->assertSame(
                'FakeMasterPty close refused (throwing-close fixture)',
                $e->getPrevious()?->getMessage(),
                'the first failure rides along as previous',
            );
        }

        // All closes attempted: the sweep reached both sessions past the
        // throwing one, and their masters really closed.
        foreach ($system->handed as $i => $master) {
            $this->assertSame(1, $master->closeAttempts, "session {$i} was never closed");
        }
        $this->assertTrue($system->handed[1]->isClosed());
        $this->assertTrue($system->handed[2]->isClosed());

        // Ledger integrity: all slots gone despite the throw.
        $this->assertSame(0, $pool->inFlight());
        $this->assertSame(3, $pool->available());

        // Unpoisoned: acquire() works again, and the fresh pair releases
        // normally through the same pool.
        $system->reload(1);
        $d = $pool->acquire();
        $this->assertSame(1, $pool->inFlight());
        $pool->release($d);
        $this->assertSame(0, $pool->inFlight());

        // sweepDead() over the drained ledger: the abandoned pairs
        // collect against an empty ledger and nothing reappears.
        unset($a, $b, $c);
        $this->assertSame(0, $pool->inFlight(), 'drain must leave sweepDead() nothing to reap');
    }

    /**
     * The combined throw counts EVERY failure, so a shutdown caller
     * learns how many descriptors stayed open instead of only the first
     * complaint — and the healthy session between two throwing ones is
     * still closed.
     */
    public function testDrainCombinesEveryFailedClose(): void
    {
        $system = new FakePtySystem(opens: 3, throwOnClose: [0, 2]);
        $pool = new PtyLimiter(system: $system, maxSize: 3);

        $pairs = [$pool->acquire(), $pool->acquire(), $pool->acquire()];

        try {
            $pool->drain();
            $this->fail('two failed closes must combine into one throw');
        } catch (PtyException $e) {
            $this->assertStringContainsString('2 master close(s) failed', $e->getMessage());
        }

        $this->assertSame(1, $system->handed[1]->closeAttempts, 'the healthy middle session was skipped');
        $this->assertTrue($system->handed[1]->isClosed());
        $this->assertSame(0, $pool->inFlight());

        unset($pairs);
    }

    /**
     * The `release()` ordering drain now shares: the slot leaves the
     * ledger BEFORE the master is closed. Read back from inside the close
     * (the FakeMasterPty hook), because the end state cannot distinguish
     * unset-then-close from close-then-unset.
     */
    public function testDrainUnsetsTheSlotBeforeClosingTheMaster(): void
    {
        $system = new FakePtySystem(opens: 2);
        $pool = new PtyLimiter(system: $system, maxSize: 2);

        $a = $pool->acquire();
        $b = $pool->acquire();
        $ledger = new \ReflectionProperty(PtyLimiter::class, 'inFlight');

        $stillCounted = null;
        $system->handed[0]->onClose = static function () use (&$stillCounted, $pool, $a, $ledger): void {
            $stillCounted = \array_key_exists(\spl_object_id($a), $ledger->getValue($pool));
        };

        $pool->drain();

        $this->assertFalse($stillCounted, 'drain must unset the slot before close(), as release() does');
        $this->assertSame(1, $system->handed[1]->closeAttempts);
        $this->assertSame(0, $pool->inFlight());

        unset($b);
    }

    public function testRealPtyAcquireAndReleaseRoundTrip(): void
    {
        $this->requirePtySyscalls();

        $pool = new PtyLimiter(system: new PosixPtySystem(), maxSize: 4);
        $pair = $pool->acquire(80, 24);

        try {
            $this->assertInstanceOf(PtyPair::class, $pair);
            $this->assertSame(1, $pool->inFlight());
        } finally {
            $pool->release($pair);
        }

        $this->assertSame(0, $pool->inFlight());
        $this->assertTrue($pair->master()->isClosed(), 'release must close the underlying master');
    }

    public function testRealPtyExhaustionSurfacesAsPoolException(): void
    {
        $this->requirePtySyscalls();

        $pool = new PtyLimiter(system: new PosixPtySystem(), maxSize: 2);
        $a = $pool->acquire();
        $b = $pool->acquire();

        try {
            $this->expectException(LimiterExhaustedException::class);
            $pool->acquire();
        } finally {
            $pool->release($a);
            $pool->release($b);
        }
    }

    /**
     * Stress check: 200 acquire/release cycles on a 4-slot pool.
     * Catches fd leaks because each iteration releases before the next
     * acquire — if `release()` failed to close, `acquire()` would hit
     * the ptmx limit by ~iteration 1000.
     */
    public function testRealPtyStressAcquireReleaseCycles(): void
    {
        $this->requirePtySyscalls();

        $pool = new PtyLimiter(system: new PosixPtySystem(), maxSize: 4);

        for ($i = 0; $i < 200; $i++) {
            $pair = $pool->acquire();
            $pool->release($pair);
        }

        $this->assertSame(0, $pool->inFlight());
        $this->assertSame(200, $pool->totalAcquired());
    }

    /**
     * Build a fake {@see PtySystem} that hands back lightweight stub
     * pairs without touching libc. Lets the validation / accounting
     * tests run on FFI-less hosts.
     */
    private function fakeSystem(int $opens): FakePtySystem
    {
        return new FakePtySystem(opens: $opens);
    }
}

/**
 * Minimal fake PtySystem for pool bookkeeping tests. Holds a fixed
 * budget of "opens" — each `open()` decrements it, throwing once
 * exhausted so a misbehaving pool can't silently allocate forever.
 * `reload()` lets a test extend the budget mid-run after a release.
 */
final class FakePtySystem implements PtySystem
{
    /** @var list<FakeMasterPty> every master handed out, in open order */
    public array $handed = [];

    /**
     * @param list<int> $throwOnClose 0-based open indexes whose master
     *                                refuses to close — the throwing-close
     *                                fixture sugar-pty-029 pins against.
     */
    public function __construct(
        private int $opens,
        private readonly array $throwOnClose = [],
    ) {}

    public function open(int $cols = 80, int $rows = 24): PtyPair
    {
        if ($this->opens <= 0) {
            throw new PtyException('FakePtySystem out of opens');
        }
        $this->opens--;
        $master = new FakeMasterPty(
            throwsOnClose: \in_array(\count($this->handed), $this->throwOnClose, true),
        );
        $this->handed[] = $master;

        return new FakePtyPair($master);
    }

    public function capabilities(): array
    {
        return ['pty' => true, 'termios' => true, 'signal' => true];
    }

    public function reload(int $additional): void
    {
        $this->opens += $additional;
    }
}

final class FakePtyPair implements PtyPair
{
    public function __construct(private readonly \SugarCraft\Pty\Contract\MasterPty $master) {}

    public function master(): \SugarCraft\Pty\Contract\MasterPty
    {
        return $this->master;
    }

    public function slave(): \SugarCraft\Pty\Contract\SlavePty
    {
        throw new \LogicException('FakePtyPair does not expose a slave; pool tests do not spawn');
    }
}

final class FakeMasterPty implements \SugarCraft\Pty\Contract\MasterPty
{
    private bool $closed = false;

    /** How many times the pool reached this master (release/drain leg). */
    public int $closeAttempts = 0;

    /**
     * Test hook invoked inside `close()` — the only way to observe the
     * ledger from mid-close, i.e. to pin the slot-before-close ordering
     * rather than infer it from the end state.
     *
     * @var ?\Closure(): void
     */
    public ?\Closure $onClose = null;

    public function __construct(private readonly bool $throwsOnClose = false) {}

    public function read(int $len = 8192, ?float $timeout = null): ?string { return null; }
    public function write(string $bytes): int { return \strlen($bytes); }
    public function resize(int $cols, int $rows): void {}
    public function size(): array { return ['cols' => 80, 'rows' => 24, 'xpix' => 0, 'ypix' => 0]; }
    public function stream(): mixed { throw new \LogicException('FakeMasterPty has no real stream'); }
    public function setBlocking(bool $blocking): void {}

    public function close(): void
    {
        $this->closeAttempts++;
        if ($this->onClose !== null) {
            ($this->onClose)();
        }
        if ($this->throwsOnClose) {
            throw new PtyException('FakeMasterPty close refused (throwing-close fixture)');
        }
        $this->closed = true;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function fd(): int
    {
        return -1;
    }
}
