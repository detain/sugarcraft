<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Diagnostics;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Diagnostics\NoticeSink;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\HostProc;

/**
 * The sink's own behaviour, backend by backend.
 *
 * {@see RuntimeNoticeSinkDeliveryTest} is the one that matters — it drives the
 * whole path from a real parser in a forked child to a row in a real Chat's
 * `view()`. This file is the unit half: the clip, the caps, the de-duplication
 * window, and the two things a static must not do (leak between cases, leak
 * file descriptors).
 */
final class RuntimeNoticeSinkTest extends TestCase
{
    use HomeSandboxTrait;

    protected function setUp(): void
    {
        RuntimeNoticeSink::reset();
    }

    protected function tearDown(): void
    {
        // BOTH ENDS. A static sink that survives a test case makes one test's
        // warning another test's assertion, and — on the transport backend —
        // two fds per case across a suite this size is an fd table.
        RuntimeNoticeSink::reset();
        $this->restoreHomeSandbox();
    }

    public function testAnEmptySinkHasNothingPendingAndDrainsToNothing(): void
    {
        RuntimeNoticeSink::arm(false);

        self::assertFalse(RuntimeNoticeSink::hasPending());
        self::assertSame([], RuntimeNoticeSink::drain());
    }

    public function testTheInProcessBackendRoundTripsANotice(): void
    {
        RuntimeNoticeSink::arm(false);

        self::assertTrue(RuntimeNoticeSink::record('a parser refused a call'));
        self::assertTrue(RuntimeNoticeSink::hasPending());
        self::assertSame(['a parser refused a call'], RuntimeNoticeSink::drain());
        self::assertFalse(RuntimeNoticeSink::hasPending());
    }

    public function testAnEmptyOrWhitespaceNoticeIsRefusedRatherThanQueuedBlank(): void
    {
        RuntimeNoticeSink::arm(false);

        self::assertFalse(RuntimeNoticeSink::record(''));
        self::assertFalse(RuntimeNoticeSink::record("  \n\t "));
        self::assertSame([], RuntimeNoticeSink::drain());
    }

    public function testDrainDeDuplicatesWithinTheBatchAndKeepsTheFirst(): void
    {
        RuntimeNoticeSink::arm(false);

        RuntimeNoticeSink::record('duplicate parameter "path"');
        RuntimeNoticeSink::record('an invoke was refused');
        RuntimeNoticeSink::record('duplicate parameter "path"');

        self::assertSame(
            ['duplicate parameter "path"', 'an invoke was refused'],
            RuntimeNoticeSink::drain(),
        );
    }

    public function testDrainDoesNotDeDuplicateAcrossBatches(): void
    {
        RuntimeNoticeSink::arm(false);

        // The same warning on turn 1 and on turn 50 is two events; collapsing
        // them would tell the user the second turn was clean.
        RuntimeNoticeSink::record('the same complaint');
        self::assertSame(['the same complaint'], RuntimeNoticeSink::drain());
        RuntimeNoticeSink::record('the same complaint');
        self::assertSame(['the same complaint'], RuntimeNoticeSink::drain());
    }

    public function testTheInProcessBackendCapsAtTheLimitAndReportsTheOverflowAsARow(): void
    {
        RuntimeNoticeSink::arm(false);

        for ($i = 0; $i < RuntimeNoticeSink::NOTICE_LIMIT + 3; $i++) {
            $accepted = RuntimeNoticeSink::record("notice {$i}");
            self::assertSame($i < RuntimeNoticeSink::NOTICE_LIMIT, $accepted, "notice {$i}");
        }

        $drained = RuntimeNoticeSink::drain();

        self::assertCount(RuntimeNoticeSink::NOTICE_LIMIT + 1, $drained);
        self::assertSame(
            RuntimeNoticeSink::overflowNotice(3),
            $drained[RuntimeNoticeSink::NOTICE_LIMIT],
        );
    }

    public function testASingleOverflowUsesTheSingularForm(): void
    {
        RuntimeNoticeSink::arm(false);

        for ($i = 0; $i < RuntimeNoticeSink::NOTICE_LIMIT + 1; $i++) {
            RuntimeNoticeSink::record("notice {$i}");
        }

        $drained = RuntimeNoticeSink::drain();

        self::assertSame(
            RuntimeNoticeSink::overflowNotice(1),
            $drained[RuntimeNoticeSink::NOTICE_LIMIT],
        );
    }

    /**
     * THE NAME THIS CARRIED WAS THE OPPOSITE OF WHAT IT ASSERTS, and the body
     * was the half that was right. WHAT IT SAID: "an overflow alone is enough
     * to make the sink pending". WHAT IS TRUE NOW, derived rather than argued:
     * that state is UNREACHABLE through the public API. `record()` increments
     * the dropped counter only once the queue has reached
     * {@see RuntimeNoticeSink::NOTICE_LIMIT}, and the only thing that empties
     * the queue is `drain()`, which zeroes the counter in the same breath — so
     * `dropped > 0 && queue === []` cannot occur, and `hasPending()`'s
     * `|| self::$dropped > 0` clause is defensive rather than live. MEASURED by
     * deleting that clause: this whole file stays green. It is kept under rule
     * 6 and documented here rather than removed, because it is the clause that
     * starts mattering the moment anything other than `drain()` clears the
     * queue.
     *
     * WHAT THIS TEST ACTUALLY PINS, which is worth pinning: the overflow row is
     * SYNTHESISED at drain and stored nowhere, so a second drain must not
     * repeat it. A counter left standing would put "… and N more" into the
     * transcript on every tick for the rest of the session, and every one of
     * those rows is sent to the model again on the next turn.
     */
    public function testDrainClearsTheOverflowCounterSoTheRowIsNotRepeated(): void
    {
        RuntimeNoticeSink::arm(false);

        for ($i = 0; $i < RuntimeNoticeSink::NOTICE_LIMIT + 1; $i++) {
            RuntimeNoticeSink::record("notice {$i}");
        }

        $first = RuntimeNoticeSink::drain();
        self::assertSame(
            RuntimeNoticeSink::overflowNotice(1),
            $first[RuntimeNoticeSink::NOTICE_LIMIT],
        );

        self::assertFalse(RuntimeNoticeSink::hasPending());
        self::assertSame([], RuntimeNoticeSink::drain());

        // And a later, honest notice arrives with no tail glued to it.
        RuntimeNoticeSink::record('a later, unrelated warning');
        self::assertSame(['a later, unrelated warning'], RuntimeNoticeSink::drain());
    }

    /**
     * E199, THE OPT-IN HALF. The per-turn budget is armed by
     * {@see RuntimeNoticeSink::beginTurn()} and by nothing else — a drain with
     * no owner announcing turn boundaries keeps the pre-E199 shape even under
     * load that WOULD have truncated mid-turn. The second drain here is the
     * discriminator: had the cap leaked into an unarmed process, its batch
     * would arrive as one overflow row instead of twenty notices.
     */
    public function testTheTurnBudgetIsOptInAndAnUnarmedDrainKeepsThePerBatchShapeOnly(): void
    {
        RuntimeNoticeSink::arm(false);

        for ($i = 0; $i < RuntimeNoticeSink::NOTICE_LIMIT + 3; $i++) {
            RuntimeNoticeSink::record("notice {$i}");
        }
        $first = RuntimeNoticeSink::drain();
        self::assertCount(RuntimeNoticeSink::NOTICE_LIMIT + 1, $first);

        for ($i = 0; $i < RuntimeNoticeSink::NOTICE_LIMIT; $i++) {
            RuntimeNoticeSink::record("later {$i}");
        }
        self::assertCount(
            RuntimeNoticeSink::NOTICE_LIMIT,
            RuntimeNoticeSink::drain(),
            'an unarmed drain truncated the turn — beginTurn() is supposed to be the only thing that arms it',
        );

        // And arming is not permanent: reset() takes the budget back off, so a
        // host that began turns and died down to the sink still sees the old
        // per-batch-only shape on the next arm.
        RuntimeNoticeSink::reset();
        RuntimeNoticeSink::arm(false);
        RuntimeNoticeSink::beginTurn();
        RuntimeNoticeSink::record('one row');
        self::assertSame(['one row'], RuntimeNoticeSink::drain());
        RuntimeNoticeSink::reset();
        RuntimeNoticeSink::arm(false);

        for ($i = 0; $i < RuntimeNoticeSink::NOTICE_LIMIT * 2; $i++) {
            RuntimeNoticeSink::record("post-reset {$i}");
        }
        self::assertCount(RuntimeNoticeSink::NOTICE_LIMIT + 1, RuntimeNoticeSink::drain());
        for ($i = 0; $i < RuntimeNoticeSink::NOTICE_LIMIT; $i++) {
            RuntimeNoticeSink::record("post-reset later {$i}");
        }
        self::assertCount(
            RuntimeNoticeSink::NOTICE_LIMIT,
            RuntimeNoticeSink::drain(),
            'reset() did not disarm the turn budget; a fresh arm truncates like a budgeted one',
        );
    }

    /**
     * E199, THE BUDGET ITSELF. Within ONE turn the transcript sees at most
     * {@see RuntimeNoticeSink::TURN_NOTICE_LIMIT} rows: the first batch spends
     * the budget honestly, the next batch arrives to an empty budget and is
     * truncated to nothing, announced by exactly one overflow row naming what
     * the turn will not show. A third batch vanishes WITHOUT a second
     * announcement — and then, having discarded everything, the inbox reads
     * empty, because a pending transport with a saturated budget is Chat
     * repainting on an empty payload forever.
     *
     * TURN_NOTICE_LIMIT deliberately EQUALS NOTICE_LIMIT today, so this test
     * is written against both constants: were they ever separated, the second
     * batch still overruns a spent budget and the assertions hold unchanged.
     */
    public function testTheTurnBudgetTruncatesTheSecondBatchOfATurnAndAnnouncesTheOverflowOnce(): void
    {
        RuntimeNoticeSink::arm(false);
        RuntimeNoticeSink::beginTurn();

        for ($i = 0; $i < RuntimeNoticeSink::TURN_NOTICE_LIMIT; $i++) {
            RuntimeNoticeSink::record("notice {$i}");
        }
        $first = RuntimeNoticeSink::drain();
        self::assertCount(RuntimeNoticeSink::TURN_NOTICE_LIMIT, $first);
        self::assertSame(
            'notice ' . (RuntimeNoticeSink::TURN_NOTICE_LIMIT - 1),
            $first[RuntimeNoticeSink::TURN_NOTICE_LIMIT - 1],
            'the budgeted batch did not end where the budget says it ends',
        );

        $overrun = RuntimeNoticeSink::TURN_NOTICE_LIMIT;
        for ($i = 0; $i < $overrun; $i++) {
            RuntimeNoticeSink::record("extra {$i}");
        }
        $second = RuntimeNoticeSink::drain();
        self::assertSame(
            [RuntimeNoticeSink::overflowNotice($overrun)],
            $second,
            'the over-budget batch did not collapse into exactly one overflow row naming its count',
        );
        self::assertFalse(RuntimeNoticeSink::hasPending());

        RuntimeNoticeSink::record('late');
        self::assertTrue(RuntimeNoticeSink::hasPending(), 'a saturated turn stopped accepting at all');
        self::assertSame([], RuntimeNoticeSink::drain());
        self::assertFalse(RuntimeNoticeSink::hasPending(), 'the saturated drain deferred the row instead of discarding it');

        // A new turn re-opens the budget AND re-allows the single announcement.
        RuntimeNoticeSink::beginTurn();
        RuntimeNoticeSink::record('next turn');
        self::assertSame(['next turn'], RuntimeNoticeSink::drain());
    }

    /**
     * N-1, THE END THAT SURVIVES (owner ruling, gap-6 wave). The fix-1017
     * review kept the head of a truncated batch; the ruling reversed it: the
     * rows a turn gets are the batch's freshest TAIL in recorded order, and
     * the older head is counted into the overflow row. Both budget pins above
     * exercise an already-spent budget (`remaining == 0`), where head and tail
     * collapse to the same shape, so this pin spends only PART of the budget
     * first — otherwise it would pass under either polarity and pin nothing.
     */
    public function testAnOverBudgetDrainKeepsTheMostRecentRowsInRecordOrder(): void
    {
        RuntimeNoticeSink::arm(false);
        RuntimeNoticeSink::beginTurn();

        $spent = 10;
        for ($i = 0; $i < $spent; $i++) {
            RuntimeNoticeSink::record("early {$i}");
        }
        self::assertCount($spent, RuntimeNoticeSink::drain(), 'the first batch did not spend a partial budget');

        $overrun = 5;
        $incoming = RuntimeNoticeSink::TURN_NOTICE_LIMIT - $spent + $overrun;
        for ($i = 0; $i < $incoming; $i++) {
            RuntimeNoticeSink::record("late {$i}");
        }

        $rows = RuntimeNoticeSink::drain();

        $kept = $incoming - $overrun;
        self::assertCount(
            1 + $kept,
            $rows,
            'the truncating drain did not surface the remaining budget plus exactly one overflow row',
        );
        $expected = [];
        for ($i = $overrun; $i < $incoming; $i++) {
            $expected[] = "late {$i}";
        }
        self::assertSame(
            $expected,
            array_slice($rows, 0, $kept),
            'the surfaced half of a truncated batch was not the freshest tail in record order',
        );
        self::assertSame(RuntimeNoticeSink::overflowNotice($overrun), $rows[$kept]);
        self::assertFalse(RuntimeNoticeSink::hasPending(), 'the truncated head stayed pending past its turn');
    }

    /**
     * E199, THE TRANSPORT HALF — the backend the session cap was actually
     * filed for. Thirty datagrams are in flight; the turn budget spends on the
     * first readable batch, and the truncating drain must read the transport
     * DRY as it truncates: the ten rows the budget will never surface are
     * counted into the overflow row and gone from `hasPending()`, not parked
     * where the next tick re-reads them forever.
     */
    public function testTheTurnTruncationDiscardsTheTransportRemainderSoNothingStaysPending(): void
    {
        HostProc::requireUnixDatagramPair();
        RuntimeNoticeSink::arm(true);
        RuntimeNoticeSink::beginTurn();

        $inFlight = RuntimeNoticeSink::NOTICE_LIMIT + 10;
        for ($i = 0; $i < $inFlight; $i++) {
            RuntimeNoticeSink::record("transport notice {$i}");
        }

        $first = RuntimeNoticeSink::drain();
        self::assertCount(RuntimeNoticeSink::NOTICE_LIMIT, $first);
        self::assertTrue(RuntimeNoticeSink::hasPending(), 'the transport remainder vanished before the budget spent');

        $second = RuntimeNoticeSink::drain();
        self::assertSame(
            [RuntimeNoticeSink::overflowNotice(10)],
            $second,
            'the truncating drain did not count the transport remainder into its one overflow row',
        );
        self::assertFalse(
            RuntimeNoticeSink::hasPending(),
            'a saturated turn left the transport readable — Chat would repaint on rows that never surface',
        );
        self::assertSame([], RuntimeNoticeSink::drain());
    }

    public function testALongNoticeIsClippedToTheBudgetWithTheSuffixCountedIn(): void
    {
        RuntimeNoticeSink::arm(false);

        RuntimeNoticeSink::record(str_repeat('x', RuntimeNoticeSink::MAX_CHARS * 2));

        $drained = RuntimeNoticeSink::drain();

        self::assertCount(1, $drained);
        self::assertSame(RuntimeNoticeSink::MAX_CHARS, mb_strlen($drained[0], 'UTF-8'));
        self::assertStringEndsWith(RuntimeNoticeSink::clipSuffix(), $drained[0]);
    }

    public function testTheClipNeverCutsACodepointInHalf(): void
    {
        RuntimeNoticeSink::arm(false);

        // json_encode() — the session store, the `-p` document — refuses
        // invalid UTF-8 outright rather than degrading, so a byte-wise cut
        // would take the transcript down rather than shorten a row.
        RuntimeNoticeSink::record(str_repeat('é', RuntimeNoticeSink::MAX_CHARS * 2));

        $drained = RuntimeNoticeSink::drain();

        self::assertNotFalse(mb_check_encoding($drained[0], 'UTF-8'));
        self::assertNotFalse(json_encode($drained[0]));
    }

    public function testAMessageExactlyAtTheBudgetIsNotClipped(): void
    {
        RuntimeNoticeSink::arm(false);

        $exact = str_repeat('y', RuntimeNoticeSink::MAX_CHARS);
        RuntimeNoticeSink::record($exact);

        self::assertSame([$exact], RuntimeNoticeSink::drain());
    }

    public function testWarnPutsTheMessageOnBothChannels(): void
    {
        RuntimeNoticeSink::arm(false);

        $log = tempnam(sys_get_temp_dir(), 'sc_lane_a_notice_sink_');
        self::assertIsString($log);
        $previous = ini_set('error_log', $log);

        try {
            RuntimeNoticeSink::warn('a provider degraded to echo');

            self::assertSame(['a provider degraded to echo'], RuntimeNoticeSink::drain());
            self::assertStringContainsString(
                'a provider degraded to echo',
                (string) file_get_contents($log),
            );
        } finally {
            if ($previous !== false) {
                ini_set('error_log', $previous);
            }
            @unlink($log);
        }
    }

    public function testTheStderrCopyIsUnclippedEvenWhenTheTranscriptRowIsNot(): void
    {
        RuntimeNoticeSink::arm(false);

        // The whole argument for keeping both channels: stderr is the COMPLETE
        // record and costs no model tokens, which is what makes the clip safe
        // to advertise in the clip suffix.
        $long = str_repeat('z', RuntimeNoticeSink::MAX_CHARS * 2);
        $log = tempnam(sys_get_temp_dir(), 'sc_lane_a_notice_sink_');
        self::assertIsString($log);
        $previous = ini_set('error_log', $log);

        try {
            RuntimeNoticeSink::warn($long);

            $drained = RuntimeNoticeSink::drain();
            self::assertSame(RuntimeNoticeSink::MAX_CHARS, mb_strlen($drained[0], 'UTF-8'));
            self::assertStringContainsString($long, (string) file_get_contents($log));
        } finally {
            if ($previous !== false) {
                ini_set('error_log', $previous);
            }
            @unlink($log);
        }
    }

    public function testArmingIsIdempotentAndKeepsTheFirstTransport(): void
    {
        HostProc::requireUnixDatagramPair();
        self::assertFalse(RuntimeNoticeSink::isArmed());
        self::assertFalse(RuntimeNoticeSink::hasTransport());
        self::assertTrue(RuntimeNoticeSink::arm());
        self::assertTrue(RuntimeNoticeSink::isArmed());
        self::assertTrue(RuntimeNoticeSink::hasTransport());
        // A second chat() in one process must keep the first pair rather than
        // orphan two fds.
        self::assertTrue(RuntimeNoticeSink::arm());
        self::assertTrue(RuntimeNoticeSink::hasTransport());
    }

    /**
     * ARMING FOR THE IN-PROCESS BACKEND IS A DECISION, NOT A FAILURE: the
     * return value says WHICH BACKEND you got, not whether the call worked.
     *
     * This row is what keeps the array backend from being dormant code (rule
     * 6). Every real interactive launch takes the transport, so without a
     * caller that asks for the other one nothing would ever walk it.
     */
    public function testArmingWithoutTheCrossForkTransportStillOpensTheInbox(): void
    {
        self::assertFalse(RuntimeNoticeSink::arm(false), 'arm(false) claimed to have made a transport');
        self::assertTrue(RuntimeNoticeSink::isArmed());
        self::assertFalse(RuntimeNoticeSink::hasTransport());

        self::assertTrue(RuntimeNoticeSink::record('through the array backend'));
        self::assertSame(['through the array backend'], RuntimeNoticeSink::drain());

        // And it is sticky: a later arm() must not upgrade an armed sink to a
        // transport behind the caller's back, because the fork that transport
        // would have to precede may already have happened.
        self::assertFalse(RuntimeNoticeSink::arm());
        self::assertFalse(RuntimeNoticeSink::hasTransport());
    }

    /**
     * AN UNARMED SINK DROPS, AND {@see RuntimeNoticeSink::warn()} STILL WRITES
     * ITS STDERR HALF.
     *
     * The `-p` one-shot's shape, and the reason the gate exists: nothing in
     * that process will ever build a {@see \SugarCraft\Code\Chat}, so a
     * queued row is a row lost with extra steps. See the class doc-block for
     * the measurement of what the ungated version did to this very suite.
     */
    public function testAnUnarmedSinkDropsTheNoticeButKeepsTheStderrCopy(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'sc_lane_a_notice_unarmed_');
        self::assertIsString($log);
        $previous = ini_set('error_log', $log);

        try {
            self::assertFalse(RuntimeNoticeSink::isArmed());
            self::assertFalse(RuntimeNoticeSink::record('nobody armed the inbox'));
            RuntimeNoticeSink::warn('and this one went out through warn()');

            self::assertFalse(RuntimeNoticeSink::hasPending());
            self::assertSame([], RuntimeNoticeSink::drain());

            self::assertStringContainsString(
                'and this one went out through warn()',
                (string) file_get_contents($log),
                'the forensic half of warn() stopped working when the transcript half was gated',
            );
        } finally {
            if ($previous !== false) {
                ini_set('error_log', $previous);
            }
            @unlink($log);
        }
    }

    /** Reset disarms, so a torn-down sink drops until something arms it again. */
    public function testResetDisarms(): void
    {
        RuntimeNoticeSink::arm(false);
        self::assertTrue(RuntimeNoticeSink::isArmed());

        RuntimeNoticeSink::reset();

        self::assertFalse(RuntimeNoticeSink::isArmed());
        self::assertFalse(RuntimeNoticeSink::record('after the teardown'));
    }

    public function testTheTransportBackendRoundTripsWithinOneProcess(): void
    {
        RuntimeNoticeSink::arm();

        self::assertFalse(RuntimeNoticeSink::hasPending());
        self::assertTrue(RuntimeNoticeSink::record('recorded through the socket'));
        self::assertTrue(RuntimeNoticeSink::hasPending());
        self::assertSame(['recorded through the socket'], RuntimeNoticeSink::drain());
        self::assertFalse(RuntimeNoticeSink::hasPending());
    }

    public function testTheTransportBackendPreservesOrderAndDeDuplicatesTheBatch(): void
    {
        RuntimeNoticeSink::arm();

        RuntimeNoticeSink::record('first');
        RuntimeNoticeSink::record('second');
        RuntimeNoticeSink::record('first');

        self::assertSame(['first', 'second'], RuntimeNoticeSink::drain());
    }

    public function testResetDropsTheTransportSoTheNextInstallIsFresh(): void
    {
        RuntimeNoticeSink::arm();
        RuntimeNoticeSink::record('will not survive');
        RuntimeNoticeSink::reset();

        self::assertFalse(RuntimeNoticeSink::hasTransport());
        self::assertFalse(RuntimeNoticeSink::hasPending());
        self::assertSame([], RuntimeNoticeSink::drain());
    }

    public function testTheTransportRefusesRatherThanBlockingWhenNothingDrainsIt(): void
    {
        // MEASURED on PHP 8.3.6 / Linux 6.8: the kernel send buffer took 167
        // datagrams of 500 bytes and then refused, with no diagnostic and no
        // block. The exact number is a kernel tunable and is NOT asserted; what
        // is asserted is the only property the design depends on — that the
        // refusal is a return value and the call returns.
        RuntimeNoticeSink::arm();

        $accepted = 0;
        $started = microtime(true);
        for ($i = 0; $i < 100000; $i++) {
            if (!RuntimeNoticeSink::record(str_repeat('q', 500))) {
                break;
            }
            $accepted++;
        }
        $elapsed = microtime(true) - $started;

        self::assertGreaterThan(0, $accepted, 'the transport accepted nothing at all');
        self::assertLessThan(100000, $accepted, 'the transport never refused, so it is not bounded');
        self::assertLessThan(10.0, $elapsed, 'a refused write blocked instead of returning');
    }

    /** S-O55: a full pipe is counted child-side and reported once it accepts writes again. */
    public function testRefusedTransportWritesAreCountedAndReportedOnceThePipeDrains(): void
    {
        HostProc::requireUnixDatagramPair();
        RuntimeNoticeSink::arm();

        $refused = 0;
        for ($i = 0; $i < 100000 && $refused < 3; $i++) {
            if (!RuntimeNoticeSink::record(str_repeat('q', 500))) {
                $refused++;
            }
        }
        self::assertSame(3, $refused, 'the full-pipe fixture never refused');
        self::assertSame(3, RuntimeNoticeSink::transportDropped());
        self::assertFalse(RuntimeNoticeSink::flushDropReport(), 'still full: the count is kept');
        self::assertSame(3, RuntimeNoticeSink::transportDropped());

        // drain() is bounded per call, so empty the socket completely.
        do {
            $rows = RuntimeNoticeSink::drain();
        } while ($rows !== []);

        self::assertTrue(RuntimeNoticeSink::record('after the gap'));
        self::assertSame(0, RuntimeNoticeSink::transportDropped());
        $after = RuntimeNoticeSink::drain();
        self::assertCount(2, $after);
        self::assertStringContainsString('and 3 more runtime notices', $after[0]);
        self::assertSame('after the gap', $after[1]);
    }

    public function testAWriteAfterTheReaderIsGoneRaisesNothingPhpWouldPrint(): void
    {
        HostProc::requireUnixDatagramPair();
        // MEASURED, PHP 8.3.6 / Linux 6.8: an fwrite() to a dgram pair whose
        // read end is closed raises `Send of N bytes failed with errno=111
        // Connection refused`. That diagnostic goes to fd 2 — the precise
        // corruption this class exists to stop — so the write is `@fwrite()`.
        //
        // WHAT `@` ACTUALLY DOES, because the first draft of this test asserted
        // the wrong thing and went red. It does NOT stop a custom
        // `set_error_handler()` from being CALLED — PHPUnit installs one, so
        // does any application error reporter — it narrows `error_reporting()`
        // for the duration of the expression. A conforming handler (and PHP's
        // default one, which is what a production launch has) therefore prints
        // nothing. So the property to assert is SUPPRESSION, not silence.
        //
        // TWO FIGURES IN THIS PARAGRAPH WERE WRONG AND ARE CORRECTED HERE,
        // both re-measured on PHP 8.3.6 / Linux 6.8 by the generator below.
        // WHAT IT SAID: "inside the handler `error_reporting()` is 4437 under
        // `@` and 22527 without, and `4437 & E_WARNING === 0`."
        // WHAT IS TRUE NOW, and what was already true when it was written:
        //   - under `@` it is 4437. That half stands.
        //   - WITHOUT `@` it is 32767, i.e. `E_ALL`, NOT 22527. 22527 is
        //     `ini_get('error_reporting')` on this box — the AMBIENT mask, the
        //     very thing the `error_reporting(E_ALL)` pin four lines below
        //     exists to take out of the comparison. The old figure was measured
        //     before that pin, so it described a test that no longer runs.
        //   - the diagnostic a dead-datagram `fwrite()` raises is `E_NOTICE`
        //     (8), NOT `E_WARNING` (2). The conclusion is unchanged —
        //     `4437 & 8 === 0` as well — but naming the wrong level is how the
        //     next reader "fixes" the mask and takes the guard with it.
        // WHY THE PARAGRAPH STILL EARNS ITS PLACE: the mechanism it explains is
        // the reason the assertion is on `suppressed` and not on an absence of
        // output, and getting that backwards is what reddened the first draft.
        // GENERATOR (no PHPUnit, so nothing narrows the mask for you): open a
        // dgram pair, `fclose()` the read end, install a handler that records
        // `$errno` and `error_reporting()`, then do one `@fwrite()` and one
        // bare `fwrite()` on the write end.
        //
        // THE CONTROL IS IN THE SAME TEST, on purpose: an unsuppressed write is
        // driven through the identical handler and must come back UNsuppressed.
        // Without it, a handler that never fired would read as a pass.
        RuntimeNoticeSink::arm();

        $seen = [];
        // PINNED TO E_ALL FOR THE DURATION, and the control below is what
        // found the need: PHPUnit runs the suite with `error_reporting()`
        // already narrowed, so BOTH writes came back "suppressed" and the test
        // would have passed with the `@` deleted. Comparing against an ambient
        // mask you do not control is not a comparison.
        $ambient = error_reporting(E_ALL);
        set_error_handler(static function (int $no, string $message) use (&$seen): bool {
            $seen[] = ['errno' => $no, 'suppressed' => (error_reporting() & $no) === 0];

            return true;
        });

        try {
            // O-2a: the transport lives on the current NoticeSink instance.
            $sink = RuntimeNoticeSink::current();
            $reader = (new \ReflectionClass(NoticeSink::class))->getProperty('transportRead');
            $handle = $reader->getValue($sink);
            self::assertIsResource($handle);
            $writer = (new \ReflectionClass(NoticeSink::class))->getProperty('transportWrite');
            $rawWrite = $writer->getValue($sink);
            fclose($handle);

            self::assertFalse(RuntimeNoticeSink::record('nobody is listening'));

            // KNOWN-POSITIVE CONTROL through the same handler and the same fd.
            fwrite($rawWrite, 'unsuppressed control');
        } finally {
            restore_error_handler();
            error_reporting($ambient);
            RuntimeNoticeSink::reset();
        }

        self::assertCount(2, $seen, 'the handler did not see both writes; the probe is broken');
        self::assertTrue($seen[0]['suppressed'], "record()'s write was NOT suppressed — the `@` is gone");
        self::assertFalse($seen[1]['suppressed'], 'the control was suppressed too; this test proves nothing');
    }

    public function testTheLongestNoticeThisParserActuallyEmitsIsMeasuredByEmittingIt(): void
    {
        // MAX_CHARS' doc-block claims DsmlToolCallParser's no-positioned-
        // envelope diagnostic is the longest message routed here and that it IS
        // clipped. Both halves are DERIVED — by running the parser and reading
        // what it wrote — rather than written into prose that a rewording would
        // leave stale (rule 18). An earlier draft scraped single-quoted
        // literals out of the source instead and reported 2018, because a
        // parser file is full of long literals that are not messages: a scan
        // whose alphabet cannot tell those apart is not a measurement.
        $log = tempnam(sys_get_temp_dir(), 'sc_lane_a_notice_len_');
        self::assertIsString($log);
        $previous = ini_set('error_log', $log);

        try {
            $token = "\u{FF5C}DSML\u{FF5C}";
            $parser = \SugarCraft\Code\Providers\ToolCallParser\DsmlToolCallParser::new();
            // The no-positioned-envelope path: the prefilter matches, and the
            // positional scan judges the one occurrence to be inside a fence.
            $parser->parse(['content' => "here is the format:\n```\n<{$token}tool_calls>\n</{$token}tool_calls>\n```\n"]);
        } finally {
            if ($previous !== false) {
                ini_set('error_log', $previous);
            }
        }

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($log))));
        @unlink($log);

        self::assertNotSame([], $lines, 'the parser emitted nothing — the fixture no longer triggers it');

        $longest = 0;
        foreach ($lines as $line) {
            // Strip error_log()'s own `[date] ` envelope; it is not part of the
            // message the sink would clip.
            $message = (string) preg_replace('/^\[[^\]]+\] /', '', $line);
            $longest = max($longest, mb_strlen($message, 'UTF-8'));
        }

        self::assertGreaterThan(
            RuntimeNoticeSink::MAX_CHARS,
            $longest,
            "MAX_CHARS' doc-block says this message IS clipped; it now fits, so rewrite that paragraph",
        );
        self::assertLessThan(
            RuntimeNoticeSink::MAX_CHARS * 3,
            $longest,
            'a routed message has grown past three times the budget; re-read MAX_CHARS',
        );
    }

    /**
     * Audit C4: in the TUI the full text of a clipped or overflowed notice is
     * in TuiErrorLog's file, so the rows must name that file — not stderr,
     * where nothing was written. The home is spelled `~`.
     */
    public function testATuiArmedSinkNamesTheLogFileInItsClipAndOverflowRows(): void
    {
        HostProc::requireUnixDatagramPair();
        $home = sys_get_temp_dir() . '/sc_c4_home_' . getmypid() . '_' . bin2hex(random_bytes(4));
        $log = $home . '/.candy-code/logs/candy-code.log';
        $previousLog = ini_get('error_log');
        ini_set('error_log', $log);
        $this->useHomeSandbox($home, create: false);

        try {
            self::assertTrue(RuntimeNoticeSink::arm(), 'this host could not create the transport');
            RuntimeNoticeSink::record(str_repeat('x', RuntimeNoticeSink::MAX_CHARS * 2));
            $drained = RuntimeNoticeSink::drain();
            $overflow = RuntimeNoticeSink::overflowNotice(2);
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            $this->restoreHomeSandbox();
        }

        self::assertCount(1, $drained);
        self::assertSame(RuntimeNoticeSink::MAX_CHARS, mb_strlen($drained[0], 'UTF-8'));
        self::assertStringEndsWith('… (clipped; full text in ~/.candy-code/logs/candy-code.log)', $drained[0]);
        self::assertSame(
            '… and 2 more runtime notices this session; full text in ~/.candy-code/logs/candy-code.log.',
            $overflow,
        );
        self::assertStringNotContainsString('stderr', $drained[0] . $overflow);
    }

    /** The `-p` / embedder shape: stderr IS where the copy went, so say so. */
    public function testAnUnarmedTransportWithStderrDestinationStillSaysStderr(): void
    {
        $previous = ini_get('error_log');
        ini_set('error_log', '');

        try {
            RuntimeNoticeSink::arm(false);
            RuntimeNoticeSink::record(str_repeat('y', RuntimeNoticeSink::MAX_CHARS + 1));
            $drained = RuntimeNoticeSink::drain();
            $overflow = RuntimeNoticeSink::overflowNotice(1);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        self::assertStringEndsWith('… (clipped; full text on stderr)', $drained[0]);
        self::assertSame('… and 1 more runtime notice this session; full text on stderr.', $overflow);
    }

    /**
     * Two shapes keep no readable copy — warn()'s C2a skip (transport armed,
     * error_log still on stderr) and TuiErrorLog's R16 null-device last
     * resort — and the rows must say so instead of pointing at stderr.
     */
    public function testARowWhoseFullTextWasNotKeptSaysSo(): void
    {
        HostProc::requireUnixDatagramPair();
        $previous = ini_get('error_log');

        try {
            self::assertTrue(RuntimeNoticeSink::arm(), 'this host could not create the transport');

            ini_set('error_log', '');
            self::assertSame('… (clipped; full text not kept)', RuntimeNoticeSink::clipSuffix(), 'C2a skip');

            ini_set('error_log', '/dev/null');
            self::assertSame('… (clipped; full text not kept)', RuntimeNoticeSink::clipSuffix(), 'R16 null device');
            self::assertSame(
                '… and 3 more runtime notices this session; full text not kept.',
                RuntimeNoticeSink::overflowNotice(3),
            );
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
    }

    /**
     * C-CTX-6.e: the structured frame head is 0x01 rather than the more obvious
     * NUL because `record()` trims its input, and PHP's default trim charlist is
     * " \t\n\r\0\x0B" — a NUL-head prefix would be shaved off before the
     * queue ever saw it. The 0x01 head survives that trim and still cannot be
     * produced by any plain runtime row.
     */
    public function testAStructuredFrameSurvivesTheRecordTrimWhole(): void
    {
        RuntimeNoticeSink::arm(false);

        self::assertTrue(RuntimeNoticeSink::recordStructured(
            RuntimeNoticeSink::KIND_MEMORY_RECALL,
            ['count' => 2, 'titles' => ['alpha note', 'beta note']],
        ));

        $rows = RuntimeNoticeSink::drain();
        self::assertCount(1, $rows);
        self::assertTrue(RuntimeNoticeSink::isStructuredFrame($rows[0]), 'the 0x01 head did not survive record()\'s trim');

        $frame = RuntimeNoticeSink::decodeStructured($rows[0]);
        self::assertIsArray($frame);
        self::assertSame(RuntimeNoticeSink::KIND_MEMORY_RECALL, $frame['kind']);
        self::assertSame(2, $frame['count']);
        self::assertSame(['alpha note', 'beta note'], $frame['titles']);
    }

    /** C-CTX-6.e: the MAX_CHARS bound sheds TAIL titles and keeps the count. */
    public function testAStructuredFrameShedsTailTitlesRatherThanTheCount(): void
    {
        RuntimeNoticeSink::arm(false);

        $titles = [];
        for ($index = 0; $index < 200; $index++) {
            $titles[] = str_repeat("\u{5B57}", 90) . ' ' . $index;
        }

        self::assertTrue(RuntimeNoticeSink::recordStructured(
            RuntimeNoticeSink::KIND_MEMORY_RECALL,
            ['count' => 200, 'titles' => $titles],
        ));

        $rows = RuntimeNoticeSink::drain();
        self::assertCount(1, $rows);
        self::assertLessThanOrEqual(
            RuntimeNoticeSink::MAX_CHARS,
            mb_strlen($rows[0], 'UTF-8'),
            'a structured frame outran the datagram bound the plain rows are clipped to',
        );

        $frame = RuntimeNoticeSink::decodeStructured($rows[0]);
        self::assertIsArray($frame);
        self::assertSame(200, $frame['count'], 'the bound must never cost the row its count');
        self::assertNotSame([], $frame['titles'], 'the best-ranked head titles must survive');
        self::assertLessThan(200, count($frame['titles']), 'the tail should have been shed');
        self::assertSame(str_repeat("\u{5B57}", 80), $frame['titles'][0], 'the first surviving title should be the head, title-clipped');
    }

    /** C-CTX-6.e: memory.recall is the only kind the wire accepts. */
    public function testAnUnknownStructuredKindIsRefused(): void
    {
        RuntimeNoticeSink::arm(false);

        self::assertFalse(RuntimeNoticeSink::recordStructured('memory.forget', ['count' => 1, 'titles' => ['nope']]));
        self::assertFalse(RuntimeNoticeSink::hasPending());
        self::assertSame([], RuntimeNoticeSink::drain());
    }

    /** C-CTX-6.e: a frame the decoder did not write reads as nothing, never garbage. */
    public function testTheStructuredDecoderRefusesFramesItDidNotWrite(): void
    {
        self::assertNull(RuntimeNoticeSink::decodeStructured('an ordinary runtime row'));
        self::assertNull(RuntimeNoticeSink::decodeStructured(RuntimeNoticeSink::STRUCTURED_PREFIX . '{broken'));
        self::assertNull(RuntimeNoticeSink::decodeStructured(
            RuntimeNoticeSink::STRUCTURED_PREFIX . json_encode(['kind' => 'memory.other', 'count' => 1, 'titles' => []]),
        ));
        self::assertNull(RuntimeNoticeSink::decodeStructured(
            RuntimeNoticeSink::STRUCTURED_PREFIX . json_encode(['kind' => RuntimeNoticeSink::KIND_MEMORY_RECALL, 'count' => -2, 'titles' => []]),
        ));
        self::assertNull(RuntimeNoticeSink::decodeStructured(
            RuntimeNoticeSink::STRUCTURED_PREFIX . json_encode(['kind' => RuntimeNoticeSink::KIND_MEMORY_RECALL, 'count' => 'two', 'titles' => []]),
        ));
    }

    /** C-CTX-6.e: the socket backend carries the frame byte-whole, 0x01 head included. */
    public function testTheTransportBackendCarriesAStructuredFrameWhole(): void
    {
        HostProc::requireUnixDatagramPair();
        self::assertTrue(RuntimeNoticeSink::arm(), 'this host could not create the transport');

        self::assertTrue(RuntimeNoticeSink::recordStructured(
            RuntimeNoticeSink::KIND_MEMORY_RECALL,
            ['count' => 3, 'titles' => ['staging notes freeze', 'the ship ledger']],
        ));

        $rows = RuntimeNoticeSink::drain();
        self::assertCount(1, $rows);
        $frame = RuntimeNoticeSink::decodeStructured($rows[0]);
        self::assertIsArray($frame);
        self::assertSame(3, $frame['count']);
        self::assertSame(['staging notes freeze', 'the ship ledger'], $frame['titles']);
    }
}
