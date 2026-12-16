<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// OffLoopSenderTest::settle() arms a 0.01s periodic stop-timer on the shared
// Loop::get() and then calls run() with no deadline of its own — the suite's
// only pump for the D11-A child-process send seam. Where ext-uv is installed,
// Loop::get() auto-detects ExtUvLoop, which computes every timer deadline
// against a clock refreshed once per loop iteration: a timer armed while that
// clock is N seconds stale is short by N, so the stop-ticker and the child's
// IO bookkeeping stop agreeing with wall time in exactly the way that turns a
// bounded wait into a hang-not-fail (or an early-stop false "never settled").
//
// StreamSelectLoop refreshes its clock at arm time (Timers::add() calls
// Timers::updateTime()), so pinning it makes the periodic deadline honest on
// every host. ext-uv is not loaded on the dev box, so no test here reproduces
// red-as-proof today; the pin is preventive rather than a repair, the same
// posture sugar-async and sugar-image ship in their bootstraps.
//
// See \SugarCraft\Testing\LoopPin for the mechanism.
\SugarCraft\Testing\LoopPin::pinStableClock();
