<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// Pre-rename env compat: CANDY_PTY_HANG_BUDGET was this suite's documented // @rename-keep
// watchdog knob before the package was renamed; an existing export must keep
// working during the deprecation window instead of silently arming nothing.
// Runs BEFORE HangWatchdog::install() below (install reads the budget at arm
// time) and before LoopPin (which must stay the first thing to touch
// Loop::get() — LegacyEnv::import() touches no loop).
foreach (\SugarCraft\Core\Util\LegacyEnv::import(['CANDY_PTY_' => 'SUGAR_PTY_']) as $legacy) { // @rename-keep
    \fwrite(STDERR, "warning: {$legacy} is deprecated; use the SUGAR_PTY_ prefix\n"); // @rename-keep
}

// PtyLimiterReactLoopTest and SignalForwarderReactLoopTest bound their waits with
// a timer armed on the shared Loop::get(), which is ExtUvLoop wherever ext-uv
// is installed and therefore computes deadlines against a clock refreshed only
// once per loop iteration.
//
// The demonstrably exposed one is PtyLimiterReactLoopTest::testRapidCycleInside-
// LoopDoesNotLeakSignals. Its 5s cap is armed after the 0.01s periodic that
// does the work, so a sooner-due handle ends the first poll and the periodic
// gets exactly one tick before the cap stops the loop — the assertion fails on
// `iterations == 1`, not on zero work. Injecting staleness ahead of it flips it
// between 4.5s (passes) and 4.8s (fails) here: the 5s cap less the ~0.2s the 20
// iterations need.
//
// It survives today only because it is the FIRST thing in the whole suite to
// touch Loop::get() — it constructs the loop, so the clock is fresh — and that
// is a property of file ordering, not of the test. SignalForwarderReactLoopTest
// shares the loop and is covered too, but is not itself exposed: it measured
// green at 30s of injected staleness in both shapes, because its assertion is
// already satisfied by synchronous pcntl dispatch before run() is entered.
//
// Pinning removes the dependency on that ordering. See \SugarCraft\Testing\LoopPin.
//
// The per-test `new StreamSelectLoop()` in tests/Posix/ is a different thing
// and stays: those tests need loop ISOLATION so a leaked stream or timer is
// detectable, and they get clock freshness as a side effect.
\SugarCraft\Testing\LoopPin::pinStableClock();

// E490: bound every test's wall clock so an unbounded loop in this suite can
// FAIL with a name instead of stalling forever with none. Round 55's merged
// floor take hung here for nine minutes at ~test 363/608 and had to be killed
// by pid; several loops this suite drives (PosixPump::pump()'s `while (true)`,
// MultiPump::run()'s `while (!allDone())`) have no deadline of their own unless
// the caller passes one (run()'s `$exitDeadlineSec` on both throws a typed
// PumpDeadlineExceededException), so a test built on an unbounded run can only
// hang, never fail.
//
// Installed AFTER LoopPin above because the watchdog spawns a process and
// LoopPin must be the first thing to touch Loop::get().
\SugarCraft\Pty\Tests\Support\HangWatchdog::install();
