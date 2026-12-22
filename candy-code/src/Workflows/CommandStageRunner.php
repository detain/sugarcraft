<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Async\CancellationToken;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\HeadlessPermissionPrompt;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookDispatcher;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Support\PosixShellQuote;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\WindowsShell;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Code\Tools\Sandbox\SandboxFactory;

/**
 * Runs the argv list of a `type: command` stage or map step.
 *
 * A COMMAND STAGE IS A BASH CALL THE PLAN MADE. The plan is text a model or a
 * repository wrote, so its command gets what the same command gets from the
 * Bash tool, through the same code: the session's PreToolUse chain and
 * permission gate decide whether it runs, and {@see Bash::runArgv()} contains
 * it (credential-free environment, jail, process group, kill ladder, output
 * cap). What this class adds is only the stage's side of it: nobody is there to
 * answer a question, so an ASK is a refusal, and the output becomes a row.
 *
 * WHAT THE GATE READS IS THE QUOTED COMMAND LINE. The argv never meets a shell,
 * but the gate parses its `command` argument as one. Joined by bare spaces, an
 * argument holding a quote or a `#` hid every argument after it from the rules,
 * while the child received them all.
 */
final class CommandStageRunner
{
    /**
     * Cap on a command's captured output; beyond it the rest is dropped and a
     * text row ends in a truncation marker.
     */
    public const MAX_OUTPUT_BYTES = 1_000_000;

    /** Rolling tail kept from a command's stderr for the failure sentence. */
    public const STDERR_TAIL_BYTES = 4096;

    /**
     * @param Bash $shell the session's Bash tool, whose containment the command runs under
     * @param ?PermissionGate $gate the launch's gate, or null for an ungated engine
     * @param ?HookDispatcher $hooks the session's hook chain, or null when it has none
     * @param ?string $root the session's project root: the command's working directory, unless it names one inside it
     * @param (\Closure(): void)|null $beat called once per wait, so a turn that is
     *        only waiting on this command is not taken for a stalled one
     * @param ?CallPlanLimits $limits the lists of the agent that wrote the plan, or null when nothing limits it
     */
    public function __construct(
        private readonly Bash $shell,
        private readonly ?PermissionGate $gate = null,
        private readonly ?HookDispatcher $hooks = null,
        private readonly ?string $root = null,
        private readonly string $sessionId = '',
        private readonly string $model = '',
        private readonly string $provider = '',
        private readonly ?\Closure $beat = null,
        private readonly ?CallPlanLimits $limits = null,
    ) {}

    /**
     * The Bash tool of $tools, else one built as the catalog builds it: a
     * session whose tool list leaves Bash out still has its `bashSandbox`.
     *
     * @param ?array<array-key, mixed> $tools
     */
    public static function shellFrom(?array $tools, ?string $root): Bash
    {
        foreach ($tools ?? [] as $tool) {
            if ($tool instanceof Bash) {
                return $tool;
            }
        }

        return new Bash($root, sandbox: SandboxFactory::fromSetting(Bootstrap::readUserConfig()['bashSandbox'] ?? null));
    }

    /**
     * Judge $argv, run it, and return the settled stage. The result carries one
     * agent record when a child ran and none when it was refused or never
     * started.
     *
     * A COMMAND RUNS ONCE unless $retries says otherwise. Then a command that
     * ran and failed runs again: a non-zero exit, a signal, or its own $timeout.
     * A refusal, a command that cannot start, a cancelled run and a spent
     * $budget end it at once, because the next attempt would meet the same
     * answer. The guards judge the command once: every attempt is that same
     * command.
     *
     * @param list<string> $argv already interpolated
     * @param ?float $budget seconds the command may take, null for no bound
     * @param ?int $declared the declared timeout $budget is what is left of, for the overrun sentence
     * @param ?int $timeout the command's own seconds per attempt, within $budget
     * @param ?string $cwd the directory to run in, already interpolated; null for the root
     * @param (\Closure(string, StageResult): void)|null $onRetry told why the command runs again, and the attempt that failed
     */
    public function run(string $name, array $argv, ?float $budget = null, ?int $declared = null, ?CancellationToken $cancellation = null, ?\DateTimeImmutable $startedAt = null, ?int $timeout = null, ?string $cwd = null, int $retries = 0, ?\Closure $onRetry = null): StageResult
    {
        $startedAt ??= new \DateTimeImmutable();
        $clock = hrtime(true);
        $line = self::commandLine($argv);
        $root = $this->root ?? (getcwd() ?: null);
        $directory = $root;
        if ($cwd !== null) {
            $inside = $root === null ? null : self::directoryInside($root, $cwd);
            if ($inside === null) {
                return self::failed($name, "\"cwd\" must name an existing directory inside the project root, got \"{$cwd}\"", $startedAt);
            }
            [$directory, $relative] = $inside;
            // The guards read a line as run from the root. Elsewhere the same
            // words touch other files, so the line has to say where.
            if ($relative !== '') {
                $line = self::commandLine(['cd', './' . $relative]) . ' && ' . $line;
            }
        }

        // First, and on the very line the gate reads: what the author may not
        // run, no answer of the session's guards allows.
        $refusal = $this->limits?->refusalOfCommand($line, $root);
        if ($refusal !== null) {
            return self::failed($name, "command \"{$line}\" {$refusal}", $startedAt);
        }

        $verdict = $this->judge($line);
        if ($verdict['refusal'] !== null) {
            return self::failed($name, $verdict['refusal'], $startedAt);
        }
        if ($verdict['rewritten'] !== null) {
            $argv = [WindowsShell::isWindows() ? WindowsShell::bash() : 'bash', '-c', $verdict['rewritten']];
            // The hook saw the whole line and answered with a whole line: a
            // `cd` it kept runs from the root, as the guards read it.
            $directory = $root;
        }

        if (!self::startable($argv[0] ?? '', $directory)) {
            return self::failed($name, "command could not start: {$line}", $startedAt);
        }

        for ($attempt = 1; ; $attempt++) {
            $left = $budget === null ? null : $budget - (hrtime(true) - $clock) / 1_000_000_000;
            $settled = $this->attempt($name, $argv, $line, $directory, $left, $declared ?? $budget, $timeout, $cancellation, $startedAt);
            $left = $budget === null ? null : $budget - (hrtime(true) - $clock) / 1_000_000_000;
            if ($settled->status === WorkflowStatus::Completed || $settled->agents === [] || $attempt > $retries
                || ($left !== null && $left <= 0.0) || $cancellation?->isCancelled() === true) {
                return $settled;
            }
            if ($onRetry !== null) {
                $onRetry("Command '{$name}' failed ({$settled->error}); running it again, retry {$attempt} of {$retries}", $settled);
            }
        }
    }

    /**
     * One run of a command the guards have passed. Without an agent record
     * nothing ran, and trying again would not change that.
     *
     * @param list<string> $argv
     * @param ?float $left seconds left of the stage's budget
     * @param int|float|null $declared what the overrun sentence calls that budget
     */
    private function attempt(string $name, array $argv, string $line, ?string $directory, ?float $left, int|float|null $declared, ?int $timeout, ?CancellationToken $cancellation, \DateTimeImmutable $startedAt): StageResult
    {
        $own = $timeout !== null && ($left === null || $timeout < $left);
        $seconds = $own ? (float) $timeout : $left;
        $overrun = 'command exceeded ' . ($own ? $timeout : $declared) . 's wall-clock';
        if ($seconds !== null && $seconds <= 0.0) {
            return self::failed($name, $overrun, $startedAt);
        }

        $stderrTail = '';
        try {
            $ran = $this->shell->runArgv(
                $argv,
                $directory,
                self::MAX_OUTPUT_BYTES,
                $seconds,
                $cancellation,
                $this->beat,
                // The capture keeps the head of a long stderr; the reason a
                // command failed is at its end.
                static function (int $slot, string $chunk) use (&$stderrTail): void {
                    if ($slot === 2) {
                        $stderrTail = substr($stderrTail . $chunk, -self::STDERR_TAIL_BYTES);
                    }
                },
            );
        } catch (\RuntimeException $e) {
            return self::failed($name, 'command could not start: ' . $line . ': ' . $e->getMessage(), $startedAt);
        }

        // The row, the stage's JSON document and the run record all hold this
        // text, and none can hold a byte that is not UTF-8: a Latin-1 file
        // name, or a character the output cap cut in two.
        $out = mb_scrub(trim($ran['stdout']), 'UTF-8');
        // Plain text is the stage's output verbatim, so `{{<stage>.output}}`
        // reads the text itself rather than a wrapper object.
        $document = self::isDocument($out) || $ran['stdoutDropped'] === 0
            ? $out
            : $out . "\n[truncated: stdout exceeded " . self::MAX_OUTPUT_BYTES . ' bytes]';

        $signal = $ran['signal'] ?? null;
        $error = match (true) {
            $ran['cancelled'] => 'command stopped: the run was cancelled',
            $ran['timedOut'] => $overrun,
            $signal !== null => "command was killed by signal {$signal}",
            $ran['exitCode'] !== 0 => 'command exited with code ' . $ran['exitCode'],
            default => null,
        };
        $tail = mb_scrub($stderrTail !== '' ? $stderrTail : $ran['stderr'], 'UTF-8');
        if ($error !== null && !$ran['cancelled'] && !$ran['timedOut'] && trim($tail) !== '') {
            $error .= ': ' . trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $tail));
        }

        $completedAt = new \DateTimeImmutable();
        $agent = new AgentResult(
            agentId: $name,
            status: $error === null ? AgentStatus::Completed : AgentStatus::Failed,
            output: $document,
            tokensUsed: 0,
            startedAt: $startedAt,
            completedAt: $completedAt,
        );

        return new StageResult(
            stageName: $name,
            status: $error === null ? WorkflowStatus::Completed : WorkflowStatus::Failed,
            output: $error === null ? $document : null,
            error: $error,
            agents: [$agent],
            startedAt: $startedAt,
            completedAt: $completedAt,
        );
    }

    /**
     * The real path of $cwd and its path below $root ('' for the root itself),
     * or null when it is no directory or its symlinks lead out of the root.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function directoryInside(string $root, string $cwd): ?array
    {
        // An earlier step may have replaced a directory by a link since PHP
        // last looked.
        clearstatcache(true);
        $directory = PathJail::resolveDir($root, $cwd);
        $rootReal = realpath($root);
        if ($directory === null || $rootReal === false || !is_dir($directory)) {
            return null;
        }

        return [$directory, strtr(ltrim(substr($directory, \strlen($rootReal)), '\\/'), '\\', WindowsShell::isWindows() ? '/' : '\\')];
    }

    /** Whether $output is a JSON object or array, which makes it the stage's typed row. */
    public static function isDocument(?string $output): bool
    {
        return \is_array(json_decode($output ?? '', true));
    }

    /**
     * $argv as the shell line that would run exactly these words. Words a shell
     * reads literally stay bare, so a rule such as `Bash(git log *)` binds the
     * command as its author wrote it.
     *
     * @param list<string> $argv
     */
    public static function commandLine(array $argv): string
    {
        $words = [];
        foreach ($argv as $i => $word) {
            // `A=b` in the command position is an assignment to a shell and a
            // program name to execvp().
            $literal = preg_match('#^[A-Za-z0-9_@%+=:,./-]+$#D', $word) === 1
                && !($i === 0 && str_contains($word, '='));
            $words[] = $literal ? $word : PosixShellQuote::quote($word);
        }

        return implode(' ', $words);
    }

    /**
     * The line the guards will read for a command stage or step, or null when
     * a `{{token}}` in its argv or `cwd` is filled in only at run time.
     *
     * @param array<array-key, mixed> $declaration
     */
    public static function literalLine(array $declaration, ?string $root = null): ?string
    {
        $argv = array_map('strval', array_values(is_array($declaration['command'] ?? null) ? $declaration['command'] : []));
        $cwd = is_string($declaration['cwd'] ?? null) ? $declaration['cwd'] : null;
        foreach ([...$argv, (string) $cwd] as $part) {
            if (str_contains($part, '{{')) {
                return null;
            }
        }
        $line = self::commandLine($argv);
        if ($cwd === null) {
            return $line;
        }
        $relative = ($root === null ? null : self::directoryInside($root, $cwd))[1] ?? preg_replace('#^(\./+)+|/+$#', '', $cwd);

        return $relative === '' || $relative === '.' ? $line : self::commandLine(['cd', './' . $relative]) . ' && ' . $line;
    }

    /**
     * What the session's guards say about $line as a Bash call: the refusal to
     * report, or null to run it, with the command a hook replaced it by.
     *
     * @return array{refusal: ?string, rewritten: ?string}
     */
    private function judge(string $line): array
    {
        $rewritten = null;
        if ($this->hooks !== null) {
            $verdict = $this->hooks->judgeToolCall($this->bashCall($line));
            // The turn's own rule for a question nobody can answer: the bypass
            // mode already answered it, unless the hook demands a person
            // ({@see \SugarCraft\Code\Runtime}'s ask arm).
            $answered = $verdict->isAsk()
                && $this->hooks->permissionGate()?->mode()->isBypass() === true
                && !HeadlessPermissionPrompt::demandsUnattendedAnswer($verdict);
            if (!$answered && !$verdict->permitsExecution()) {
                return ['refusal' => self::chainRefusal($verdict, $line), 'rewritten' => null];
            }

            $arguments = $verdict->rewrittenArgs();
            if ($arguments !== null) {
                $command = $arguments['command'] ?? null;
                if (!\is_string($command) || $command === '') {
                    return ['refusal' => "command refused: a hook rewrote its arguments and left no command to run: {$line}", 'rewritten' => null];
                }
                $rewritten = $command === $line ? null : $command;
            }
        }

        // The chain usually carries the launch's gate. Asking the same gate
        // twice would count one refusal as two `auto` strikes.
        $refusal = $this->gate === null || $this->gate === $this->hooks?->permissionGate()
            ? null
            : $this->gateRefusal($this->gate, $rewritten ?? $line);

        return ['refusal' => $refusal, 'rewritten' => $rewritten];
    }

    private function bashCall(string $line): HookContext
    {
        return self::callOf($line, $this->root, $this->sessionId, $this->model, $this->provider);
    }

    /** The Bash call the guards are shown for $line. */
    public static function callOf(string $line, ?string $root, string $sessionId = '', string $model = '', string $provider = ''): HookContext
    {
        $arguments = ['command' => $line];

        return new HookContext(
            sessionId: $sessionId,
            toolName: Bash::NAME,
            toolArgs: $arguments,
            toolInput: (string) json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            toolOutput: '',
            model: $model,
            provider: $provider,
            projectRoot: $root ?? (getcwd() ?: ''),
        );
    }

    private static function chainRefusal(HookResult $verdict, string $line): string
    {
        $by = $verdict->isAsk() ? ($verdict->askedBy[0] ?? null) : $verdict->refusedBy;
        $who = match ($by) {
            PermissionGateHook::NAME => 'the permission gate',
            null => "the session's hooks",
            default => "the hook \"{$by}\"",
        };

        return sprintf('command refused by %s (%s): %s: %s', $who, $verdict->isAsk() ? 'ask' : 'deny', $line, $verdict->message);
    }

    private function gateRefusal(PermissionGate $gate, string $line): ?string
    {
        $decision = $gate->evaluate(
            new ToolCall(Bash::NAME, ['command' => $line]),
            $this->root ?? (getcwd() ?: null),
            $this->sessionId === '' ? null : $this->sessionId,
        );

        return $decision === PermissionDecision::Allow
            ? null
            : sprintf('command refused by the permission gate (%s): %s', $decision->value, $line);
    }

    /**
     * Whether $binary names something execvp() could run. Asked first because
     * the detach wrapper starts either way: a missing binary would come back as
     * the wrapper's own exit 127, indistinguishable from the command's.
     */
    public static function startable(string $binary, ?string $cwd): bool
    {
        if ($binary === '') {
            return false;
        }
        if (WindowsShell::isWindows()) {
            // PATHEXT and `.cmd` shims are resolved by the spawn itself.
            return true;
        }
        if (!str_contains($binary, '/')) {
            return ProcessContainment::locateOnPath($binary) !== '';
        }
        $path = str_starts_with($binary, '/') || $cwd === null ? $binary : $cwd . '/' . $binary;

        return is_file($path) && is_executable($path);
    }

    private static function failed(string $name, string $error, \DateTimeImmutable $startedAt): StageResult
    {
        return new StageResult(
            stageName: $name,
            status: WorkflowStatus::Failed,
            error: $error,
            agents: [],
            startedAt: $startedAt,
            completedAt: new \DateTimeImmutable(),
        );
    }
}
