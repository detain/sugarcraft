<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Timer;

use SugarCraft\Widgets\Timer\TimerTick;
use SugarCraft\Widgets\Timer\TimeoutMsg;
use SugarCraft\Widgets\Timer\Timer;
use SugarCraft\Core\TickRequest;
use PHPUnit\Framework\TestCase;

final class TimerTest extends TestCase
{
    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(Timer::class);
        $prop = $reflection->getProperty('nextId');
        $prop->setAccessible(true);
        $prop->setValue(null, 0);
    }

    public function testInitialState(): void
    {
        $t = Timer::new(10.0);
        $this->assertSame(10.0, $t->remaining);
        $this->assertFalse($t->isRunning());
        $this->assertFalse($t->timedOut());
        // Fresh-and-never-started renders the not-started tag (W-19/066) —
        // the RUNNING bytes are the zero-move contract, tested separately.
        $this->assertSame("0:10 \x1b[2mnot started\x1b[0m", $t->view());
        $this->assertFalse($t->started, 'a fresh timer has never run (066)');
    }

    public function testStartReturnsTickCmd(): void
    {
        $t = Timer::new(10.0);
        [$next, $cmd] = $t->start();
        $this->assertTrue($next->isRunning());
        $this->assertNotNull($cmd);
        $req = $cmd();
        $this->assertInstanceOf(TickRequest::class, $req);
        $this->assertEqualsWithDelta(1.0, $req->seconds, 1e-6);
    }

    public function testTickDecrements(): void
    {
        [$t, ] = Timer::new(3.0)->start();
        [$next, $cmd] = $t->update(new TimerTick($t->id, $t->epoch));
        $this->assertSame(2.0, $next->remaining);
        $this->assertTrue($next->isRunning());
        $this->assertNotNull($cmd);
    }

    public function testTimeoutEmitsAndStops(): void
    {
        [$t, ] = Timer::new(1.0, 1.0)->start();
        [$next, $cmd] = $t->update(new TimerTick($t->id, $t->epoch));
        $this->assertSame(0.0, $next->remaining);
        $this->assertFalse($next->isRunning());
        $this->assertTrue($next->timedOut());
        $this->assertNotNull($cmd);
        $this->assertInstanceOf(TimeoutMsg::class, $cmd());
    }

    public function testStartIsIdempotentWhenAlreadyRunning(): void
    {
        [$a, $cmd1] = Timer::new(5.0)->start();
        $this->assertNotNull($cmd1);

        [$b, $cmd2] = $a->start();
        $this->assertSame($a, $b, 'second start() must be a no-op so duplicate tick chains do not run');
        $this->assertNull($cmd2);
    }

    public function testIgnoresTickForOtherTimer(): void
    {
        [$a, ] = Timer::new(5.0)->start();
        $b     = Timer::new(5.0);
        [$next, $cmd] = $a->update(new TimerTick($b->id));
        $this->assertSame($a, $next);
        $this->assertNull($cmd);
    }

    public function testStopHaltsTicking(): void
    {
        [$t, ] = Timer::new(5.0)->start();
        $t = $t->stop();
        $this->assertFalse($t->isRunning());
        [$next, $cmd] = $t->update(new TimerTick($t->id, $t->epoch));
        $this->assertSame($t, $next);
        $this->assertNull($cmd);
    }

    public function testResetRestoresDuration(): void
    {
        [$t, ] = Timer::new(5.0)->start();
        [$t, ] = $t->update(new TimerTick($t->id, $t->epoch));
        $reset = $t->reset(10.0);
        $this->assertSame(10.0, $reset->remaining);
        $this->assertFalse($reset->isRunning());
        $this->assertFalse($reset->timedOut());
        $this->assertFalse($reset->started, 'reset rewinds to the never-started state (066)');
    }

    public function testFormatHoursMinutesSeconds(): void
    {
        $this->assertSame('0:00',    Timer::format(0));
        $this->assertSame('0:05',    Timer::format(5));
        $this->assertSame('1:30',    Timer::format(90));
        $this->assertSame('1:00:00', Timer::format(3600));
        $this->assertSame('2:05:30', Timer::format(2 * 3600 + 5 * 60 + 30));
    }

    public function testNegativeDurationRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Timer::new(-1.0);
    }

    public function testZeroIntervalRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Timer::new(5.0, 0.0);
    }

    public function testIdAccessor(): void
    {
        $t = Timer::new(3.0);
        $this->assertSame($t->id, $t->id());
    }

    public function testIdsAreMonotonicAcrossInstances(): void
    {
        $t1 = Timer::new(3.0);
        $t2 = Timer::new(3.0);
        $t3 = Timer::new(3.0);
        $this->assertSame(1, $t1->id);
        $this->assertSame(2, $t2->id);
        $this->assertSame(3, $t3->id);
    }

    public function testToggleStartsWhenStopped(): void
    {
        $t = Timer::new(3.0);
        [$t, $cmd] = $t->toggle();
        $this->assertTrue($t->isRunning());
        $this->assertNotNull($cmd);
    }

    public function testToggleStopsWhenRunning(): void
    {
        $t = Timer::new(3.0);
        [$t, ] = $t->start();
        [$t, $cmd] = $t->toggle();
        $this->assertFalse($t->isRunning());
        $this->assertNull($cmd);
    }

    public function testIntervalAndTimeoutGetters(): void
    {
        $t = Timer::new(5.0, 0.5);
        $this->assertSame(0.5, $t->interval());
        $this->assertSame(5.0, $t->timeout());
    }

    public function testWithIntervalReplacesIntervalOnly(): void
    {
        $t = Timer::new(5.0, 1.0);
        $t2 = $t->withInterval(0.25);
        $this->assertSame(0.25, $t2->interval());
        $this->assertSame(5.0, $t2->timeout());
        $this->assertFalse($t2->isRunning());
        $this->assertSame($t->id(), $t2->id());
    }

    public function testWithIntervalRejectsNonPositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Timer::new(1.0)->withInterval(0.0);
    }

    /**
     * 038: the wither must preserve every field it does not name. The pin
     * enumerates the promoted constructor props instead of listing them, so a
     * field added later that the carrier forgets goes red here rather than
     * silently reverting to its default on the derived timer.
     */
    public function testWithIntervalCarriesEveryConstructorField(): void
    {
        [$src, ] = Timer::new(5.0, 1.0)->start();
        [$src, ] = $src->update(new TimerTick($src->id, 1));

        $derived = $src->withInterval(0.25);

        $this->assertSame(0.25, $derived->interval(), 'the named field is the one replaced');

        $promoted = [];
        foreach ((new \ReflectionMethod(Timer::class, '__construct'))->getParameters() as $param) {
            if ($param->isPromoted() && $param->getName() !== 'interval') {
                $promoted[] = $param->getName();
            }
        }
        $this->assertNotEmpty($promoted);
        foreach ($promoted as $field) {
            $this->assertSame(
                $src->$field,
                $derived->$field,
                "withInterval() must preserve \${$field} (038: route the wither through mutate())",
            );
        }
        // id is not promoted but is the invariant that matters most: a copy
        // keeps its source id, or in-flight ticks orphan (M12).
        $this->assertSame($src->id, $derived->id);
    }

    /**
     * 038 structural pin: `withInterval()` builds through the single
     * construction carrier, not a hand-rolled replay of the seven-field
     * constructor (the replay is what let a field drift out of the wither).
     */
    public function testWithIntervalBuildsThroughTheMutateCarrier(): void
    {
        $src = (string) file_get_contents((new \ReflectionClass(Timer::class))->getFileName());
        $this->assertSame(
            1,
            preg_match('/function withInterval\(.*?\n    \}/s', $src, $body),
            'withInterval() must be found in the source',
        );
        $this->assertStringContainsString('$this->mutate([', $body[0]);
        $this->assertStringNotContainsString('new self(', $body[0]);

        $carrier = new \ReflectionMethod(Timer::class, 'mutate');
        $this->assertTrue($carrier->isPrivate(), 'mutate() is the private carrier, not API');
    }

    public function testInitReturnsNull(): void
    {
        $t = Timer::new(5.0);
        $this->assertNull($t->init());
    }

    public function testSubscriptionsReturnsNull(): void
    {
        $t = Timer::new(5.0);
        $this->assertNull($t->subscriptions());
    }

    public function testViewRendersRemainingTime(): void
    {
        $t = Timer::new(5.0);
        $this->assertSame("0:05 \x1b[2mnot started\x1b[0m", $t->view());
    }

    // ─── finite guards + reset validation + negative format (008/063) ──

    public function testNonFiniteDurationThrowsAtNew(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Timer::new(NAN);
    }

    public function testInfiniteDurationThrowsAtNew(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Timer::new(INF);
    }

    public function testNonFiniteIntervalThrowsAtNew(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Timer::new(5.0, NAN);
    }

    public function testNonFiniteIntervalThrowsAtWithInterval(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Timer::new(5.0)->withInterval(INF);
    }

    public function testResetValidatesTheSameDoorAsTheFactory(): void
    {
        $t = Timer::new(5.0);
        $this->expectException(\InvalidArgumentException::class);
        $t->reset(NAN);
    }

    public function testResetRejectsNegativeDuration(): void
    {
        $t = Timer::new(5.0);
        $this->expectException(\InvalidArgumentException::class);
        $t->reset(-1.0);
    }

    public function testFormatRendersSaneZeroForNegativeAndNonFinite(): void
    {
        $this->assertSame('0:00', Timer::format(-5.0));
        $this->assertSame('0:00', Timer::format(-0.4));
        $this->assertSame('0:00', Timer::format(NAN));
        $this->assertSame('0:00', Timer::format(INF));
        $this->assertSame('0:05', Timer::format(5.0), 'positive rendering unchanged');
        $this->assertSame('1:02:03', Timer::format(3723.0));
    }

    public function testStateTagsArePairwiseVisibleAcrossTheMatrix(): void
    {
        $fresh = Timer::new(3.0, 1.0);
        [$running, ] = $fresh->start();
        $t = $running;
        for ($i = 0; $i < 10 && !$t->timedOut(); $i++) {
            [$t, ] = $t->update(new TimerTick($t->id, $t->epoch));
        }
        $this->assertTrue($t->timedOut(), 'ticks drove the timer to timeout');
        // Running bytes are the zero-move contract: no tag, no dim SGR.
        $this->assertSame('', $running->stateLabel());
        $this->assertStringNotContainsString("\x1b[2m", $running->view());
        // 066: the three non-running states are three distinct labels.
        $this->assertSame('not started', $fresh->stateLabel(), 'never-run is not paused');
        $this->assertSame('paused', $running->stop()->stateLabel());
        $this->assertSame('timeout', $t->stateLabel());
        $never   = $fresh->view();
        $paused  = $running->stop()->view();
        $timeout = $t->view();
        $this->assertNotSame($never, $paused, 'not-started vs paused visible in the frame');
        $this->assertNotSame($paused, $timeout, 'paused vs timeout visible in the frame');
        $this->assertStringContainsString(" \x1b[2mnot started\x1b[0m", $never);
        $this->assertStringContainsString(" \x1b[2mpaused\x1b[0m", $paused);
        $this->assertStringContainsString(" \x1b[2mtimeout\x1b[0m", $timeout);
        $this->assertStringEndsWith("timeout\x1b[0m", $timeout);
    }

    /**
     * Re-homed value-object pins (SW-W12, sugar-widgets-013): id and the
     * optional epoch slot, the legacy zero-epoch default, zero as a valid
     * id, and distinct instances — coverage that lived in the deleted
     * alias-only TickMsgTest, now on the canonical class. Alias resolution
     * itself is pinned in AliasesTest only.
     */
    public function testTickValueObjectCarriesIdAndEpoch(): void
    {
        $tick = new TimerTick(42);
        $this->assertSame(42, $tick->id);
        $this->assertSame(0, $tick->epoch, 'legacy ticks minted without an epoch default to 0');
        $this->assertNotSame($tick, new TimerTick(42), 'each tick is its own value object');
        $this->assertSame(0, (new TimerTick(0))->id, 'zero id is a valid tick target');

        [$next, $cmd] = Timer::new(5.0)->update(new TimerTick(3, 1));
        $this->assertInstanceOf(Timer::class, $next);
    }

    public function testCrossWidgetTickIsFatalNotSilent(): void
    {
        $this->expectException(\TypeError::class);
        Timer::new(5.0)->update(new \SugarCraft\Widgets\Stopwatch\StopwatchTick(0));
    }

    /**
     * 029: `remaining()` is the honest accessor; `timeout()` and the
     * property-restating `interval()` stay as deprecated BC aliases to 2.0.
     */
    public function testRemainingIsTheHonestAccessor(): void
    {
        $t = Timer::new(5.0, 0.5);
        $this->assertSame(5.0, $t->remaining());
        $this->assertSame($t->remaining, $t->remaining());
        $this->assertSame($t->remaining(), $t->timeout(), 'the deprecated alias still answers');
        $this->assertSame($t->interval, $t->interval(), 'the deprecated alias still answers');
        [$next, ] = $t->start();
        [$next, ] = $next->update(new TimerTick($next->id, $next->epoch));
        $this->assertSame(4.5, $next->remaining(), 'remaining() tracks the countdown');
    }

    /**
     * 066: `started` latches on start(), carries through stop() the way
     * `timedOut` does, and clears on reset().
     */
    public function testStartedFlowsThroughStopAndReset(): void
    {
        $fresh = Timer::new(5.0, 1.0);
        $this->assertFalse($fresh->started);
        [$running, ] = $fresh->start();
        $this->assertTrue($running->started);
        $stopped = $running->stop();
        $this->assertTrue($stopped->started, 'stop carries started, the way it carries timedOut');
        $this->assertSame('paused', $stopped->stateLabel());
        $this->assertFalse($stopped->reset(10.0)->started, 'reset rewinds the cycle');
        $this->assertSame('not started', $stopped->reset(10.0)->stateLabel());
    }

    /**
     * 066 acceptance: the resumed running frame is byte-identical to the
     * first running frame — the started latch must not leak into view().
     */
    public function testResumedBytesMatchFirstRunningBytes(): void
    {
        [$running, ] = Timer::new(5.0, 1.0)->start();
        [$resumed, ] = $running->stop()->start();
        $this->assertSame($running->view(), $resumed->view());
        $this->assertStringNotContainsString("\x1b[2m", $resumed->view());
    }

    /**
     * A timed-out timer has run: `started` stays true under stop() and the
     * timeout tag keeps winning the label ladder.
     */
    public function testTimeoutKeepsStartedLatch(): void
    {
        [$t, ] = Timer::new(1.0, 1.0)->start();
        [$fired, ] = $t->update(new TimerTick($t->id, $t->epoch));
        $this->assertTrue($fired->started);
        $this->assertTrue($fired->timedOut());
        $this->assertSame('timeout', $fired->stop()->stateLabel(), 'timeout outranks paused under stop()');
    }
}
