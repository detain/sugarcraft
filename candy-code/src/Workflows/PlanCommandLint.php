<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookDispatcher;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\ReadOnlyCommands;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Permissions\ShellWords;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\PathJail;

/**
 * Whether this session's permission gate will let a plan's commands run, and
 * whether they start at all ({@see CommandStart}).
 *
 * A command stage puts no question to anybody: a line the gate would ask about
 * is refused, and by then the stages before it have been paid for. The line of
 * a command without `{{tokens}}` is known from the plan, so its refusal is too.
 *
 * An error is a stage that is sure to be refused before anything has run: the
 * line is known, no `when:` can skip it, no hook of the session's own could
 * rewrite the call, and the refusal rests on the words of the line and on
 * rules, mode and lists, which the run does not change. A line that only reads
 * is judged by the files it names as well, and those are what earlier stages
 * change: it is an error only for the stage the run starts with. A command
 * that will not start always warns: its program may be there by then.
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
     * @param bool $now whether that stage starts at once, with the files as they are
     * @param bool $reached whether the run is sure to come to $workflow
     * @param bool $written whether something before it may have left files behind
     * @return list<array{severity: string, stage: string, message: string}>
     */
    public function findings(Workflow $workflow, int $from = 0, bool $now = true, bool $reached = true, bool $written = false): array
    {
        $findings = [];
        foreach (array_values($workflow->stages) as $i => $stage) {
            if ($i >= $from && is_array($stage)) {
                $this->walk($stage, (string) ($stage['name'] ?? 'unknown'), (string) ($stage['name'] ?? ''), $reached && !is_array($stage['when'] ?? null), $written, $now && $i === $from, $findings);
            }
            $written = $written || PlanDataLint::mayWrite($stage);
        }

        return $findings;
    }

    /**
     * The findings on the commands of the workflows that $workflow includes, at
     * any depth, each at the stage of $workflow that leads there; the message
     * names the stage it is in, its file, and those that include it. An include that cannot be loaded, that
     * comes round to itself or lies too deep is the linter's to report.
     *
     * @param callable(string): ?Workflow $resolver
     * @param int $from the first stage to judge, and in $inside the same one level down each
     * @param list<int> $inside
     * @param bool $now whether that stage starts at once, with the files as they are
     * @param ?\Closure(string): ?string $fileOf the file of a workflow
     * @param list<string> $chain the workflows around $workflow
     * @param ?string $around the file of $workflow and those that include it, null for the plan itself
     * @return list<array{severity: string, stage: string, message: string}>
     */
    public function includedFindings(Workflow $workflow, callable $resolver, int $from = 0, array $inside = [], bool $now = true, ?\Closure $fileOf = null, bool $reached = true, bool $written = false, array $chain = [], ?string $around = null): array
    {
        $chain[] = $workflow->name;
        $findings = [];
        foreach (array_values($workflow->stages) as $i => $stage) {
            $name = is_array($stage) ? $stage['uses'] ?? null : null;
            if ($i < $from || !is_string($name) || in_array($name, $chain, true) || count($chain) >= WorkflowEngine::MAX_USES_DEPTH) {
                $written = $written || PlanDataLint::mayWrite($stage);
                continue;
            }
            try {
                $inner = $resolver($name);
            } catch (WorkflowLoadException|WorkflowNotFoundException) {
                $inner = null;
            }
            if ($inner !== null) {
                $first = $i === $from;
                $comes = $reached && !is_array($stage['when'] ?? null);
                $label = (string) ($stage['name'] ?? 'unknown');
                $lint = new self($this->gate, $this->hooks, $this->root, $this->limits?->inside($inner, is_array($stage['with'] ?? null) ? $stage['with'] : [], $label));
                $start = $first ? $inside[0] ?? 0 : 0;
                $file = $this->shown($fileOf === null ? null : $fileOf($name)) ?? "workflow \"{$name}\"";
                $file .= $around === null ? '' : ", included by stage \"{$label}\" of {$around}";
                foreach ($lint->findings($inner, $start, $now && $first, $comes, $written) as $finding) {
                    $findings[] = ['severity' => $finding['severity'], 'stage' => $label, 'message' => "in stage \"{$finding['stage']}\" of {$file}: {$finding['message']}"];
                }
                foreach ($lint->includedFindings($inner, $resolver, $start, $first ? array_slice($inside, 1) : [], $now && $first, $fileOf, $comes, $written, $chain, $file) as $finding) {
                    $findings[] = ['stage' => $label] + $finding;
                }
            }
            $written = $written || PlanDataLint::mayWrite($stage);
        }

        return $findings;
    }

    /** $file as somebody in the project would write it. */
    private function shown(?string $file): ?string
    {
        $root = $this->root === null ? '' : rtrim($this->root, '/') . '/';

        return $file !== null && $root !== '' && str_starts_with($file, $root) ? substr($file, \strlen($root)) : $file;
    }

    /**
     * The first command stage of $workflow that is sure to be refused.
     *
     * @return array{0: string, 1: string}|null its name and why
     */
    public function firstRefusal(Workflow $workflow, int $from = 0, bool $now = true): ?array
    {
        foreach ($this->findings($workflow, $from, $now) as $finding) {
            if ($finding['severity'] === 'error') {
                return [$finding['stage'], "Stage '{$finding['stage']}': {$finding['message']} Nothing was dispatched."];
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param string $stage the top-level stage $node is or belongs to
     * @param bool $written whether a stage or step before $node may have left files behind
     * @param bool $now whether $node starts with the files as they are
     * @param list<array{severity: string, stage: string, message: string}> $findings
     */
    private function walk(array $node, string $label, string $stage, bool $reached, bool $written, bool $now, array &$findings): void
    {
        if (($node['type'] ?? null) === 'command') {
            $finding = $this->judge($node, $stage, $label === $stage ? null : (string) ($node['name'] ?? ''), $reached, $written, $now);
            if ($finding !== null) {
                $findings[] = ['severity' => $finding[0], 'stage' => $label, 'message' => $finding[1]];
            }

            return;
        }
        foreach (is_array($node['steps'] ?? null) ? $node['steps'] : [] as $step) {
            if (is_array($step)) {
                $this->walk($step, $label . '/' . ($step['name'] ?? 'step'), $stage, false, $written, false, $findings);
                $written = $written || PlanDataLint::mayWrite($step);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $command
     * @param ?string $step its name when it is a step of $stage
     * @return array{0: string, 1: string}|null
     */
    private function judge(array $command, string $stage, ?string $step, bool $reached, bool $written, bool $now): ?array
    {
        $start = CommandStart::problem($command, $this->root, $written && !$now);
        $line = CommandStageRunner::literalLine($command, $this->root);
        $filled = $line === null;
        // Any one word stands for what the tokens become: a rule that
        // allows it with this one is a rule on the words around them. Only
        // the path of a capture is judged by what it is.
        $plain = static fn (mixed $part): mixed => is_string($part) ? RunTokens::sample($part) : $part;
        if ($filled) {
            $line = CommandStageRunner::literalLine([
                'command' => array_map($plain, is_array($command['command'] ?? null) ? $command['command'] : []),
                'cwd' => $plain($command['cwd'] ?? null),
            ]);
        }
        $cwd = is_string($command['cwd'] ?? null) ? $command['cwd'] : null;
        $argv = array_values(array_map('strval', is_array($command['command'] ?? null) ? $command['command'] : []));
        // First, as when it runs: what the author may not run, no rule allows.
        $limits = $this->limits?->bind($argv, $stage, $cwd, $this->root, step: $step) === true ? $this->limits : null;
        $held = fn (string $line): ?string => $limits?->refusalOfCommand($line, $this->root);
        $why = (string) $line === '' ? null : $held($line);
        $once = 'cd ./. && ' . CommandStageRunner::commandLine(array_map($plain, $argv)); // as in a directory that is there
        $open = $why !== null && !$now && $this->dependsOnFiles((string) $line, $cwd, $limits?->patterns() ?? [], static fn (string $part): bool => $held($part) === null);
        // A directory that is not there yet is all that is in the way of the
        // author's lists: the gate has its say then.
        if ($why !== null && !($open && $this->runsOnceMade($cwd, $held($once) === null))) {
            return [
                $reached && !$filled && !$open ? 'error' : 'warning',
                "command \"{$line}\" {$why}" . ($open ? ', with the files as they are now' : '')
                    . ($limits?->saved() === true
                        ? '. The value is only data after a script file inside the project, so the user can put the command into one: [sh, ./the-script.sh, "{{value}}"]. Not behind an option or a word that has the script run it, such as -c, --run or exec, and not after a program that was installed.'
                        : '. A plan written in the call is held to the lists of the agent that writes it: use a command those allow, or have the user save the plan as a workflow and run that.'),
            ];
        }
        $policy = (string) $line === '' ? null : $this->policyRefusal((string) $line);
        if ($policy !== null) {
            // What such a line reads can still be another file by then.
            $sure = $reached && !$filled && ($now || !ReadOnlyCommands::planAllows((string) $line)) && $this->hooks?->hasForeignHookFor(Bash::NAME) !== true;

            return [$sure ? 'error' : 'warning', $policy . ($filled ? CommandStageRunner::commandLine($argv) : $line) . '. It names a file that decides what a later session may do or runs, a command stage cannot ask, and no permission rule answers that question. Leave the path out of the command, or give the step to an agent with Bash, which can ask.'];
        }
        $verdict = $line === null ? null : $this->verdict($line);
        if ($verdict === null || $line === '') {
            return $start === null ? null : ['warning', $start];
        }

        $open = !$now && !$this->ruledOut($line) && $this->dependsOnFiles($line, $cwd, array_map(static fn (PermissionRule $rule): string => $rule->pattern, $this->gate?->rules() ?? []), fn (string $part): bool => $this->verdict($part) === null);
        if ($open && $this->runsOnceMade($cwd, $this->verdict($once) === null)) {
            return $start === null ? null : ['warning', $start];
        }
        $shown = $filled ? CommandStageRunner::commandLine($argv) : $line;
        $severity = $reached && !$filled && !$open && $this->hooks?->hasForeignHookFor(Bash::NAME) !== true ? 'error' : 'warning';
        $refused = $filled
            ? "the permission gate would refuse this command ({$verdict->value}), judged without the values its tokens get at run time: {$shown}."
            : "command refused by the permission gate ({$verdict->value})" . ($open ? ' with the files as they are now' : '') . ": {$shown}.";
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

        return [$severity, "{$refused} A command stage cannot ask. To let it run, add this to \"permissionRules\" in " . (LaunchContext::configPathOverride() ?? '~/.candy-code/config.json') . ", which a session reads when it starts: "
            . json_encode(['pattern' => $rule, 'action' => 'allow'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '.'
            . (str_starts_with($rule, 'Bash(cd ') ? ' With "cwd" the gate reads `cd ./<dir> && <command>`, so a rule for the command alone does not match.' : '')];
    }

    /**
     * Whether the refusal of $line rests on files, so that a stage before it
     * could turn it: every part of the line is allowed or only reads, and
     * reading is allowed as such. A link that `cwd:` follows also decides
     * which `cd` a rule has to name.
     *
     * @param list<string> $patterns the rules that could allow the line
     * @param \Closure(string): bool $allows
     */
    private function dependsOnFiles(string $line, ?string $cwd, array $patterns, \Closure $allows): bool
    {
        if ($cwd !== null && preg_grep('/\(\s*(?:cd\b|\*)/', $patterns) !== []) {
            return true;
        }
        if (!$allows('pwd') && !$allows('ls')) {
            return false;
        }
        $parsed = ShellWords::parse($line);
        $reads = false;
        foreach ($parsed->complete ? $parsed->sources : [$line] as $part) {
            if (ReadOnlyCommands::planAllows($part)) {
                $reads = true;
            } elseif (!$allows($part)) {
                return false;
            }
        }

        return $reads;
    }

    /** Whether a rule of the gate's, and not its mode, keeps $line from running. */
    private function ruledOut(string $line): bool
    {
        $rules = new PermissionGate(PermissionMode::BypassPermissions, $this->gate?->rules() ?? [], new SafetyClassifier());

        return $rules->foresee(new ToolCall(Bash::NAME, ['command' => $line]), $this->root ?? (getcwd() ?: null)) !== PermissionDecision::Allow;
    }

    /** Whether all that is in the way of a command is a directory that is not there yet; $elsewhere: it may run in one that is. */
    private function runsOnceMade(?string $cwd, bool $elsewhere): bool
    {
        return $elsewhere && $cwd !== null && $this->root !== null && !str_contains($cwd, '{{')
            && PathJail::resolveDir($this->root, $cwd) === null && PathJail::resolveForCreate($this->root, $cwd) !== null;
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

    /** The refusal of $line by the guard of the policy files, up to where the line follows, or null. */
    private function policyRefusal(string $line): ?string
    {
        $verdict = $this->hooks?->foreseePolicyQuestion(CommandStageRunner::callOf($line, $this->root));
        // As when it runs: the bypass mode has answered every question.
        if ($verdict === null || ($verdict->isAsk() && $this->hooks?->permissionGate()?->mode()->isBypass() === true)) {
            return null;
        }

        return 'command refused by the hook "' . ProtectFilesHook::NAME . '" (' . ($verdict->isAsk() ? 'ask' : 'deny') . '): ';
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
