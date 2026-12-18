<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Tools\ToolLimits;

/**
 * The operator's fallback bounds for a delegated run: its step cap and its
 * wall-clock timeout, each applied only when nothing closer to the run set
 * one.
 *
 * NEITHER HAS A DEFAULT. A sub-agent that runs out of steps or time mid-task
 * ends with no report, and a run lost that way costs its whole spend; the
 * operator would rather stop a runaway by hand than lose finished work to a
 * number nobody chose. So an agent runs uncapped and unbounded unless a
 * bound was set, and the precedence is, highest first:
 *
 *  - step cap: the Task call's `max_turns`, the preset's `maxTurns`, the
 *    workflow task's `maxTurns`, then `subagentMaxTurns`;
 *  - timeout: the Task call's `timeout`, the preset's `timeout`, the
 *    workflow task's `timeout`, the workflow stage budget, then
 *    `subagentTimeoutSeconds`.
 *
 * This class answers only the last rung. Both settings read 0 as "no bound",
 * the `subagentMaxConcurrent` idiom, so a lower tier can lift a bound an
 * upper one set. Read when each run starts, so a save applies to the next.
 */
final class AgentLimits
{
    /** The settings key of the step-cap fallback. */
    public const MAX_TURNS_SETTINGS_KEY = 'subagentMaxTurns';

    /** The settings key of the wall-clock fallback, in seconds. */
    public const TIMEOUT_SETTINGS_KEY = 'subagentTimeoutSeconds';

    private function __construct()
    {
    }

    /**
     * The `subagentMaxTurns` step cap, or null for none (unset, 0, or a value
     * the schema refuses).
     *
     * @param ?array<string, mixed> $config the already-read merged config;
     *                                      null reads it (an unreadable one
     *                                      costs the bound, never the run)
     */
    public static function maxTurns(?array $config = null): ?int
    {
        return self::positive($config, self::MAX_TURNS_SETTINGS_KEY);
    }

    /**
     * The `subagentTimeoutSeconds` wall-clock bound, or null for none.
     *
     * @param ?array<string, mixed> $config see {@see maxTurns()}
     */
    public static function timeoutSeconds(?array $config = null): ?int
    {
        return self::positive($config, self::TIMEOUT_SETTINGS_KEY);
    }

    /**
     * A preset's `maxTurns:` or `timeout:` value read strictly: a positive
     * whole number (or its digit string) is the bound, absence is none, and
     * anything else is a problem the reader reports. A cast would turn
     * `timeout: soon` into 0, which means "no bound" — the opposite of what
     * the author wrote, and invisible.
     *
     * @return array{0: ?int, 1: ?string} the bound, and why the value is not one
     */
    public static function presetBound(mixed $value): array
    {
        if ($value === null) {
            return [null, null];
        }
        if (\is_string($value) && \preg_match('/^\s*[0-9]+\s*$/', $value) === 1) {
            $value = (int) \trim($value);
        }
        if (\is_int($value) && $value > 0) {
            return [$value, null];
        }

        return [null, \sprintf(
            'is %s, not a positive whole number; omit the key for no bound',
            \is_scalar($value) ? \var_export($value, true) : \get_debug_type($value),
        )];
    }

    /** @param ?array<string, mixed> $config */
    private static function positive(?array $config, string $key): ?int
    {
        if ($config === null) {
            try {
                $config = Bootstrap::readUserConfig();
            } catch (\Throwable) {
                return null;
            }
        }

        $value = ToolLimits::honoured($config, $key);

        return \is_int($value) && $value > 0 ? $value : null;
    }
}
