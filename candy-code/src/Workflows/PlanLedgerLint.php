<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * A plan that hands its finished work to a program of the user's, under a
 * name the run was given: `php board.php book --run {{run}}`.
 *
 * If that program does not know the name, every agent before it was paid for
 * nothing, and a program that then exits 0 even lets the run succeed. One
 * short command at the start finds it out for free, so the plan is told to
 * have one. Said once a plan, always as a warning: what the program checks is
 * not in the plan.
 */
final class PlanLedgerLint
{
    private const SCRIPT = '/\.(?:php|sh|bash|py|js|mjs|ts|rb|pl)$/i';

    private function __construct() {}

    /** @return list<array{severity: string, stage: string, message: string}> */
    public static function findings(Workflow $workflow): array
    {
        $paid = null;
        $checked = [];
        foreach ($workflow->stages as $stage) {
            if (!\is_array($stage)) {
                continue;
            }
            $name = (string) ($stage['name'] ?? 'unknown');
            $hasAgents = false;
            foreach (self::commands($stage, $hasAgents) as $argv) {
                $script = array_values(preg_grep(self::SCRIPT, $argv) ?: [])[0] ?? null;
                $tokens = preg_grep('/^\{\{(?!prevResult|item\b|input\b)' . PlanTokenLint::NAME . '\}\}$/', $argv) ?: [];
                if ($script === null || $tokens === [] || isset($checked[$script])) {
                    continue;
                }
                if ($paid === null) {
                    $checked[$script] = true;
                    continue;
                }
                $at = array_key_first($tokens);
                $flag = $at > 0 && str_starts_with($argv[$at - 1], '-') ? [$argv[$at - 1]] : [];
                $check = json_encode(
                    ['name' => 'check', 'type' => 'command', 'command' => [...\array_slice($argv, 0, (int) array_search($script, $argv, true) + 1), '<check>', ...$flag, $tokens[$at]]],
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
                );

                return [[
                    'severity' => 'warning',
                    'stage' => $name,
                    'message' => basename($script) . " is told of {$tokens[$at]} only here, when the agents since \"{$paid}\" are paid for. If it does not know that value, their work is lost. "
                        . "Before \"{$paid}\" write `- {$check}`, where <check> is the call of it that exits non-zero for a value it does not know. "
                        . 'Let it exit non-zero here too when it took nothing: a command that exits 0 counts as done.',
                ]];
            }
            $paid ??= $hasAgents ? $name : null;
        }

        return [];
    }

    /**
     * The commands $node runs, and those it orders an agent to run.
     *
     * @return list<list<string>>
     */
    private static function commands(mixed $node, bool &$hasAgents): array
    {
        if ($node instanceof WorkflowTask) {
            $hasAgents = true;

            return array_map(
                // A blank the agent is to fill in is a word like any other here.
                static fn (int|string $order): array => CommandStart::argv((string) preg_replace('/<[\w -]+>/', 'blank', (string) $order)),
                array_keys(PlanPromptLint::orders($node)),
            );
        }
        if (!\is_array($node)) {
            return [];
        }
        $commands = ($node['type'] ?? null) === 'command' && \is_array($node['command'] ?? null) ? [array_values(array_map('strval', $node['command']))] : [];
        foreach ($node as $child) {
            $commands = [...$commands, ...self::commands($child, $hasAgents)];
        }

        return $commands;
    }
}
