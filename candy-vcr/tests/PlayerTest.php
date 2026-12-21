<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Vcr\Assert\ByteAssertion;
use SugarCraft\Vcr\Cassette;
use SugarCraft\Vcr\CassetteHeader;
use SugarCraft\Vcr\Event;
use SugarCraft\Vcr\EventKind;
use SugarCraft\Vcr\Format\JsonlFormat;
use SugarCraft\Vcr\Player;
use SugarCraft\Vcr\Recorder;
use SugarCraft\Vcr\Tests\Support\ConvergedFrameProbe;
use SugarCraft\Vcr\Tests\Support\Stream;

/**
 * Round-trip integration: record a Program session, then replay it
 * into a fresh Program and assert outputs match.
 */
final class PlayerTest extends TestCase
{
    public function testInstantSpeedConstantExists(): void
    {
        $instant = (new \ReflectionClassConstant(Player::class, 'SPEED_INSTANT'))->getValue();
        $realtime = (new \ReflectionClassConstant(Player::class, 'SPEED_REALTIME'))->getValue();
        $this->assertSame(0, $instant);
        $this->assertSame(1, $realtime);
    }

    public function testCassetteAccessorExposesUnderlyingCassette(): void
    {
        $cassette = new Cassette(
            $this->stubHeader(),
            [new Event(t: 0.0, kind: EventKind::Quit, payload: [])],
        );
        $player = new Player($cassette);
        $this->assertSame($cassette, $player->cassette);
    }

    public function testOpenLoadsFromPath(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cv-player-');
        $this->assertNotFalse($path);
        try {
            $r = Recorder::open($path);
            $r->recordResize(80, 24);
            $r->recordQuit();
            $r->close();

            $player = Player::open($path);
            $this->assertSame(2, $player->cassette->eventCount());
        } finally {
            @unlink($path);
        }
    }

    public function testDetectFormatFallsBackLoudlyWhenTheSniffCannotRead(): void
    {
        // candy-vcr-018: an undecodable first event line picked JsonlFormat
        // in silence, so a relative cassette mangled at line 2 was read as
        // absolute and replayed at the wrong pace with nothing naming the
        // file. The default is still kept — the guess is the kindest thing
        // the sniffer can do — but it now says which reader it settled for.
        $path = tempnam(sys_get_temp_dir(), 'cv-sniff-');
        $this->assertNotFalse($path);
        $sink = Stream::memory();
        try {
            file_put_contents($path, "{\"v\":1}\nnot json at all\n{\"t\":1.0,\"k\":\"o\",\"b\":\"x\"}\n");

            $detect = new \ReflectionMethod(Player::class, 'detectFormat');
            /** @var \SugarCraft\Vcr\Format\Format $format */
            $format = $detect->invoke(null, $path, $sink);

            $this->assertInstanceOf(JsonlFormat::class, $format, 'the default is kept, no throw');
            rewind($sink);
            $notice = (string) stream_get_contents($sink);
            $this->assertStringContainsString('candy-vcr player: warning:', $notice);
            $this->assertStringContainsString($path, $notice, 'the notice names the offending file');
            $this->assertStringContainsString('defaulting to the jsonl reader', $notice, 'the notice states the fallback');
        } finally {
            @unlink($path);
            fclose($sink);
        }
    }

    public function testReplayProcessesAllEventsAndProgramQuitsCleanly(): void
    {
        $path = $this->recordSession(quitAfter: 4);

        $player = Player::open($path);
        $result = $player->play(
            programFactory: $this->programFactory(quitAfter: PHP_INT_MAX),
            assertion: new ByteAssertion(),
            speed: Player::SPEED_INSTANT,
        );

        @unlink($path);

        // PR4 ships ByteAssertion which is byte-strict. Round-trip
        // byte equality between recording and replay is not currently
        // expected — replay's framerate-based renderer fires more
        // ticks (over the chained event interval) than recording's
        // briefer loop, producing extra frame bytes. PR5's
        // ScreenAssertion via sugar-vterm collapses these to cell-grid
        // equality, which IS round-trippable. The structural
        // assertions here are what PR4 guarantees:
        $this->assertGreaterThan(0, $result->resizeCount);
        $this->assertGreaterThan(0, $result->outputCount);
        $this->assertSame(1, $result->quitCount);
        $this->assertTrue($result->programQuitCleanly, $result->diffSummary());
    }

    public function testReplayWithMatchingByteStreamPasses(): void
    {
        // Hand-crafted minimal cassette whose output bytes match what
        // the replay program produces (a no-render program — model
        // returns empty view so no frame body is emitted, only setup
        // / teardown bytes).
        $cassette = new Cassette(
            $this->stubHeader(),
            [
                new Event(t: 0.0, kind: EventKind::Resize, payload: ['cols' => 80, 'rows' => 24]),
                new Event(t: 0.001, kind: EventKind::Quit, payload: []),
            ],
        );

        $player = new Player($cassette);
        $result = $player->play(
            programFactory: $this->programFactory(quitAfter: PHP_INT_MAX),
            assertion: new ByteAssertion(),
            speed: Player::SPEED_INSTANT,
            timeoutSeconds: 1.0,
        );

        $this->assertSame(1, $result->resizeCount);
        $this->assertSame(1, $result->quitCount);
        $this->assertTrue($result->programQuitCleanly, $result->diffSummary());
    }

    public function testReplayWithoutQuitEventReportsUnclean(): void
    {
        // Build a cassette with no quit event — Player can't ask the
        // program to stop, so the safety timeout fires.
        $cassette = new Cassette(
            $this->stubHeader(),
            [
                new Event(t: 0.0, kind: EventKind::Resize, payload: ['cols' => 80, 'rows' => 24]),
                new Event(t: 0.001, kind: EventKind::Output, payload: ['b' => 'tick: 0']),
            ],
        );
        $player = new Player($cassette);
        $result = $player->play(
            programFactory: $this->programFactory(quitAfter: PHP_INT_MAX),
            assertion: new ByteAssertion(),
            speed: Player::SPEED_INSTANT,
            timeoutSeconds: 0.5,
        );

        $this->assertFalse($result->ok);
        $this->assertFalse($result->programQuitCleanly);
        $this->assertSame(0, $result->quitCount);
    }

    /**
     * Record a session by running the test Model under a Recorder.
     * The model is configured to NEVER self-quit (quitAfter:
     * PHP_INT_MAX) so the recording loop survives long enough for
     * the renderer's tick to produce frame-body bytes — without
     * frames, the cassette has only setup/teardown bytes and any
     * downstream replay-equality test is trivially "equal".
     * Quit is driven externally by the ConvergedFrameProbe — an
     * event, not a wall-clock timer (finding 013).
     */
    private function recordSession(int $quitAfter): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cv-roundtrip-');
        $this->assertNotFalse($path);

        $sockets = \SugarCraft\Vcr\Support\SocketPair::open();
        $this->assertNotFalse($sockets);
        [$reader, $writer] = $sockets;
        $output = Stream::memory('w+');
        $this->assertNotFalse($output);

        $loop = new StreamSelectLoop();
        $program = new Program(
            new TickModel(quitAfter: PHP_INT_MAX),
            new ProgramOptions(
                useAltScreen: false,
                catchInterrupts: false,
                hideCursor: false,
                framerate: 1000.0,
                input: $reader,
                output: $output,
                loop: $loop,
            ),
        );
        $program->withRecorder(Recorder::open($path));
        // Pipe a few key bytes through the input stream so the
        // recorder captures them as `input` events; sends via
        // $program->send() bypass the input parser and aren't
        // recorded, which would defeat the round-trip test.
        $loop->futureTick(static function () use ($writer): void {
            fwrite($writer, 'abc');
        });
        // The model makes EXACTLY 6 update() calls — the three startup
        // Msgs (WindowSizeMsg, EnvMsg, ColorProfileMsg) plus the three
        // KeyMsgs from the piped 'abc' input — so it converges on
        // `tick: 6`. Quit is event-driven on that frame (finding 013):
        // the old `addTimer(0.020, quit)` raced the input read + render
        // under load, recording `quit` AHEAD of the final `output`
        // frame and making replay comparisons flaky.
        $finalFrame = 'tick: 6';
        ConvergedFrameProbe::arm($loop, $program, $output, $finalFrame);
        $loop->addTimer(2.0, static fn () => $loop->stop());
        $program->run();

        fclose($writer);
        fclose($reader);
        fclose($output);
        return $path;
    }

    private function programFactory(int $quitAfter, bool $divergent = false): \Closure
    {
        $factory = static function ($input, $output, LoopInterface $loop) use ($quitAfter, $divergent): Program {
            // Player hands the factory stream resources; parse that contract
            // at the boundary instead of trusting mixed all the way down.
            if (!is_resource($input) || !is_resource($output)) {
                throw new \TypeError('program factory expects stream resources');
            }
            return new Program(
                new TickModel(quitAfter: $quitAfter, divergent: $divergent),
                new ProgramOptions(
                    useAltScreen: false,
                    catchInterrupts: false,
                    hideCursor: false,
                    framerate: 1000.0,
                    input: $input,
                    output: $output,
                    loop: $loop,
                ),
            );
        };

        return $factory;
    }

    private function stubHeader(): CassetteHeader
    {
        return new CassetteHeader(
            version: 1,
            createdAt: '2026-05-08T12:00:00Z',
            cols: 80,
            rows: 24,
            runtime: 'sugarcraft/candy-vcr@dev',
        );
    }
}

/**
 * Test Model: counts Msgs, quits after `quitAfter`, renders either
 * "tick: <count>" or (when `divergent`) "DIVERGED: <count>" so the
 * Player's negative test can detect the byte mismatch.
 */
final class TickModel implements Model
{
    public int $count = 0;

    public function __construct(
        public readonly int $quitAfter = 4,
        public readonly bool $divergent = false,
    ) {
    }

    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        $next = clone $this;
        $next->count = $this->count + 1;
        $cmd = $next->count >= $this->quitAfter ? Cmd::quit() : null;
        return [$next, $cmd];
    }

    public function view(): string
    {
        return ($this->divergent ? 'DIVERGED: ' : 'tick: ') . $this->count;
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}
