<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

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
 * The status bar reads it while painting and never arms a timer of its own:
 * the warning is current as of the frame that shows it, and clears at the next
 * frame the loop paints anyway. A frame scheduled only to show or clear the
 * warning would itself be the cost it reports.
 *
 * "The next frame the loop paints" is not enough on its own once the App skips
 * view() for inert messages: an idle session keeps repainting the memoized
 * frame, warning included. So the App notes the warning's state each time it
 * renders ({@see markPainted()}), and lets an inert message repaint while that
 * noted state differs from what the probe reports now ({@see paintedIsStale()}).
 * That costs one frame per on/off change, never a frame per tick.
 */
final class LoopHealth
{
    /** The line above which a frame or the loop counts as slow, in seconds. */
    public const WARN_SECONDS = 0.25;

    /** @var (\Closure(): array{frame: float, lag: float})|null */
    private static ?\Closure $probe = null;

    /** Whether the probe reported a slow loop when the App last rendered. */
    private static bool $paintedSlow = false;

    private function __construct()
    {
    }

    /**
     * Read the loop through $probe from now on; null detaches it.
     *
     * @param (\Closure(): array{frame: float, lag: float})|null $probe the last
     *        frame's duration and the last timer's lateness, in seconds
     */
    public static function attach(?\Closure $probe): void
    {
        self::$probe = $probe;
        // A new probe is a new loop; nothing it measures has been painted yet.
        self::$paintedSlow = false;
    }

    /**
     * The probe that reads $program's frame duration and loop lag, or null
     * when the sugar-core it runs on predates either reader.
     *
     * WHY NOT CALL THEM DIRECTLY. A launch whose vendored sugar-core is older
     * than this source (a run copy whose sibling vendors were not refreshed)
     * died at startup with "Call to undefined method Program::lastLoopLag()".
     * The probe is a diagnostic; a missing reader means "not measured", never
     * a launch that cannot start.
     *
     * @return (\Closure(): array{frame: float, lag: float})|null
     */
    public static function probeOf(object $program): ?\Closure
    {
        if (!method_exists($program, 'lastFrameDuration') || !method_exists($program, 'lastLoopLag')) {
            return null;
        }

        return static fn (): array => ['frame' => (float) $program->lastFrameDuration(), 'lag' => (float) $program->lastLoopLag()];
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

        return ['frame' => max(0.0, $sample['frame']), 'lag' => max(0.0, $sample['lag'])];
    }

    /**
     * The worse of the two figures when it is above {@see WARN_SECONDS},
     * else null: what the status bar warns with.
     */
    public static function slowSeconds(): ?float
    {
        $sample = self::sample();
        if ($sample === null) {
            return null;
        }

        $worst = max($sample['frame'], $sample['lag']);

        return $worst > self::WARN_SECONDS ? $worst : null;
    }

    /**
     * Note the warning's on/off state as of the frame being rendered now.
     *
     * Records what the probe reports, not whether the bar had room for the
     * segment: a warning dropped by a narrow row would otherwise read as
     * stale on every inert tick and repaint each one.
     */
    public static function markPainted(): void
    {
        self::$paintedSlow = self::slowSeconds() !== null;
    }

    /**
     * Whether the warning's on/off state now differs from the one last
     * noted by {@see markPainted()}: the screen shows a warning the loop has
     * recovered from, or misses one it now needs.
     */
    public static function paintedIsStale(): bool
    {
        return (self::slowSeconds() !== null) !== self::$paintedSlow;
    }
}
