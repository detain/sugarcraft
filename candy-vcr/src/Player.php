<?php

declare(strict_types=1);

namespace SugarCraft\Vcr;

use React\EventLoop\LoopInterface;
use SugarCraft\Core\InputReader;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Program;
use SugarCraft\Vcr\Assert\Assertion;
use SugarCraft\Vcr\Assert\ByteAssertion;
use SugarCraft\Vcr\Format\CassetteLoader;
use SugarCraft\Vcr\Format\CompressedJsonlFormat;
use SugarCraft\Vcr\Format\Format;
use SugarCraft\Vcr\Format\JsonlFormat;
use SugarCraft\Vcr\Format\RelativeFormat;
use SugarCraft\Vcr\Input\MouseModeTracker;
use SugarCraft\Vcr\Input\MouseReplayDecoder;
use SugarCraft\Vcr\Matcher\EventMatcher;
use SugarCraft\Vcr\Msg\Registry;
use SugarCraft\Vcr\Support\Notices;
use SugarCraft\Vcr\Support\Scalars;

/**
 * Drive a sugar-core {@see Program} through a recorded {@see Cassette},
 * then compare the program's actual output against the cassette's
 * recorded output via an {@see Assertion}.
 *
 * Usage:
 * ```php
 * $player = Player::open('session.cas');
 * $result = $player->play(
 *     fn ($input, $output, $loop) => new Program(
 *         new MyModel(),
 *         new ProgramOptions(input: $input, output: $output, loop: $loop, useAltScreen: false, catchInterrupts: false),
 *     ),
 *     assertion: new ByteAssertion(),
 * );
 * if (!$result->ok) {
 *     echo $result->diffSummary();
 *     exit(1);
 * }
 * ```
 *
 * Each `resize` event becomes a `WindowSizeMsg` sent to the program.
 * Each `input` event is converted into one or more sugar-core Msgs
 * (via {@see Registry} for `msg`-form payloads, or via
 * {@see InputReader} for `b`-form raw bytes) and sent. The `quit`
 * event triggers `program->quit()`. Recorded `output` events are
 * accumulated into the `expected` byte buffer; the `actual` byte
 * buffer is what the program writes to its output stream during
 * replay. The two are compared in aggregate via the supplied
 * assertion when replay completes.
 *
 * SugarCraft-original: x/vcr models HTTP interactions and has no Player;
 * this is the cassette-vocabulary replay loop for TUI events.
 */
final class Player
{
    public const SPEED_INSTANT = 0;
    public const SPEED_REALTIME = 1;

    /**
     * In SPEED_INSTANT mode the loop yields this many seconds between
     * dispatch batches. Without a non-zero gap, the framerate-based
     * render tick never fires — every event would be processed in the
     * same loop iteration. 5 ms is enough for a 1 kHz tickInterval to
     * produce a frame; programs with a slower framerate will still
     * eventually render.
     */
    public const INSTANT_YIELD_SECONDS = 0.005;

    /**
     * How many INSTANT events are dispatched inline per loop visit
     * (finding 054). The old shape armed one 5 ms timer per event, so an
     * INSTANT replay cost event-count x yield of pure scheduler round
     * trips — a 2000-event tape burned 10 s of pacing for zero content.
     * A batch keeps the same render-tick opportunity (one yield per
     * batch still clears a 1 kHz tickInterval fifteen times over) while
     * the replay advances in line with the work, not the timer floor.
     */
    public const INSTANT_BATCH = 64;

    /**
     * DEC mouse reporting modes observed in recorded output during the
     * current {@see play()} — tells the raw-input path which encoding
     * produced a mouse byte sequence instead of assuming SGR.
     */
    private MouseModeTracker $mouseModes;

    public function __construct(
        public readonly Cassette $cassette,
        private readonly ?float $idleTrimSeconds = null,
    ) {
    }

    public static function open(string $path): self
    {
        return new self(self::detectFormat($path)->read($path));
    }

    /**
     * Like {@see open()} but auto-detects the file kind in addition to the
     * cassette serializer: a `.tape` file (VHS DSL) is compiled to a
     * Cassette via Lexer → Parser → Compiler; a `.cas`/`.jsonl`/`.cast`/
     * `.yaml`/`.yml` file is read through the matching {@see Format}.
     *
     * Throws {@see \InvalidArgumentException} when neither sniff succeeds —
     * the CLI maps this to exit code 1.
     */
    public static function loadAny(string $path): self
    {
        return new self((new CassetteLoader())->load($path));
    }

    /**
     * Fluent setter for idle-trim threshold. When set, delays between
     * consecutive events that exceed `$seconds` are clamped to `$seconds`
     * during SPEED_REALTIME playback. Has no effect in SPEED_INSTANT mode.
     *
     * Idle-time trimming follows the asciinema v3 "idle time trimming"
     * option (docs/research/libraries/candy-vcr-research.md §4.1) —
     * x/vcr has no such knob.
     */
    public function withIdleTrim(?float $seconds): self
    {
        return new self($this->cassette, $seconds);
    }

    /**
     * Detect which format to use by examining the first event line.
     * RelativeFormat uses `dt` field; JsonlFormat uses `t` field.
     *
     * @param resource|null $noticeStream Sink for the fallback notice of
     *        {@see Notices::warn()} — null (what every shipped caller passes)
     *        writes to the process STDERR.
     */
    private static function detectFormat(string $path, mixed $noticeStream = null): Format
    {
        // The sniff below reads raw bytes; a gzipped cassette is binary
        // until decompressed, so the extension is the only honest tell.
        if (str_ends_with(strtolower($path), '.gz')) {
            return new CompressedJsonlFormat();
        }

        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new \RuntimeException("cannot open cassette {$path}");
        }

        try {
            // Skip header line
            $headerLine = fgets($fh);
            if ($headerLine === false) {
                throw new \RuntimeException('cassette is empty');
            }

            // Read first event line to detect format
            $eventLine = fgets($fh);
            if ($eventLine === false) {
                // No events, default to JsonlFormat
                return new JsonlFormat();
            }

            $data = json_decode($eventLine, true);
            if (!is_array($data)) {
                // Can't detect, default to JsonlFormat — but say so. The
                // guess used to cost the caller its whole timeline in silence:
                // a relative-timestamp cassette whose first event line had
                // been mangled was read as absolute jsonl and replayed at the
                // wrong pace with nothing naming the file (finding
                // candy-vcr-018). A blank line is not a mangled one, so only
                // real corruption earns the notice.
                if (trim($eventLine) !== '') {
                    Notices::warn(
                        'player',
                        "{$path}: first event line is not decodable JSON; defaulting to the jsonl reader",
                        $noticeStream,
                    );
                }
                return new JsonlFormat();
            }

            // RelativeFormat uses `dt` field instead of `t`
            if (array_key_exists('dt', $data)) {
                return new RelativeFormat();
            }

            return new JsonlFormat();
        } finally {
            // Keep: finally-close must never throw/moan over a body
            // exception already unwinding; the fopen above proved readable.
            @fclose($fh);
        }
    }

    /**
     * Drive `programFactory` through the cassette and assert the
     * output matches the recording.
     *
     * @param \Closure(resource, resource, LoopInterface): Program $programFactory
     *        Build a fresh Program. Receives the two pipe ends of a stream
     *        pair and the React loop the Player owns: the factory wires
     *        them into ProgramOptions as the child's stdin and stdout.
     *        Recorded inputs are NOT written to the first resource — they
     *        reach the program through Program::send(); the Player keeps
     *        its write end open (closing only at teardown) so the child's
     *        stdin never sees an EOF mid-session. The Player reads the
     *        second resource for output frames.
     * @param Assertion|null $assertion        Defaults to {@see ByteAssertion}.
     * @param int            $speed            {@see self::SPEED_INSTANT} (default) or {@see self::SPEED_REALTIME}.
     * @param Registry|null  $serializerRegistry For `input.msg`-form events. Defaults to {@see Registry::new}.
     * @param float          $timeoutSeconds   Hard cap on the loop. Default: cassette duration + 5s.
     * @param EventMatcher|null $matcher       Event matching policy. Defaults to null (no matcher-based filtering).
     * @param float|null      $idleThresholdSeconds If set in REALTIME mode, pauses longer than this (seconds) are clamped to this value for faster CI runs.
     * @param bool $useRawTimestamps  When true and an event carries `tRaw` (recorded
     *                                with `--idle-trim`), use `tRaw` for inter-event
     *                                delays so the replay matches the original cadence
     *                                rather than the compressed timeline. Has no effect
     *                                on cassettes recorded without idle-trim. Mirrors
     *                                the `--no-trim` flag of {@see ReplayCommand}.
     * @param LoopInterface|null $loop  Test seam (finding 014): schedule every
     *                                event timer on the supplied loop instead of
     *                                owning a fresh StreamSelectLoop. A fake-clock
     *                                loop makes the idle-trim clamps directly
     *                                observable (scheduled interval == clamped
     *                                delta) instead of being inferred from wall
     *                                clock elapsed time. Omit in production.
     */
    public function play(
        \Closure $programFactory,
        ?Assertion $assertion = null,
        int $speed = self::SPEED_INSTANT,
        ?Registry $serializerRegistry = null,
        ?float $timeoutSeconds = null,
        bool $skipFirstResize = true,
        ?EventMatcher $matcher = null,
        ?float $idleThresholdSeconds = null,
        bool $useRawTimestamps = false,
        ?LoopInterface $loop = null,
    ): ReplayResult {
        $assertion ??= new ByteAssertion();
        $registry = $serializerRegistry ?? Registry::new();
        $this->mouseModes = new MouseModeTracker();
        // Resolve idleThresholdSeconds: explicit parameter wins, otherwise
        // fall back to the fluent withIdleTrim() setting.
        $idleThreshold = $idleThresholdSeconds ?? $this->idleTrimSeconds;

        $sockets = \SugarCraft\Vcr\Support\SocketPair::open();
        if ($sockets === false) {
            throw new \RuntimeException('stream_socket_pair() failed');
        }
        [$inputRead, $inputWrite] = $sockets;

        // The descriptors built below live inside a try/finally.
        // $output is declared before the try so finally sees it even when
        // fopen() itself is the throwing call.
        $output = null;
        try {
            $output = fopen('php://memory', 'w+b');
            if ($output === false) {
                throw new \RuntimeException('fopen(php://memory) failed');
            }

            // The seam: honour an injected loop (fake-clock tests), else own
            // a fresh StreamSelectLoop exactly as before (finding 014).
            $loop ??= new \React\EventLoop\StreamSelectLoop();
            $program = ($programFactory)($inputRead, $output, $loop);

            // 'undecoded' counts Input events that reached no message at the
            // program (envelope refused by the registry, or a payload with
            // neither form the Player can consume). It is a subset of
            // 'input', never a fifth event kind. 'undecodedAt' names the
            // 1-based event ordinals and reasons so a caller's stderr can
            // point at the offending tape lines (finding 035) — the loop
            // never dies on a bad envelope.
            $tally = ['input' => 0, 'resize' => 0, 'output' => 0, 'quit' => 0, 'undecoded' => 0];
            /** @var list<string> $undecodedAt */
            $undecodedAt = [];
            $expectedOutput = '';
            $programQuitCleanly = false;
            // Track whether the first resize has been seen (and possibly
            // skipped). The replay program emits its own startup
            // WindowSizeMsg from its tty.size() lookup, so the cassette's
            // first resize would be a duplicate that throws the model's
            // msg count off by one.
            $firstResizeSkipped = !$skipFirstResize;

            $events = $this->cassette->events;
            $eventCount = count($events);
            $i = 0;
            $step = function () use (
                &$step,
                &$i,
                $events,
                $eventCount,
                $program,
                $registry,
                $loop,
                $speed,
                $idleThreshold,
                $useRawTimestamps,
                &$tally,
                &$undecodedAt,
                &$expectedOutput,
                &$programQuitCleanly,
                &$firstResizeSkipped,
            ): void {
                if ($i >= $eventCount) {
                    return;
                }

                if ($speed !== self::SPEED_REALTIME) {
                    // Inline fast path (finding 054): dispatch a batch of
                    // INSTANT events within this callback and arm a single
                    // yield per batch — the old per-event 5 ms timer made
                    // replay cost scale with the timer floor instead of
                    // the work. Realtime keeps one delta timer per event.
                    $batchEnd = min($eventCount, $i + self::INSTANT_BATCH);
                    $batchStart = $i;
                    $batchSentMsg = false;
                    do {
                        if (
                            $events[$i]->kind === EventKind::Quit
                            && $i > $batchStart
                            && $batchSentMsg
                        ) {
                            // VCR-S27 follow-up: dispatching Quit stops the
                            // loop, and a final frame render armed on the
                            // program's frame timer dies with it. When this
                            // batch already sent a Msg, yield once (the same
                            // inter-event budget pre-batching code had) so
                            // pending renders flush before teardown. A batch
                            // whose only program-visible work is Quit itself
                            // has nothing to flush and runs straight through.
                            $loop->addTimer(self::INSTANT_YIELD_SECONDS, $step);
                            return;
                        }
                        if ($events[$i]->kind === EventKind::Input || $events[$i]->kind === EventKind::Resize) {
                            $batchSentMsg = true;
                        }
                        $this->dispatchInline(
                            $events[$i],
                            $program,
                            $registry,
                            $i + 1,
                            $tally,
                            $undecodedAt,
                            $expectedOutput,
                            $programQuitCleanly,
                            $firstResizeSkipped,
                        );
                        $i++;
                    } while ($i < $batchEnd);
                    if ($i >= $eventCount) {
                        return;
                    }
                    $loop->addTimer(self::INSTANT_YIELD_SECONDS, $step);
                    return;
                }

                $event = $events[$i];
                $i++;
                ($this->dispatchEvent(
                    $event,
                    $program,
                    $registry,
                    $i,
                    $tally,
                    $undecodedAt,
                    $expectedOutput,
                    $programQuitCleanly,
                    $firstResizeSkipped,
                ))();

                if ($i >= $eventCount) {
                    return;
                }
                // Schedule the next step: REALTIME uses the recorded delta
                // between consecutive event timestamps, clamped to >= 0.
                // If idleThreshold is set, long pauses are clamped to that
                // value for faster CI.
                $thisT = self::eventTimestamp($events[$i], $useRawTimestamps);
                $prevT = self::eventTimestamp($event, $useRawTimestamps);
                $delta = max(0.0, $thisT - $prevT);
                if ($idleThreshold !== null && $delta > $idleThreshold) {
                    $delta = $idleThreshold;
                }
                $loop->addTimer($delta, $step);
            };

            // Kick off the first event. For REALTIME mode honour its
            // recorded `t`; for INSTANT mode start immediately.
            $firstDelay = ($speed === self::SPEED_REALTIME && $eventCount > 0)
                ? max(0.0, self::eventTimestamp($events[0], $useRawTimestamps))
                : 0.0;
            if ($eventCount > 0) {
                $loop->addTimer($firstDelay, $step);
            }

            // Safety net: stop the loop if the program never quits.
            $cap = $timeoutSeconds ?? max(5.0, $this->cassette->duration() + 5.0);
            $loop->addTimer($cap, static fn () => $loop->stop());

            $program->run();

            // Snapshot what the program actually wrote.
            $actualEnd = ftell($output);
            rewind($output);
            $actualOutput = $actualEnd > 0 ? (string) stream_get_contents($output) : '';

            $verdict = $assertion->compare($expectedOutput, $actualOutput);

            return new ReplayResult(
                ok: $verdict['ok'] && $programQuitCleanly,
                diff: $verdict['ok']
                    ? ($programQuitCleanly ? '' : 'program did not exit on cassette quit event')
                    : $verdict['diff'],
                eventCount: $tally['input'] + $tally['resize'] + $tally['output'] + $tally['quit'],
                inputCount: $tally['input'],
                resizeCount: $tally['resize'],
                outputCount: $tally['output'],
                quitCount: $tally['quit'],
                programQuitCleanly: $programQuitCleanly,
                undecodedInputCount: $tally['undecoded'],
                undecodedInputAt: $undecodedAt,
            );
        } finally {
            // Keep: ephemeral pipe teardown after their contents were
            // fully drained into $actualOutput — a close failure here cannot
            // change the verdict, and a warning would corrupt CLI stderr.
            // Teardown moved out of the straight-line tail into
            // finally — a throw at the factory door, inside run(), or in any
            // dispatched timer now still releases the socket pair and the
            // memory buffer; pre-fix each failed replay leaked two fds plus a
            // stream, unbounded across a batch.
            // finally also runs on the throw paths, where $output may still
            // be false (fopen door) — guard on the resource shape itself.
            if (is_resource($output)) {
                @fclose($output);
            }
            @fclose($inputRead);
            @fclose($inputWrite);
        }
    }

    /**
     * Return the wall-clock timestamp to honour for `$event`. With
     * `$useRaw === true` and a `tRaw` payload key present, the raw
     * (uncompressed) timestamp wins — that's the recorder's original
     * time before `--idle-trim` compressed it. Otherwise return `t`,
     * which is the timeline the cassette stores by default.
     */
    private static function eventTimestamp(Event $event, bool $useRaw): float
    {
        if ($useRaw && isset($event->payload['tRaw']) && \is_numeric($event->payload['tRaw'])) {
            return (float) $event->payload['tRaw'];
        }
        return $event->t;
    }

    /**
     * Inline INSTANT dispatch: run this event's closure without going
     * through a timer arm, sharing dispatchEvent's tally/expected wiring.
     *
     * @param array{input:int,resize:int,output:int,quit:int,undecoded:int} $tally
     * @param list<string> $undecodedAt
     */
    private function dispatchInline(
        Event $event,
        Program $program,
        Registry $registry,
        int $ordinal,
        array &$tally,
        array &$undecodedAt,
        string &$expectedOutput,
        bool &$programQuitCleanly,
        bool &$firstResizeSkipped,
    ): void {
        ($this->dispatchEvent(
            $event,
            $program,
            $registry,
            $ordinal,
            $tally,
            $undecodedAt,
            $expectedOutput,
            $programQuitCleanly,
            $firstResizeSkipped,
        ))();
    }

    /**
     * Build the closure that runs when the loop fires this event's
     * scheduled timer. Tally counters and `expectedOutput` are passed
     * by reference so the closure mutates the outer aggregate state.
     * `$ordinal` is the event's 1-based position — the number a refusal
     * note is tagged with so stderr can name the tape line.
     *
     * @param array{input:int,resize:int,output:int,quit:int,undecoded:int} $tally
     * @param list<string> $undecodedAt
     */
    private function dispatchEvent(
        Event $event,
        Program $program,
        Registry $registry,
        int $ordinal,
        array &$tally,
        array &$undecodedAt,
        string &$expectedOutput,
        bool &$programQuitCleanly,
        bool &$firstResizeSkipped,
    ): \Closure {
        return function () use ($event, $program, $registry, $ordinal, &$tally, &$undecodedAt, &$expectedOutput, &$programQuitCleanly, &$firstResizeSkipped): void {
            switch ($event->kind) {
                case EventKind::Resize:
                    $tally['resize']++;
                    if (!$firstResizeSkipped) {
                        // First resize is the cassette-recorded startup
                        // size; the replay program emits its own
                        // startup WindowSizeMsg, so dispatching this
                        // would duplicate it and throw msg counts off.
                        $firstResizeSkipped = true;
                        break;
                    }
                    $cols = Scalars::int($event->payload['cols'] ?? 0, 'Player resize cols');
                    $rows = Scalars::int($event->payload['rows'] ?? 0, 'Player resize rows');
                    if ($cols > 0 && $rows > 0) {
                        $program->send(new WindowSizeMsg($cols, $rows));
                    }
                    break;

                case EventKind::Input:
                    $tally['input']++;
                    /** @var array<string, mixed>|null $envelope — a JSON-object envelope is string-keyed by construction. */
                    $envelope = $event->payload['msg'] ?? null;
                    if (is_array($envelope)) {
                        try {
                            $msg = $registry->decode($envelope);
                            $reason = $msg === null ? 'no registered serializer claims the envelope' : null;
                        } catch (\UnexpectedValueException $e) {
                            // A claimed envelope with an unbuildable field
                            // (finding 035): count the refusal and keep the
                            // timer alive — Registry::decode has normalised
                            // the raw \ValueError/\InvalidArgumentException
                            // families into this one named exception.
                            $msg = null;
                            $reason = $e->getMessage();
                        }
                        if ($msg !== null) {
                            $program->send($msg);
                        } else {
                            $tally['undecoded']++;
                            $undecodedAt[] = "event on line {$ordinal}: {$reason}";
                        }
                    } elseif (isset($event->payload['b']) && is_string($event->payload['b'])) {
                        // Raw-byte input (un-enveloped form): re-parse via a fresh
                        // InputReader and send the resulting Msgs directly.
                        // Bypassing the program's stream watcher avoids the
                        // async race between fwrite + fread + parse.
                        // Mouse bytes carry no encoding marker in X10/1005/1015
                        // form, so try the mode-explicit decoder first; SGR and
                        // all other sequences keep using InputReader unchanged.
                        $mouse = MouseReplayDecoder::decode($event->payload['b'], $this->mouseModes);
                        if ($mouse !== null) {
                            $program->send($mouse);
                            break;
                        }
                        $reader = new InputReader();
                        $parsed = $reader->parse($event->payload['b']);
                        foreach ($parsed as $msg) {
                            $program->send($msg);
                        }
                        if ($parsed === []) {
                            $tally['undecoded']++;
                            $undecodedAt[] = "event on line {$ordinal}: raw bytes parsed to no message";
                        }
                    } else {
                        $tally['undecoded']++;
                        $undecodedAt[] = "event on line {$ordinal}: payload carries neither an envelope nor a byte string";
                    }
                    break;

                case EventKind::Output:
                    $tally['output']++;
                    $outputBytes = Scalars::string($event->payload['b'] ?? '', 'Player output bytes');
                    $this->mouseModes->observe($outputBytes);
                    $expectedOutput .= $outputBytes;
                    break;

                case EventKind::Quit:
                    $tally['quit']++;
                    $programQuitCleanly = true;
                    $program->quit();
                    break;

                case EventKind::Snapshot:
                    // Screenshots are render-side only — nothing to send to the program
                    break;

                case EventKind::Hide:
                case EventKind::Show:
                    // Hide/Show control cursor rasterization in GIF output — nothing to send to the program
                    break;
            }
        };
    }
}
