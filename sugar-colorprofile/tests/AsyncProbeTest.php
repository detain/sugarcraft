<?php

declare(strict_types=1);

namespace SugarCraft\ColorProfile\Tests;

use SugarCraft\ColorProfile\AsyncProbe;
use SugarCraft\ColorProfile\ColorProfile;
use SugarCraft\ColorProfile\Probe;
use SugarCraft\ColorProfile\Probe\InfocmpBinary;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;

/**
 * @covers \SugarCraft\ColorProfile\AsyncProbe
 *
 * CP-14 contract: AsyncProbe::colorProfile() spawns its infocmp child ONLY
 * on an explicitly supplied loop; called without one it resolves in-place
 * through the bounded sync face. Tests that exercise the async leg pass a
 * private StreamSelectLoop and run THAT — the react/event-loop singleton is
 * never picked up implicitly.
 */
final class AsyncProbeTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Clear environment variables that might affect detection — and
        // save each key (CP-26): a developer/CI shell exporting
        // FORCE_COLOR=1|3 outranks every TERM rung asserted below, and the
        // old list omitted FORCE_COLOR entirely. tearDown restores.
        $keys = ['CLICOLOR_FORCE', 'NO_COLOR', 'CLICOLOR', 'TERM', 'COLORTERM', 'FORCE_COLOR', 'WT_SESSION', 'GOOGLE_CLOUD_SHELL', 'TMUX', 'STY'];
        foreach ($keys as $key) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            unset($_ENV[$key]);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // CP-13: the settled-answer memo must never ride across cases — a
        // planted child binary in one test would otherwise seed another.
        AsyncProbe::resetForTesting();

        foreach ($this->savedEnv as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                putenv("{$key}={$value}");
            }
        }
    }

    public function testColorProfileReturnsPromiseInterface(): void
    {
        $promise = AsyncProbe::colorProfile();

        $this->assertInstanceOf(PromiseInterface::class, $promise);
    }

    public function testProbeColorProfileFloorsAsciiByDefault(): void
    {
        // This tests the underlying Probe that AsyncProbe falls back to.
        // Without TERM set, the answer is the colorless floor (CP-10 —
        // formerly Ansi-by-default over-detection).
        $profile = Probe::colorProfile();

        $this->assertSame(ColorProfile::Ascii, $profile);
    }

    public function testProbeColorProfileReturnsTrueColorWhenForced(): void
    {
        $_ENV['CLICOLOR_FORCE'] = '1';
        putenv('CLICOLOR_FORCE=1');

        try {
            $profile = Probe::colorProfile();
            $this->assertSame(ColorProfile::TrueColor, $profile);
        } finally {
            unset($_ENV['CLICOLOR_FORCE']);
            putenv('CLICOLOR_FORCE');
        }
    }

    public function testProbeColorProfileReturnsAsciiWhenDisabled(): void
    {
        // CP-05 Shape B: suppression answers the colorless Ascii rung.
        $_ENV['NO_COLOR'] = '1';
        putenv('NO_COLOR=1');

        try {
            $profile = Probe::colorProfile();
            $this->assertSame(ColorProfile::Ascii, $profile);
        } finally {
            unset($_ENV['NO_COLOR']);
            putenv('NO_COLOR');
        }
    }

    public function testProbeColorProfileReturnsANSI256For256ColorTerm(): void
    {
        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');

        try {
            $profile = Probe::colorProfile();
            $this->assertSame(ColorProfile::Ansi256, $profile);
        } finally {
            unset($_ENV['TERM']);
            putenv('TERM');
        }
    }

    public function testProbeColorProfileReturnsANSIForXterm(): void
    {
        $_ENV['TERM'] = 'xterm';
        putenv('TERM=xterm');

        try {
            $profile = Probe::colorProfile();
            $this->assertSame(ColorProfile::Ansi, $profile);
        } finally {
            unset($_ENV['TERM']);
            putenv('TERM');
        }
    }

    public function testProbeIsNoColorWhenNoColorSet(): void
    {
        $_ENV['NO_COLOR'] = '1';
        putenv('NO_COLOR=1');

        try {
            $this->assertTrue(Probe::isNoColor());
        } finally {
            unset($_ENV['NO_COLOR']);
            putenv('NO_COLOR');
        }
    }

    public function testProbeIsNoColorWhenNoColorNotSet(): void
    {
        $this->assertFalse(Probe::isNoColor());
    }

    public function testProbeIsForceColorWhenForced(): void
    {
        $_ENV['CLICOLOR_FORCE'] = '1';
        putenv('CLICOLOR_FORCE=1');

        try {
            $this->assertTrue(Probe::isForceColor());
        } finally {
            unset($_ENV['CLICOLOR_FORCE']);
            putenv('CLICOLOR_FORCE');
        }
    }

    public function testProbeIsForceColorWhenNotForced(): void
    {
        $this->assertFalse(Probe::isForceColor());
    }

    // ─── env gate, no fabricated TERM, bounded concurrency ───────────────

    public function testNoColorResolvesSynchronouslyWithoutSpawning(): void
    {
        $_ENV['NO_COLOR'] = '1';
        putenv('NO_COLOR=1');
        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');

        try {
            $resolved = null;
            AsyncProbe::colorProfile()->then(function (ColorProfile $p) use (&$resolved): void {
                $resolved = $p;
            });

            // The suppression legs resolve through an already-resolved
            // promise — a pending child would leave $resolved null until
            // Loop::run(). CP-05: the colorless rung skips the promotion
            // leg (it can only ADD TrueColor), so the answer is Ascii.
            $this->assertSame(ColorProfile::Ascii, $resolved);
        } finally {
            unset($_ENV['NO_COLOR'], $_ENV['TERM']);
            putenv('NO_COLOR');
            putenv('TERM');
        }
    }

    public function testUnsetTermResolvesSyncInsteadOfProbingFabricatedXterm(): void
    {
        // TERM absent: the old code ran `infocmp -1 xterm`, reporting the
        // capabilities of a terminal nobody declared.
        $resolved = null;
        AsyncProbe::colorProfile()->then(function (ColorProfile $p) use (&$resolved): void {
            $resolved = $p;
        });

        $this->assertSame(ColorProfile::Ascii, $resolved, 'must be the sync colorless floor (CP-10), not an async probe');
    }

    public function testFreshSlotsAtCapDegradeToSyncDetection(): void
    {
        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');
        $counter = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $counter->setAccessible(true);

        try {
            $counter->setValue(null, self::fakeSlots(4, \microtime(true) + 10.0));

            $resolved = null;
            AsyncProbe::colorProfile(new \React\EventLoop\StreamSelectLoop())->then(function (ColorProfile $p) use (&$resolved): void {
                $resolved = $p;
            });

            $this->assertSame(ColorProfile::Ansi256, $resolved, 'at-cap calls must sync-resolve');
            $this->assertCount(4, $counter->getValue(), 'the cap path must neither spawn nor book a slot');
        } finally {
            self::clearSlots($counter);
            unset($_ENV['TERM']);
            putenv('TERM');
        }
    }

    public function testSettledMemoAnswersAtCapWithoutBookingASlot(): void
    {
        // A completed child already promoted this TERM to TrueColor. With all
        // four slots busy the memo must still answer: a hit books nothing, so
        // the in-flight cap must not flip the verdict under unrelated load
        // (the cap check used to sit above the memo read, unlike report()).
        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');
        $counter = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $counter->setAccessible(true);
        $memo = new \ReflectionProperty(AsyncProbe::class, 'settledMemo');
        $memo->setAccessible(true);

        try {
            $counter->setValue(null, self::fakeSlots(4, \microtime(true) + 10.0));
            $memo->setValue(null, ['xterm-256color' => ColorProfile::TrueColor]);

            $resolved = null;
            AsyncProbe::colorProfile(new \React\EventLoop\StreamSelectLoop())->then(function (ColorProfile $p) use (&$resolved): void {
                $resolved = $p;
            });

            $this->assertSame(ColorProfile::TrueColor, $resolved, 'a memo hit must answer even at the cap');
            $this->assertCount(4, $counter->getValue(), 'a memo hit must neither spawn nor book a slot');
        } finally {
            self::clearSlots($counter);
            $memo->setValue(null, []);
            unset($_ENV['TERM']);
            putenv('TERM');
        }
    }

    public function testStaleSlotsAreReclaimedAndTheAsyncLegSettles(): void
    {
        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');
        $counter = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $counter->setAccessible(true);

        try {
            // Four slots whose deadline passed: their callers abandoned the
            // loop, so no exit event could ever release them. The next call
            // must reclaim them instead of degrading forever.
            $counter->setValue(null, self::fakeSlots(4, \microtime(true) - 10.0));

            $loop = new \React\EventLoop\StreamSelectLoop();
            $resolved = null;
            AsyncProbe::colorProfile($loop)->then(function (ColorProfile $p) use (&$resolved): void {
                $resolved = $p;
            });

            if ($resolved === null) {
                // The reclaimed capacity went to a real infocmp child on the
                // loop we passed in; run it until the settlement lands, with
                // a wall-clock watchdog so a wedged child cannot hang the
                // suite (the probe's own ceiling timer settles it at 5s+1s
                // regardless).
                $poll = null;
                $watchdog = $loop->addTimer(8.0, static function () use ($loop): void {
                    $loop->stop();
                });
                $poll = $loop->addPeriodicTimer(0.005, static function () use ($loop, &$resolved, &$poll, $watchdog): void {
                    if ($resolved === null) {
                        return;
                    }
                    $loop->cancelTimer($watchdog);
                    if ($poll !== null) {
                        $loop->cancelTimer($poll);
                    }
                    $loop->stop();
                });
                $loop->run();
            }

            $this->assertInstanceOf(ColorProfile::class, $resolved, 'reclaimed capacity must settle a result');
            $this->assertCount(0, $counter->getValue(), 'every settle path releases its slot');
        } finally {
            self::clearSlots($counter);
            unset($_ENV['TERM']);
            putenv('TERM');
        }
    }

    public function testEverySpawnPathBooksABoundedDeadlineSlot(): void
    {
        // Structural pin for the bounded-child ladder: the ceiling timer
        // escalates and settles, the exit handler cancels it, and stale
        // reclamation kills the wedged child — remove any leg and this reddens.
        $src = file_get_contents(__DIR__ . '/../src/AsyncProbe.php');
        // CP-28 moved the two rung durations behind the test seam, so the
        // needles follow the accessor shape (the constants remain the null
        // default behind it).
        $this->assertStringContainsString('addTimer(self::timeoutSeconds()', $src);
        $this->assertStringContainsString('addTimer(self::graceSeconds()', $src);
        $this->assertStringContainsString('$process->terminate();', $src);
        $this->assertStringContainsString('terminate(defined(\'SIGKILL\') ? \\SIGKILL : 9)', $src);
        $this->assertStringContainsString('cancelTimer($timeoutTimer)', $src);
        $this->assertStringContainsString('reclaimStaleSlots()', $src);
    }

    public function testAsciiFloorSettlesFromTheChainWithoutSpawning(): void
    {
        // The terminfo leg may only ADD TrueColor on the Ansi/Ansi256 rungs
        // (parity with the sync Probe). On a forced Ascii floor the chain
        // answer is final: before the gate this resolved TrueColor straight
        // from the child's Tc-declaring stdout.
        Probe::resetForTesting();
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $slots->setValue(null, []);

        $printer = \tempnam(\sys_get_temp_dir(), 'tc');
        $this->assertIsString($printer);
        \file_put_contents($printer, "#!/bin/sh\nprintf '\\tTc,\\n'\n");
        \chmod($printer, 0755);
        (new \ReflectionProperty(InfocmpBinary::class, 'path'))->setValue(null, $printer);

        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');
        $_ENV['FORCE_COLOR'] = '0';
        putenv('FORCE_COLOR=0');

        try {
            $resolved = null;
            AsyncProbe::colorProfile()->then(function (ColorProfile $p) use (&$resolved): void {
                $resolved = $p;
            });

            $this->assertSame(ColorProfile::Ascii, $resolved, 'the forced floor must settle from the chain, not the child');
            $this->assertCount(0, $slots->getValue(), 'the floor path must neither spawn nor book a slot');
        } finally {
            unset($_ENV['TERM'], $_ENV['FORCE_COLOR']);
            putenv('TERM');
            putenv('FORCE_COLOR');
            Probe::resetForTesting();
            $slots->setValue(null, []);
            @\unlink($printer);
        }
    }

    public function testTrueColorLineBeyondTheStdoutCapIsDiscarded(): void
    {
        // M10: the capability scan judges AT MOST the kept prefix. A child that
        // buries its Tc declaration under more than 8 KiB of filler is noise by
        // contract — the line never reaches the accumulator. Without the cap
        // this exact child promoted the answer to TrueColor (base-red).
        //
        // The filler is ~128 KiB so the Tc bytes can never ride the first
        // pipe read (the OS pipe holds 64 KiB); once the accumulator has
        // reached the ceiling every later chunk is dropped whole.
        Probe::resetForTesting();
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $slots->setValue(null, []);

        $printer = \tempnam(\sys_get_temp_dir(), 'tc');
        $this->assertIsString($printer);
        $hadForceColor = \getenv('FORCE_COLOR');
        unset($_ENV['FORCE_COLOR']);
        putenv('FORCE_COLOR');
        \file_put_contents(
            $printer,
            "#!/bin/sh\nprintf '\\tFx0," . \str_repeat('x', 131100) . ",\\n'\nprintf '\\tTc,\\n'\n",
        );
        \chmod($printer, 0755);
        (new \ReflectionProperty(InfocmpBinary::class, 'path'))->setValue(null, $printer);

        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');

        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            $resolved = null;
            AsyncProbe::colorProfile($loop)->then(function (ColorProfile $p) use (&$resolved): void {
                $resolved = $p;
            });

            if ($resolved === null) {
                $poll = null;
                $watchdog = $loop->addTimer(8.0, static function () use ($loop): void {
                    $loop->stop();
                });
                $poll = $loop->addPeriodicTimer(0.005, static function () use ($loop, &$resolved, &$poll, $watchdog): void {
                    if ($resolved === null) {
                        return;
                    }
                    $loop->cancelTimer($watchdog);
                    if ($poll !== null) {
                        $loop->cancelTimer($poll);
                    }
                    $loop->stop();
                });
                $loop->run();
            }

            $this->assertSame(
                ColorProfile::Ansi256,
                $resolved,
                'a Tc line past the 8 KiB prefix must not reach the capability scan',
            );
            $this->assertCount(0, $slots->getValue(), 'the settle released its slot');
        } finally {
            unset($_ENV['TERM']);
            putenv('TERM');
            if ($hadForceColor !== false) {
                $_ENV['FORCE_COLOR'] = $hadForceColor;
                putenv('FORCE_COLOR=' . $hadForceColor);
            }
            Probe::resetForTesting();
            $slots->setValue(null, []);
            @\unlink($printer);
        }
    }

    // ─── CP-14: explicit loop contract, start-throw safety, kill-AND-reap ───

    public function testNullLoopResolvesInPlaceThroughTheBoundedSyncFace(): void
    {
        // CP-14: called without a loop the surface spawns on NOTHING and the
        // promise settles in-place via the bounded synchronous face (chain +
        // deadline-capped door exec). The old code silently took the
        // react/event-loop singleton, so this exact call returned a PENDING
        // promise parked on a loop the plain-CLI caller never runs.
        Probe::resetForTesting();
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $slots->setValue(null, []);

        $counter = \tempnam(\sys_get_temp_dir(), 'cp-syncface-cnt');
        $printer = \tempnam(\sys_get_temp_dir(), 'cp-syncface');
        \file_put_contents($printer, "#!/bin/sh\nprintf x >> " . \escapeshellarg($counter) . "\nprintf '\\tTc,\\n'\n");
        \chmod($printer, 0755);
        (new \ReflectionProperty(InfocmpBinary::class, 'path'))->setValue(null, $printer);

        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');

        try {
            $resolved = null;
            AsyncProbe::colorProfile()->then(function (ColorProfile $p) use (&$resolved): void {
                $resolved = $p;
            });

            // Settled before the call even returned — there was no loop to run.
            $this->assertSame(
                ColorProfile::TrueColor,
                $resolved,
                'the no-loop path must settle in-place through the bounded sync face',
            );
            $this->assertSame(
                1,
                \strlen((string) \file_get_contents($counter)),
                'the answer is ONE door exec — the async surface adds no child of its own',
            );
            $this->assertCount(0, $slots->getValue(), 'the no-loop path registers nothing on any loop');
        } finally {
            unset($_ENV['TERM']);
            putenv('TERM');
            Probe::resetForTesting();
            @\unlink($printer);
            @\unlink($counter);
        }
    }

    public function testThrowingLoopReleasesTheSlotAndSettlesFromChain(): void
    {
        // CP-14 start-throw safety: `new Process()` and `start($loop)` are
        // the only fallible calls outside every promise handler. A loop that
        // refuses the child's stream watchers makes start() throw — the
        // exception must not escape the method, the booked cap slot must be
        // released, and the promise must settle with the chain answer.
        Probe::resetForTesting();
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $slots->setValue(null, []);

        $printer = \tempnam(\sys_get_temp_dir(), 'cp-throw');
        \file_put_contents($printer, "#!/bin/sh\nexec sleep 30\n");
        \chmod($printer, 0755);
        (new \ReflectionProperty(InfocmpBinary::class, 'path'))->setValue(null, $printer);

        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');

        try {
            $resolved = null;
            AsyncProbe::colorProfile(new ThrowingProbeLoop())->then(function (ColorProfile $p) use (&$resolved): void {
                $resolved = $p;
            });

            $this->assertSame(
                ColorProfile::Ansi256,
                $resolved,
                'a failed spawn must fail open to the chain, in-place, without throwing',
            );
            $this->assertCount(0, $slots->getValue(), 'a failed spawn must release its cap slot');
        } finally {
            unset($_ENV['TERM']);
            putenv('TERM');
            Probe::resetForTesting();
            @\unlink($printer);
        }
    }

    public function testForcedReflectionExceptionAtTheSpawnCatchStillSettlesThePromise(): void
    {
        // cp-S10 (sugar-colorprofile-006): the spawn catch reads the vendor
        // handle through reflection. If that read itself throws — a react/
        // child-process bump that renamed the private $process — the
        // exception must not escape colorProfile() synchronously. The caller
        // contract is a settled promise, fail-open to the chain, exactly
        // what the plain CP-14 start-throw arm gives.
        Probe::resetForTesting();
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $slots->setValue(null, []);

        $printer = \tempnam(\sys_get_temp_dir(), 'cp-s10-refl');
        \file_put_contents($printer, "#!/bin/sh\nexec sleep 30\n");
        \chmod($printer, 0755);
        (new \ReflectionProperty(InfocmpBinary::class, 'path'))->setValue(null, $printer);

        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');

        // Plant the vendor-rename scenario: the handle probe can no longer
        // read the property and must default to "handle open".
        (new \ReflectionProperty(AsyncProbe::class, 'handleProperty'))->setValue(null, 'renamedByAVendorBump');

        try {
            $resolved = null;
            $threw = null;
            try {
                AsyncProbe::colorProfile(new ThrowingProbeLoop())->then(function (ColorProfile $p) use (&$resolved): void {
                    $resolved = $p;
                });
            } catch (\Throwable $e) {
                $threw = $e;
            }

            $this->assertNull($threw, 'a ReflectionException inside the spawn catch must not escape colorProfile()');
            $this->assertSame(
                ColorProfile::Ansi256,
                $resolved,
                'a forced ReflectionException still yields a settled-not-thrown promise',
            );
            $this->assertCount(0, $slots->getValue(), 'the failed spawn must release its cap slot');
        } finally {
            unset($_ENV['TERM']);
            putenv('TERM');
            Probe::resetForTesting();
            @\unlink($printer);
        }
    }

    public function testPlantedThrowInOnExitSettlesTheDeferredAndFreesTheSlot(): void
    {
        // cp-S10 (sugar-colorprofile-038): the $onExit dispatch runs inside
        // react's exit handler on the embedding loop. A verdict closure that
        // throws must still settle the deferred — with the fallback, not the
        // honest verdict — and free the slot, never fatal Loop::run() or
        // strand the caller on a promise whose slot is already gone. Driven
        // straight through spawnInfocmp so the planted throw is the
        // callback's own, not a synthetic host failure.
        AsyncProbe::resetForTesting();
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');

        $printer = \tempnam(\sys_get_temp_dir(), 'cp-s10-exit');
        // Prints a TrueColor cap and exits 0: the honest verdict would be
        // TrueColor plus a memo entry, so a fallback settle is observable.
        \file_put_contents($printer, "#!/bin/sh\nprintf '\\tTc,\\n'\n");
        \chmod($printer, 0755);

        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');

        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            $deferred = new \React\Promise\Deferred();
            $settled = 'pending';
            $rejected = null;
            $deferred->promise()->then(
                static function (mixed $v) use (&$settled, $loop): void {
                    $settled = $v;
                    $loop->stop();
                },
                static function (\Throwable $e) use (&$rejected): void {
                    $rejected = $e;
                },
            );

            $spawned = (new \ReflectionMethod(AsyncProbe::class, 'spawnInfocmp'))->invoke(
                null,
                $loop,
                $printer,
                'xterm-256color',
                $deferred,
                static function (?int $exitCode, string $stdout): never {
                    throw new \LogicException('planted onExit throw');
                },
                static function (): string {
                    throw new \LogicException('the deadline arm must not answer a completed child');
                },
                static function (): string {
                    return 'FALLBACK-SETTLE';
                },
            );
            $this->assertTrue($spawned, 'the child launches: the throw is planted in the verdict callback, not the spawn');
            $this->assertCount(1, $slots->getValue(), 'the slot is booked while the child is in flight');

            $loop->addTimer(2.0, static function () use ($loop): void {
                $loop->stop();
            });
            // Without the guard, the planted throw fatals right here.
            $loop->run();

            $this->assertSame('FALLBACK-SETTLE', $settled, 'the fallback settle answers where the callback threw');
            $this->assertNull($rejected, 'the guard resolves the deferred, it never rejects it');
            $this->assertSame([], $slots->getValue(), 'the slot is freed');
            $this->assertSame(
                [],
                (new \ReflectionProperty(AsyncProbe::class, 'settledMemo'))->getValue(),
                'the throwing verdict never reached memoWrite: it mints no entry',
            );
        } finally {
            unset($_ENV['TERM']);
            putenv('TERM');
            @\unlink($printer);
        }
    }

    public function testPlantedThrowInOnLadderSettlesTheDeferredAndFreesTheSlot(): void
    {
        // cp-S10 (sugar-colorprofile-038), ladder arm: the $onLadder dispatch
        // runs inside the deadline timer callback. Same contract — a throwing
        // verdict callback must settle the deferred with the fallback and
        // free the slot, not fatal the loop. TERM-ignoring child, TERM rung
        // at 1 s, grace deliberately past the stop so the KILL rung never
        // fires inside the run.
        AsyncProbe::resetForTesting();
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');

        $script = \tempnam(\sys_get_temp_dir(), 'cp-s10-ladder');
        \file_put_contents($script, "#!/bin/sh\ntrap '' TERM\nwhile :; do :; done\n");
        \chmod($script, 0755);

        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');
        AsyncProbe::setDeadlinesForTesting(1, 3);

        $process = null;
        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            $deferred = new \React\Promise\Deferred();
            $settled = 'pending';
            $deferred->promise()->then(static function (mixed $v) use (&$settled, $loop): void {
                $settled = $v;
                $loop->stop();
            });

            $spawned = (new \ReflectionMethod(AsyncProbe::class, 'spawnInfocmp'))->invoke(
                null,
                $loop,
                $script,
                'xterm-256color',
                $deferred,
                static function (?int $exitCode, string $stdout): string {
                    throw new \LogicException('the exit arm must not answer a laddered child');
                },
                static function (): never {
                    throw new \LogicException('planted onLadder throw');
                },
                static function (): string {
                    return 'LADDER-FALLBACK';
                },
            );
            $this->assertTrue($spawned);

            $capture = $loop->addPeriodicTimer(0.05, static function () use ($loop, &$process, &$capture, $slots): void {
                $inFlight = $slots->getValue();
                if ($inFlight === []) {
                    return;
                }
                $process = $inFlight[array_key_first($inFlight)]['process'];
                $loop->cancelTimer($capture);
            });
            $loop->addTimer(2.5, static function () use ($loop): void {
                $loop->stop();
            });
            // Without the guard, the planted throw fatals right here.
            $loop->run();

            $this->assertSame('LADDER-FALLBACK', $settled, 'the fallback settle answers where the deadline callback threw');
            $this->assertSame([], $slots->getValue(), 'the slot is freed at the deadline rung');
            $this->assertNotNull($process, 'the TERM-ignoring child must have been captured before the release');
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->terminate(\defined('SIGKILL') ? \SIGKILL : 9);
            }
            if ($process !== null) {
                $process->stdout?->close();
                $process->stderr?->close();
                $process->stdin?->close();
            }
            unset($_ENV['TERM']);
            putenv('TERM');
            @\unlink($script);
        }
    }

    public function testReclaimKillsAndReapsAbandonedChildrenAcrossCycles(): void
    {
        // CP-14 reclaim reap: terminate() alone strands a ZOMBIE — react/
        // child-process reaps only through Process::close(), which its own
        // code reaches from stream-close events on the child's (abandoned)
        // loop. Real abandoned children across ten cycles prove the reclaim
        // path leaves neither zombies nor a growing file-descriptor bill.
        //
        // The pid asserted is the child proc_open tracks (proc_get_status),
        // which is what terminate() signals and close() reaps — a killed-but-
        // unreaped child keeps its /proc entry as state Z on Linux, so entry
        // absence == killed AND reaped. Since CP-28 the spawn is shell-less
        // (array command), so the tracked pid IS the script — and the script
        // `exec`s its sleep, keeping that pid through the replacement. No
        // pidfile indirection is needed (the pre-CP-28 string spawn forked a
        // grandchild dash, which is why this test once distrusted the
        // tracked pid; that wrapper is gone and the ladder now signals the
        // process that can actually hang).
        if (\PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('zombie-fd accounting requires /proc');
        }

        Probe::resetForTesting();
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $slots->setValue(null, []);

        $printer = \tempnam(\sys_get_temp_dir(), 'cp-reap');
        \file_put_contents($printer, "#!/bin/sh\nexec sleep 30\n");
        \chmod($printer, 0755);
        (new \ReflectionProperty(InfocmpBinary::class, 'path'))->setValue(null, $printer);

        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');

        $cycles = 10;
        $fdCount = static fn (): int => \count(\array_diff(\scandir('/proc/self/fd'), ['.', '..']));
        $trackedPid = static function (\React\ChildProcess\Process $process): int {
            $resource = (new \ReflectionProperty($process, 'process'))->getValue($process);
            if (!\is_resource($resource)) {
                return -1;
            }
            return (int) (\proc_get_status($resource)['pid'] ?? -1);
        };

        $fdBaseline = $fdCount();
        $previousPid = null;

        try {
            for ($cycle = 1; $cycle <= $cycles; $cycle++) {
                // Spawn on a loop that is never run — an abandoning caller.
                AsyncProbe::colorProfile(new \React\EventLoop\StreamSelectLoop());

                if ($previousPid !== null) {
                    $entries = $slots->getValue();
                    $this->assertCount(1, $entries, "cycle {$cycle}: aged slot reclaimed, the new child owns the only one");
                    $this->assertFalse(
                        \file_exists('/proc/' . $previousPid),
                        "cycle {$cycle}: abandoned child {$previousPid} must be killed AND reaped — no zombie may accumulate",
                    );
                }

                $entries = $slots->getValue();
                $entry = \reset($entries);
                $pid = $trackedPid($entry['process']);
                $this->assertGreaterThan(0, $pid, "cycle {$cycle}: the direct child must be live before aging");
                $this->assertFileExists('/proc/' . $pid, "cycle {$cycle}: child {$pid} alive before aging");

                // Age its deadline so the NEXT call reclaims it.
                $key = \array_key_first($entries);
                $entries[$key]['deadline'] = \microtime(true) - 1.0;
                $slots->setValue(null, $entries);
                $previousPid = $pid;
            }

            // One more call reclaims the final aged child and leaves its own.
            AsyncProbe::colorProfile(new \React\EventLoop\StreamSelectLoop());
            $this->assertLessThan(
                $fdBaseline + 5,
                $fdCount(),
                "fds must not accumulate across {$cycles} abandon/reclaim cycles (baseline {$fdBaseline})",
            );

            $entries = $slots->getValue();
            $this->assertCount(1, $entries);
            $lastPid = $trackedPid(\reset($entries)['process']);
            $this->assertGreaterThan(0, $lastPid);

            foreach ($entries as $entry) {
                $entry['process']->terminate(defined('SIGKILL') ? \SIGKILL : 9);
                $entry['process']->close();
            }
            $this->assertFalse(\file_exists('/proc/' . $lastPid), 'the last abandoned child must be killed AND reaped too');
            $previousPid = null;
        } finally {
            unset($_ENV['TERM']);
            putenv('TERM');
            foreach ($slots->getValue() as $entry) {
                $entry['process']->terminate(defined('SIGKILL') ? \SIGKILL : 9);
                $entry['process']->close();
            }
            $slots->setValue(null, []);
            Probe::resetForTesting();
            @\unlink($printer);
            if (isset($previousPid) && $previousPid > 0) {
                @\posix_kill($previousPid, \SIGKILL);
            }
        }
    }

    // ─── CP-13: settled-answer memo (sugar-colorprofile-050) ───────────────

    public function testCompletedChildSettlesTheNextCallWithoutASpawn(): void
    {
        AsyncProbe::resetForTesting();
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $slots->setValue(null, []);

        $script = $this->plantProbe('#!/bin/sh' . "\n" . "printf '\\tTc,\\n'\n");
        $_ENV['TERM'] = 'xterm';
        putenv('TERM=xterm');

        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            $first = null;
            AsyncProbe::colorProfile($loop)->then(function (ColorProfile $p) use (&$first): void {
                $first = $p;
            });
            $this->runUntilSettled($loop, $first);
            $this->assertSame(ColorProfile::TrueColor, $first, 'the planted child promotes once');

            // Swap in a child that would answer differently (and exit
            // nonzero, proving nothing). A memo hit must never consult it:
            // an UNRUN loop cannot tick, so a synchronously-settled second
            // call is observable without reflection.
            \file_put_contents($script, "#!/bin/sh\nprintf '\\tFx,\\n'\nexit 7\n");

            $second = null;
            AsyncProbe::colorProfile(new \React\EventLoop\StreamSelectLoop())->then(function (ColorProfile $p) use (&$second): void {
                $second = $p;
            });
            $this->assertSame(
                ColorProfile::TrueColor,
                $second,
                'the settled TrueColor verdict answers in place — no second child, no loop tick',
            );
            $this->assertCount(0, $slots->getValue(), 'a memo answer books no slot');
        } finally {
            $this->disarmTerm();
            $slots->setValue(null, []);
            AsyncProbe::resetForTesting();
            @\unlink($script);
        }
    }

    /**
     * The memo policy is the sync door's for colorProfile() too: a child that
     * exits nonzero after printing a TERM cap is a completed verdict, so its
     * promotion is memoized and a repeat call settles in place without a spawn.
     */
    public function testNonZeroChildVerdictIsMemoizedLikeTheSyncDoor(): void
    {
        AsyncProbe::resetForTesting();
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $slots->setValue(null, []);

        $script = $this->plantProbe("#!/bin/sh\nprintf '\\tTc,\\n'\nexit 2\n");
        $_ENV['TERM'] = 'xterm';
        putenv('TERM=xterm');

        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            $first = null;
            AsyncProbe::colorProfile($loop)->then(function (ColorProfile $p) use (&$first): void {
                $first = $p;
            });
            $this->runUntilSettled($loop, $first);
            $this->assertSame(ColorProfile::TrueColor, $first, 'the completed child promotes whatever its exit code');

            \file_put_contents($script, "#!/bin/sh\nprintf '\\tFx,\\n'\nexit 0\n");
            $second = null;
            AsyncProbe::colorProfile(new \React\EventLoop\StreamSelectLoop())->then(function (ColorProfile $p) use (&$second): void {
                $second = $p;
            });
            $this->assertSame(ColorProfile::TrueColor, $second, 'the memoized verdict answers in place, with no second spawn');
            $this->assertCount(0, $slots->getValue(), 'a memo answer books no slot');
        } finally {
            AsyncProbe::resetForTesting();
            @\unlink($script);
        }
    }

    /**
     * CP-13: a child killed by a signal answered nothing, so it mints no memo
     * entry. The planted child prints nothing and SIGKILLs itself (react emits
     * a null exit code for an external signal death). The spawn counter pins
     * that the next call spawns again, so a TERM that advertises TrueColor is
     * not demoted for the life of the process by one transient kill.
     */
    public function testSignalKilledChildMintsNoMemoEntryAndTheNextCallRespawns(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('the planted /bin/sh stub needs a POSIX shell.');
        }

        AsyncProbe::resetForTesting();
        $log = \tempnam(\sys_get_temp_dir(), 'cp13kill');
        $this->assertIsString($log);
        $script = $this->plantProbe('#!/bin/sh' . "\n" . 'echo spawn >> ' . \escapeshellarg($log) . "\n" . "kill -KILL \$\$\n");
        $_ENV['TERM'] = 'xterm';
        putenv('TERM=xterm');

        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            $first = null;
            AsyncProbe::colorProfile($loop)->then(function (ColorProfile $p) use (&$first): void {
                $first = $p;
            });
            $this->runUntilSettled($loop, $first);
            $this->assertNotNull($first, 'the killed child still settles the caller');
            $this->assertSame(
                [],
                (new \ReflectionProperty(AsyncProbe::class, 'settledMemo'))->getValue(),
                'a signal-killed child mints no memo entry',
            );

            $second = null;
            $loop2 = new \React\EventLoop\StreamSelectLoop();
            AsyncProbe::colorProfile($loop2)->then(function (ColorProfile $p) use (&$second): void {
                $second = $p;
            });
            $this->runUntilSettled($loop2, $second);
            $this->assertNotNull($second);
            $this->assertSame(
                2,
                \substr_count((string) \file_get_contents($log), 'spawn'),
                'with no memo entry the next call spawns a fresh child',
            );
        } finally {
            AsyncProbe::resetForTesting();
            @\unlink($script);
            @\unlink($log);
        }
    }

    /**
     * A signal kill answers no dump, on both doors. The planted child prints a
     * Tc (truecolor) capability and then SIGKILLs itself; the async door must
     * settle to the chain answer (Ansi256 for xterm-256color), never promote
     * from the partial stdout, exactly as Probe::colorProfile() does.
     */
    public function testSignalKilledChildWithATcPrefixNeverPromotesAndSettlesToTheChain(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('the planted /bin/sh stub needs a POSIX shell.');
        }

        AsyncProbe::resetForTesting();
        $script = $this->plantProbe("#!/bin/sh\nprintf '\\tTc,\\n'\nkill -KILL \$\$\n");
        $_ENV['TERM'] = 'xterm-256color';
        putenv('TERM=xterm-256color');

        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            $profile = null;
            AsyncProbe::colorProfile($loop)->then(function (ColorProfile $p) use (&$profile): void {
                $profile = $p;
            });
            $this->runUntilSettled($loop, $profile);

            $this->assertSame(
                ColorProfile::Ansi256,
                $profile,
                'a signal-killed child answers no dump: the partial Tc prefix must not promote past the chain answer',
            );
            $this->assertSame(
                [],
                (new \ReflectionProperty(AsyncProbe::class, 'settledMemo'))->getValue(),
                'a signal-killed child mints no memo entry',
            );
        } finally {
            AsyncProbe::resetForTesting();
            @\unlink($script);
        }
    }

    public function testNegativeVerdictIsTermStaticWhileTheEnvRungIsReDerived(): void
    {
        // The child proved this TERM advertises no promotion; the ANSWER to
        // a later call still comes from the CURRENT chain — env drift must
        // never be served stale (that is why negatives store the sentinel,
        // not a frozen profile).
        AsyncProbe::resetForTesting();
        $script = $this->plantProbe("#!/bin/sh\nprintf '\\tFx,\\n'\n");
        $_ENV['TERM'] = 'VT100';
        putenv('TERM=VT100');

        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            $first = null;
            AsyncProbe::colorProfile($loop)->then(function (ColorProfile $p) use (&$first): void {
                $first = $p;
            });
            $this->runUntilSettled($loop, $first);
            $this->assertSame(ColorProfile::Ansi, $first, 'VT100 known family, no Tc in the dump');

            $_ENV['COLORTERM'] = 'yes';
            putenv('COLORTERM=yes');
            // A Tc-printing replacement: if a fresh child ran it, the
            // answer would be TrueColor; the negative memo re-derives the
            // env rung from the current chain instead — Ansi256.
            \file_put_contents($script, "#!/bin/sh\nprintf '\\tTc,\\n'\n");

            $second = null;
            AsyncProbe::colorProfile(new \React\EventLoop\StreamSelectLoop())->then(function (ColorProfile $p) use (&$second): void {
                $second = $p;
            });
            $this->assertSame(
                ColorProfile::Ansi256,
                $second,
                'memoized no-promotion + current chain (yes=256 post CP-09): fresh env, same verdict',
            );
        } finally {
            unset($_ENV['COLORTERM']);
            putenv('COLORTERM');
            $this->disarmTerm();
            AsyncProbe::resetForTesting();
            @\unlink($script);
        }
    }

    public function testMemoKeysAreCaseFoldedAcrossTermSpellings(): void
    {
        AsyncProbe::resetForTesting();
        $script = $this->plantProbe("#!/bin/sh\nprintf '\\tTc,\\n'\n");
        $_ENV['TERM'] = 'XTTERM-256COLOR';
        putenv('TERM=XTTERM-256COLOR');

        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            $first = null;
            AsyncProbe::colorProfile($loop)->then(function (ColorProfile $p) use (&$first): void {
                $first = $p;
            });
            $this->runUntilSettled($loop, $first);
            $this->assertSame(ColorProfile::TrueColor, $first);

            $_ENV['TERM'] = 'xtterm-256color';
            putenv('TERM=xtterm-256color');
            \file_put_contents($script, "#!/bin/sh\nprintf '\\tFx,\\n'\nexit 7\n");

            $second = null;
            AsyncProbe::colorProfile(new \React\EventLoop\StreamSelectLoop())->then(function (ColorProfile $p) use (&$second): void {
                $second = $p;
            });
            $this->assertSame(
                ColorProfile::TrueColor,
                $second,
                'the lowercase re-spelling hits the case-folded entry (InfocmpBinary dump-memo idiom)',
            );
        } finally {
            $this->disarmTerm();
            AsyncProbe::resetForTesting();
            @\unlink($script);
        }
    }

    private function plantProbe(string $body): string
    {
        // House binary-stub shape (M10 precedent): tempnam script + the
        // InfocmpBinary path seam stuffed by reflection.
        $path = \tempnam(\sys_get_temp_dir(), 'cp13');
        $this->assertIsString($path);
        \file_put_contents($path, $body);
        \chmod($path, 0755);
        (new \ReflectionProperty(InfocmpBinary::class, 'path'))->setValue(null, $path);

        return $path;
    }

    private function disarmTerm(): void
    {
        unset($_ENV['TERM']);
        putenv('TERM');
        (new \ReflectionProperty(InfocmpBinary::class, 'path'))->setValue(null, null);
    }

    private function runUntilSettled(\React\EventLoop\StreamSelectLoop $loop, mixed &$resolved, float $budget = 8.0): void
    {
        if ($resolved !== null) {
            return;
        }
        $poll = null;
        $watchdog = $loop->addTimer($budget, static function () use ($loop): void {
            $loop->stop();
        });
        $poll = $loop->addPeriodicTimer(0.005, static function () use ($loop, &$resolved, &$poll, $watchdog): void {
            if ($resolved === null) {
                return;
            }
            $loop->cancelTimer($watchdog);
            if ($poll !== null) {
                $loop->cancelTimer($poll);
            }
            $loop->stop();
        });
        $loop->run();
    }

    /**
     * @return array<int, array{process: \\React\\ChildProcess\\Process, deadline: float}>
     */
    private static function fakeSlots(int $count, float $deadline): array    {
        $slots = [];
        for ($i = 0; $i < $count; $i++) {
            $slots[$i + 1] = ['process' => new \React\ChildProcess\Process('sleep 30'), 'deadline' => $deadline];
        }

        return $slots;
    }

    public function testDeprecatedUnderscoreAliasStillDrainsBothStatics(): void
    {
        // CP-42: `_reset()` survives only as a deprecated delegate — pin the
        // wiring on this side too: seed the CP-13 memo, drain through the
        // alias, observe it empty (reflection is legitimate HERE precisely
        // because the seam contract is the subject).
        $memo = new \ReflectionProperty(AsyncProbe::class, 'settledMemo');
        $memo->setValue(null, ['alias-term' => null]);

        AsyncProbe::_reset();

        $this->assertSame([], $memo->getValue(), 'the deprecated alias must reach the memo drain');
    }

    private static function clearSlots(\ReflectionProperty $counter): void
    {
        foreach ($counter->getValue() as $slot) {
            $slot['process']->terminate(defined('SIGKILL') ? \SIGKILL : 9);
        }
        $counter->setValue(null, []);
    }
}

/**
 * Loop double for the CP-14 start-throw pin: it refuses the child's stream
 * watchers exactly like a poisoned or shut-down loop would, so
 * Process::start() throws AFTER proc_open succeeded — the one shape that
 * proves the spawn catch releases the slot and settles from the chain.
 * Every other LoopInterface member is out of contract for that path and
 * shouts if the spawn flow ever reaches it.
 */
final class ThrowingProbeLoop implements \React\EventLoop\LoopInterface
{
    public function addReadStream($stream, $listener)
    {
        throw new \RuntimeException('test loop refuses stream watchers');
    }

    public function addWriteStream($stream, $listener)
    {
        throw new \RuntimeException('test loop refuses stream watchers');
    }

    public function removeReadStream($stream)
    {
        throw new \BadMethodCallException('out of contract for the spawn-failure path');
    }

    public function removeWriteStream($stream)
    {
        throw new \BadMethodCallException('out of contract for the spawn-failure path');
    }

    public function addTimer($interval, $callback)
    {
        throw new \BadMethodCallException('out of contract for the spawn-failure path');
    }

    public function addPeriodicTimer($interval, $callback)
    {
        throw new \BadMethodCallException('out of contract for the spawn-failure path');
    }

    public function cancelTimer(\React\EventLoop\TimerInterface $timer)
    {
        throw new \BadMethodCallException('out of contract for the spawn-failure path');
    }

    public function futureTick($listener)
    {
        throw new \BadMethodCallException('out of contract for the spawn-failure path');
    }

    public function addSignal($signal, $listener)
    {
        throw new \BadMethodCallException('out of contract for the spawn-failure path');
    }

    public function removeSignal($signal, $listener)
    {
        throw new \BadMethodCallException('out of contract for the spawn-failure path');
    }

    public function run()
    {
        throw new \BadMethodCallException('out of contract for the spawn-failure path');
    }

    public function stop()
    {
        throw new \BadMethodCallException('out of contract for the spawn-failure path');
    }
}

