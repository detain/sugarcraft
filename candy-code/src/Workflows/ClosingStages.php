<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * The stages with `always: true`: they run where they stand in a run that goes
 * well, and when it ends early (a stage failed, the user cancelled, the budget
 * was spent) those still to come run before the run gives its result.
 *
 * They change nothing about how the run ended, and nothing they do is kept as
 * finished work of it: a resume takes up the stages that are missing and comes
 * to them again in its own time.
 */
final class ClosingStages
{
    /** What `config.finalTokens` is when the workflow does not say. */
    public const TOKENS = 100_000;

    /** Dispatches a closing stage has left when `config.maxAgents` is used up. */
    public const AGENTS = 10;

    /** Seconds all closing stages together may take after a cancel: whoever cancelled is waiting. */
    public const SECONDS_AFTER_CANCEL = 300;

    /** What a closing stage can be told about the run. */
    public const ENDINGS = ['completed', 'failed', 'cancelled', 'paused'];

    private function __construct() {}

    /**
     * The closing stages from place $from on, under the places they have.
     *
     * @param array<array-key, mixed> $stages
     * @return array<int, array<array-key, mixed>>
     */
    public static function from(array $stages, int $from): array
    {
        return array_filter(
            $stages,
            static fn (mixed $stage, int|string $at): bool => is_array($stage) && self::isOne($stage) && (int) $at >= $from,
            \ARRAY_FILTER_USE_BOTH,
        );
    }

    /** @param array<array-key, mixed> $stage */
    public static function isOne(array $stage): bool
    {
        return ($stage['always'] ?? false) === true;
    }

    /**
     * The names of the closing stages a run would still come to when it is
     * cancelled in the stage at place $at: none once only closing stages are
     * left, since that cancel is meant for them.
     *
     * @param array<array-key, mixed> $stages
     * @return list<string>
     */
    public static function afterCancel(array $stages, int $at): array
    {
        $left = array_filter($stages, static fn (int|string $place): bool => (int) $place >= $at, \ARRAY_FILTER_USE_KEY);
        $closing = self::from($stages, $at);
        if (count($left) === count($closing)) {
            return [];
        }
        unset($closing[$at]);

        return array_values(array_map(static fn (array $stage): string => (string) ($stage['name'] ?? 'unknown'), $closing));
    }

    /**
     * What `{{run.error}}` says of a run that ended as $ended.
     *
     * @param list<StageResult> $rows
     */
    public static function error(array $rows, WorkflowStatus $ended): string
    {
        $said = [];
        foreach ($rows as $row) {
            if ($row->isFailure() || $row->tolerated) {
                $said[] = ($row->tolerated ? 'optional stage ' : 'stage ') . "'{$row->stageName}': " . ($row->error ?? $row->status->value);
            }
        }

        return $said === [] && $ended === WorkflowStatus::Cancelled ? 'the run was cancelled' : implode("\n", $said);
    }
}
