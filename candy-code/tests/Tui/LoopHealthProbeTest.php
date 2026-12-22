<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\Tabs\TabScope;
use SugarCraft\Code\Attachments\MentionIndex;
use SugarCraft\Code\Context\SymbolMapBlock;
use SugarCraft\Code\Diagnostics\CoreVersion;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Support\Log;
use SugarCraft\Code\Tests\Support\HostFs;
use SugarCraft\Code\Tests\Support\RemovesTempDirHoldingLockSidecarsTrait;
use SugarCraft\Code\Tui\LoopBlame;
use SugarCraft\Code\Tui\LoopHealth;
use SugarCraft\Code\Workspace\GitRunner;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Program;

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
    use RemovesTempDirHoldingLockSidecarsTrait;

    private const NEW_CAUSES = [LoopBlame::WORKSPACE_SNAPSHOT, LoopBlame::SYMBOL_MAP, LoopBlame::MENTION_INDEX, LoopBlame::CHECKPOINT_SAVE, LoopBlame::UPDATE_CHECK, LoopBlame::GIT];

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
        foreach ([LoopHealth::CAUSE_RENDER, LoopHealth::CAUSE_PAINT, LoopHealth::CAUSE_BACKGROUND_POLL, LoopHealth::CAUSE_BUSY, LoopBlame::TRANSCRIPT_SAVE, LoopBlame::SESSION_OPEN, ...self::NEW_CAUSES, LoopHealth::CAUSE_UPDATE, LoopHealth::CAUSE_COMMAND] as $cause) {
            $words[] = LoopHealth::describe($cause);
        }
        self::assertSame($words, array_unique($words));
        self::assertSame(Lang::t('tui.loop_cause.update', ['name' => 'KeyMsg']), LoopHealth::describe(LoopHealth::CAUSE_UPDATE . 'KeyMsg'));
        self::assertSame(Lang::t('tui.loop_cause.command', ['name' => 'Chat']), LoopHealth::describe(LoopHealth::CAUSE_COMMAND . 'Chat'));
    }

    public function testBlameKeepsTheLongestRunOfEachCauseUntilTakenAndCountsAThrow(): void
    {
        self::assertSame('ok', LoopBlame::during(LoopBlame::TRANSCRIPT_SAVE, function (): string {
            $this->now += 0.1;

            return 'ok';
        }), 'the result of the work is handed back');
        $this->blame(LoopBlame::SESSION_OPEN, 0.05);
        $this->blame(LoopBlame::SESSION_OPEN, 0.2);
        self::assertSame([LoopBlame::SESSION_OPEN => 0.2, LoopBlame::TRANSCRIPT_SAVE => 0.1], self::rounded(LoopBlame::takeAll()));
        self::assertSame([], LoopBlame::takeAll(), 'taking starts over');

        try {
            LoopBlame::during(LoopBlame::TRANSCRIPT_SAVE, function (): void {
                $this->now += 0.3;

                throw new \RuntimeException('disk full');
            });
        } catch (\RuntimeException) {
        }
        $this->blame(LoopBlame::GIT, 0.1);
        self::assertSame([LoopBlame::TRANSCRIPT_SAVE => 0.3, LoopBlame::GIT => 0.1], self::rounded(LoopBlame::takeAll()));
    }

    /** The git calls of a snapshot are the snapshot's time, not a second cause. */
    public function testWorkInsideBlamedWorkIsTheOuterWorks(): void
    {
        LoopBlame::during(LoopBlame::WORKSPACE_SNAPSHOT, function (): void {
            $this->blame(LoopBlame::GIT, 0.2);
        });
        $this->blame(LoopBlame::GIT, 0.05);

        self::assertSame([LoopBlame::WORKSPACE_SNAPSHOT => 0.2, LoopBlame::GIT => 0.05], self::rounded(LoopBlame::takeAll()));
    }

    /** Each cause reaches the log from the place that does the work. */
    public function testRealWorkIsBlamedOnItsOwnCause(): void
    {
        HostFs::requirePosixIdentity();
        $dir = sys_get_temp_dir() . '/candy_code_blame_' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700);
        try {
            foreach ([['init', '-q'], ['-c', 'user.name=t', '-c', 'user.email=t@example.com', 'commit', '-q', '--allow-empty', '-m', 'one']] as $args) {
                self::assertTrue(GitRunner::new($dir)->run(...$args)['ok']);
            }
            self::assertSame([LoopBlame::GIT], array_keys(LoopBlame::takeAll()));

            file_put_contents($dir . '/a.txt', 'a');
            self::assertSame(['a.txt'], MentionIndex::files($dir));
            self::assertSame([LoopBlame::MENTION_INDEX], array_keys(LoopBlame::takeAll()));
            MentionIndex::files($dir);
            self::assertSame([], LoopBlame::takeAll(), 'a held list costs nothing and is blamed for nothing');

            $store = new EnhancedSessionStore($dir . '/session.db');
            $session = 'blame';
            $store->createSession($session, 'echo', 'echo');
            LoopBlame::takeAll();
            $capture = (new \ReflectionClass(TurnController::class))->newInstanceWithoutConstructor()->saveCheckpoint($store, $session, $dir, ['history' => []]);
            self::assertNotNull($capture);
            self::assertArrayHasKey(LoopBlame::CHECKPOINT_SAVE, LoopBlame::takeAll());
            $store->captureWorkspace($session, 0, $dir);
            self::assertSame([LoopBlame::WORKSPACE_SNAPSHOT], array_keys(LoopBlame::takeAll()));

            // In a child these leave the loop alone. A PHP that cannot fork,
            // as the bootstrap has it here, does them in this process.
            $store->captureWorkspaceAsync($session, 0, $dir);
            self::assertArrayHasKey(LoopBlame::WORKSPACE_SNAPSHOT, LoopBlame::takeAll());
            SymbolMapBlock::captureAsync($dir);
            self::assertSame([LoopBlame::SYMBOL_MAP], array_keys(LoopBlame::takeAll()));
            MentionIndex::expire();
            MentionIndex::refresh($dir);
            self::assertSame([LoopBlame::MENTION_INDEX], array_keys(LoopBlame::takeAll()));
        } finally {
            MentionIndex::forget($dir);
            self::removeTempTree($dir);
        }
    }

    public function testALateFrameLogsItsThreeLongestCauses(): void
    {
        $this->attachReading();
        $lines = [];
        LoopHealth::useLogForTesting(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $command = static fn (float $seconds): array => ['kind' => 'command', 'label' => 'Chat', 'seconds' => $seconds];

        $this->blame(LoopBlame::WORKSPACE_SNAPSHOT, 0.207);
        $this->blame(LoopBlame::SYMBOL_MAP, 0.113);
        $this->blame(LoopBlame::GIT, 0.004);
        $this->late(0.358, $command(0.35));
        self::assertSame('slow UI: 1 slow frame since the last report, worst 358 ms (workspace_snapshot 207, symbol_map 113)', $lines[0] ?? null);

        // Work nothing names stands beside what is named, with its own time.
        $this->now += LoopHealth::LOG_EVERY_SECONDS;
        $this->blame(LoopBlame::GIT, 0.05);
        $this->late(0.4, $command(0.38));
        self::assertSame('slow UI: 1 slow frame since the last report, worst 400 ms (command:Chat 380, git 50)', $lines[1] ?? null);

        foreach (self::NEW_CAUSES as $n => $cause) {
            $this->now += LoopHealth::LOG_EVERY_SECONDS;
            $this->blame($cause, 0.3);
            $this->late(0.3);
            self::assertStringContainsString("worst 300 ms ({$cause})", $lines[$n + 2] ?? '');
        }

        // Over several frames: the longest three, whichever frame they were in.
        $this->now += 1.0;
        foreach ([LoopBlame::GIT => 0.26, LoopBlame::MENTION_INDEX => 0.3, LoopBlame::CHECKPOINT_SAVE => 0.28, LoopBlame::SYMBOL_MAP => 0.5] as $cause => $seconds) {
            $this->blame($cause, $seconds);
            $this->late($seconds);
        }
        $this->now += LoopHealth::LOG_EVERY_SECONDS;
        $this->late(0.27);
        self::assertStringContainsString('5 slow frames since the last report, worst 500 ms (symbol_map 500, mention_index 300, checkpoint_save 280)', end($lines) ?: '');
    }

    /** A tab's Cmds all ran as "TabScope", whichever class they came from. */
    public function testATabsCmdKeepsTheNameOfWhatItRuns(): void
    {
        $scoped = TabScope::cmd('k', static fn (): ?Msg => null);
        self::assertNotNull($scoped);
        self::assertSame('LoopHealthProbeTest', Cmd::labelOf($scoped));

        $named = TabScope::cmd('k', Cmd::labelled('sync', static fn (): ?Msg => null));
        self::assertNotNull($named);
        self::assertSame('sync', Cmd::labelOf($named));
    }

    public function testAnOlderLibraryIsNamedInTheLogOnce(): void
    {
        $older = new class {
            public function lastFrameDuration(): float
            {
                return 0.01;
            }

            public function lastLoopLag(): float
            {
                return 0.0;
            }
        };
        $log = (string) tempnam(sys_get_temp_dir(), 'candy_code_loop_');
        $before = ini_set('error_log', $log);
        $quiet = getenv(Log::QUIET_LOGS_ENV);
        putenv(Log::QUIET_LOGS_ENV);
        try {
            LoopHealth::useLogForTesting(null);
            foreach ([1, 2] as $_) {
                LoopHealth::attach(LoopHealth::probeOf($older), log: true);
            }
            $written = (string) file_get_contents($log);
            LoopHealth::useLogForTesting(null);
            LoopHealth::attach(LoopHealth::probeOf(new Program($this->createStub(Model::class))), log: true);
            self::assertSame($written, file_get_contents($log), 'the library beside this source has every reader');
        } finally {
            ini_set('error_log', (string) $before);
            putenv($quiet === false ? Log::QUIET_LOGS_ENV : Log::QUIET_LOGS_ENV . '=' . $quiet);
            unlink($log);
        }

        self::assertSame(1, substr_count($written, 'cannot name what held the loop'), $written);
        self::assertStringContainsString('sugar-core ' . CoreVersion::installed() . ' has no lastViewDuration, renderedFrames, lastBlockingWork;', $written);
        self::assertStringContainsString(CoreVersion::updateCommand(), $written);

        self::assertSame(['status' => 'OK', 'detail' => CoreVersion::installed()], CoreVersion::doctorRow());
        $row = CoreVersion::doctorRow($older);
        self::assertSame('WARN', $row['status']);
        self::assertStringContainsString(CoreVersion::updateCommand(), $row['detail']);
        self::assertStringEndsWith("composer update 'sugarcraft/*'", CoreVersion::updateCommand());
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

    /** Work of $seconds blamed on $cause. */
    private function blame(string $cause, float $seconds): void
    {
        LoopBlame::during($cause, function () use ($seconds): void {
            $this->now += $seconds;
        });
    }

    /**
     * One frame whose timer came $seconds late.
     *
     * @param array<string, mixed>|null $work
     */
    private function late(float $seconds, ?array $work = null): void
    {
        $this->reading = ['frame' => 0.01, 'lag' => $seconds, 'frames' => (int) $this->reading['frames'] + 1, 'work' => $work];
        LoopHealth::markPainted();
    }

    /**
     * @param array<string, float> $held
     *
     * @return array<string, float>
     */
    private static function rounded(array $held): array
    {
        return array_map(static fn (float $seconds): float => round($seconds, 6), $held);
    }
}
