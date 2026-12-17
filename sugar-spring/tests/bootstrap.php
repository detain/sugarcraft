<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// SP-02 (sugar-spring-002): a host exporting REDUCE_MOTION=1 (an a11y user's
// shell, or a CI runner honoring it) used to make every Spring-dependent test
// snap instead of animate — the suite was green serially only because the
// alphabetical file order ran the defensive classes first and their
// delete-on-tearDown cleared the ambient var for the rest. `--filter SpringTest`
// on such a host reddened with zero code change. Neutralize both signals once
// per process, before any spring is constructed, so no class inherits the
// ordering luck.
//
// Both snapshots colorprofile's Env::resolve() merges must be cleared: putenv()
// with the bare name removes the getenv() side, and unset() takes the $_ENV
// side (populated on hosts whose variables_order carries E). Deliberate
// reduced-motion arms (ReducedMotionTest, ReducedMotionOverrideTest,
// SpringChainTest) self-set the env per test and observe ON as before.
foreach (['REDUCE_MOTION', 'PREFERS_REDUCED_MOTION'] as $key) {
    putenv($key);
    unset($_ENV[$key]);
}

// The probe memo is process-wide (SPR-09); drop any verdict frozen before this
// point so the first probe of the run reads the neutralized environment.
\SugarCraft\Spring\Spring::resetReducedMotionProbe();

// No LoopPin::pinStableClock() here: this suite arms no timers on the shared
// Loop::get() (measured — zero Loop/sleep references under tests/), so the
// project law for timer-bounding suites does not apply.
