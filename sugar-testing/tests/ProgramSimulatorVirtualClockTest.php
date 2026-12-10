<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Testing\Clock\VirtualClock;
use SugarCraft\Testing\Input\ScriptedInput;
use SugarCraft\Testing\ProgramSimulator;

/**
 * End-to-end pins for the armed-clock arm of ProgramSimulator: scheduled
 * ticks fire in DUE order (not list order), only after the sent queue
 * drains, with cancelled handles never producing, quit counting pending
 * ticks, the drain bound tripping by name on a re-arming tick, and the
 * disarmed default staying byte-identical to the pre-clock harness.
 *
 * The discriminating pair is tests 1 and 2: the same script — a batch
 * arming a 10s tick before a 1s tick — observes list order disarmed and
 * due order armed. A clock that merely renamed immediate-fire would pass
 * one of them; passing both pins real scheduling.
 */
final class ProgramSimulatorVirtualClockTest extends TestCase
{
    public function testArmedClockFiresScheduledTicksInDueOrderAfterTheSentQueue(): void
    {
        $clock = VirtualClock::new();
        $sim = ProgramSimulator::new(VirtualClockTickModel::start())
            ->withVirtualClock($clock);

        $script = ScriptedInput::new()->key('A')->key('z')->build();
        $result = $sim->addMsgs(...$script)->run();

        self::assertInstanceOf(VirtualClockTickModel::class, $result->model);
        // 'z' is processed before any tick: the drain fires only after the
        // sent queue is empty, exactly like the loop keeping timers off the
        // dispatch path of already-queued input.
        self::assertSame(['A', 'z', 'one', 'ten'], $result->model->log);
        // The batch lists ten FIRST — due order moved it last.
        self::assertNotSame(['A', 'z', 'ten', 'one'], $result->model->log);
        self::assertSame(10.0, $clock->now(), 'virtual time lands on the latest dueAt, no further');
    }

    public function testDisarmedArmKeepsTheLegacyListOrderImmediateFire(): void
    {
        $sim = ProgramSimulator::new(VirtualClockTickModel::start());

        $script = ScriptedInput::new()->key('A')->key('z')->build();
        $result = $sim->addMsgs(...$script)->run();

        self::assertInstanceOf(VirtualClockTickModel::class, $result->model);
        // Pre-clock contract: producers run inside the same pump, in the
        // order the drain reached them — 'ten' lands BEFORE 'z' even.
        self::assertSame(['A', 'ten', 'one', 'z'], $result->model->log);
    }

    public function testTwoIdenticalScriptedRunsAreByteEqual(): void
    {
        $observe = static function (): array {
            $script = ScriptedInput::new()->key('A')->key('z')->build();
            $result = ProgramSimulator::new(VirtualClockTickModel::start())
                ->withVirtualClock(VirtualClock::new())
                ->addMsgs(...$script)
                ->run();

            return [$result->output, $result->frames, $result->model->log];
        };

        [$outputA, $framesA, $logA] = $observe();
        [$outputB, $framesB, $logB] = $observe();

        self::assertSame($outputA, $outputB, 'a virtual-clock timeline must not leak wall time');
        self::assertSame($framesA, $framesB);
        self::assertSame($logA, $logB);
        self::assertNotSame([], $framesA, 'byte-equality of empty frames would prove nothing');
    }

    public function testClockMovesOnlyToScheduledDueInstants(): void
    {
        $clock = VirtualClock::new(2.5);
        $sim = ProgramSimulator::new(VirtualClockTickModel::start())
            ->withVirtualClock($clock);

        $script = ScriptedInput::new()->key('A')->build();
        $result = $sim->addMsgs(...$script)->run();

        self::assertSame(['A', 'one', 'ten'], $result->model->log);
        // 3.5 (1s after 2.5) then 12.5 — the armed start rides every dueAt.
        self::assertSame(12.5, $clock->now());
    }

    public function testHandleCancelledBeforeSchedulingNeverProduces(): void
    {
        $clock = VirtualClock::new();
        $sim = ProgramSimulator::new(VirtualClockTickModel::start())
            ->withVirtualClock($clock);

        $script = ScriptedInput::new()->key('P')->build();
        $result = $sim->addMsgs(...$script)->run();

        self::assertSame(['P'], $result->model->log);
        self::assertSame(0.0, $clock->now(), 'a never-armed tick must not advance the timeline');
    }

    public function testHandleCancelledBetweenSchedulingAndDueIsDisarmedQuietly(): void
    {
        $clock = VirtualClock::new();
        $sim = ProgramSimulator::new(VirtualClockTickModel::start())
            ->withVirtualClock($clock);

        // 'C' arms a 10s 'late' tick plus a 5s tick producing 'H', whose
        // update cancels the 10s handle — the pending-timer disarm leg.
        $script = ScriptedInput::new()->key('C')->build();
        $result = $sim->addMsgs(...$script)->run();

        self::assertInstanceOf(VirtualClockTickModel::class, $result->model);
        self::assertSame(['C', 'H'], $result->model->log);
        self::assertSame(5.0, $clock->now(), 'the abandoned 10s dueAt must not be walked to');
    }

    public function testQuitCountsPendingScheduledTicksInsteadOfDroppingThemSilently(): void
    {
        $clock = VirtualClock::new();
        $sim = ProgramSimulator::new(VirtualClockTickModel::start())
            ->withVirtualClock($clock);

        $script = ScriptedInput::new()->key('A')->quit()->build();
        $result = $sim->addMsgs(...$script)->run();

        self::assertInstanceOf(VirtualClockTickModel::class, $result->model);
        self::assertSame(['A'], $result->model->log, 'no producer runs after the halt');
        self::assertSame(2, $result->droppedAfterStop, 'both pending ticks are counted, not vanished');
        self::assertSame(0.0, $clock->now());
    }

    public function testReArmingTickDrainTripsTheNamedBound(): void
    {
        $clock = VirtualClock::new();
        $sim = ProgramSimulator::new(VirtualClockTickModel::start())
            ->withVirtualClock($clock)
            ->withFrameCapture(false);

        $script = ScriptedInput::new()->key('R')->build();

        try {
            $sim->addMsgs(...$script)->run();
            self::fail('the zero-delay re-arming tick must trip the drain bound');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Tick drain exceeded', $e->getMessage());
            self::assertStringContainsString('10000', str_replace('_', '', $e->getMessage()));
        }
    }

    public function testUnschedulableDelayThrowsByNamedUnderArmedClock(): void
    {
        foreach (['-1.0' => -1.0, 'NAN' => NAN, 'INF' => INF] as $label => $bad) {
            $clock = VirtualClock::new();
            $sim = ProgramSimulator::new(VirtualClockTickModel::start(nonsenseDelay: $bad))
                ->withVirtualClock($clock);

            $script = ScriptedInput::new()->key('N')->build();

            try {
                $sim->addMsgs(...$script)->run();
                self::fail("a {$label} tick delay must be refused under an armed clock");
            } catch (RuntimeException $e) {
                self::assertStringContainsString('scheduled tick', $e->getMessage(), "refusal for {$label} must name itself");
            }

            self::assertSame(0.0, $clock->now(), "the refused {$label} delay must not move the clock");
        }
    }

    public function testDisarmedArmStillIgnoresTheDelayEntirely(): void
    {
        // Byte-identical BC: the pre-clock harness never READS seconds, so a
        // nonsense delay fired its producer just the same — the new check
        // binds only the armed branch.
        $sim = ProgramSimulator::new(VirtualClockTickModel::start(nonsenseDelay: -3.0));

        $script = ScriptedInput::new()->key('N')->build();
        $result = $sim->addMsgs(...$script)->run();

        self::assertInstanceOf(VirtualClockTickModel::class, $result->model);
        self::assertSame(['N', 'late'], $result->model->log);
    }

    public function testWithVirtualClockFollowsTheCloneAndConfigureBeforeSendLaw(): void
    {
        $sim = ProgramSimulator::new(VirtualClockTickModel::start());
        $script = ScriptedInput::new()->key('z')->build();
        $sim->addMsgs(...$script);

        try {
            $sim->withVirtualClock(VirtualClock::new());
            self::fail('configuring after sending must throw');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('configure', $e->getMessage());
        }

        // And the setter CLONES: the original handle stays disarmed.
        $configured = ProgramSimulator::new(VirtualClockTickModel::start());
        $armed = $configured->withVirtualClock(VirtualClock::new());
        self::assertNotSame($configured, $armed);

        $script2 = ScriptedInput::new()->key('A')->key('z')->build();
        $legacy = $configured->addMsgs(...$script2)->run();
        self::assertInstanceOf(VirtualClockTickModel::class, $legacy->model);
        self::assertSame(['A', 'ten', 'one', 'z'], $legacy->model->log, 'an un-armed handle keeps immediate fire');
    }
}
