<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

/**
 * Names the blocking work candy-code knows it does on the terminal loop, so
 * a slow-UI warning can say what held the loop instead of only that it was
 * held ({@see LoopHealth}).
 *
 * The loop runs every update() and Cmd in one thread; sugar-core's Program
 * already reports the slowest of those since the last frame, by message
 * class. That names the message, not the work: a save rides whichever
 * message changed the history. So the few calls that block by design — a
 * transcript save, a session load — run through {@see during()}, which keeps
 * the slowest one since the warning last looked ({@see take()}).
 *
 * Process-wide for the reason {@see LoopHealth} is: one terminal loop per
 * process. In a process with no terminal loop the record is simply never
 * read. Recording costs two clock reads per call.
 */
final class LoopBlame
{
    /** A transcript written to the session store. */
    public const TRANSCRIPT_SAVE = 'transcript_save';

    /** A session's transcript read back from the store (a resume, a tab, a switch). */
    public const SESSION_OPEN = 'session_open';

    /** @var (\Closure(): float)|null seconds on a monotonic clock; null for hrtime */
    private static ?\Closure $clock = null;

    /** @var array{cause: string, seconds: float}|null */
    private static ?array $slowest = null;

    private function __construct()
    {
    }

    /**
     * Run $work as $cause, keeping its duration when it is the slowest
     * blamed work since the last {@see take()}. A throw still counts: the
     * loop was held all the same.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public static function during(string $cause, \Closure $work): mixed
    {
        $start = self::now();
        try {
            return $work();
        } finally {
            $seconds = self::now() - $start;
            if ($seconds > (self::$slowest['seconds'] ?? -1.0)) {
                self::$slowest = ['cause' => $cause, 'seconds' => $seconds];
            }
        }
    }

    /**
     * The slowest blamed work since the last call, and start over.
     *
     * @return array{cause: string, seconds: float}|null
     */
    public static function take(): ?array
    {
        $slowest = self::$slowest;
        self::$slowest = null;

        return $slowest;
    }

    /**
     * Test seam: read durations off $clock (seconds) instead of the real
     * one, or back off it with null; either way the record starts empty.
     * Tests only.
     *
     * @param (\Closure(): float)|null $clock
     */
    public static function useClockForTesting(?\Closure $clock): void
    {
        self::$clock = $clock;
        self::$slowest = null;
    }

    private static function now(): float
    {
        return self::$clock !== null ? (self::$clock)() : hrtime(true) / 1e9;
    }
}
