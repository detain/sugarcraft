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
 */
final class LoopHealth
{
    /** The line above which a frame or the loop counts as slow, in seconds. */
    public const WARN_SECONDS = 0.25;

    /** @var (\Closure(): array{frame: float, lag: float})|null */
    private static ?\Closure $probe = null;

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
}
