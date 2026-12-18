<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tui\LoopBlame;
use SugarCraft\Code\Tui\LoopHealth;

/**
 * The launch's loop probe ({@see LoopHealth::probeOf()}) and what the warning
 * makes of its samples. A run copy whose vendored sugar-core predated
 * `Program::lastLoopLag()` died at startup on the undefined call; a Program
 * missing either reader now yields no probe, and every reader says "not
 * measured". The warning is debounced, names what held the loop, and logs at
 * a bounded rate; every figure here is fed in, and time is the test's clock.
 */
final class LoopHealthProbeTest extends TestCase
{
    private float $now = 1000.0;

    /** @var array<string, mixed> */
    private array $reading = ['frame' => 0.0, 'lag' => 0.0, 'frames' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        LoopHealth::useClockForTesting(fn (): float => $this->now);
        LoopBlame::useClockForTesting(fn (): float => $this->now);
    }

    protected function tearDown(): void
    {
        LoopHealth::attach(null);
        LoopHealth::useClockForTesting(null);
        LoopBlame::useClockForTesting(null);
        parent::tearDown();
    }

    public function testAProgramWithBothReadersIsProbed(): void
    {
        $program = new class {
            public float $lag = 0.4;

            public function lastFrameDuration(): float
            {
                return 0.01;
            }

            public function lastLoopLag(): float
            {
                return $this->lag;
            }
        };

        LoopHealth::attach(LoopHealth::probeOf($program));

        $this->assertSame(['frame' => 0.01, 'lag' => 0.4], LoopHealth::sample());
        $this->assertNull(LoopHealth::slowSeconds(), 'no frame sampled yet');
        // Each a late timer of its own: with no frame count, a reading that
        // did not move is the same frame, sampled once.
        foreach (range(1, LoopHealth::SUSTAIN_COUNT) as $n) {
            $program->lag = 0.25 + $n / 4;
            LoopHealth::observe();
        }
        $this->assertSame(0.25 + LoopHealth::SUSTAIN_COUNT / 4, LoopHealth::slowSeconds());
    }

    public function testAnOlderProgramWithoutTheLagReaderStartsUnmeasured(): void
    {
        $older = new class {
            public function lastFrameDuration(): float
            {
                return 0.01;
            }
        };

        $this->assertNull(LoopHealth::probeOf($older));
        LoopHealth::attach(LoopHealth::probeOf($older));
        $this->assertNull(LoopHealth::sample());
        $this->assertNull(LoopHealth::slowSeconds());
    }

    /** Both launchers build the probe through the guard, never by calling the readers inline. */
    public function testBothLaunchersAttachThroughTheGuard(): void
    {
        foreach (['bin/candy-code', 'src/Cli/Attach.php'] as $file) {
            $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/' . $file);
            $this->assertStringContainsString('LoopHealth::probeOf($program)', $source, $file);
            $this->assertStringNotContainsString('$program->lastLoopLag()', $source, $file);
        }
    }

    public function testANewerProgramIsAlsoReadForItsViewFrameCountAndBlockingWork(): void
    {
        $program = new class {
            public function lastFrameDuration(): float
            {
                return 0.3;
            }

            public function lastLoopLag(): float
            {
                return 0.0;
            }

            public function lastViewDuration(): float
            {
                return 0.1;
            }

            public function renderedFrames(): int
            {
                return 7;
            }

            /** @return array{kind: string, label: string, seconds: float} */
            public function lastBlockingWork(): array
            {
                return ['kind' => 'update', 'label' => 'KeyMsg', 'seconds' => 0.01];
            }
        };

        $probe = LoopHealth::probeOf($program);
        self::assertNotNull($probe);
        self::assertSame(
            ['frame' => 0.3, 'lag' => 0.0, 'view' => 0.1, 'frames' => 7, 'work' => ['kind' => 'update', 'label' => 'KeyMsg', 'seconds' => 0.01]],
            $probe(),
        );
    }

    public function testOneSlowFrameDoesNotWarnButThreeInsideTheWindowDo(): void
    {
        $this->attachReading();

        $this->frame(0.4);
        self::assertNull(LoopHealth::warning(), 'one slow frame is not a slow UI');
        self::assertSame(LoopHealth::CAUSE_RENDER, LoopHealth::lastSlow()['cause'] ?? null, 'but it is remembered');

        $this->now += 1.0;
        $this->frame(0.05);
        $this->now += 1.0;
        $this->frame(0.4);
        self::assertNull(LoopHealth::warning(), 'two slow frames of three are not a pattern yet');
        $this->now += 1.0;
        $this->frame(0.5);
        self::assertSame(['seconds' => 0.5, 'cause' => LoopHealth::CAUSE_RENDER], LoopHealth::warning(), 'three slow frames inside five seconds are sustained');
        self::assertSame(0.5, LoopHealth::slowSeconds());

        $this->now += LoopHealth::SUSTAIN_SECONDS + 0.1;
        self::assertNull(LoopHealth::warning(), 'a quiet session stops warning without a frame to say so');
    }

    public function testAMedianOverTheLineWarnsEvenWhenTheSlowFramesAreSpreadOut(): void
    {
        $this->attachReading();
        foreach ([0.3, 0.1, 0.3, 0.1, 0.3, 0.3, 0.1] as $seconds) {
            $this->frame($seconds);
            $this->now += 3.0;
        }
        self::assertNull(LoopHealth::warning(), 'never three slow inside five seconds, and the window is not full');
        $this->frame(0.3);
        self::assertNotNull(LoopHealth::warning(), 'five of the last eight over the line');

        $this->now += LoopHealth::SUSTAIN_SECONDS + 0.1;
        self::assertNull(LoopHealth::warning(), 'no frame for a while: nothing to say it is still slow');
        foreach ([0.1, 0.1, 0.1] as $seconds) {
            $this->frame($seconds);
        }
        self::assertNull(LoopHealth::warning(), 'the median dropped under the line');
    }

    public function testASingleFrameOverASecondWarnsAloneForAWhile(): void
    {
        $this->attachReading();
        $this->frame(1.5);
        self::assertSame(['seconds' => 1.5, 'cause' => LoopHealth::CAUSE_RENDER], LoopHealth::warning());

        $this->now += LoopHealth::SPIKE_HOLD_SECONDS - 0.5;
        $this->frame(0.02);
        self::assertNotNull(LoopHealth::warning(), 'held while the spike is fresh');
        $this->now += 1.0;
        self::assertNull(LoopHealth::warning(), 'and gone after');
    }

    public function testAFrameIsSampledOnceHoweverOftenTheWarningIsRead(): void
    {
        $this->attachReading();
        $this->reading = ['frame' => 0.4, 'lag' => 0.0, 'frames' => 1];
        for ($i = 0; $i < 5; $i++) {
            LoopHealth::markPainted();
            LoopHealth::paintedIsStale();
        }
        self::assertNull(LoopHealth::warning(), 'five reads of one slow frame are one sample, not a sustained stall');
    }

    /**
     * An older sugar-core's probe has no frame count. Its figures still tell
     * one frame from the next — a new frame or a new timer moves them — so a
     * slow frame read again by every inert message stays one sample, while
     * frames that really follow each other still add up.
     */
    public function testAProbeWithoutAFrameCountSamplesEachFrameOnce(): void
    {
        $this->reading = ['frame' => 0.3, 'lag' => 0.0];
        $this->attachReading();
        LoopHealth::markPainted();
        LoopHealth::paintedIsStale();
        LoopHealth::paintedIsStale();
        self::assertNull(LoopHealth::warning(), 'one slow frame read three times is one sample');

        foreach ([0.31, 0.32] as $seconds) {
            $this->now += 1.0;
            $this->reading = ['frame' => $seconds, 'lag' => 0.0];
            LoopHealth::markPainted();
            LoopHealth::paintedIsStale();
        }
        self::assertSame(['seconds' => 0.32, 'cause' => LoopHealth::CAUSE_RENDER], LoopHealth::warning(), 'three slow frames are still sustained');
    }

    public function testTheCauseNamesWhatHeldTheLoop(): void
    {
        $this->attachReading();
        $cases = [
            'a frame mostly spent painting' => [['frame' => 0.4, 'lag' => 0.0, 'view' => 0.1], null, LoopHealth::CAUSE_PAINT],
            'a frame mostly spent in view()' => [['frame' => 0.4, 'lag' => 0.0, 'view' => 0.3], null, LoopHealth::CAUSE_RENDER],
            'a late timer and a blamed save' => [['frame' => 0.01, 'lag' => 0.5, 'work' => ['kind' => 'update', 'label' => 'KeyMsg', 'seconds' => 0.5]], LoopBlame::TRANSCRIPT_SAVE, LoopBlame::TRANSCRIPT_SAVE],
            'a late timer and a slow update' => [['frame' => 0.01, 'lag' => 0.5, 'work' => ['kind' => 'update', 'label' => 'KeyMsg', 'seconds' => 0.4]], null, LoopHealth::CAUSE_UPDATE . 'KeyMsg'],
            'the background poll' => [['frame' => 0.01, 'lag' => 0.5, 'work' => ['kind' => 'update', 'label' => 'BackgroundTickMsg', 'seconds' => 0.4]], null, LoopHealth::CAUSE_BACKGROUND_POLL],
            'a slow command' => [['frame' => 0.01, 'lag' => 0.5, 'work' => ['kind' => 'command', 'label' => 'Chat', 'seconds' => 0.4]], null, LoopHealth::CAUSE_COMMAND . 'Chat'],
            'an unnameable command' => [['frame' => 0.01, 'lag' => 0.5, 'work' => ['kind' => 'command', 'label' => "class@anonymous\0/x.php", 'seconds' => 0.4]], null, LoopHealth::CAUSE_COMMAND],
            'work too short to explain the lag' => [['frame' => 0.01, 'lag' => 0.5, 'work' => ['kind' => 'update', 'label' => 'KeyMsg', 'seconds' => 0.05]], null, LoopHealth::CAUSE_BUSY],
        ];
        $frames = 0;
        foreach ($cases as $case => [$reading, $blamed, $cause]) {
            if ($blamed !== null) {
                LoopBlame::during($blamed, function (): void {
                    $this->now += 0.45;
                });
            }
            $this->reading = $reading + ['frames' => ++$frames];
            LoopHealth::markPainted();
            self::assertSame($cause, LoopHealth::lastSlow()['cause'] ?? null, $case);
        }
    }

    public function testEveryCauseHasWordsOfItsOwn(): void
    {
        $words = [];
        foreach ([LoopHealth::CAUSE_RENDER, LoopHealth::CAUSE_PAINT, LoopHealth::CAUSE_BACKGROUND_POLL, LoopHealth::CAUSE_BUSY, LoopBlame::TRANSCRIPT_SAVE, LoopBlame::SESSION_OPEN, LoopHealth::CAUSE_UPDATE, LoopHealth::CAUSE_COMMAND] as $cause) {
            $words[] = LoopHealth::describe($cause);
        }
        self::assertSame($words, array_unique($words));
        self::assertSame(Lang::t('tui.loop_cause.update', ['name' => 'KeyMsg']), LoopHealth::describe(LoopHealth::CAUSE_UPDATE . 'KeyMsg'));
        self::assertSame(Lang::t('tui.loop_cause.command', ['name' => 'Chat']), LoopHealth::describe(LoopHealth::CAUSE_COMMAND . 'Chat'));
    }

    public function testBlameKeepsTheSlowestWorkUntilTakenAndCountsAThrow(): void
    {
        LoopBlame::during(LoopBlame::SESSION_OPEN, function (): void {
            $this->now += 0.2;
        });
        self::assertSame('ok', LoopBlame::during(LoopBlame::TRANSCRIPT_SAVE, function (): string {
            $this->now += 0.1;

            return 'ok';
        }), 'the result of the work is handed back');
        self::assertSame(['cause' => LoopBlame::SESSION_OPEN, 'seconds' => 0.2], self::rounded(LoopBlame::take()));
        self::assertNull(LoopBlame::take(), 'taking starts over');

        try {
            LoopBlame::during(LoopBlame::TRANSCRIPT_SAVE, function (): void {
                $this->now += 0.3;

                throw new \RuntimeException('disk full');
            });
        } catch (\RuntimeException) {
        }
        self::assertSame(['cause' => LoopBlame::TRANSCRIPT_SAVE, 'seconds' => 0.3], self::rounded(LoopBlame::take()));
    }

    public function testSlowFramesAreLoggedAtMostOnceAMinuteWithTheirCount(): void
    {
        $this->attachReading();
        $lines = [];
        LoopHealth::useLogForTesting(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->frame(0.4, 120);
        self::assertSame(['slow UI: 1 slow frame since the last report, worst 400 ms (render), session of 120 rows'], $lines);

        foreach ([0.3, 0.9, 0.05, 0.3] as $seconds) {
            $this->now += 10.0;
            $this->frame($seconds, 120);
        }
        self::assertCount(1, $lines, 'inside the minute nothing more is written');

        $this->now += LoopHealth::LOG_EVERY_SECONDS;
        $this->frame(0.26, 121);
        self::assertSame('slow UI: 4 slow frames since the last report, worst 900 ms (render), session of 121 rows', $lines[1] ?? null);
    }

    public function testAttachingWithoutTheLogWritesNothing(): void
    {
        $lines = [];
        LoopHealth::useLogForTesting(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $this->attachReading();
        $this->frame(2.0);
        self::assertSame([], $lines, 'a test that attaches a probe logs nothing');
    }

    /** Attach a probe reading {@see $reading}. */
    private function attachReading(): void
    {
        LoopHealth::attach(fn (): array => $this->reading);
    }

    /** One finished frame of $seconds, rendered after, as the App does. */
    private function frame(float $seconds, ?int $rows = null): void
    {
        $this->reading = ['frame' => $seconds, 'lag' => 0.0, 'frames' => (int) $this->reading['frames'] + 1];
        LoopHealth::markPainted($rows);
    }

    /**
     * @param array{cause: string, seconds: float}|null $blame
     *
     * @return array{cause: string, seconds: float}|null
     */
    private static function rounded(?array $blame): ?array
    {
        return $blame === null ? null : ['cause' => $blame['cause'], 'seconds' => round($blame['seconds'], 6)];
    }
}
