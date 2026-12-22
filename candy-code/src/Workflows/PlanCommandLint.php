<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Hooks\HookDispatcher;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * Whether this session's permission gate will let a plan's commands run, and
 * whether they start at all ({@see CommandStart}).
 *
 * A command stage puts no question to anybody: a line the gate would ask about
 * is refused, and by then the stages before it have been paid for. The line of
 * a command without `{{tokens}}` is known from the plan, so its refusal is too.
 *
 * An error is a stage that is sure to be refused. A step that may not be
 * reached, a line that is filled in at run time and a session whose own hooks
 * could still rewrite the call warn. So does a command that will not start: its
 * program may be there by the time the run gets to it.
 */
final class PlanCommandLint
{
    public function __construct(
        private readonly ?PermissionGate $gate,
        private readonly ?HookDispatcher $hooks = null,
        private readonly ?string $root = null,
        private readonly ?CallPlanLimits $limits = null,
    ) {}

    /**
     * @param int $from the first stage to judge; those before it have run
     * @return list<array{severity: string, stage: string, message: string}>
     */
    public function findings(Workflow $workflow, int $from = 0): array
    {
        $findings = [];
        $written = false;
        foreach (array_values($workflow->stages) as $i => $stage) {
            if ($i >= $from && is_array($stage)) {
                $this->walk($stage, (string) ($stage['name'] ?? 'unknown'), !is_array($stage['when'] ?? null), $written, $findings);
            }
            $written = $written || PlanDataLint::mayWrite($stage);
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
     * @param bool $written whether a stage or step before $node may have left files behind
     * @param list<array{severity: string, stage: string, message: string}> $findings
     */
    private function walk(array $node, string $label, bool $reached, bool $written, array &$findings): void
    {
        if (($node['type'] ?? null) === 'command') {
            $finding = $this->judge($node, $reached, $written);
            if ($finding !== null) {
                $findings[] = ['severity' => $finding[0], 'stage' => $label, 'message' => $finding[1]];
            }

            return;
        }
        foreach (is_array($node['steps'] ?? null) ? $node['steps'] : [] as $step) {
            if (is_array($step)) {
                $this->walk($step, $label . '/' . ($step['name'] ?? 'step'), false, $written, $findings);
                $written = $written || PlanDataLint::mayWrite($step);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $command
     * @return array{0: string, 1: string}|null
     */
    private function judge(array $command, bool $reached, bool $written): ?array
    {
        $start = CommandStart::problem($command, $this->root, $written);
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
        // First, as when it runs: what the author may not run, no rule allows.
        $held = (string) $line === '' ? null : $this->limits?->refusalOfCommand($line, $this->root);
        if ($held !== null) {
            return [
                $reached && !$filled ? 'error' : 'warning',
                "command \"{$line}\" {$held}. A plan written in the call is held to the lists of the agent that writes it: use a command those allow, or have the user save the plan as a workflow and run that.",
            ];
        }
        $verdict = $line === null ? null : $this->verdict($line);
        if ($verdict === null || $line === '') {
            return $start === null ? null : ['warning', $start];
        }

        $argv = array_values(array_map('strval', is_array($command['command'] ?? null) ? $command['command'] : []));
        $cwd = is_string($command['cwd'] ?? null) ? $command['cwd'] : null;
        $shown = $filled ? CommandStageRunner::commandLine($argv) : $line;
        $severity = $reached && !$filled && $this->hooks?->hasForeignHookFor(Bash::NAME) !== true ? 'error' : 'warning';
        $refused = $filled
            ? "the permission gate would refuse this command ({$verdict->value}), judged without the values its tokens get at run time: {$shown}."
            : "command refused by the permission gate ({$verdict->value}): {$shown}.";
        if ($start !== null) {
            // A rule for a line that does not do what it says helps nobody.
            return [$severity, "{$refused} And {$start}"];
        }
        if ($verdict === PermissionDecision::Deny) {
            return [$severity, $refused . ' Use a command this session\'s permissions allow, or change the rule or mode that denies it.'];
        }

        $rule = $filled ? CommandRule::template($argv, $cwd, $this->root) : CommandRule::line($line);
        if ($rule === null || !$this->allowedBy($rule, $line)) {
            return [$severity, "{$refused} A command stage cannot ask, and " . ($filled
                ? 'no permission rule lets it run without letting every other command run too, since the program or its code is filled in at run time. Name the program or the script in the plan, before the first token.'
                : 'no permission rule matches this line. Put it in a script file and run that.')];
        }

        return [$severity, "{$refused} A command stage cannot ask. To let it run, add this to \"permissionRules\" in ~/.candy-code/config.json, which a session reads when it starts: "
            . json_encode(['pattern' => $rule, 'action' => 'allow'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '.'
            . (str_starts_with($rule, 'Bash(cd ') ? ' With "cwd" the gate reads `cd ./<dir> && <command>`, so a rule for the command alone does not match.' : '')];
    }

    /** Whether $line runs once $rule is among the user's own: a rule that asks, or a finding of a safety check, may outrank it. */
    private function allowedBy(string $rule, string $line): bool
    {
        if ($this->gate === null) {
            return true;
        }
        $with = new PermissionGate($this->gate->mode(), [new PermissionRule($rule, PermissionAction::Allow), ...$this->gate->rules()], new SafetyClassifier());

        return $with->foresee(new ToolCall(Bash::NAME, ['command' => $line]), $this->root ?? (getcwd() ?: null)) === PermissionDecision::Allow;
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
