<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use React\EventLoop\TimerInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Tests\Support\BigFrameModel;
use SugarCraft\Core\Tests\Support\BumpMsg;
use SugarCraft\Core\Tests\Support\SaturatingFrameModel;
use SugarCraft\Core\Tests\Support\CountingModel;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Writer;

/**
 * P1-1 render scheduling and queued output, driven through a real loop: an idle
 * program renders on dirty only (rank 16), and a reader that stalls cannot
 * block the loop.
 */
final class ProgramRenderSchedulingTest extends TestCase
{
    /** @var list<resource> */
    private array $held = [];

    protected function tearDown(): void
    {
        foreach ($this->held as $res) {
            if (is_resource($res)) {
                fclose($res);
            }
        }
        $this->held = [];
        CountingModel::$views = 0;
    }

    /** @return array{0: resource, 1: resource} */
    private function pair(): array
    {
        $pair = stream_socket_pair(\SugarCraft\Core\Tests\Support\LocalSocketPair::DOMAIN, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($pair);
        $this->held[] = $pair[0];
        $this->held[] = $pair[1];
        return $pair;
    }

    private function program(Model $model, $output, $input, StreamSelectLoop $loop, float $framerate = 240.0): Program
    {
        return new Program($model, new ProgramOptions(
            useAltScreen: false,
            catchInterrupts: false,
            hideCursor: false,
            input: $input,
            output: $output,
            loop: $loop,
            framerate: $framerate,
        ));
    }

    public function testAnIdleProgramDoesNotRenderOnEveryTick(): void
    {
        // 240 fps for half a second would be ~120 polled frames. Rendering on
        // dirty only keeps it to the first paint plus the quit.
        [$input] = $this->pair();
        $output = fopen('php://memory', 'w+');
        $this->held[] = $output;
        $loop = new StreamSelectLoop();
        $program = $this->program(new CountingModel(), $output, $input, $loop);
        $loop->addTimer(0.5, static function () use ($program): void {
            $program->quit();
        });

        $program->run();

        self::assertLessThan(10, CountingModel::$views, 'an idle program paints on dirty, not at the framerate');
    }

    public function testOneMessageRendersOneFrame(): void
    {
        [$input] = $this->pair();
        $output = fopen('php://memory', 'w+');
        $this->held[] = $output;
        $loop = new StreamSelectLoop();
        $program = $this->program(new CountingModel(), $output, $input, $loop);
        $before = 0;
        $after = 0;
        $loop->addTimer(0.1, static function () use ($program, &$before): void {
            $before = CountingModel::$views;
            $program->send(new BumpMsg());
        });
        $loop->addTimer(0.3, static function () use (&$after): void {
            $after = CountingModel::$views;
        });
        $loop->addTimer(0.4, static function () use ($program): void {
            $program->quit();
        });

        $program->run();

        self::assertSame(1, $after - $before, 'one dirtying message is one frame');
    }

    public function testABurstOfMessagesInsideOneFrameIntervalIsOneFrame(): void
    {
        [$input] = $this->pair();
        $output = fopen('php://memory', 'w+');
        $this->held[] = $output;
        $loop = new StreamSelectLoop();
        // 10 fps: the frame interval is 100 ms, far longer than the burst.
        $program = $this->program(new CountingModel(), $output, $input, $loop, 10.0);
        $before = 0;
        $after = 0;
        $loop->addTimer(0.05, static function () use ($program, &$before): void {
            $before = CountingModel::$views;
            for ($i = 0; $i < 5; $i++) {
                $program->send(new BumpMsg());
            }
        });
        $loop->addTimer(0.5, static function () use (&$after): void {
            $after = CountingModel::$views;
        });
        $loop->addTimer(0.6, static function () use ($program): void {
            $program->quit();
        });

        $program->run();

        self::assertSame(1, $after - $before, 'a burst of dirtying messages coalesces into one frame');
    }

    public function testARunThatThrowsLeavesTheOutputBlocking(): void
    {
        // run() attaches the writer inside its try, so a throw anywhere after
        // that point must still detach it: the caller's stream goes back to
        // blocking mode instead of staying non-blocking after the program.
        [$input] = $this->pair();
        [$output] = $this->pair();
        $model = new class () implements Model {
            use \SugarCraft\Core\SubscriptionCapable;

            public function init(): ?\Closure
            {
                return null;
            }

            public function update(\SugarCraft\Core\Msg $msg): array
            {
                return [$this, null];
            }

            public function view(): string
            {
                throw new \RuntimeException('boom');
            }
        };
        $program = $this->program($model, $output, $input, new StreamSelectLoop());

        try {
            $program->run();
            self::fail('the view throw must propagate');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertTrue(stream_get_meta_data($output)['blocked'], 'the output is blocking again after the throw');
    }

    public function testReleasingTheTerminalHandsTheOutputBackInBlockingMode(): void
    {
        // An exec child or the shell inherits the output's open file description,
        // so O_NONBLOCK must not survive a release. restoreTerminal() re-enters
        // queued mode.
        [$input] = $this->pair();
        [$output] = $this->pair();
        $program = $this->program(new CountingModel(), $output, $input, new StreamSelectLoop());
        $live = new \ReflectionProperty(Program::class, 'renderLive');
        $attach = new \ReflectionMethod(Program::class, 'attachOutput');
        $detach = new \ReflectionMethod(Program::class, 'detachOutput');
        $live->setValue($program, true);
        $attach->invoke($program);
        self::assertFalse(stream_get_meta_data($output)['blocked'], 'queued mode is non-blocking');

        $program->releaseTerminal();
        self::assertTrue(stream_get_meta_data($output)['blocked'], 'the external program gets a blocking stream');

        $program->restoreTerminal();
        self::assertFalse(stream_get_meta_data($output)['blocked'], 'the restored program queues again');

        $live->setValue($program, false);
        $detach->invoke($program);
    }

    public function testAStalledOutputReaderDoesNotBlockTimersOrRun(): void
    {
        if (!function_exists('socket_import_stream')) {
            self::markTestSkipped('ext-sockets is needed to pin SO_SNDBUF on the output end');
        }
        [$input] = $this->pair();
        [$output, $stalledPeer] = $this->pair();
        $sock = socket_import_stream($output);
        self::assertNotFalse($sock);
        self::assertTrue(socket_set_option($sock, SOL_SOCKET, SO_SNDBUF, 8192));
        $loop = new StreamSelectLoop();
        $program = $this->program(new BigFrameModel(), $output, $input, $loop);
        $fired = false;
        $pending = -1;
        $loop->addTimer(0.3, function () use (&$fired, &$pending, $program, $stalledPeer): void {
            // Timers still fire while a frame sits queued behind a reader that
            // never reads; the queued bytes are what keep the loop responsive.
            $writer = (new \ReflectionProperty(Program::class, 'writer'))->getValue($program);
            self::assertInstanceOf(Writer::class, $writer);
            $pending = $writer->pendingBytes();
            $fired = true;
            fclose($stalledPeer);
        });
        $loop->addTimer(0.6, static function () use ($program): void {
            $program->quit();
        });

        $started = microtime(true);
        $program->run();
        $elapsed = microtime(true) - $started;

        self::assertTrue($fired, 'a timer fired while the output was stalled');
        self::assertGreaterThan(0, $pending, 'the frame was queued, not written into the full pipe');
        self::assertLessThan(5.0, $elapsed, 'teardown is bounded once the reader is gone');
    }

    public function testASaturatedWriterHoldsTheFrameAndPaintsOnceTheBacklogDrains(): void
    {
        if (!function_exists('socket_import_stream')) {
            self::markTestSkipped('ext-sockets is needed to pin SO_SNDBUF on the output end');
        }
        [$input] = $this->pair();
        [$output, $reader] = $this->pair();
        $sock = socket_import_stream($output);
        self::assertNotFalse($sock);
        self::assertTrue(socket_set_option($sock, SOL_SOCKET, SO_SNDBUF, 8192));
        $loop = new StreamSelectLoop();
        SaturatingFrameModel::$views = 0;
        SaturatingFrameModel::$bumps = 0;
        $program = $this->program(new SaturatingFrameModel(), $output, $input, $loop);
        $writer = (new \ReflectionProperty(Program::class, 'writer'))->getValue($program);
        self::assertInstanceOf(Writer::class, $writer);

        // Program's frame gate, read to tell "the frame timer fired and held the
        // frame" apart from "the frame timer has not fired yet".
        $dirty = new \ReflectionProperty(Program::class, 'dirty');
        $renderTimer = new \ReflectionProperty(Program::class, 'renderTimer');

        $sent = 0;
        $saturatedWhileStalled = false;
        $stalledViews = -1;
        $frameHeld = false;
        $heldViews = -1;
        $drained = 0;
        $quitDeadline = null;

        // Each phase waits on a condition, never on a wall-clock guess: how many
        // frames a slow host (or pcov) paints for a burst of messages varies, so
        // a fixed schedule cannot know whether any change is still unpainted
        // when the writer saturates.
        //
        // Phase 3: read the pipe dry and quit once the held frame has painted,
        // or after a grace period that still fails the assertion below.
        $quit = static function () use (&$quit, &$drained, &$quitDeadline, &$heldViews, $program, $loop, $writer, $reader): void {
            // Empty the pipe so teardown's last writes cannot block on a full socket.
            while (($chunk = fread($reader, 1 << 20)) !== false && $chunk !== '') {
                $drained++;
            }
            $quitDeadline ??= microtime(true) + 10.0;
            $painted = $writer->pendingBytes() === 0 && SaturatingFrameModel::$views > $heldViews;
            if (!$painted && microtime(true) < $quitDeadline) {
                $loop->addTimer(0.01, $quit);
                return;
            }
            $program->quit();
        };

        // Phase 2: one change arrives while the writer is saturated. Once
        // update() has applied it and its frame timer has fired, the frame must
        // still be dirty and unpainted. Then the reader starts draining.
        $awaitHeld = static function (TimerInterface $timer) use (&$sent, &$frameHeld, &$heldViews, $dirty, $renderTimer, $program, $loop, $reader, &$drained, $quit): void {
            if (SaturatingFrameModel::$bumps < $sent || $renderTimer->getValue($program) !== null) {
                return;
            }
            $loop->cancelTimer($timer);
            $frameHeld = $dirty->getValue($program) === true;
            $heldViews = SaturatingFrameModel::$views;
            stream_set_blocking($reader, false);
            // Reading frees the pipe; the writer's own write watcher drains the backlog.
            $loop->addReadStream($reader, static function ($reader) use (&$drained): void {
                while (($chunk = fread($reader, 1 << 20)) !== false && $chunk !== '') {
                    $drained++;
                }
            });
            $loop->addTimer(0.01, $quit);
        };

        // Phase 1: dirty a ~1 MiB frame every 20 ms while nothing reads, until
        // the backlog saturates the writer.
        $loop->addPeriodicTimer(0.02, static function (TimerInterface $timer) use (&$sent, &$saturatedWhileStalled, &$stalledViews, $writer, $program, $loop, $reader, $awaitHeld, $quit): void {
            if (!$writer->isSaturated()) {
                if ($sent < 64) {
                    $program->send(new BumpMsg());
                    $sent++;
                    return;
                }
                // Never saturated: wind down and let the assertions report it.
                $loop->cancelTimer($timer);
                stream_set_blocking($reader, false);
                $loop->addTimer(0.01, $quit);
                return;
            }
            $loop->cancelTimer($timer);
            $saturatedWhileStalled = true;
            $stalledViews = SaturatingFrameModel::$views;
            $program->send(new BumpMsg());
            $sent++;
            $loop->addPeriodicTimer(0.01, $awaitHeld);
        });

        $program->run();

        self::assertTrue($saturatedWhileStalled, 'the stalled reader saturated the writer');
        self::assertTrue($frameHeld, 'the change made while saturated is still dirty after its frame timer fired');
        self::assertSame($stalledViews, $heldViews, 'a saturated writer holds the frame: no paint while stalled');
        self::assertGreaterThan($heldViews, SaturatingFrameModel::$views, 'the held frame paints once the backlog drains');
        self::assertGreaterThan(0, $drained, 'the reader drained the queued output');
    }

    /**
     * A model whose view sleeps {@see SLOW_VIEW_SECONDS} when its count is 1,
     * records every paint, and runs a hook from view() so a test can act at
     * a known point of a frame. A BumpMsg that takes the count to 2..5
     * returns a Cmd producing the next BumpMsg: each link of that chain is
     * its own loop tick.
     */
    private function pacedModel(): Model
    {
        return new class (0) implements Model {
            use SubscriptionCapable;

            public const SLOW_VIEW_SECONDS = 0.25;

            /** @var list<array{start: int, end: int, n: int}> */
            public static array $views = [];
            /** @var (\Closure(int): void)|null */
            public static ?\Closure $onView = null;

            public function __construct(private readonly int $n)
            {
            }

            public function init(): ?\Closure
            {
                return null;
            }

            public function update(Msg $msg): array
            {
                if (!$msg instanceof BumpMsg) {
                    return [$this, null];
                }
                $n = $this->n + 1;
                $cmd = $n >= 2 && $n < 6 ? static fn(): Msg => new BumpMsg() : null;
                return [new self($n), $cmd];
            }

            public function view(): string
            {
                $start = hrtime(true);
                if ($this->n === 1) {
                    usleep((int) (self::SLOW_VIEW_SECONDS * 1e6));
                }
                if (self::$onView !== null) {
                    (self::$onView)($this->n);
                }
                self::$views[] = ['start' => $start, 'end' => hrtime(true), 'n' => $this->n];
                return 'count ' . $this->n;
            }
        };
    }

    public function testASlowFrameDelaysTheNextOneAndTheQueuedMessagesDispatchFirst(): void
    {
        [$input] = $this->pair();
        $output = fopen('php://memory', 'w+');
        $this->held[] = $output;
        $loop = new StreamSelectLoop();
        $model = $this->pacedModel();
        $class = $model::class;
        $slow = $model::SLOW_VIEW_SECONDS;
        $class::$views = [];
        $program = $this->program($model, $output, $input, $loop);
        $durationSeenAfterSlowFrame = -1.0;
        $class::$onView = static function (int $n) use ($program, &$durationSeenAfterSlowFrame): void {
            if ($n === 1) {
                // Queued while the slow frame paints: this message and the
                // four its Cmd chain produces must all land before the next frame.
                $program->send(new BumpMsg());
            } elseif ($n === 6) {
                // renderFrame() stamps the duration after the paint, so the
                // value read here is still the slow frame's.
                $durationSeenAfterSlowFrame = $program->lastFrameDuration();
                $program->quit();
            }
        };
        $loop->addTimer(0.1, static function () use ($program): void {
            $program->send(new BumpMsg());
        });
        $loop->addTimer(10.0, static function () use ($program): void {
            $program->quit();
        });

        $program->run();
        $class::$onView = null;

        $views = $class::$views;
        $slowAt = null;
        foreach ($views as $i => $view) {
            if ($view['n'] === 1) {
                $slowAt = $i;
                break;
            }
        }
        self::assertNotNull($slowAt, 'the slow frame painted');
        self::assertArrayHasKey($slowAt + 1, $views, 'a frame followed the slow one');
        $next = $views[$slowAt + 1];
        self::assertSame(6, $next['n'], 'every message queued during the pause, chained Cmds included, dispatched before the next frame');
        $gap = ($next['start'] - $views[$slowAt]['end']) / 1e9;
        // Lower bound only: the frame runs a little past view()'s end, and a
        // loaded host only lengthens the gap.
        self::assertGreaterThanOrEqual(
            0.9 * Program::FRAME_BACKOFF_FACTOR * $slow,
            $gap,
            'the next frame waits at least the backoff factor times the slow frame',
        );
        self::assertGreaterThanOrEqual($slow, $durationSeenAfterSlowFrame, 'lastFrameDuration() reports the slow frame');
    }

    /**
     * The backoff after a slow frame is capped: a lone 2 s frame holds the
     * next one a quarter second, not another 2 s. Read off the delay itself,
     * right after the frame, so nothing here waits on a clock.
     */
    public function testTheBackoffAfterAVerySlowFrameIsCapped(): void
    {
        [$input] = $this->pair();
        $output = fopen('php://memory', 'w+');
        $this->held[] = $output;
        $program = $this->program(new CountingModel(), $output, $input, new StreamSelectLoop(), 60.0);
        $delay = static function (float $frame) use ($program): float {
            (new \ReflectionProperty($program, 'lastFrameDuration'))->setValue($program, $frame);
            (new \ReflectionProperty($program, 'lastRenderAt'))->setValue($program, hrtime(true));

            return (new \ReflectionMethod($program, 'nextFrameDelay'))->invoke($program);
        };

        self::assertLessThanOrEqual(Program::FRAME_BACKOFF_CAP_SECONDS, $delay(2.0));
        self::assertGreaterThan(Program::FRAME_BACKOFF_CAP_SECONDS / 2, $delay(2.0), 'still backed off');
        self::assertLessThanOrEqual(Program::FRAME_BACKOFF_FACTOR * 0.1, $delay(0.1), 'under the cap the factor rules as before');
        self::assertGreaterThan(0.05, $delay(0.1));
    }

    /**
     * The cap answers a lone spike. While frames keep outlasting the
     * interval the backoff stays proportional: input gets its share of
     * the loop between paints, the shape the backoff exists to protect.
     */
    public function testTheCapReleasesWhileFramesKeepRunningSlow(): void
    {
        [$input] = $this->pair();
        $output = fopen('php://memory', 'w+');
        $this->held[] = $output;
        $program = $this->program(new CountingModel(), $output, $input, new StreamSelectLoop(), 60.0);
        $delay = static function (float $frame, float $previous) use ($program): float {
            (new \ReflectionProperty($program, 'lastFrameDuration'))->setValue($program, $frame);
            (new \ReflectionProperty($program, 'previousFrameDuration'))->setValue($program, $previous);
            (new \ReflectionProperty($program, 'lastRenderAt'))->setValue($program, hrtime(true));

            return (new \ReflectionMethod($program, 'nextFrameDelay'))->invoke($program);
        };

        self::assertLessThanOrEqual(
            Program::FRAME_BACKOFF_CAP_SECONDS,
            $delay(2.0, 1.0 / 60.0),
            'a lone slow frame is still capped',
        );

        $sustained = $delay(2.0, 2.0);
        self::assertGreaterThan(4 * Program::FRAME_BACKOFF_CAP_SECONDS, $sustained, 'sustained slowness keeps the proportional backoff');
        self::assertGreaterThanOrEqual(0.9 * Program::FRAME_BACKOFF_FACTOR * 2.0, $sustained, 'the full factor rules');
        self::assertLessThanOrEqual(
            Program::FRAME_BACKOFF_CAP_SECONDS,
            $delay(2.0, 0.001),
            'a fast frame in between ends the sustained regime',
        );
        // Frames slower than the interval but under the cap — ordinary
        // typing frames on a long transcript — are not a slow run: the
        // spike after one is still a lone spike.
        foreach ([0.019, 0.035, Program::FRAME_BACKOFF_CAP_SECONDS] as $previous) {
            self::assertLessThanOrEqual(
                Program::FRAME_BACKOFF_CAP_SECONDS,
                $delay(2.0, $previous),
                sprintf('a spike after a %.3f s frame is capped', $previous),
            );
        }
        self::assertGreaterThan(
            4 * Program::FRAME_BACKOFF_CAP_SECONDS,
            $delay(2.0, 0.3),
            'a frame over the cap before the spike is a slow run',
        );
    }

    public function testFrameTimingAccessorsStartAtZeroAndLoopLagCountsALateFrameTimer(): void
    {
        [$input] = $this->pair();
        $output = fopen('php://memory', 'w+');
        $this->held[] = $output;
        $loop = new StreamSelectLoop();
        $model = $this->pacedModel();
        $class = $model::class;
        $class::$views = [];
        $program = $this->program($model, $output, $input, $loop);
        self::assertSame(0.0, $program->lastFrameDuration());
        self::assertSame(0.0, $program->lastLoopLag());

        $lagSeen = -1.0;
        $class::$onView = static function (int $n) use ($program, &$lagSeen): void {
            if ($n === 1) {
                $lagSeen = $program->lastLoopLag();
                $program->quit();
            }
        };
        $loop->addTimer(0.1, static function () use ($program, $loop): void {
            $program->send(new BumpMsg());
            // Queued behind the send: the update arms the frame timer, then
            // this tick holds the loop well past the timer's due time.
            $loop->futureTick(static function (): void {
                usleep(200_000);
            });
        });
        $loop->addTimer(10.0, static function () use ($program): void {
            $program->quit();
        });

        $program->run();
        $class::$onView = null;

        self::assertGreaterThanOrEqual(0.15, $lagSeen, 'the frame timer fired late by about the blocked time');
        self::assertGreaterThan(0.0, $program->lastFrameDuration());
    }

    /**
     * A late frame timer names what held the loop: the slowest update() or
     * Cmd that ran since the timer before it. Only the attribution is
     * asserted — which work, never how long it took.
     */
    #[TestWith([null, 'ProgramRenderSchedulingTest'], 'named by the class whose code built it')]
    #[TestWith(['sync', 'sync'], 'named by its label')]
    public function testTheLastBlockingWorkNamesTheSlowUpdateAndTheSlowCommand(?string $label, string $named): void
    {
        [$input] = $this->pair();
        $output = fopen('php://memory', 'w+');
        $this->held[] = $output;
        $loop = new StreamSelectLoop();
        $model = $this->blockingModel();
        $class = $model::class;
        $program = $this->program($model, $output, $input, $loop);
        self::assertNull($program->lastBlockingWork(), 'nothing has run yet');
        self::assertSame(0, $program->renderedFrames());

        $seen = [];
        $class::$command = static function (): ?Msg {
            usleep(30_000);

            return null;
        };
        if ($label !== null) {
            Cmd::labelled($label, $class::$command);
        }
        $class::$onView = static function (int $n) use ($program, &$seen): void {
            $seen[$n] = [$program->lastBlockingWork(), $program->renderedFrames()];
            if ($n === 1) {
                $program->send(new BumpMsg());
            } elseif ($n === 2) {
                $program->quit();
            }
        };
        $loop->addTimer(0.05, static function () use ($program): void {
            $program->send(new BumpMsg());
        });
        $loop->addTimer(10.0, static function () use ($program): void {
            $program->quit();
        });

        $program->run();
        $class::$onView = null;
        $class::$command = null;

        self::assertArrayHasKey(1, $seen, 'the slow update painted');
        self::assertSame('update', $seen[1][0]['kind'] ?? null);
        self::assertSame('BumpMsg', $seen[1][0]['label'] ?? null);
        self::assertGreaterThan(0.0, $seen[1][0]['seconds'] ?? 0.0);
        self::assertArrayHasKey(2, $seen, 'the slow command painted');
        self::assertSame('command', $seen[2][0]['kind'] ?? null);
        self::assertSame($named, $seen[2][0]['label'] ?? null);
        self::assertGreaterThan($seen[1][1], $seen[2][1], 'each frame counts');
        self::assertGreaterThan(0.0, $program->lastViewDuration());
        self::assertLessThanOrEqual($program->lastFrameDuration(), $program->lastViewDuration(), 'the view is part of the frame');
    }

    /**
     * A model whose first BumpMsg blocks in update(), and whose second answers
     * with the test's `$command`, which blocks in its turn.
     */
    private function blockingModel(): Model
    {
        return new class (0) implements Model {
            use SubscriptionCapable;

            /** @var (\Closure(int): void)|null */
            public static ?\Closure $onView = null;
            /** @var (\Closure(): ?Msg)|null */
            public static ?\Closure $command = null;

            public function __construct(private readonly int $n)
            {
            }

            public function init(): ?\Closure
            {
                return null;
            }

            public function update(Msg $msg): array
            {
                if (!$msg instanceof BumpMsg) {
                    return [$this, null];
                }
                if ($this->n === 0) {
                    usleep(30_000);

                    return [new self(1), null];
                }

                return [new self($this->n + 1), $this->n === 1 ? self::$command : null];
            }

            public function view(): string
            {
                if (self::$onView !== null) {
                    (self::$onView)($this->n);
                }

                return 'n ' . $this->n;
            }
        };
    }
}
