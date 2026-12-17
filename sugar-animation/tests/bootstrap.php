<?php

declare(strict_types=1);

/*
 * The skip-roster RECORDER for sugar-animation's suite, installed by
 * tests/SkipRosterCensusTest.php's child `phpunit` runs through
 * `--bootstrap`.
 *
 * This is the house SuiteSkipRoster genre's observation half, mirrored from
 * candy-code/tests/Support/SuiteSkipRoster.php (the genre itself was minted
 * in sugar-crush at 73dece8b47, "assert the suite's skip roster by name
 * instead of by eye (E438)"; sugar-crush is no longer in this tree, so
 * candy-code is the living exemplar). What is deliberately NOT copied is the
 * enforcement half: candy-code installs its roster from its own bootstrap
 * because its phpunit.xml points `bootstrap` at `tests/bootstrap.php`, and
 * it exits 1 from a shutdown handler. Here the main suite's phpunit.xml
 * still bootstraps `vendor/autoload.php` (changing it was outside this
 * step's file locks), so this file is a pure recorder: it arms ONLY when
 * SA_SKIP_ROSTER_LOG names a file, accumulates the two skip event families,
 * and writes them as JSON at shutdown. The verdict — the bidirectional
 * roster comparison — lives in SkipRosterCensusTest, which judges the
 * recorded set against the expected set and goes red there. A child run
 * therefore cannot pass a violation on its exit code and never will; the
 * parent test owns the judgement.
 *
 * Why both event families, and why they are kept apart, is the exemplar's
 * measured lesson, restated because it is the whole reason a plain
 * "Skipped: N" count is not a census:
 *
 *  - `Test\Skipped` is one test opting out from its own body, from a setUp()
 *    gate, or from a requirement attribute. It has a `Class::method` key
 *    (data-provider rows collapse to the method key; the raw per-event ids
 *    are kept too, so a second row of one method is still countable).
 *    MEASURED on this box, PHPUnit 10.5.67, 2026-12-17: a class-level
 *    `@requires extension gd` emits one `Test\Skipped` PER test method
 *    (a two-method probe class printed `Tests: 2, Skipped: 2`), above
 *    `Test\Prepared` — so every rostered key here is still observed, which
 *    is why this recorder does not need the exemplar's preparation
 *    bookkeeping at all: the census child is a complete run the parent
 *    controls, not a shutdown handler blind to the back half of the tree.
 *  - `TestSuite\Skipped` is an entire CLASS opting out (a setUpBeforeClass()
 *    markTestSkipped, or class-level metadata that PHPUnit folds to a suite
 *    skip). Its test methods never run and vanish from the `Tests:` total
 *    while the printed `Skipped:` figure moves by ONE. It carries a
 *    TestSuite, not a Test, so there is no `Class::method` to roster — the
 *    census reports it as a violation, never as an expected entry.
 *
 * Registration is wrapped in try/catch so loading this file outside a live
 * PHPUnit run (a sealed facade, a plain `php` child that merely requires
 * it) is a no-op rather than a fatal — same posture as the exemplar's
 * install().
 */

require __DIR__ . '/../vendor/autoload.php';

$saSkipRosterLog = getenv('SA_SKIP_ROSTER_LOG');

if (!\is_string($saSkipRosterLog) || $saSkipRosterLog === '') {
    return;
}

$saSkipRosterState = new \ArrayObject([
    'skipped'      => [],  // raw event id => message (rows stay distinct)
    'keys'         => [],  // Class::method => message (rows collapse)
    'suiteSkipped' => [],  // suite name => message (the unrosterable family)
]);

try {
    \PHPUnit\Event\Facade::instance()->registerSubscribers(
        new class($saSkipRosterState) implements \PHPUnit\Event\Test\SkippedSubscriber {
            public function __construct(private readonly \ArrayObject $state)
            {
            }

            public function notify(\PHPUnit\Event\Test\Skipped $event): void
            {
                $test = $event->test();

                $key = $test instanceof \PHPUnit\Event\Code\TestMethod
                    ? $test->className() . '::' . $test->methodName()
                    : $test->id();

                $skipped                  = $this->state->offsetGet('skipped');
                $skipped[$test->id()]     = $event->message();
                $this->state->offsetSet('skipped', $skipped);

                $keys                 = $this->state->offsetGet('keys');
                $keys[$key]           = $event->message();
                $this->state->offsetSet('keys', $keys);
            }
        },
        new class($saSkipRosterState) implements \PHPUnit\Event\TestSuite\SkippedSubscriber {
            public function __construct(private readonly \ArrayObject $state)
            {
            }

            public function notify(\PHPUnit\Event\TestSuite\Skipped $event): void
            {
                $suites                    = $this->state->offsetGet('suiteSkipped');
                $suites[$event->testSuite()->name()] = $event->message();
                $this->state->offsetSet('suiteSkipped', $suites);
            }
        },
    );
} catch (\Throwable) {
    return;
}

$saSkipRosterOwner = getmypid();

register_shutdown_function(static function () use ($saSkipRosterState, $saSkipRosterLog, $saSkipRosterOwner): void {
    // A pcntl child would inherit this handler and overwrite the parent's
    // bookkeeping with its own; no sugar-animation test forks today, and the
    // guard is here so the day one does, the log stays the runner's.
    if (getmypid() !== $saSkipRosterOwner) {
        return;
    }

    file_put_contents(
        $saSkipRosterLog,
        json_encode(
            [
                'skipped'      => $saSkipRosterState->offsetGet('skipped'),
                'keys'         => $saSkipRosterState->offsetGet('keys'),
                'suiteSkipped' => $saSkipRosterState->offsetGet('suiteSkipped'),
            ],
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
        ),
    );
});
