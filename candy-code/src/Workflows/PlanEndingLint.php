<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * What the lint says about how a run ends: a stage that asks how the run went
 * without being one that runs however it went, and settings for such stages in
 * a plan that has none.
 */
final class PlanEndingLint
{
    private function __construct() {}

    /**
     * @param ?int $budget the tokens the call allows the run
     * @return list<array{severity: string, stage: string, message: string}>
     */
    public static function findings(Workflow $workflow, ?int $budget = null): array
    {
        $findings = [];
        $say = static function (string $stage, string $message) use (&$findings): void {
            $findings[] = ['severity' => 'warning', 'stage' => $stage, 'message' => $message];
        };
        $stages = array_values(array_filter($workflow->stages, is_array(...)));
        $owned = \in_array('run', array_merge(...array_map(self::names(...), $stages), ...[[]]), true);
        foreach ($owned ? [] : $stages as $at => $stage) {
            $name = (string) ($stage['name'] ?? 'unknown');
            $asks = self::conditions($stage);
            foreach ($asks as $leaf) {
                if (!RunTokens::isRunToken('run.' . ltrim((string) ($leaf['pointer'] ?? ''), '/'))) {
                    $say($name, 'a condition on "run" asks how the run went, and it does not say what to look at, so it is never met. Write pointer: /status beside it.');
                } elseif (($leaf['pointer'] ?? '') === '/status' && ($leaf['op'] ?? '') === 'equals' && !\in_array($leaf['value'] ?? null, ClosingStages::ENDINGS, true)) {
                    $say($name, 'a condition waits for a run that is "' . (string) ($leaf['value'] ?? '') . '", which none is: in a stage with `always: true` it is ' . implode(', ', ClosingStages::ENDINGS) . '.');
                }
            }
            $asksForStatus = RunTokens::reads([$stage], 'status') || \in_array('/status', array_column($asks, 'pointer'), true);
            if ($asksForStatus && ClosingStages::isOne($stage) && !ClosingStages::onlyFrom($stages, $at)) {
                $ordinary = array_filter($stages, static fn (array $other): bool => !ClosingStages::isOne($other));
                $say($name, 'this stage asks how the run went, and in a run that goes well that is not known here: the status is "running" while other stages follow, and it is not run again after them. Write it after the last of them, "' . ($ordinary[array_key_last($ordinary)]['name'] ?? 'unknown') . '".');
            }
            if (!ClosingStages::isOne($stage) && $asksForStatus) {
                $say($name, 'this stage asks for the status of the run, which is "running" whenever it gets to run. To have it run however the run ends, and be told how, write always: true on it.');
            }
        }
        $budget = min($workflow->maxTokens ?? \PHP_INT_MAX, $budget ?? \PHP_INT_MAX);
        if ($workflow->finalTokens !== null && !ClosingStages::askAgents($stages)) {
            $say('workflow', 'config.finalTokens keeps part of the budget for the agents of stages with `always: true`, and this plan has no such ' . (ClosingStages::from($stages, 0) === [] ? 'stage' : 'agent') . ', so it does nothing. Delete it, or write always: true on the stage it is meant for.');
        } elseif ($workflow->finalTokens !== null && $budget < \PHP_INT_MAX && $workflow->finalTokens > intdiv($budget, 2)) {
            $say('workflow', sprintf('config.finalTokens is more than half of the %d tokens this run may spend, and more than half is not kept for the closing stages.', $budget) . ' Write finalTokens: ' . intdiv($budget, 2) . ', or less.');
        }

        return $findings;
    }

    /** @return list<string> the names of $stage and of the steps in it */
    private static function names(array $stage): array
    {
        return array_merge(StageNames::of($stage), ...array_map(StageNames::of(...), array_filter(\is_array($stage['steps'] ?? null) ? $stage['steps'] : [], is_array(...))));
    }

    /** @return list<array<array-key, mixed>> the parts of $node's conditions that look at the run */
    private static function conditions(mixed $node): array
    {
        if (!\is_array($node)) {
            return [];
        }
        if (isset($node['op'], $node['stage'])) {
            return $node['stage'] === 'run' ? [$node] : [];
        }

        return array_merge(...array_values(array_map(self::conditions(...), $node)), ...[[]]);
    }
}
