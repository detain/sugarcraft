<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\Log;

/**
 * How the terminal UI's event loop is keeping up: the duration of the last
 * frame and how late the last frame timer fired, read from the running
 * sugar-core Program ({@see \SugarCraft\Core\Program::lastFrameDuration()},
 * {@see \SugarCraft\Core\Program::lastLoopLag()}).
 *
 * Process-wide because there is one terminal loop per process and the models
 * never hold their Program: the launcher that builds the Program attaches a
 * probe that reads it ({@see attach()}), and `/doctor` and the status bar read
 * through here. A process with no terminal loop (serve, a headless host, a
 * test) has no probe, and every reader then says "not measured" rather than
 * reporting a zero it never measured.
 *
 * WHAT IT WARNS ON. Each frame the App renders is one sample ({@see
 * markPainted()}): the worse of the last frame's duration and the loop's
 * lateness, and what caused it. The warning is on while the slowness is
 * SUSTAINED — {@see SUSTAIN_COUNT} slow samples inside
 * {@see SUSTAIN_SECONDS}, or a median of the last {@see WINDOW} samples over
 * {@see WARN_SECONDS} while frames keep arriving — and for
 * {@see SPIKE_HOLD_SECONDS} after a single frame over {@see SPIKE_SECONDS}.
 * One ordinary slow frame (a first save, a resize) no longer flashes it.
 * Both figures still count: a save that holds update() delays the keystroke
 * as surely as a slow view does, so the warning names which it was
 * ({@see cause()}) rather than reporting renders only.
 *
 * The status bar reads it while painting and never arms a timer of its own:
 * a frame scheduled only to show or clear the warning would itself be the
 * cost it reports. "The next frame the loop paints" is not enough on its own
 * once the App skips view() for inert messages: an idle session keeps
 * repainting the memoized frame, warning included. So the App notes the
 * warning's state each time it renders ({@see markPainted()}), and lets an
 * inert message repaint while that noted state differs from what holds now
 * ({@see paintedIsStale()}). That costs one frame per change, never a frame
 * per tick.
 *
 * Slow frames are also logged ({@see attach()}'s `$log`), at most one line
 * per {@see LOG_EVERY_SECONDS}, so a stall can be investigated after the
 * fact; the screen is gone by then.
 */
final class LoopHealth
{
    /** The line above which a frame or the loop counts as slow, in seconds. */
    public const WARN_SECONDS = 0.25;

    /** A single frame this slow warns on its own, in seconds. */
    public const SPIKE_SECONDS = 1.0;

    /** How long a lone spike keeps the warning up, in seconds. */
    public const SPIKE_HOLD_SECONDS = 3.0;

    /** Samples the median is taken over. */
    public const WINDOW = 8;

    /** Slow samples inside {@see SUSTAIN_SECONDS} that make the warning sustained. */
    public const SUSTAIN_COUNT = 3;

    /** The window {@see SUSTAIN_COUNT} counts in, and how long a sustained warning outlives its last sample. */
    public const SUSTAIN_SECONDS = 5.0;

    /** The least time between two log lines, in seconds. */
    public const LOG_EVERY_SECONDS = 60.0;

    /** The frame took the time: its view() and its paint. */
    public const CAUSE_RENDER = 'render';

    /** The frame took the time writing to the terminal, not building it. */
    public const CAUSE_PAINT = 'paint';

    /** The background-run poll held the loop. */
    public const CAUSE_BACKGROUND_POLL = 'background_poll';

    /** Something held the loop that nothing names. */
    public const CAUSE_BUSY = 'busy';

    /** Prefix of a cause naming the message whose update() held the loop. */
    public const CAUSE_UPDATE = 'update:';

    /** Prefix of a cause naming the class whose Cmd held the loop. */
    public const CAUSE_COMMAND = 'command:';

    /** @var (\Closure(): array<string, mixed>)|null */
    private static ?\Closure $probe = null;

    /** @var (\Closure(): float)|null seconds on a monotonic clock; null for hrtime */
    private static ?\Closure $clock = null;

    /** @var (\Closure(string): void)|null where slow frames are logged; null logs nothing */
    private static ?\Closure $log = null;

    /**
     * The newest samples, oldest first, at most {@see WINDOW}.
     *
     * @var list<array{seconds: float, cause: string, at: float}>
     */
    private static array $samples = [];

    /** @var array{seconds: float, cause: string, at: float}|null the newest slow sample */
    private static ?array $lastSlow = null;

    /**
     * Which frame the last sample read — the probe's frame count, or with
     * none its figures — so one frame is never two samples.
     */
    private static ?string $lastFrame = null;

    /** @var array{on: bool, cause: ?string} the warning as of the frame the App last rendered */
    private static array $painted = ['on' => false, 'cause' => null];

    /** @var array{count: int, worst: float, cause: string}|null slow samples the log has not reported yet */
    private static ?array $unlogged = null;

    private static ?float $loggedAt = null;

    private function __construct()
    {
    }

    /**
     * Read the loop through $probe from now on; null detaches it.
     *
     * @param (\Closure(): array<string, mixed>)|null $probe the last frame's
     *        duration (`frame`) and the last timer's lateness (`lag`), in
     *        seconds; optionally `view`, `frames` and `work` ({@see probeOf()})
     * @param bool $log write slow frames to the process log (the launchers'
     *        choice: a test that attaches a probe logs nothing)
     */
    public static function attach(?\Closure $probe, bool $log = false): void
    {
        self::$probe = $probe;
        self::$log = $log ? static function (string $line): void {
            Log::sub(Log::LOOP_HEALTH, $line);
        } : null;
        // A new probe is a new loop; nothing it measures has been seen yet.
        self::$samples = [];
        self::$lastSlow = null;
        self::$lastFrame = null;
        self::$painted = ['on' => false, 'cause' => null];
        self::$unlogged = null;
        self::$loggedAt = null;
        LoopBlame::take();
    }

    /**
     * The probe that reads $program's frame duration and loop lag — and,
     * when its sugar-core has them, the frame's view() share, its frame
     * count and the work that last held the loop — or null when the
     * sugar-core it runs on predates either of the first two readers.
     *
     * WHY NOT CALL THEM DIRECTLY. A launch whose vendored sugar-core is older
     * than this source (a run copy whose sibling vendors were not refreshed)
     * died at startup with "Call to undefined method Program::lastLoopLag()".
     * The probe is a diagnostic; a missing reader means "not measured", never
     * a launch that cannot start.
     *
     * @return (\Closure(): array<string, mixed>)|null
     */
    public static function probeOf(object $program): ?\Closure
    {
        if (!method_exists($program, 'lastFrameDuration') || !method_exists($program, 'lastLoopLag')) {
            return null;
        }
        $view = method_exists($program, 'lastViewDuration');
        $frames = method_exists($program, 'renderedFrames');
        $work = method_exists($program, 'lastBlockingWork');

        return static function () use ($program, $view, $frames, $work): array {
            $reading = ['frame' => (float) $program->lastFrameDuration(), 'lag' => (float) $program->lastLoopLag()];
            if ($view) {
                $reading['view'] = (float) $program->lastViewDuration();
            }
            if ($frames) {
                $reading['frames'] = (int) $program->renderedFrames();
            }
            if ($work) {
                $reading['work'] = $program->lastBlockingWork();
            }

            return $reading;
        };
    }

    /**
     * The last frame's duration and the loop lag, in seconds, or null when no
     * terminal loop runs in this process.
     *
     * @return array{frame: float, lag: float}|null
     */
    public static function sample(): ?array
    {
        if (self::$probe === null) {
            return null;
        }

        $sample = (self::$probe)();

        return ['frame' => max(0.0, (float) ($sample['frame'] ?? 0.0)), 'lag' => max(0.0, (float) ($sample['lag'] ?? 0.0))];
    }

    /**
     * Take the probe's reading as one more sample: the figures of the last
     * frame the loop finished. The same frame is never sampled twice: a
     * probe that counts frames is told apart by its count, and one that does
     * not (an older sugar-core) by its figures, which a new frame or a new
     * timer moves — sampled at every call, an inert message after one slow
     * frame counted that frame again, and one frame read as a sustained
     * stall. Figures cannot tell two frames apart that came out exactly the
     * same, so on an older sugar-core such a pair is one sample and a run of
     * them warns later than it would; that build only ever undercounts. {@see
     * markPainted()} and {@see paintedIsStale()} call this; nothing else
     * needs to.
     */
    public static function observe(?int $sessionRows = null): void
    {
        if (self::$probe === null) {
            return;
        }
        $reading = (self::$probe)();
        $frame = max(0.0, (float) ($reading['frame'] ?? 0.0));
        $lag = max(0.0, (float) ($reading['lag'] ?? 0.0));
        $seen = isset($reading['frames'])
            ? 'n' . (int) $reading['frames']
            : sprintf('f%.17g|%.17g|%.17g', $frame, $lag, (float) ($reading['view'] ?? -1.0));
        if ($seen === self::$lastFrame) {
            return;
        }
        self::$lastFrame = $seen;

        $blamed = LoopBlame::take();
        $seconds = max($frame, $lag);
        $sample = [
            'seconds' => $seconds,
            'cause' => self::causeOf($frame, $lag, $reading['view'] ?? null, $reading['work'] ?? null, $blamed),
            'at' => self::now(),
        ];
        self::$samples[] = $sample;
        if (\count(self::$samples) > self::WINDOW) {
            array_shift(self::$samples);
        }
        if ($seconds > self::WARN_SECONDS) {
            self::$lastSlow = $sample;
            self::logSlow($sample, $sessionRows);
        }
    }

    /**
     * The warning the status bar shows now — how slow, and what caused it —
     * or null while the loop keeps up (see the class doc for when that is).
     *
     * @return array{seconds: float, cause: string}|null
     */
    public static function warning(): ?array
    {
        if (self::$probe === null || self::$samples === []) {
            return null;
        }
        $now = self::now();
        $slowCount = \count(array_filter(
            self::$samples,
            static fn (array $sample): bool => $sample['seconds'] > self::WARN_SECONDS && $now - $sample['at'] <= self::SUSTAIN_SECONDS,
        ));
        // The median catches slowness too spread out to bunch up inside
        // the window, over a full window only (two slow frames of three are
        // not a pattern yet), and only while frames are still arriving: a
        // session that went quiet after a slow patch stops warning without
        // a frame to say so.
        $sustained = $slowCount >= self::SUSTAIN_COUNT
            || (\count(self::$samples) === self::WINDOW
                && $now - self::$samples[self::WINDOW - 1]['at'] <= self::SUSTAIN_SECONDS
                && self::median(array_column(self::$samples, 'seconds')) > self::WARN_SECONDS);
        $slow = self::$lastSlow;
        if ($sustained && $slow !== null) {
            return ['seconds' => $slow['seconds'], 'cause' => $slow['cause']];
        }
        if ($slow !== null && $slow['seconds'] > self::SPIKE_SECONDS && $now - $slow['at'] <= self::SPIKE_HOLD_SECONDS) {
            return ['seconds' => $slow['seconds'], 'cause' => $slow['cause']];
        }

        return null;
    }

    /** {@see warning()}'s figure in seconds, or null while there is no warning. */
    public static function slowSeconds(): ?float
    {
        return self::warning()['seconds'] ?? null;
    }

    /**
     * The newest slow sample — over {@see WARN_SECONDS}, whether or not it
     * warned — for `/doctor`, which reports the last stall and its cause.
     *
     * @return array{seconds: float, cause: string, ago: float}|null
     */
    public static function lastSlow(): ?array
    {
        $slow = self::$lastSlow;

        return $slow === null ? null : ['seconds' => $slow['seconds'], 'cause' => $slow['cause'], 'ago' => max(0.0, self::now() - $slow['at'])];
    }

    /** $cause ({@see CAUSE_RENDER} and the rest) in the user's words. */
    public static function describe(string $cause): string
    {
        if (str_starts_with($cause, self::CAUSE_UPDATE)) {
            $name = substr($cause, \strlen(self::CAUSE_UPDATE));

            return $name === '' ? Lang::t('tui.loop_cause.update_unnamed') : Lang::t('tui.loop_cause.update', ['name' => $name]);
        }
        if (str_starts_with($cause, self::CAUSE_COMMAND)) {
            $name = substr($cause, \strlen(self::CAUSE_COMMAND));

            return $name === '' ? Lang::t('tui.loop_cause.command_unnamed') : Lang::t('tui.loop_cause.command', ['name' => $name]);
        }

        return match ($cause) {
            self::CAUSE_RENDER => Lang::t('tui.loop_cause.render'),
            self::CAUSE_PAINT => Lang::t('tui.loop_cause.paint'),
            self::CAUSE_BACKGROUND_POLL => Lang::t('tui.loop_cause.background_poll'),
            LoopBlame::TRANSCRIPT_SAVE => Lang::t('tui.loop_cause.transcript_save'),
            LoopBlame::SESSION_OPEN => Lang::t('tui.loop_cause.session_open'),
            default => Lang::t('tui.loop_cause.busy'),
        };
    }

    /**
     * Take this frame's sample ({@see observe()}) and note the warning's
     * state as of the frame being rendered now.
     *
     * Records what holds, not whether the bar had room for the segment: a
     * warning dropped by a narrow row would otherwise read as stale on every
     * inert tick and repaint each one.
     *
     * @param int|null $sessionRows the session's size, for the log line
     */
    public static function markPainted(?int $sessionRows = null): void
    {
        self::observe($sessionRows);
        self::$painted = self::state();
    }

    /**
     * Whether the warning now differs from the one last noted by
     * {@see markPainted()} — on or off, or what it names: the screen shows a
     * warning the loop has recovered from, misses one it now needs, or
     * blames the wrong work. A changed figure alone is not a change. Takes
     * the newest frame's sample first ({@see observe()}).
     */
    public static function paintedIsStale(): bool
    {
        // A frame that finished after the last render is a sample the
        // warning has not seen yet: an idle session that just had its one
        // slow frame learns of it here, not at a next frame that may never
        // come.
        self::observe();

        return self::state() !== self::$painted;
    }

    /**
     * Test seam: read sample times off $clock (seconds) instead of the real
     * one, or back off it with null. Tests only.
     *
     * @param (\Closure(): float)|null $clock
     */
    public static function useClockForTesting(?\Closure $clock): void
    {
        self::$clock = $clock;
    }

    /**
     * Test seam: send log lines to $sink instead of the process log, or stop
     * logging with null. Tests only.
     *
     * @param (\Closure(string): void)|null $sink
     */
    public static function useLogForTesting(?\Closure $sink): void
    {
        self::$log = $sink;
    }

    /** @return array{on: bool, cause: ?string} */
    private static function state(): array
    {
        $warning = self::warning();

        return ['on' => $warning !== null, 'cause' => $warning['cause'] ?? null];
    }

    /**
     * What a sample's time went on. A frame at least as long as the lag is
     * the render — or the paint, when view() took under half of it. A late
     * timer is whatever held the loop for at least half the lateness: the
     * work candy-code names itself ({@see LoopBlame}), else the update() or
     * Cmd sugar-core saw run longest, else nothing in particular.
     *
     * @param mixed                                       $work   the probe's `work`
     * @param array{cause: string, seconds: float}|null $blamed
     */
    private static function causeOf(float $frame, float $lag, mixed $view, mixed $work, ?array $blamed): string
    {
        if ($frame >= $lag) {
            return \is_float($view) && $frame > 0.0 && $view < $frame / 2 ? self::CAUSE_PAINT : self::CAUSE_RENDER;
        }
        if ($blamed !== null && $blamed['seconds'] >= $lag / 2) {
            return $blamed['cause'];
        }
        if (\is_array($work) && (float) ($work['seconds'] ?? 0.0) >= $lag / 2) {
            // A label is a class's short name; anything else (an anonymous
            // class carries NUL bytes and a path) is left unnamed.
            $label = (string) ($work['label'] ?? '');
            $label = preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $label) === 1 ? $label : '';
            if (($work['kind'] ?? '') === 'update') {
                return $label === 'BackgroundTickMsg' ? self::CAUSE_BACKGROUND_POLL : self::CAUSE_UPDATE . $label;
            }
            if (($work['kind'] ?? '') === 'command') {
                return self::CAUSE_COMMAND . $label;
            }
        }

        return self::CAUSE_BUSY;
    }

    /** @param list<float> $values */
    private static function median(array $values): float
    {
        sort($values);
        $count = \count($values);
        $mid = intdiv($count, 2);

        return $count % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }

    /**
     * Count $sample toward the log, and write one line when the last was
     * {@see LOG_EVERY_SECONDS} ago or more: how many slow frames since then,
     * the worst and what caused it, and how big the session is.
     *
     * @param array{seconds: float, cause: string, at: float} $sample
     */
    private static function logSlow(array $sample, ?int $sessionRows): void
    {
        if (self::$log === null) {
            return;
        }
        $unlogged = self::$unlogged ?? ['count' => 0, 'worst' => 0.0, 'cause' => $sample['cause']];
        $unlogged['count']++;
        if ($sample['seconds'] >= $unlogged['worst']) {
            $unlogged['worst'] = $sample['seconds'];
            $unlogged['cause'] = $sample['cause'];
        }
        self::$unlogged = $unlogged;
        if (self::$loggedAt !== null && $sample['at'] - self::$loggedAt < self::LOG_EVERY_SECONDS) {
            return;
        }

        (self::$log)(sprintf(
            'slow UI: %d slow frame%s since the last report, worst %d ms (%s)%s',
            $unlogged['count'],
            $unlogged['count'] === 1 ? '' : 's',
            (int) round($unlogged['worst'] * 1000),
            $unlogged['cause'],
            $sessionRows === null ? '' : sprintf(', session of %d rows', $sessionRows),
        ));
        self::$unlogged = null;
        self::$loggedAt = $sample['at'];
    }

    private static function now(): float
    {
        return self::$clock !== null ? (self::$clock)() : hrtime(true) / 1e9;
    }
}
