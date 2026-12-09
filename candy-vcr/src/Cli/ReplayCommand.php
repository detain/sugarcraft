<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Cli;

use SugarCraft\Vcr\EventKind;
use SugarCraft\Vcr\Format\CassetteLoader;
use SugarCraft\Vcr\Lang;
use SugarCraft\Vcr\Support\Scalars;
use SugarCraft\Vterm\Mode\AltScreen;

/**
 * `candy-vcr replay <cassette> [--speed=instant|realtime|--speed instant|realtime] [--idle-trim=N|--idle-trim N]`
 *
 * Stream the cassette's recorded output bytes to stdout. With
 * `--speed=realtime` (or the space form `--speed realtime`), sleeps
 * between events so playback matches the
 * recorded cadence (useful for visual inspection and demos); when the
 * flag is absent the default is `instant` — the whole stream is flushed
 * as fast as the kernel accepts it. The header's `playbackSpeed`
 * multiplier is a RENDER-side concept (honoured by `render-tape` /
 * `render-batch` through FrameStream); live replay does not scale by it.
 *
 * `--idle-trim=N` clamps inter-event gaps longer than N seconds to N,
 * so long pauses in the recording don't produce long pauses in replay.
 * The space form `--idle-trim N` is accepted as well, like every other
 * value-taking flag on this verb — including `--speed instant`.
 * Use `--no-trim` to restore original (pre-trim) wall-clock timing.
 *
 * A realtime gap taken from the cassette's own bytes is clamped to
 * {@see self::MAX_SLEEP_SECONDS} and slept in slices, so a corrupted
 * timestamp cannot block the replay for hours and a signal lands within
 * one slice.
 *
 * The recorded stream is VERBATIM terminal bytes — it may leave the
 * screen on the alternate buffer with a hidden cursor (a vim cassette
 * does exactly that). On an interactive stdout the replay therefore
 * brackets the stream with a DEC 1049 save/restore plus cursor-show
 * and SGR-reset trailer, and SIGINT/SIGTERM/SIGHUP abort playback
 * long enough to emit that restore before exiting 128+signo. When
 * stdout is a pipe or file the byte stream is passed through with no
 * wrapper — capture stays byte-exact. Replaying a foreign cassette
 * executes its raw bytes AT your terminal (OSC-8, OSC-52 clipboard,
 * title, PUA): treat cassettes like binaries from strangers.
 *
 * No Program is involved — this just plays back what was recorded.
 * For round-trip-replay-into-a-fresh-Program use the
 * {@see \SugarCraft\Vcr\Player} class from PHP code. Envelope decoding
 * lives there: a malformed message envelope is counted into the Player's
 * undecoded tally (named 'event on line N' on the result summary) and
 * the replay runs on — it never kills the loop (finding 035).
 *
 * A finished replay reports where it got to (events streamed, output bytes,
 * virtual time) on stderr — never on stdout, because with a piped stdout the
 * byte stream IS the capture. Silence used to make an empty cassette and a
 * full replay indistinguishable, and both of those indistinguishable from a
 * failure that simply said nothing.
 */
final class ReplayCommand implements DocumentedCommand
{
    /** DEC VT: save the DEC 1049 family's screen state before replay (CSI ? 1049 s). */
    public const SCREEN_GUARD_SAVE = AltScreen::SAVE;

    /** Restore saved screen, show the cursor, reset every SGR attribute (sugar-vterm's guard bracket). */
    public const SCREEN_GUARD_RESTORE = AltScreen::RESTORE_GUARD;

    /**
     * Wall-clock belt for realtime pacing: a cassette is a data file, and
     * the parse doors (S01) only bound `t` to 24 h of virtual tape — a
     * hostile or corrupted gap must never block a replay for hours. Gaps
     * above this are clamped down to it; `--idle-trim` remains the user's
     * policy knob for legitimate long pauses.
     */
    public const MAX_SLEEP_SECONDS = 300.0;

    /**
     * Longest single blocking sleep. Signals dispatch between opcodes, so
     * a Ctrl-C mid-gap lands (at worst) one slice later instead of waiting
     * out the remainder of a multi-minute pause.
     */
    public const SLEEP_SLICE_SECONDS = 0.1;

    /** @var \Closure(resource): bool */
    private readonly \Closure $ttyProbe;

    /** @var \Closure(float): void */
    private readonly \Closure $sleeper;

    /** Prior `pcntl_async_signals` mode captured at arm, restored at disarm. */
    private ?bool $priorAsyncSignals = null;

    /**
     * @param (callable(resource): bool)|null $ttyProbe seam used by tests to
     *                                          force the interactive path
     *                                          without a controlling terminal
     * @param (callable(float): void)|null    $sleeper  seam used by tests to
     *                                          observe realtime pacing without
     *                                          paying wall clock
     */
    public function __construct(?callable $ttyProbe = null, ?callable $sleeper = null)
    {
        $this->ttyProbe = $ttyProbe !== null
            ? \Closure::fromCallable($ttyProbe)
            : static fn (mixed $stream): bool => \is_resource($stream) && \stream_isatty($stream);
        $this->sleeper = $sleeper !== null
            ? \Closure::fromCallable($sleeper)
            : static function (float $seconds): void {
                \usleep((int) round($seconds * 1_000_000));
            };
    }

    public function summary(): string
    {
        return Lang::t('summary.replay');
    }

    public function usage(): string
    {
        return Lang::t('cli.usage_label') . ' candy-vcr replay <cassette> [--speed=instant|realtime|--speed instant]
       [--idle-trim=N|--idle-trim N] [--no-trim]' . "\n"
            . '  ' . str_replace("\n", "\n  ", Lang::t('replay.help_speed')) . "\n";
    }

    public function run(array $args, $stdout, $stderr): int
    {
        $path = null;
        $speed = 'instant';
        $noTrim = false;
        $idleTrim = null;
        $argCount = count($args);
        for ($i = 0; $i < $argCount; $i++) {
            $arg = $args[$i];
            if (str_starts_with($arg, '--speed=')) {
                $speed = substr($arg, 8);
            } elseif ($arg === '--speed') {
                // VCR-S71 (finding 099): the space form must work here —
                // the class doc has always advertised space form "like
                // every other value-taking flag on this verb", and
                // --idle-trim honors that. Only the equals form being
                // accepted made `--speed realtime` an unknown-option
                // error for a flag that plainly exists.
                $next = $args[$i + 1] ?? null;
                if ($next === null || str_starts_with($next, '--')) {
                    fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => Lang::t('cli.speed_requires')]) . "\n");
                    return 2;
                }
                $i++;
                $speed = $next;
            } elseif ($arg === '--no-trim') {
                $noTrim = true;
            } elseif (str_starts_with($arg, '--idle-trim=')) {
                $trimRaw = substr($arg, 12);
                if (!is_numeric($trimRaw)) {
                    // Naming the actual fault: `abc` was silently cast to
                    // 0.0 and reported under the wrong sign (COPY-10).
                    fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => Lang::t('cli.idle_trim_number', ['value' => $trimRaw])]) . "\n");
                    return 2;
                }
                $idleTrim = (float) $trimRaw;
                if ($idleTrim <= 0.0) {
                    fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => Lang::t('cli.idle_trim_positive')]) . "\n");
                    return 2;
                }
            } elseif ($arg === '--idle-trim') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || str_starts_with($next, '--')) {
                    fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => Lang::t('cli.idle_trim_requires')]) . "\n");
                    return 2;
                }
                $i++;
                if (!is_numeric($next)) {
                    fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => Lang::t('cli.idle_trim_number', ['value' => $next])]) . "\n");
                    return 2;
                }
                $idleTrim = (float) $next;
                if ($idleTrim <= 0.0) {
                    fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => Lang::t('cli.idle_trim_positive')]) . "\n");
                    return 2;
                }
            } elseif (str_starts_with($arg, '--')) {
                fwrite($stderr, Lang::t('cli.unknown_option', ['verb' => 'replay', 'option' => $arg]) . "\n");
                return 2;
            } else {
                $path = $arg;
            }
        }

        if ($path === null) {
            fwrite($stderr, $this->usage());
            return 2;
        }
        if (!in_array($speed, ['instant', 'realtime'], true)) {
            fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => Lang::t('replay.speed_invalid')]) . "\n");
            return 2;
        }

        $loader = new CassetteLoader();
        try {
            $cassette = $loader->load($path);
        } catch (\Throwable $e) {
            fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => $e->getMessage()]) . "\n");
            return 1;
        }
        CassetteLoader::writeTapeWarnings($loader, $stderr, 'replay');

        $interrupted = 0;
        $signalsArmed = $this->armInterruptHandlers($interrupted);
        $interactive = ($this->ttyProbe)($stdout);

        try {
            if ($interactive) {
                fwrite($stdout, self::SCREEN_GUARD_SAVE);
            }

            $previousT = 0.0;
            $outputBytes = 0;
            $playedEvents = 0;
            $totalEvents = count($cassette->events);
            foreach ($cassette->events as $event) {
                if ($interrupted !== 0) {
                    break;
                }
                // Dual-timestamp replay: when --no-trim is passed
                // and the event carries `tRaw` (recorded with --idle-trim),
                // honour the uncompressed timestamp so the playback cadence
                // matches the original wallclock. Default replay (no flag)
                // uses `t` (compressed) which matches existing behaviour.
                $effectiveT = ($noTrim && isset($event->payload['tRaw']))
                    ? Scalars::float($event->payload['tRaw'], 'cassette event `tRaw`')
                    : $event->t;
                if ($speed === 'realtime') {
                    $delta = $effectiveT - $previousT;
                    // Apply idle-trim: clamp long delays to the specified threshold
                    // so playback doesn't wait for multi-second gaps that were
                    // only present in the recording environment.
                    if ($idleTrim !== null && $delta > $idleTrim) {
                        $delta = $idleTrim;
                    }
                    // File-side belt clamp (finding 031): the delta rides
                    // cassette bytes, so an absurd gap is capped at the wall
                    // clock before it can block this process — and it is
                    // sliced so a pending signal lands between pieces.
                    if ($delta > self::MAX_SLEEP_SECONDS) {
                        $delta = self::MAX_SLEEP_SECONDS;
                    }
                    if ($delta > 0) {
                        $this->interruptibleSleep($delta, $interrupted);
                    }
                }
                if ($event->kind === EventKind::Output) {
                    $bytes = Scalars::string($event->payload['b'] ?? '', 'cassette event `b`');
                    fwrite($stdout, $bytes);
                    $outputBytes += strlen($bytes);
                }
                $previousT = $effectiveT;
                $playedEvents++;
            }

            if ($interrupted !== 0) {
                fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => Lang::t('replay.interrupted', [
                    'played' => $playedEvents,
                    'total' => $totalEvents,
                    'bytes' => $outputBytes,
                ])]) . "\n");

                return 128 + $interrupted;
            }

            if ($loader->compiledTape() && $outputBytes === 0) {
                // A .tape describes KEYSTROKES; compiling it yields input
                // events and zero output bytes. Printing nothing and exiting
                // 0 was a dead success — the user wanted render-tape.
                fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => Lang::t('replay.tape_no_output', ['path' => $path])]) . "\n");
                return 1;
            }

            // A replay that printed nothing used to be indistinguishable from a
            // silent failure — an empty cassette and a full one both exited 0
            // with an empty terminal. The verdict goes to STDERR because on a
            // piped stdout the byte stream IS the capture and must stay
            // byte-exact.
            fwrite($stderr, Lang::t('cli.err', ['verb' => 'replay', 'message' => Lang::t('replay.played', [
                'played' => $playedEvents,
                'total' => $totalEvents,
                'bytes' => $outputBytes,
                'seconds' => sprintf('%.3f', $previousT),
            ])]) . "\n");

            return 0;
        } finally {
            if ($interactive) {
                // Runs on normal end, a signal break, AND an exception
                // escaping the loop — the terminal always gets its screen
                // and cursor back.
                fwrite($stdout, self::SCREEN_GUARD_RESTORE);
            }
            if ($signalsArmed) {
                $this->disarmInterruptHandlers();
            }
        }
    }

    /**
     * Install abort handlers so a Ctrl-C mid-replay still restores the
     * terminal. Returns false when ext-pcntl is unavailable (then the
     * trailer only covers the normal/exception paths, not signals).
     *
     * The process-wide `pcntl_async_signals` mode is captured here and put
     * back at disarm (finding 039): a caller embedding this command in its
     * own pcntl-driven process must not silently lose its signal-dispatch
     * contract when the replay finishes.
     */
    private function armInterruptHandlers(int &$interrupted): bool
    {
        if (!\function_exists('pcntl_async_signals') || !\defined('SIGINT')) {
            return false;
        }
        $this->priorAsyncSignals = pcntl_async_signals(true);
        $handler = static function (int $signo) use (&$interrupted): void {
            $interrupted = $signo;
        };
        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);
        pcntl_signal(SIGHUP, $handler);
        return true;
    }

    private function disarmInterruptHandlers(): void
    {
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGHUP, SIG_DFL);
        pcntl_async_signals($this->priorAsyncSignals ?? false);
        $this->priorAsyncSignals = null;
    }

    /**
     * Sleep in bounded slices, re-checking the interrupt flag between them
     * so a signal that arrived mid-gap stops pacing within one slice
     * instead of waiting out the whole delay.
     */
    private function interruptibleSleep(float $seconds, int &$interrupted): void
    {
        while ($seconds > 0.0 && $interrupted === 0) {
            $slice = min($seconds, self::SLEEP_SLICE_SECONDS);
            ($this->sleeper)($slice);
            $seconds -= $slice;
        }
    }
}
