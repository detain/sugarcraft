<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Pty\SignalForwarder;
use SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

use function posix_getpid;
use function posix_kill;

/**
 * Covers {@see SignalForwarder::forwardSignalsTo()} — the fan-in half of
 * the Go signal pattern: `signal.Notify`, then signalling the child.
 *
 * Deterministic triggers only: the handler is armed with async:false and
 * each delivery is pulled through {@see SignalForwarder::dispatch()}
 * after a self-directed posix_kill — the same proof pair the existing
 * SignalForwarderTest uses for SIGWINCH. No child is spawned; real-child
 * integration rides the kill-on-drop and Child::kill coverage.
 *
 * Safety note: the SIGTSTP delivery in the roster test only ever fires
 * AFTER forwardSignalsTo() answered true — meaning our handler already
 * replaced the default stop disposition, so the kill lands in the
 * callback instead of suspending the runner.
 *
 * @requires extension pcntl
 */
final class SignalForwarderForwardTest extends TestCase
{
    use RequiresPtyCapability;

    protected function setUp(): void
    {
        parent::setUp();
        if (!\function_exists('pcntl_signal') || !\function_exists('pcntl_signal_dispatch')) {
            $this->markTestSkipped('pcntl is not available on this host.');
        }
    }

    protected function tearDown(): void
    {
        // Full reset detaches everything the ledger armed — the roster
        // included — and restores the default dispositions for the
        // suite's other signal tests.
        SignalForwarder::reset();
        parent::tearDown();
    }

    public function testForwardableSignalsIsThePosixTerminalRoster(): void
    {
        $expected = [];
        foreach (['SIGINT', 'SIGTERM', 'SIGHUP', 'SIGTSTP', 'SIGQUIT'] as $name) {
            if (\defined($name)) {
                $expected[] = \constant($name);
            }
        }
        sort($expected);

        $actual = SignalForwarder::forwardableSignals();
        sort($actual);

        self::assertSame($expected, $actual);
        self::assertNotEmpty($actual, 'A POSIX host must expose the terminal roster.');
        // The roster is resize/reaper-free by construction:
        self::assertNotContains(\defined('SIGWINCH') ? \constant('SIGWINCH') : -1, $actual);
        self::assertNotContains(\defined('SIGCHLD') ? \constant('SIGCHLD') : -2, $actual);
    }

    public function testForwardSignalsToDeliversEachRosterSignalToTheCallback(): void
    {
        $roster = SignalForwarder::forwardableSignals();
        $deliveries = [];
        $attached = SignalForwarder::forwardSignalsTo(
            static function (int $signo) use (&$deliveries): void {
                $deliveries[] = $signo;
            },
            async: false,
        );
        self::assertTrue($attached, 'forwardSignalsTo must attach the full roster here.');
        // The ledger now carries every roster signo.
        sort($roster);
        $ledger = SignalForwarder::attachedSignals();
        sort($ledger);
        self::assertSame($roster, $ledger);

        $ordered = [];
        foreach ([SIGINT, SIGTERM, SIGHUP, SIGQUIT, SIGTSTP] as $signo) {
            if (!\in_array($signo, $roster, true)) {
                continue; // Host defines a subset — the defined ones all ride.
            }
            self::assertTrue(posix_kill(posix_getpid(), $signo));
            SignalForwarder::dispatch();
            $ordered[] = $signo;
        }
        self::assertSame($ordered, $deliveries);
        self::assertNotEmpty($deliveries);

        SignalForwarder::reset();
        self::assertSame([], SignalForwarder::attachedSignals());
    }

    public function testForwardRollsBackEverythingOnUnknownSignal(): void
    {
        // SIGINT installs first, then 12345 refuses — the half-set must
        // never survive: rollback-or-none.
        $attached = SignalForwarder::forwardSignalsTo(
            static function (int $signo): void {},
            [SIGINT, 12345],
            async: false,
        );
        self::assertFalse($attached);
        self::assertSame([], SignalForwarder::attachedSignals());
    }

    public function testForwardRefusesSignalsOwnedByOtherAttachments(): void
    {
        if (!\defined('SIGWINCH')) {
            $this->markTestSkipped('SIGWINCH is not defined on this host.');
        }
        self::assertFalse(SignalForwarder::forwardSignalsTo(
            static function (int $signo): void {},
            [SIGWINCH],
            async: false,
        ));
        self::assertSame([], SignalForwarder::attachedSignals());

        self::assertFalse(SignalForwarder::forwardSignalsTo(
            static function (int $signo): void {},
            [SIGCHLD],
            async: false,
        ));
        self::assertSame([], SignalForwarder::attachedSignals());
    }

    public function testForwardHandlerSwallowsDeliverThrowables(): void
    {
        $attempts = 0;
        self::assertTrue(SignalForwarder::forwardSignalsTo(
            static function (int $signo) use (&$attempts): void {
                $attempts++;
                throw new RuntimeException('deliver failed for signal ' . $signo);
            },
            [SIGINT],
            async: false,
        ));

        self::assertTrue(posix_kill(posix_getpid(), SIGINT));
        SignalForwarder::dispatch();
        self::assertTrue(posix_kill(posix_getpid(), SIGINT));
        SignalForwarder::dispatch();
        // Both forwards were attempted; neither throwable escaped into
        // the dispatcher (signal handlers must not throw).
        self::assertSame(2, $attempts);
    }

    public function testEmptyRosterDeclinesWithoutTouchingDispositions(): void
    {
        // The Windows shape: a host whose roster computation is empty,
        // and a caller who passes an explicit empty list — both decline.
        self::assertFalse(SignalForwarder::forwardSignalsTo(
            static function (int $signo): void {},
            [],
            async: false,
        ));
        self::assertSame([], SignalForwarder::attachedSignals());
    }
}
