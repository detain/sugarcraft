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
 * message changed the history. So the few calls that block — by design, like
 * a transcript save or a session load, or because nobody moved them off the
 * loop yet — run through {@see during()}, which keeps how long each kind held
 * it since the warning last looked ({@see takeAll()}).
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

    /** The git snapshot of the project's files taken with a checkpoint. */
    public const WORKSPACE_SNAPSHOT = 'workspace_snapshot';

    /** The symbol-level repo map captured for a session's prompts. */
    public const SYMBOL_MAP = 'symbol_map';

    /** The project's file list behind `@`. */
    public const MENTION_INDEX = 'mention_index';

    /** A checkpoint row written to the session store. */
    public const CHECKPOINT_SAVE = 'checkpoint_save';

    /** The once-a-day look for a newer release. */
    public const UPDATE_CHECK = 'update_check';

    /** A git process that none of the above accounts for. */
    public const GIT = 'git';

    /** @var (\Closure(): float)|null seconds on a monotonic clock; null for hrtime */
    private static ?\Closure $clock = null;

    /** @var array<string, float> cause → its longest single run, in seconds */
    private static array $held = [];

    /** Whether blamed work is running now. */
    private static bool $busy = false;

    private function __construct()
    {
    }

    /**
     * Run $work as $cause, keeping its duration when it is the longest run
     * of that cause since the last {@see takeAll()}. A throw still counts: the
     * loop was held all the same.
     *
     * Work blamed inside other blamed work is not recorded: the git calls of
     * a snapshot are the snapshot's time, and would be reported twice.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public static function during(string $cause, \Closure $work): mixed
    {
        if (self::$busy) {
            return $work();
        }
        self::$busy = true;
        $start = self::now();
        try {
            return $work();
        } finally {
            self::$busy = false;
            self::$held[$cause] = max(self::$held[$cause] ?? 0.0, self::now() - $start);
        }
    }

    /**
     * How long each cause held the loop since the last call, longest first,
     * and start over.
     *
     * @return array<string, float> cause → seconds
     */
    public static function takeAll(): array
    {
        $held = self::$held;
        self::$held = [];
        arsort($held);

        return $held;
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
        self::$held = [];
    }

    private static function now(): float
    {
        return self::$clock !== null ? (self::$clock)() : hrtime(true) / 1e9;
    }
}
