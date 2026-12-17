<?php

declare(strict_types=1);

namespace SugarCraft\Code\Hooks;

/**
 * The seconds this process has spent inside the `PreToolUse` and
 * `PostToolUse` chains, as one running total.
 *
 * It exists for the per-phase timing of a delegated run
 * ({@see \SugarCraft\Code\Agents\Live\AgentPhaseClock}). The run only sees a
 * tool call as the span between its ToolStarted and ToolFinished events, and
 * both hook chains run inside that span, so a slow user hook read as a slow
 * tool. The run reads this total at each phase change and charges the growth
 * to its `hook` phase instead.
 *
 * Process-wide on purpose: a delegated run owns its process for as long as it
 * runs (a forked member, or the turn child blocked in the Task call), so the
 * growth between two reads is that run's own hook time. A total, never reset,
 * so two readers in one process cannot disturb each other.
 */
final class HookClock
{
    private static float $spent = 0.0;

    private function __construct()
    {
    }

    /**
     * Run $chain and add its wall time to the total, also when it throws.
     *
     * @template T
     * @param \Closure(): T $chain
     * @return T
     */
    public static function measure(\Closure $chain): mixed
    {
        $start = hrtime(true);
        try {
            return $chain();
        } finally {
            self::$spent += (hrtime(true) - $start) / 1e9;
        }
    }

    /** Seconds spent in the tool hook chains since this process started. */
    public static function spent(): float
    {
        return self::$spent;
    }
}
