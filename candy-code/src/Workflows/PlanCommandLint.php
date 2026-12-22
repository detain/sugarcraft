<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Hooks\HookDispatcher;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * Whether this session's permission gate will let a plan's commands run.
 *
 * A command stage puts no question to anybody: a line the gate would ask about
 * is refused, and by then the stages before it have been paid for. The line of
 * a command without `{{tokens}}` is known from the plan, so its refusal is too.
 *
 * An error is a stage that is sure to be refused. A step that may not be
 * reached, a line that is filled in at run time and a session whose own hooks
 * could still rewrite the call warn.
 */
final class PlanCommandLint
{
    public function __construct(
        private readonly ?PermissionGate $gate,
        private readonly ?HookDispatcher $hooks = null,
        private readonly ?string $root = null,
    ) {}

    /**
     * @param int $from the first stage to judge; those before it have run
     * @return list<array{severity: string, stage: string, message: string}>
     */
    public function findings(Workflow $workflow, int $from = 0): array
    {
        $findings = [];
        foreach (array_slice($workflow->stages, $from) as $stage) {
            if (is_array($stage)) {
                $this->walk($stage, (string) ($stage['name'] ?? 'unknown'), !is_array($stage['when'] ?? null), $findings);
            }
        }

        return $findings;
    }

    /**
     * The first command stage of $workflow that is sure to be refused.
     *
     * @return array{0: string, 1: string}|null its name and why
     */
    public function firstRefusal(Workflow $workflow, int $from = 0): ?array
    {
        foreach ($this->findings($workflow, $from) as $finding) {
            if ($finding['severity'] === 'error') {
                return [$finding['stage'], "Stage '{$finding['stage']}': {$finding['message']} Nothing was dispatched."];
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<array{severity: string, stage: string, message: string}> $findings
     */
    private function walk(array $node, string $label, bool $reached, array &$findings): void
    {
        if (($node['type'] ?? null) === 'command') {
            $finding = $this->judge($node, $reached);
            if ($finding !== null) {
                $findings[] = ['severity' => $finding[0], 'stage' => $label, 'message' => $finding[1]];
            }

            return;
        }
        foreach (is_array($node['steps'] ?? null) ? $node['steps'] : [] as $step) {
            if (is_array($step)) {
                $this->walk($step, $label . '/' . ($step['name'] ?? 'step'), false, $findings);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $command
     * @return array{0: string, 1: string}|null
     */
    private function judge(array $command, bool $reached): ?array
    {
        $line = CommandStageRunner::literalLine($command, $this->root);
        $filled = $line === null;
        if ($filled) {
            // Any one word stands for what the tokens become: a rule that
            // allows it with this one is a rule on the words around them.
            $plain = static fn (mixed $part): mixed => is_string($part) ? preg_replace('/\{\{[^{}]*\}\}/', 'x', $part) : $part;
            $line = CommandStageRunner::literalLine([
                'command' => array_map($plain, is_array($command['command'] ?? null) ? $command['command'] : []),
                'cwd' => $plain($command['cwd'] ?? null),
            ]);
        }
        $verdict = $line === null ? null : $this->verdict($line);
        if ($verdict === null || $line === '') {
            return null;
        }

        $argv = array_map('strval', is_array($command['command'] ?? null) ? $command['command'] : []);
        $moved = str_starts_with((string) $line, 'cd ');
        $shown = $filled ? CommandStageRunner::commandLine($argv) : $line;
        $rule = $filled ? ($moved ? substr($line, 0, strpos($line, ' && ') + 4) : '') . CommandStageRunner::commandLine(array_slice($argv, 0, 1)) . ' *' : $line;
        $severity = $reached && !$filled && $this->hooks?->hasForeignHookFor(Bash::NAME) !== true ? 'error' : 'warning';
        $refused = $filled
            ? "the permission gate would refuse this command ({$verdict->value}), judged without the values its tokens get at run time: {$shown}."
            : "command refused by the permission gate ({$verdict->value}): {$shown}.";
        $fix = $verdict === PermissionDecision::Deny
            ? ' Use a command this session\'s permissions allow, or change the rule or mode that denies it.'
            : ' A command stage cannot ask. To let it run, add this to "permissions" in the settings: '
                . json_encode(['pattern' => "Bash({$rule})", 'action' => 'allow'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '.';

        return [$severity, $refused . $fix . ($moved
            ? ' With "cwd" the gate reads `cd ./<dir> && <command>`, so a rule for the command alone does not match.'
            : '')];
    }

    /** What the gates would refuse $line with, or null when they let it run or cannot say yet. */
    private function verdict(string $line): ?PermissionDecision
    {
        $call = new ToolCall(Bash::NAME, ['command' => $line]);
        foreach ([$this->gate, $this->hooks?->permissionGate()] as $gate) {
            $verdict = $gate?->foresee($call, $this->root ?? (getcwd() ?: null));
            // Bypass answers its own questions; a hook's it may not.
            if ($verdict === PermissionDecision::Deny || ($verdict === PermissionDecision::Ask && $gate?->mode()->isBypass() !== true)) {
                return $verdict;
            }
        }

        return null;
    }
}
