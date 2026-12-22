<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * What makes two declarations of a map stage select the same items: its name
 * and its `from:`. A resume trusts a recorded item ledger only when this
 * matches.
 *
 * What the stage does WITH the items is left out, so editing it to rescue a
 * failed run (a looser `minSuccess`, a wider `chunk`, a raised `max`) keeps
 * the finished items. Each step is checked against its own declaration, and
 * each item against its own value, so a changed list costs only the items that
 * changed.
 *
 * Older versions hashed the whole declaration minus its steps. Their ledgers
 * are translated on resume ({@see adoptPlan()}, {@see adopt()}).
 */
final class FanOutIdentity
{
    /** `from:` keys that say how many items run at once, how many are admitted, and what becomes of their rows. */
    private const NOT_SELECTING = ['chunk', 'max', 'settle'];

    private function __construct() {}

    /** @param array<array-key, mixed> $stage */
    public static function of(array $stage): string
    {
        $from = \is_array($stage['from'] ?? null) ? $stage['from'] : [];

        return self::hash(['name' => $stage['name'] ?? null, 'from' => array_diff_key($from, array_flip(self::NOT_SELECTING))]);
    }

    /**
     * A ledger an older version wrote for $stage as it is declared now, under
     * the present identity; any other ledger unchanged.
     *
     * @param ?array<string, mixed> $ledger
     * @param array<array-key, mixed> $stage
     * @return ?array<string, mixed>
     */
    public static function adopt(?array $ledger, array $stage): ?array
    {
        if ($ledger !== null && \is_string($ledger['hash'] ?? null) && $ledger['hash'] !== '' && $ledger['hash'] === self::older($stage)) {
            $ledger['hash'] = self::of($stage);
        }

        return $ledger;
    }

    /**
     * {@see adopt()} against the plan the ledger was written under, so an older
     * run keeps its items even when it is resumed with an edited plan.
     *
     * @param ?array<string, mixed> $ledger
     * @param \Closure(): Workflow $plan reads that plan; asked only when there is a ledger
     * @return ?array<string, mixed>
     */
    public static function adoptPlan(?array $ledger, \Closure $plan): ?array
    {
        if ($ledger === null) {
            return null;
        }
        try {
            $stage = array_values($plan()->stages)[(int) ($ledger['stageIndex'] ?? -1)] ?? null;
        } catch (\Throwable) {
            // A plan this version no longer parses: the ledger stands as it is.
            return $ledger;
        }

        return \is_array($stage) ? self::adopt($ledger, $stage) : $ledger;
    }

    /** @param array<array-key, mixed> $stage */
    private static function older(array $stage): string
    {
        unset($stage['steps'], $stage['announce'], $stage['cache']);

        return self::hash($stage);
    }

    private static function hash(mixed $value): string
    {
        try {
            return hash('sha256', json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            return '';
        }
    }
}
