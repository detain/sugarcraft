<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Tests;

use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Model;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Testing\Clock\VirtualClock;
use SugarCraft\Testing\Input\ScriptedInput;
use SugarCraft\Testing\ProgramSimulator;

/**
 * Pins for P5-6 piece 3: bounded frame capture (withFrameCap + TestResult->droppedFrames).
 *
 * The eviction contract has two channels and each is pinned separately: the
 * frames list keeps the NEWEST N (content pins), and every eviction is counted
 * into droppedFrames (count pins). The pair mirrors droppedAfterStop's precedent
 * — dropped material is "counted instead of vanishing silently" — so a cap that
 * evicts-but-does-not-report cannot pass.
 */
final class ProgramSimulatorFrameCapTest extends TestCase
{
    public function testCapKeepsTheNewestFramesAndCountsEveryEviction(): void
    {
        $result = ProgramSimulator::new(self::frameLogModel())
            ->withFrameCap(2)
            ->addMsgs(...self::letters(['a', 'b', 'c', 'd']))
            ->run();

        // Five frames were produced (four update legs + the final view); the
        // cap keeps the newest two — the 'd' update leg and the final view,
        // which carry identical text for this fixture.
        self::assertSame(['F:a,b,c,d', 'F:a,b,c,d'], $result->frames);
        self::assertSame(3, $result->droppedFrames);
    }

    public function testCapOfOneKeepsOnlyTheFinalFrame(): void
    {
        $result = ProgramSimulator::new(self::frameLogModel())
            ->withFrameCap(1)
            ->addMsgs(...self::letters(['a', 'b', 'c', 'd']))
            ->run();

        self::assertSame(['F:a,b,c,d'], $result->frames);
        self::assertSame(4, $result->droppedFrames);
    }

    public function testUncappedRunKeepsEveryFrameAndCountsNothing(): void
    {
        $result = ProgramSimulator::new(self::frameLogModel())
            ->addMsgs(...self::letters(['a', 'b', 'c', 'd']))
            ->run();

        self::assertSame(
            ['F:a', 'F:a,b', 'F:a,b,c', 'F:a,b,c,d', 'F:a,b,c,d'],
            $result->frames,
        );
        self::assertSame(0, $result->droppedFrames);
    }

    public function testCapIsInertWhenFrameCaptureIsDisabled(): void
    {
        $result = ProgramSimulator::new(self::frameLogModel())
            ->withFrameCapture(false)
            ->withFrameCap(2)
            ->addMsgs(...self::letters(['a', 'b', 'c', 'd']))
            ->run();

        self::assertSame([], $result->frames);
        self::assertSame(0, $result->droppedFrames);
        // Output bytes are untouched by either knob — the soak still sees text.
        self::assertSame('F:a,b,c,d', $result->view);
    }

    public function testFrameCapRejectsNonPositiveCapsByName(): void
    {
        foreach ([0, -1] as $cap) {
            try {
                ProgramSimulator::new(self::frameLogModel())->withFrameCap($cap);
                self::fail('expected a RuntimeException for cap ' . $cap);
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Frame cap', $e->getMessage());
            }
        }
    }

    public function testFrameCapFollowsTheSendDiscipline(): void
    {
        $sim = ProgramSimulator::new(self::frameLogModel())
            ->addMsgs(...self::letters(['a']));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('configure');
        $sim->withFrameCap(2);
    }

    public function testArmedClockProducedFramesRespectTheCap(): void
    {
        // The same script the virtual-clock pins use: 'A' schedules a 10s and a
        // 1s tick, 'z' is an ordinary key. Five frames result (A, A+z, produced
        // 'one', produced 'ten', final view) — the cap trims to the newest two
        // through the SAME recorder, so tick-produced legs are not special.
        $clock = VirtualClock::new();
        $result = ProgramSimulator::new(VirtualClockTickModel::start())
            ->withVirtualClock($clock)
            ->withFrameCap(2)
            ->addMsgs(...ScriptedInput::new()->key('A')->key('z')->build())
            ->run();

        self::assertCount(2, $result->frames);
        self::assertSame(3, $result->droppedFrames);
        // The newest frames carry the fully-folded log, including the late tick.
        self::assertStringContainsString('ten', $result->frames[1]);
    }

    /**
     * Fresh model each call so tests never share mutation state.
     *
     * @return Model
     */
    private static function frameLogModel(): Model
    {
        return new class implements Model {
            /** @param list<string> $log */
            public function __construct(private readonly array $log = [])
            {
            }

            public function init(): ?Closure
            {
                return null;
            }

            /**
             * @return array{0: Model, 1: ?Closure}
             */
            public function update(Msg $msg): array
            {
                $rune = $msg instanceof KeyMsg ? $msg->rune : '?';

                return [new self([...$this->log, $rune]), null];
            }

            public function view(): string
            {
                return 'F:' . implode(',', $this->log);
            }

            public function subscriptions(): ?Subscriptions
            {
                return null;
            }
        };
    }

    /**
     * @param list<string> $letters
     *
     * @return list<Msg>
     */
    private static function letters(array $letters): array
    {
        $script = ScriptedInput::new();
        foreach ($letters as $letter) {
            $script = $script->key($letter);
        }

        return $script->build();
    }
}
