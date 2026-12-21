<?php

declare(strict_types=1);

namespace SugarCraft\ColorProfile\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\ColorProfile\AsyncProbe;

/**
 * Structural + slot-hygiene pins for the bounded async probe (fixes
 * DC3/NIT-A/DM2/MT8). Behavior-side siblings live in {@see AsyncProbeTest}.
 *
 * These scan src/AsyncProbe.php the same way the existing ladder test scans
 * it: a handler-signature regression or a re-spotted blocking sync call is
 * invisible to behavior tests that cannot drive a SIGKILL through a test
 * loop, but must not survive review either. (That concession held until
 * CP-28: the deadline-seam band at the bottom of this file drives a real
 * SIGTERM→SIGKILL escalation; the needles above stay as cheap prose guards.)
 */
final class AsyncProbeBoundedTest extends TestCase
{
    protected function tearDown(): void
    {
        // plantBinary() stuffs a temp file into InfocmpBinary's static path memo.
        // Drop the memo so the planted (since unlinked) binary cannot outlive its
        // test and answer for the next file in the same process.
        \SugarCraft\ColorProfile\Probe\InfocmpBinary::reset();
        parent::tearDown();
    }

    private static function src(): string
    {
        $src = file_get_contents(__DIR__ . '/../src/AsyncProbe.php');
        self::assertIsString($src);
        return $src;
    }

    public function testExitHandlerAcceptsTheNullExitCodeASignalKillCarries(): void
    {
        // DC3: react/child-process emits (null, SIGKILL) when the child died
        // by signal. With the old strict `int $exitCode` the TypeError was
        // raised inside Loop::run() — killing the EMBEDDING application's
        // loop, not just this probe.
        self::assertStringContainsString('function (?int $exitCode', self::src());
    }

    public function testGraceKillTimerIsCancelledOnSettle(): void
    {
        // NIT-A: the exit/error handlers must cancel BOTH ladder rungs, or a
        // fast-exiting child still receives a stray SIGKILL at grace time.
        self::assertStringContainsString('cancelTimer($timeoutTimer)', self::src());
        self::assertStringContainsString('cancelTimer($graceTimer)', self::src());
    }

    public function testAsyncSettlesNeverRunTheBlockingSyncProbe(): void
    {
        // DM2: the ONLY sanctioned call of the synchronous full probe is the
        // null-$loop branch (a caller with no loop cannot block anything).
        // Every child-related settle path must compose from the chain.
        self::assertSame(
            1,
            substr_count(self::src(), 'Probe::colorProfile('),
            'async settles must come from the chain, not the blocking sync probe',
        );
    }

    public function testTheLoopContractIsExplicitNoSingletonPickupNoGetLoopSeam(): void
    {
        // CP-14: react/event-loop 1.x Loop::get() lazily CREATES its
        // singleton, so an "is there a loop?" probe could never answer no
        // and the documented sync fallback was dead code. The surface now
        // takes the loop as a parameter and spawns only on what it is given;
        // these needles keep the foot-gun from creeping back.
        $src = self::src();
        self::assertStringNotContainsString('Loop::get(', $src, 'the singleton must never be picked up implicitly');
        self::assertStringNotContainsString('function getLoop', $src, 'the always-true getLoop() seam is deleted');
        // cp-S06 widened the door with the trailing hermetic $env map; the
        // guard's point stands — the loop stays the FIRST explicit parameter
        // and no singleton is ever picked up.
        self::assertStringContainsString('colorProfile(?LoopInterface $loop = null, array $env = [])', $src, 'the loop is an explicit parameter');
    }

    public function testSpawnFailuresReleaseTheSlotAndReclaimReaps(): void
    {
        // CP-14 structural twins of the behavior pins in {@see AsyncProbeTest}:
        // start() (and the constructor) sit in a try whose catch releases the
        // booked slot, and stale reclamation calls the vendor reaper — a
        // terminate()-only reclaim leaves a zombie per abandoned child, which
        // is precisely what "kills children whose loop was abandoned" always
        // promised and did not do.
        //
        // cp-S09 (2026-12-21) closed the two gaps this prose used to leave
        // open, and the behavior pins live in {@see AsyncProbeForkOwnershipTest}:
        // a row inherited by a forked child was reclaimed (i.e. signaled and
        // proc_close'd) although the child belonged to the PARENT, and the
        // deadline rung released the slot BEFORE the grace timer reaped the
        // child, so a loop stopped inside that window stranded a TERM'd child
        // no sweeper could see. The needles below keep both slips cheap to
        // catch even where a fork cannot be driven.
        $src = self::src();
        self::assertStringContainsString('$process->start($loop);', $src);
        self::assertStringContainsString('} catch (\Throwable) {', $src, 'fallible spawn calls must sit behind a catch');
        self::assertStringContainsString(
            'self::killAndReap($slot[\'process\']);',
            $src,
            'reclaim must reap, not only kill (CP-28 safe form: never close() on a possibly-dead handle)',
        );
        self::assertStringContainsString(
            'self::killAndReap($process);',
            $src,
            'the grace rung must kill AND reap through the handler path, or the killed child is never observed',
        );
        self::assertStringContainsString(
            "'owner' => \\getmypid(),",
            $src,
            'cp-S09: every booked row must name the pid that owns the child, or a fork cannot tell its rows from the parent\'s',
        );
        self::assertStringContainsString(
            "if ((\$slot['owner'] ?? null) !== \$me) {",
            $src,
            'cp-S09: reclaim must DROP a foreign-pid row, never signal or proc_close it',
        );
        self::assertStringContainsString(
            'self::$pendingReap[$token]',
            $src,
            'cp-S09: the released child must be booked in the pending-reap ledger the sweeper also drains',
        );
    }

    public function testTheHandleProbeNamesTheVendorPropertyAndBothSitesRouteThroughTheGuard(): void
    {
        // cp-S10 (sugar-colorprofile-006): the two handle reads were raw
        // reflection on react/child-process's PRIVATE $process — a vendor
        // bump that renames it turned ReflectionException into a synchronous
        // escape from spawnInfocmp() or a fatal inside Loop::run(). The guard
        // defaults to "handle open" (the SIGKILL + proc_close below every
        // site is the safety net), and THIS test is the vendor-bump alarm:
        // property_exists reddens the moment the literal name stops being
        // the vendor's, instead of the probe crashing at runtime.
        $src = self::src();
        self::assertTrue(
            \property_exists(\React\ChildProcess\Process::class, 'process'),
            'react/child-process renamed its private $process — update the literal the handle probe reads',
        );
        self::assertStringContainsString("private static string \$handleProperty = 'process';", $src, 'the guard names the vendor property literally');
        self::assertStringContainsString('} catch (\ReflectionException) {', $src, 'the handle read sits under a ReflectionException guard');
        self::assertStringNotContainsString(
            "(new \\ReflectionProperty(\$process, 'process'))",
            $src,
            'no raw vendor-handle reflection may bypass the guard',
        );
        self::assertSame(
            2,
            \substr_count($src, 'self::childHandleOpen($process)'),
            'the reap site and the spawn catch both route through the guard',
        );
    }

    public function testHandleProbeDefaultsToOpenWhenThePropertyCannotBeRead(): void
    {
        // cp-S10 helper arm: a never-started Process carries a null handle
        // (the probe says closed, nothing to kill); under a forced
        // ReflectionException the same object must answer OPEN — the seat's
        // safety-net ruling: a false kill on a dead child is a no-op, a
        // false "dead" on a live child strands it.
        $helper = new \ReflectionMethod(AsyncProbe::class, 'childHandleOpen');
        $seam = new \ReflectionProperty(AsyncProbe::class, 'handleProperty');
        $process = new \React\ChildProcess\Process('true');

        try {
            self::assertFalse($helper->invoke(null, $process), 'an unstarted child has no open handle');
            $seam->setValue(null, 'renamedByAVendorBump');
            self::assertTrue(
                $helper->invoke(null, $process),
                'a forced ReflectionException must default to handle-open',
            );
        } finally {
            AsyncProbe::resetForTesting();
        }
    }

    public function testSpawnDispatchesAreWrappedWithTheFallbackSettle(): void
    {
        // cp-S10 (sugar-colorprofile-038) shape needles: neither verdict
        // callback may reach the deferred unwrapped, and both public doors
        // must hand spawnInfocmp their documented fallback (chain answer for
        // colorProfile(), null dump for report()).
        $src = self::src();
        self::assertStringContainsString('self::settleWithFallback($deferred, $onLadder, $fallback);', $src);
        self::assertStringContainsString('self::settleWithFallback($deferred, $onExit, $fallback, $exitCode, $stdout);', $src);
        self::assertStringNotContainsString('$deferred->resolve($onLadder())', $src, 'the ladder dispatch must not return to its unwrapped shape');
        self::assertStringNotContainsString('$deferred->resolve($onExit(', $src, 'the exit dispatch must not return to its unwrapped shape');
        self::assertSame(
            2,
            \substr_count($src, 'cp-S10: a verdict closure that throws'),
            'both public doors hand spawnInfocmp a fallback',
        );
    }

    public function testChildStderrIsDrainedIntoABoundedBuffer(): void
    {
        // MT8: an unread stderr pipe lets a chatty infocmp block on a full
        // buffer and die on the kill ladder; the drain is capped, not unbounded.
        //
        // The pump shape is pinned too: react/child-process ^0.6 never emits
        // 'stdout'/'stderr' Process events — the child pipes are public STREAM
        // PROPERTIES created inside start() — and the exit handler must read
        // the accumulator by reference or it judges a stale empty string.
        // The old dead-shape assertion is flipped to the live one in the same
        // commit as the fix; a revert to either flaw reddens this test.
        $src = self::src();
        self::assertStringContainsString('$process->stderr?->on(\'data\'', $src);
        self::assertStringContainsString('$process->stdout?->on(\'data\'', $src);
        self::assertStringContainsString('use ($deferred, &$stdout', $src);
        self::assertStringNotContainsString("\$process->on('stderr'", $src, 'the dead event name must not return');
        self::assertStringNotContainsString("\$process->on('stdout'", $src, 'the dead event name must not return');
        self::assertStringContainsString('STDERR_CAP_BYTES', $src);
        // The stderr cut is exact, like stdout: the room left under the
        // ceiling bounds the appended slice. A per-chunk `strlen < CAP` guard
        // appends a whole read and overshoots the ceiling (the master shape).
        self::assertStringContainsString('self::STDERR_CAP_BYTES - \strlen($stderr)', $src, 'the stderr cut must be exact, not per-chunk');
        self::assertStringNotContainsString('\strlen($stderr) < self::STDERR_CAP_BYTES', $src, 'a per-chunk stderr guard overshoots the ceiling');
    }

    public function testChildStdoutIsCappedIntoABoundedBuffer(): void
    {
        // M10: the stdout accumulator was a bare append — a pathological child
        // grew it without end before the capability scan ever judged it. The
        // pump must carry the same keep-a-prefix guard as stderr: a ceiling
        // check around the append, not a raw concatenation. The behavior-side
        // pin (a Tc line beyond the cap never lands) is in AsyncProbeReportTest
        // (testStdoutCapIsExactAcrossASingleLargeRead).
        $src = self::src();
        self::assertStringContainsString('self::STDOUT_CAP_BYTES', $src);
        self::assertStringContainsString('self::STDOUT_CAP_BYTES - \strlen($stdout)', $src);
        self::assertStringNotContainsString('\strlen($stdout) < self::STDOUT_CAP_BYTES', $src, 'a per-chunk append guard overshoots the ceiling');

        $const = (new \ReflectionClass(AsyncProbe::class))->getReflectionConstant('STDOUT_CAP_BYTES');
        self::assertNotFalse($const, 'stdout needs its own named ceiling, mirroring stderr');
        self::assertSame(8192, $const->getValue(), 'the ceiling is the documented 8 KiB');
    }

    public function testConcurrencyCeilingIsAPublicDocumentedKnob(): void
    {
        $const = (new \ReflectionClass(AsyncProbe::class))->getReflectionConstant('MAX_CONCURRENT_PROBES');
        self::assertNotFalse($const);
        self::assertTrue($const->isPublic(), 'README documents it as the ceiling callers are told about');
        self::assertSame(4, $const->getValue());
    }

    public function testResetSeamClearsTheStaticSlotTable(): void
    {
        $slots = new \ReflectionProperty(AsyncProbe::class, 'inFlight');
        $pending = new \ReflectionProperty(AsyncProbe::class, 'pendingReap');
        $token = new \ReflectionProperty(AsyncProbe::class, 'nextToken');

        $slots->setValue(null, [1 => ['process' => new \React\ChildProcess\Process('true'), 'deadline' => 0.0, 'owner' => \getmypid()]]);
        // cp-S09: the pending-reap ledger is a third static a case can leave
        // behind; a drain that missed it would hand the next case a child it
        // has no handle to wait for.
        $pending->setValue(null, [1 => ['process' => new \React\ChildProcess\Process('true'), 'owner' => \getmypid()]]);
        $token->setValue(null, 42);

        AsyncProbe::resetForTesting();

        self::assertSame([], $slots->getValue());
        self::assertSame([], $pending->getValue(), 'the pending-reap ledger must drain with the slot table');
        self::assertSame(1, $token->getValue());
    }

    public function testEveryInfocmpLaunchPassesTheSharedMinimalEnvironment(): void
    {
        // M7 structural: every exec site must hand the child the shared
        // minimal environment builder — the behavior pins live in
        // tests/Probe/InfocmpEnvPurityTest.php; these needles make a silent
        // slip back to an inherited-env launch red even if those hosts die.
        // CP-11 moved the synchronous launches behind one bounded door
        // (InfocmpBinary::runBounded), so the needles follow: Probe.php and
        // TerminalProbe.php must carry NO proc_open call site at all, and
        // the door itself must launch under childEnvironment.
        $async = self::src();
        self::assertStringContainsString(
            'new Process($command, null, InfocmpBinary::childEnvironment($term))',
            $async,
            'the async child must launch with the minimal environment',
        );

        $root = \dirname(__DIR__);
        $door = (string) \file_get_contents($root . '/src/Probe/InfocmpBinary.php');
        self::assertStringContainsString(
            'self::childEnvironment($term)',
            $door,
            'the bounded sync door must carry the minimal environment',
        );

        $sync = (string) \file_get_contents($root . '/src/Probe.php');
        self::assertStringNotContainsString(
            'proc_open(',
            $sync,
            'CP-11: the sync face must not launch a child of its own anymore',
        );

        $terminal = (string) \file_get_contents($root . '/src/Probe/TerminalProbe.php');
        self::assertStringNotContainsString(
            'proc_open(',
            $terminal,
            'CP-11: the terminal probe phase-2 leg must answer through the door',
        );
    }

    /**
     * CP-28 behavior pin (i) (sugar-colorprofile-029): a TERM-ignoring child
     * must die on the grace SIGKILL and be reaped. The spelling needles above
     * can only prove the source MENTIONS the ladder; this drives a real
     * escalation over the CP-28 deadline seam (1 s TERM, 1 s KILL) against a
     * single-process fixture that traps TERM away.
     */
    public function testTheGraceKillActuallyKillsAndReapsATermIgnoringChild(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX signal semantics (trap, SIGKILL) are not available here.');
        }

        $term = 'xterm-256color';
        $saved = $this->armCleanEnv();
        $_ENV['TERM'] = $term;
        \putenv("TERM={$term}");
        $path = $this->plantBinary("#!/bin/sh\ntrap '' TERM\nwhile :; do :; done\n");

        $process = null;
        $exit = null;
        $exitAt = null;
        $settled = null;
        $settleAt = null;
        $t0 = \microtime(true);

        AsyncProbe::setDeadlinesForTesting(1, 1);
        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            AsyncProbe::colorProfile($loop)->then(static function (\SugarCraft\ColorProfile\ColorProfile $p) use (&$settled, &$settleAt, $t0): void {
                $settled = $p;
                $settleAt = \microtime(true) - $t0;
            });

            $capture = $loop->addPeriodicTimer(0.05, static function () use ($loop, &$process, &$capture, &$exit, &$exitAt, $t0): void {
                $slots = (new \ReflectionProperty(AsyncProbe::class, 'inFlight'))->getValue();
                if ($slots === []) {
                    return;
                }
                $process = $slots[array_key_first($slots)]['process'];
                $process->on('exit', static function (?int $code, ?int $signal) use (&$exit, &$exitAt, $t0): void {
                    $exit = [$code, $signal];
                    $exitAt = \microtime(true) - $t0;
                });
                $loop->cancelTimer($capture);
            });
            $loop->addTimer(3.2, static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();

            self::assertNotNull($process, 'the slot must be capturable before the deadline releases it');
            self::assertNotNull($settled, 'the deadline arm must settle the caller with the chain answer');
            self::assertSame(
                \SugarCraft\ColorProfile\ColorProfile::Ansi256,
                $settled,
                'a ladder-killed child proves nothing about the TERM; the env rung must stand',
            );
            self::assertLessThanOrEqual(2.2, $settleAt, 'the detach at the deadline must not wait for the kill');
            self::assertNotNull($exit, 'the killed child must be observed and reaped through the vendor close path');
            // On a signal death this vendor build emits proc_close()'s
            // SIGNAL NUMBER as the exit code (PHP yields the signal number
            // for signal-killed children), and the signal slot only carries
            // a value when vendor's own status refresh won the wait — so the
            // deterministic proof of WHICH rung killed is the code: the
            // TERM-immune trap guarantees 15 can never appear here, and 9 is
            // the grace rung's signature.
            self::assertSame(9, $exit[0], 'the grace rung must answer with a real SIGKILL');
            self::assertTrue(
                $exit[1] === null || $exit[1] === \SIGKILL,
                'the vendor signal slot is race-dependent on a killed child (null or SIGKILL); SIGTERM never is',
            );
            self::assertGreaterThanOrEqual(1.5, $exitAt, 'the KILL lands at deadline+grace, never before the TERM rung');
            self::assertLessThanOrEqual(2.9, $exitAt, 'the KILL lands within grace + scheduling slack');
            self::assertFalse($process->isRunning(), 'no live child survives the settle');
            self::assertNull(
                (new \ReflectionProperty(\React\ChildProcess\Process::class, 'process'))->getValue($process),
                'vendor must have proc_close-d the killed child — reaped, not merely signaled',
            );
            self::assertSame(
                [],
                (new \ReflectionProperty(AsyncProbe::class, 'inFlight'))->getValue(),
                'the slot table must drain',
            );
            self::assertSame(
                [],
                (new \ReflectionProperty(AsyncProbe::class, 'settledMemo'))->getValue(),
                'a grace-killed child answered nothing: it mints no memo entry (CP-13), and the late exit must not memoize its partial dump',
            );
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->terminate(\defined('SIGKILL') ? \SIGKILL : 9);
            }
            if ($process !== null) {
                // CP-28 lesson: close() on a dead-but-unreaped handle
                // re-enters itself through the stream-close handler — drive
                // the same canonical path the library uses (the handler's
                // single close reaps; an already-closed handle no-ops).
                $process->stdout?->close();
                $process->stderr?->close();
                $process->stdin?->close();
            }
            AsyncProbe::resetForTesting();
            $this->restoreEnv($saved);
            unset($_ENV['TERM']);
            \putenv('TERM');
            @\unlink($path);
        }
    }

    /**
     * CP-28 behavior pin (ii): the positive control — a child that HONOURS
     * SIGTERM exits at the deadline rung with a clean status, never needing
     * the grace kill (5 s grace vs ~1 s to exit). The deadline rung sent the
     * TERM, so the child answered nothing of its own and mints no memo entry.
     */
    public function testATermHonoringChildExitsAtTheDeadlineRungWithoutWaitingForGrace(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX signal semantics (trap, SIGTERM) are not available here.');
        }

        $term = 'xterm-256color';
        $saved = $this->armCleanEnv();
        $_ENV['TERM'] = $term;
        \putenv("TERM={$term}");
        // One stdout byte on purpose: react's read streams self-close on EOF
        // once data has flowed (the established fixture behavior), so the
        // handler's exit at ~the deadline is observed WITHOUT the grace rung.
        // 'x' is not a terminfo cap — the CP-13 verdict stays negative.
        $path = $this->plantBinary("#!/bin/sh\ntrap 'exit 0' TERM\nprintf x\nwhile :; do :; done\n");

        $process = null;
        $exit = null;
        $exitAt = null;
        $settled = null;
        $t0 = \microtime(true);

        // Grace deliberately LONGER than the whole run: reaching the KILL
        // rung would push the observed exit past the assertions below.
        AsyncProbe::setDeadlinesForTesting(1, 5);
        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            AsyncProbe::colorProfile($loop)->then(static function (\SugarCraft\ColorProfile\ColorProfile $p) use (&$settled, $t0): void {
                $settled = $p;
            });

            $capture = $loop->addPeriodicTimer(0.05, static function () use ($loop, &$process, &$capture, &$exit, &$exitAt, $t0): void {
                $slots = (new \ReflectionProperty(AsyncProbe::class, 'inFlight'))->getValue();
                if ($slots === []) {
                    return;
                }
                $process = $slots[array_key_first($slots)]['process'];
                $process->on('exit', static function (?int $code, ?int $signal) use (&$exit, &$exitAt, $t0): void {
                    $exit = [$code, $signal];
                    $exitAt = \microtime(true) - $t0;
                });
                $loop->cancelTimer($capture);
            });
            $loop->addTimer(2.6, static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();

            self::assertNotNull($settled, 'the TERM rung settles the caller at the deadline');
            self::assertNotNull($exit, 'the TERM-honoring child must be observed and reaped');
            self::assertLessThanOrEqual(
                1.95,
                $exitAt,
                'the exit must land on the TERM rung, long before the 5 s grace — the KILL never fired',
            );
            self::assertSame([0, null], $exit, 'a handler exit carries status 0 and no kill signal — the grace KILL never fired');
            self::assertFalse($process->isRunning());
            self::assertSame(
                [],
                (new \ReflectionProperty(AsyncProbe::class, 'settledMemo'))->getValue(),
                'the deadline rung terminated this child, so it answered nothing and mints no memo entry (CP-13)',
            );
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->terminate(\defined('SIGKILL') ? \SIGKILL : 9);
            }
            if ($process !== null) {
                // CP-28 lesson: close() on a dead-but-unreaped handle
                // re-enters itself through the stream-close handler — drive
                // the same canonical path the library uses (the handler's
                // single close reaps; an already-closed handle no-ops).
                $process->stdout?->close();
                $process->stderr?->close();
                $process->stdin?->close();
            }
            AsyncProbe::resetForTesting();
            $this->restoreEnv($saved);
            unset($_ENV['TERM']);
            \putenv('TERM');
            @\unlink($path);
        }
    }

    /**
     * The late-exit guard on the colorProfile() surface (the report() twin is
     * pinned in AsyncProbeReportTest). The child prints a TrueColor cap BEFORE
     * the deadline, ignores TERM, and is KILLed by the grace rung. The deadline
     * rung has already settled the caller and booked its recorded miss, so the
     * late exit must not run the completion closure: without the $laddered
     * guard that closure reads the printed Tc line and overwrites the miss with
     * TrueColor, which every later call on this TERM would then serve.
     */
    public function testLateExitAfterTheDeadlineRungCannotPromoteTheMemo(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX signal semantics (trap, SIGKILL) are not available here.');
        }

        $term = 'xterm-256color';
        $saved = $this->armCleanEnv();
        $_ENV['TERM'] = $term;
        \putenv("TERM={$term}");
        $path = $this->plantBinary("#!/bin/sh\nprintf '\\tTc,\\n'\ntrap '' TERM\nwhile :; do :; done\n");

        $process = null;
        $exit = null;
        $settled = null;

        AsyncProbe::setDeadlinesForTesting(1, 1);
        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            AsyncProbe::colorProfile($loop)->then(static function (\SugarCraft\ColorProfile\ColorProfile $p) use (&$settled): void {
                $settled = $p;
            });

            $capture = $loop->addPeriodicTimer(0.05, static function () use ($loop, &$process, &$capture, &$exit): void {
                $slots = (new \ReflectionProperty(AsyncProbe::class, 'inFlight'))->getValue();
                if ($slots === []) {
                    return;
                }
                $process = $slots[array_key_first($slots)]['process'];
                $process->on('exit', static function (?int $code) use (&$exit): void {
                    $exit = $code ?? -1;
                });
                $loop->cancelTimer($capture);
            });
            // Run past the KILL rung (deadline 1 s + grace 1 s) so the late exit is delivered.
            $loop->addTimer(3.2, static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();

            self::assertNotNull($process, 'the slot must be capturable before the deadline releases it');
            self::assertSame(
                \SugarCraft\ColorProfile\ColorProfile::Ansi256,
                $settled,
                'the deadline rung settles the caller with the env rung, not the printed Tc line',
            );
            self::assertNotNull($exit, 'the KILLed child must exit inside the run, after the deadline settle');
            self::assertSame(
                [],
                (new \ReflectionProperty(AsyncProbe::class, 'settledMemo'))->getValue(),
                'the late exit must not memoize the printed Tc line: a ladder-killed child mints no entry (CP-13)',
            );
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->terminate(\defined('SIGKILL') ? \SIGKILL : 9);
            }
            if ($process !== null) {
                $process->stdout?->close();
                $process->stderr?->close();
                $process->stdin?->close();
            }
            AsyncProbe::resetForTesting();
            $this->restoreEnv($saved);
            unset($_ENV['TERM']);
            \putenv('TERM');
            @\unlink($path);
        }
    }

    /**
     * cp-S10 behavior pin (sugar-colorprofile-006): the handle read inside
     * killAndReap — reached from the grace-timer callback — may not fatal
     * inside Loop::run(). A TERM-ignoring child is driven through the real
     * ladder with the vendor property renamed (the seam), so the grace KILL
     * runs on a handle the probe cannot read and defaults OPEN: the SIGKILL
     * + close/proc_close safety net still reaps the child and the embedding
     * loop survives the rung.
     */
    public function testTheGraceKillSurvivesAForcedReflectionException(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX signal semantics (trap, SIGKILL) are not available here.');
        }

        $term = 'xterm-256color';
        $saved = $this->armCleanEnv();
        $_ENV['TERM'] = $term;
        \putenv("TERM={$term}");
        $path = $this->plantBinary("#!/bin/sh\ntrap '' TERM\nwhile :; do :; done\n");

        $process = null;
        $settled = null;

        AsyncProbe::setDeadlinesForTesting(1, 1);
        (new \ReflectionProperty(AsyncProbe::class, 'handleProperty'))->setValue(null, 'renamedByAVendorBump');
        try {
            $loop = new \React\EventLoop\StreamSelectLoop();
            AsyncProbe::colorProfile($loop)->then(static function (\SugarCraft\ColorProfile\ColorProfile $p) use (&$settled): void {
                $settled = $p;
            });

            $capture = $loop->addPeriodicTimer(0.05, static function () use ($loop, &$process, &$capture): void {
                $slots = (new \ReflectionProperty(AsyncProbe::class, 'inFlight'))->getValue();
                if ($slots === []) {
                    return;
                }
                $process = $slots[array_key_first($slots)]['process'];
                $loop->cancelTimer($capture);
            });
            $loop->addTimer(3.2, static function () use ($loop): void {
                $loop->stop();
            });
            // Without the guard this run dies on the grace rung: the
            // ReflectionException would escape the timer callback and take
            // the embedding application's loop with it.
            $loop->run();

            self::assertNotNull($process, 'the slot must be capturable before the deadline releases it');
            self::assertNotNull($settled, 'the deadline arm must settle the caller despite the unreadable handle');
            self::assertSame(
                \SugarCraft\ColorProfile\ColorProfile::Ansi256,
                $settled,
                'the chain answer stands, exactly as the readable-handle ladder gives it',
            );
            self::assertFalse($process->isRunning(), 'no live child survives the run');
            self::assertNull(
                (new \ReflectionProperty(\React\ChildProcess\Process::class, 'process'))->getValue($process),
                'defaulting to handle-open must still kill AND reap: the vendor handle is gone',
            );
            self::assertSame(
                [],
                (new \ReflectionProperty(AsyncProbe::class, 'inFlight'))->getValue(),
                'the slot table must drain',
            );
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->terminate(\defined('SIGKILL') ? \SIGKILL : 9);
            }
            if ($process !== null) {
                $process->stdout?->close();
                $process->stderr?->close();
                $process->stdin?->close();
            }
            AsyncProbe::resetForTesting();
            $this->restoreEnv($saved);
            unset($_ENV['TERM']);
            \putenv('TERM');
            @\unlink($path);
        }
    }

    /**
     * Neutralize every key the ladder could answer TrueColor/suppression
     * from on THIS host (ambient COLORTERM would skip the spawn entirely),
     * house save/restore idiom. TERM is pinned by the callers.
     *
     * @return array<string, string|false>
     */
    private function armCleanEnv(): array
    {
        $saved = [];
        foreach ([
            'CLICOLOR_FORCE', 'FORCE_COLOR', 'NO_COLOR', 'CLICOLOR', 'COLORTERM',
            'TERM_PROGRAM', 'WT_SESSION', 'GOOGLE_CLOUD_SHELL', 'TMUX', 'STY',
        ] as $key) {
            $saved[$key] = \getenv($key);
            unset($_ENV[$key]);
            \putenv($key);
        }

        return $saved;
    }

    private function restoreEnv(array $saved): void
    {
        foreach ($saved as $key => $value) {
            if ($value === false) {
                unset($_ENV[$key]);
                \putenv($key);
                continue;
            }
            $_ENV[$key] = $value;
            \putenv("{$key}={$value}");
        }
    }

    private function plantBinary(string $body): string
    {
        // House binary-stub shape (M10 precedent): tempnam script + the
        // InfocmpBinary path seam stuffed by reflection.
        $path = \tempnam(\sys_get_temp_dir(), 'cp28');
        self::assertIsString($path);
        \file_put_contents($path, $body);
        \chmod($path, 0755);
        (new \ReflectionProperty(\SugarCraft\ColorProfile\Probe\InfocmpBinary::class, 'path'))->setValue(null, $path);

        return $path;
    }
}
