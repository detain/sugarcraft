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
    /** One part in this many of a run's budget is kept for them when the workflow does not say. */
    public const SHARE = 5;

    /** The most tokens that share comes to. */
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
     * How many of the $budget tokens of a run are kept for its closing stages.
     * The budget is the user's and is never passed, so what is kept is taken
     * from the other stages: `config.finalTokens`, at most half.
     */
    public static function tokensKept(Workflow $workflow, int $budget): int
    {
        return self::askAgents($workflow->stages) ? min($workflow->finalTokens ?? min(intdiv($budget, self::SHARE), self::TOKENS), intdiv($budget, 2)) : 0;
    }

    /** The same for a budget in USD, of which `finalTokens` says only whether to keep some. */
    public static function costKept(Workflow $workflow, float $budget): float
    {
        return self::askAgents($workflow->stages) && $workflow->finalTokens !== 0 ? $budget / self::SHARE : 0.0;
    }

    /**
     * Whether a closing stage among $stages asks an agent, so that it needs a budget.
     *
     * @param array<array-key, mixed> $stages
     */
    public static function askAgents(array $stages): bool
    {
        foreach (self::from($stages, 0) as $stage) {
            $steps = array_filter(is_array($stage['steps'] ?? null) ? $stage['steps'] : [$stage], is_array(...));
            if (array_diff(array_map(static fn (array $step): string => (string) ($step['type'] ?? ''), $steps), ['command']) !== []) {
                return true;
            }
        }

        return false;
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
        if (self::onlyFrom($stages, $at)) {
            return [];
        }
        $closing = self::from($stages, $at);
        unset($closing[$at]);

        return array_values(array_map(static fn (array $stage): string => (string) ($stage['name'] ?? 'unknown'), $closing));
    }

    /**
     * Whether nothing but closing stages is left from place $at on: the work
     * of the run is done then, and how it went is known.
     *
     * @param array<array-key, mixed> $stages
     */
    public static function onlyFrom(array $stages, int $at): bool
    {
        return count(self::from($stages, $at)) === count(array_filter($stages, static fn (int|string $place): bool => (int) $place >= $at, \ARRAY_FILTER_USE_KEY));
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
