<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * The names a stage and the agents in it leave their results under, as the
 * engine gives them: a task's own name, else one made of the stage's.
 */
final class StageNames
{
    private function __construct() {}

    /**
     * @param array<array-key, mixed> $stage a stage or a map step
     * @return list<string> the stage's own name first
     */
    public static function of(array $stage): array
    {
        $name = (string) ($stage['name'] ?? 'unknown');
        $names = [$name];
        if (isset($stage['from'])) {
            return $names;
        }
        foreach (['tasks', 'stages', 'reviewers'] as $list) {
            foreach (array_values(is_array($stage[$list] ?? null) ? $stage[$list] : []) as $i => $part) {
                $own = $part instanceof WorkflowTask ? $part->name : (is_array($part) && is_string($part['name'] ?? null) ? $part['name'] : null);
                $names[] = $own !== null && $own !== '' ? $own : $name . '_' . ($i + 1);
                foreach (is_array($part) && is_array($part['tasks'] ?? null) ? $part['tasks'] : [] as $task) {
                    if ($task instanceof WorkflowTask && $task->name !== null && $task->name !== '') {
                        $names[] = $task->name;
                    }
                }
            }
        }
        foreach (['task' => $name, 'verifier' => $name . '_verifier', 'judge' => null, 'fixer' => null] as $slot => $fallback) {
            if (($stage[$slot] ?? null) instanceof WorkflowTask) {
                $names[] = $stage[$slot]->name !== null && $stage[$slot]->name !== '' ? $stage[$slot]->name : $fallback;
            }
        }

        return array_values(array_unique(array_filter($names, is_string(...))));
    }
}
