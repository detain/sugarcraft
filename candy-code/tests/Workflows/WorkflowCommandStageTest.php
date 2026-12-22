<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookInterface;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Support\PosixShellQuote;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\Sandbox\SandboxBackend;
use SugarCraft\Code\Workflows\CommandOptions;
use SugarCraft\Code\Workflows\CommandStageRunner;
use SugarCraft\Code\Workflows\StageResult;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * A `type: command` stage or map step runs its argv list directly — no shell,
 * no model. These pins hold the whole contract: JSON stdout becomes the stage's
 * typed row (pointer-addressable downstream), plain text rides under `output`,
 * a non-zero exit fails the stage with the exit code, a `when:` guard that
 * false never spawns the child at all, and the launch permission gate is
 * consulted before every spawn (anything but Allow — deny or ask alike — fails
 * the stage, because a run has nobody at the prompter mid-flight).
 */
final class WorkflowCommandStageTest extends TestCase
{
    private string $tempDir;

    /** @var list<string> every prompt the fake executor was handed */
    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/candy_code_wf_command_' . uniqid('', true);
        mkdir($this->tempDir . '/workflows', 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    /**
     * @internal the capturing fake's body; public only so the anonymous class
     * can reach it. Named apart from the resource-lock fake: a byte-divergent
     * twin under the same name is what the helper-drift guard accuses.
     */
    public function capturePrompt(SubAgent $subAgent): AgentResult
    {
        $this->prompts[] = $subAgent->task;

        return new AgentResult(
            agentId: $subAgent->id,
            status: AgentStatus::Completed,
            output: 'OUT[' . $subAgent->task . ']',
            tokensUsed: 10,
            costUsd: 0.5,
            startedAt: new \DateTimeImmutable(),
            completedAt: new \DateTimeImmutable(),
        );
    }

    public function testJsonStdoutBecomesTheTypedRowAddressableByPointer(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdjson\n"
            . "description: one deterministic leg then one read of its row\n"
            . "stages:\n"
            . "  - name: drive\n"
            . "    type: command\n"
            . "    command: [/bin/echo, '{\"ok\":\"yes\"}']\n"
            . "  - name: report\n"
            . "    agent: coder\n"
            . "    prompt: 'Drive: {{drive.ok}}'\n",
            'cmdjson',
        ));

        $run = $this->commandEngine($registry)->run('cmdjson');

        self::assertSame(WorkflowStatus::Completed, $run->status, 'the JSON row settles the stage');
        self::assertSame(['Drive: yes'], $this->prompts, 'the pointer reads the echoed document');
    }

    public function testPlainTextStdoutRidesTheOutputKey(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdtext\n"
            . "description: text stdout keeps the row honest under one key\n"
            . "stages:\n"
            . "  - name: raw\n"
            . "    type: command\n"
            . "    command: [/bin/echo, hello]\n"
            . "  - name: report\n"
            . "    agent: coder\n"
            . "    prompt: 'Out: {{raw.output}}'\n",
            'cmdtext',
        ));

        $run = $this->commandEngine($registry)->run('cmdtext');

        self::assertSame(WorkflowStatus::Completed, $run->status);
        self::assertSame(['Out: hello'], $this->prompts, 'the text row lives under output');
    }

    public function testANonZeroExitFailsTheStageAndTheRun(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdfail\n"
            . "description: a command that fails is a stage that fails\n"
            . "stages:\n"
            . "  - name: broken\n"
            . "    type: command\n"
            . "    command: [/bin/false]\n",
            'cmdfail',
        ));

        $run = $this->commandEngine($registry)->run('cmdfail');

        self::assertSame(WorkflowStatus::Failed, $run->status);
        self::assertStringContainsString(
            'exited with code',
            (string) $run->stageResults[0]->error,
            'the refusal names the exit, not a vague failure',
        );
        self::assertSame([], $this->prompts, 'a failed command still never books a model');
    }

    /**
     * The child's stderr is a pipe the runner READS: opened the other way
     * round, every read failed with a bad descriptor that select kept
     * reporting ready, and the stage spun at full CPU forever. The workflow
     * timeout bounds this test, so a regression fails here instead of hanging.
     */
    public function testStderrIsReadBackIntoTheFailureAndNeverSpinsTheRunner(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdstderr\n"
            . "description: stderr reaches the failure sentence\n"
            . "config: {timeout: 20}\n"
            . "stages:\n"
            . "  - name: noisy\n"
            . "    type: command\n"
            . "    command: [/bin/sh, -c, 'echo out-line; echo boom-on-stderr >&2; exit 3']\n",
            'cmdstderr',
        ));

        $run = $this->commandEngine($registry)->run('cmdstderr');

        self::assertSame(WorkflowStatus::Failed, $run->status);
        $error = (string) $run->stageResults[0]->error;
        self::assertStringContainsString('exited with code 3', $error);
        self::assertStringContainsString('boom-on-stderr', $error, 'the stderr tail was read, not lost to a broken pipe');
        self::assertStringNotContainsString('wall-clock', $error, 'the reader finished on EOF, not on the deadline');
    }

    public function testTheChildReadsEndOfFileOnStdin(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdstdin\n"
            . "description: a stdin reader sees EOF, not the host terminal\n"
            . "config: {timeout: 20}\n"
            . "stages:\n"
            . "  - name: reader\n"
            . "    type: command\n"
            . "    command: [/bin/sh, -c, 'cat; echo end-of-input']\n",
            'cmdstdin',
        ));

        $run = $this->commandEngine($registry)->run('cmdstdin');

        self::assertSame(WorkflowStatus::Completed, $run->status, (string) $run->firstFailure()?->error);
        self::assertSame('end-of-input', $run->stageResults[0]->output, 'the reader ended at once, with nothing read');
    }

    public function testTheChildSeesNoProviderCredentialAndKeepsEveryOtherVariable(): void
    {
        $names = ['ANTHROPIC_API_KEY' => 'sk-fake-leak', 'WF_RELEASED_TOKEN' => 'released', 'WF_PLAIN_SETTING' => 'plain'];
        $before = array_map(getenv(...), array_combine(array_keys($names), array_keys($names)));
        foreach ($names as $name => $value) {
            putenv("{$name}={$value}");
        }
        ProcessContainment::useSecretEnvAllowlist(['WF_RELEASED_TOKEN']);
        try {
            $run = $this->runOneCommand(['/bin/sh', '-c', 'echo "$ANTHROPIC_API_KEY|$WF_RELEASED_TOKEN|$WF_PLAIN_SETTING|$GIT_TERMINAL_PROMPT|$HOME"']);
        } finally {
            ProcessContainment::useSecretEnvAllowlist([]);
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }

        self::assertSame(
            '|released|plain|0|' . getenv('HOME'),
            $run->stageResults[0]->output,
            'the credential is gone; the released one, the ordinary ones and the no-prompt switch arrive',
        );
    }

    public function testTheChildRunsInTheSessionRoot(): void
    {
        mkdir($this->tempDir . '/project');

        $run = $this->runOneCommand(['/bin/pwd'], root: $this->tempDir . '/project');

        self::assertSame(realpath($this->tempDir . '/project'), $run->stageResults[0]->output);
    }

    /** Each item waits for the other to have started: run one after the other, the first can only fail. */
    public function testSiblingItemsRunWhileACommandDoes(): void
    {
        $meet = 'touch "$0/$1"; n=0; while [ ! -e "$0/$2" ]; do n=$((n+1)); [ $n -gt 200 ] && exit 9; sleep 0.05; done';
        $registry = $this->registryWith('cmdmeet', [
            ['name' => 'sweep', 'type' => 'map', 'from' => ['context' => 'rows', 'key' => 'id', 'chunk' => 2], 'steps' => [
                ['name' => 'meet', 'type' => 'command', 'command' => ['/bin/sh', '-c', $meet, $this->tempDir, '{{item.id}}', '{{item.other}}']],
            ]],
        ]);

        $run = $this->commandEngine($registry)->run('cmdmeet', ['rows' => [['id' => 'a', 'other' => 'b'], ['id' => 'b', 'other' => 'a']]]);

        self::assertSame(WorkflowStatus::Completed, $run->status, (string) $run->firstFailure()?->error);
    }

    public function testACancelKillsTheRunningCommandAndItsDescendants(): void
    {
        $cancellation = CancellationSource::new();
        $fiber = $this->startLongCommand($cancellation);
        [$shell, $descendant] = $this->pidsWrittenBy($fiber);

        $cancellation->cancel();
        while (!$fiber->isTerminated()) {
            $fiber->resume();
        }

        self::assertSame(WorkflowStatus::Cancelled, $fiber->getReturn()->status);
        self::assertFalse(self::isRunning($shell), 'the command was killed');
        self::assertFalse(self::isRunning($descendant), 'and so was what it had started');
    }

    /** A detached child outlives its caller's terminal, so whoever stops waiting for it has to take it along. */
    public function testAnAbandonedWaitTakesItsCommandWithIt(): void
    {
        $runner = new CommandStageRunner(new Bash());
        $fiber = new \Fiber(fn (): StageResult => $runner->run('long', $this->longCommand()));
        $fiber->start();
        [$shell, $descendant] = $this->pidsWrittenBy($fiber);

        unset($fiber);

        self::assertFalse(self::isRunning($shell));
        self::assertFalse(self::isRunning($descendant));
    }

    /** The engine's own SIGTERM handler records the run and exits, which skips every `finally` the wait has. */
    public function testARunEndedByASignalTakesItsCommandWithIt(): void
    {
        $script = 'require $argv[1]; pcntl_async_signals(true); pcntl_signal(SIGTERM, static function (): void { exit(143); });'
            . '(new ' . CommandStageRunner::class . '(new ' . Bash::class . '()))->run("long", array_slice($argv, 2));';
        $process = proc_open(
            [PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 2) . '/vendor/autoload.php', ...$this->longCommand()],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        self::assertTrue(BoundedShutdown::waitBounded(fn (): bool => is_file($this->tempDir . '/pids'), 60.0), 'the command started');
        [$shell, $descendant] = $this->writtenPids();

        proc_terminate($process);
        self::assertSame(143, proc_close($process));

        self::assertFalse(self::isRunning($shell));
        self::assertFalse(self::isRunning($descendant));
    }

    public function testACommandThatIgnoresTheTerminateSignalStillEndsAtItsTimeout(): void
    {
        $run = $this->runOneCommand(
            ['/bin/sh', '-c', 'trap "" TERM; echo $$ > "$0/pids"; while :; do sleep 0.1; done', $this->tempDir],
            config: ['timeout' => 1],
        );

        self::assertSame(WorkflowStatus::Failed, $run->status);
        self::assertSame('command exceeded 1s wall-clock', $run->stageResults[0]->error);
        self::assertFalse(self::isRunning((int) file_get_contents($this->tempDir . '/pids')), 'nothing of it is left');
    }

    /** The step's clock is the stage's: an item whose earlier steps used the budget up gets no new one. */
    public function testAMapStepOnlyGetsWhatIsLeftOfTheStageBudget(): void
    {
        $engine = $this->commandEngine(new WorkflowRegistry($this->tempDir . '/workflows'));
        $dispatched = [];
        $stage = ['name' => 'late', 'type' => 'command', 'command' => ['/bin/sh', '-c', 'touch "$0/ran"', $this->tempDir]];

        $result = (new \ReflectionMethod($engine, 'executeCommandStage'))
            ->invokeArgs($engine, [$stage, [], &$dispatched, 5, null, hrtime(true) - 6_000_000_000]);

        self::assertSame('command exceeded 5s wall-clock', $result->error);
        self::assertFileDoesNotExist($this->tempDir . '/ran', 'a spent budget starts nothing');
    }

    public function testAWaitingCommandBeatsTheCallersHeartbeat(): void
    {
        $beats = 0;
        $runner = new CommandStageRunner(new Bash(), root: $this->tempDir, beat: function () use (&$beats): void {
            // The command ends only once it has been waited on more than once.
            if (++$beats === 3) {
                touch($this->tempDir . '/go');
            }
        });

        $result = $runner->run('waiter', ['/bin/sh', '-c', 'until [ -e go ]; do sleep 0.02; done'], 20.0);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->error);
        self::assertGreaterThanOrEqual(3, $beats);
    }

    /**
     * The gate parses its argument as shell text. These words joined by bare
     * spaces read as `find .` with one harmless quoted path, and the child then
     * deleted the tree.
     */
    public function testAnArgumentCannotHideAnotherFromTheGate(): void
    {
        file_put_contents($this->tempDir . '/keep', '');

        $run = $this->runOneCommand(['find', '.', '-name', "'", '-o', '-delete', '-name', "'"], root: $this->tempDir, gate: new PermissionGate(PermissionMode::Default));

        self::assertStringContainsString('refused by the permission gate (ask)', (string) $run->stageResults[0]->error);
        self::assertFileExists($this->tempDir . '/keep');
        self::assertSame("git log --format=%H 'a b' " . PosixShellQuote::quote("'"), CommandStageRunner::commandLine(['git', 'log', '--format=%H', 'a b', "'"]));
        self::assertSame("'A=b' c=d", CommandStageRunner::commandLine(['A=b', 'c=d']));
    }

    public function testAPreToolUseHookJudgesTheCommandAsABashCall(): void
    {
        $seen = [];
        $deny = $this->bashHook(static function (HookContext $context) use (&$seen): HookResult {
            $seen[] = [$context->toolName, $context->toolArgs, $context->projectRoot];

            return HookResult::deny('not in this project');
        });

        $run = $this->runOneCommand(['touch', 'made'], root: $this->tempDir, hooks: $deny);

        self::assertSame([['Bash', ['command' => 'touch made'], $this->tempDir]], $seen);
        self::assertSame('command refused by the hook "judge" (deny): touch made: not in this project', $run->stageResults[0]->error);
        self::assertFileDoesNotExist($this->tempDir . '/made');

        $throwing = $this->bashHook(static fn (): HookResult => throw new \RuntimeException('broken'));
        self::assertSame(WorkflowStatus::Failed, $this->runOneCommand(['touch', 'made'], root: $this->tempDir, hooks: $throwing)->status);
        self::assertFileDoesNotExist($this->tempDir . '/made', 'a hook that broke has approved nothing');
    }

    public function testAHooksRewriteIsWhatRunsAndWhatTheGateJudges(): void
    {
        $rewrite = $this->bashHook(static fn (): HookResult => HookResult::modify('{"command":"echo safe && echo twice"}'));

        self::assertSame("safe\ntwice", $this->runOneCommand(['echo', 'raw'], hooks: $rewrite)->stageResults[0]->output);

        $toWrite = $this->bashHook(static fn (): HookResult => HookResult::modify('{"command":"touch made"}'));
        $run = $this->runOneCommand(['ls'], root: $this->tempDir, gate: new PermissionGate(PermissionMode::Default), hooks: $toWrite);
        self::assertStringContainsString('permission gate (ask): touch made', (string) $run->stageResults[0]->error);
    }

    /** Known from the plan, so the agents before it are not paid first. */
    public function testACommandTheGateRefusesStopsTheRunBeforeItsFirstAgent(): void
    {
        $run = function (array $command, ?PermissionGate $gate = null): WorkflowResult {
            $this->prompts = [];
            $registry = $this->registryWith('late', [['name' => 'think', 'prompt' => 'think'], ['name' => 'made', 'type' => 'command'] + $command]);

            return $this->commandEngine($registry, $gate ?? new PermissionGate(PermissionMode::Default))->run('late');
        };

        $refused = $run(['command' => ['touch', 'made']]);
        self::assertSame([], $this->prompts);
        self::assertSame(['made'], array_column($refused->stageResults, 'stageName'));
        self::assertStringContainsString('{"pattern":"Bash(touch made)","action":"allow"}. Nothing was dispatched.', (string) $refused->stageResults[0]->error);

        $skipped = $run(['command' => ['touch', 'made'], 'when' => ['stage' => 'think', 'contains' => 'never said']]);
        self::assertSame(WorkflowStatus::Completed, $skipped->status, 'a stage that is not reached refuses nothing');
        self::assertSame(['think'], $this->prompts);

        $run(['command' => ['touch', '{{think.output}}']]);
        self::assertSame(['think'], $this->prompts, 'a line filled in at run time is judged then');
    }

    /** The launch registers its one gate in the chain too; asked twice, one refusal costs two `auto` strikes. */
    public function testAGateTheChainCarriesIsAskedOnce(): void
    {
        $gate = new PermissionGate(PermissionMode::Default);
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new PermissionGateHook($gate));

        $refused = (new CommandStageRunner(CommandStageRunner::shellFrom(null, $this->tempDir), $gate, $hooks->dispatcher(), $this->tempDir))
            ->run('only', ['touch', 'made']);

        self::assertStringContainsString('refused by the permission gate (ask): touch made: Allow Bash to run?', (string) $refused->error);
    }

    public function testTheSessionsBashJailHoldsTheCommandToo(): void
    {
        $jail = static fn (?string $refusal): Bash => new Bash(sandbox: new class($refusal) implements SandboxBackend {
            public function __construct(private readonly ?string $refusal) {}

            public function mode(): string
            {
                return 'fake';
            }

            public function name(): string
            {
                return 'fake';
            }

            public function resolvedBinary(): string
            {
                return '/usr/bin/env';
            }

            public function argv(string $writableRoot, bool $interactive = false, ?string $tmpDir = null, ?string $chdir = null, array $readOnlyBinds = [], array $writableBinds = []): array
            {
                return ['/usr/bin/env', 'WF_JAILED=yes'];
            }

            public function wrap(string $shellCommand, string $writableRoot, bool $interactive = false, ?string $tmpDir = null, ?string $chdir = null, array $readOnlyBinds = [], array $writableBinds = []): string
            {
                return $shellCommand;
            }

            public function probe(\Closure $run): ?string
            {
                return $this->refusal;
            }

            public function refusalRemedy(): string
            {
                return 'install it';
            }

            public function describe(string $writableRoot): string
            {
                return '';
            }
        });

        $inside = $this->runOneCommand(['/bin/sh', '-c', 'echo "jailed=$WF_JAILED"'], tools: [$jail(null)]);
        self::assertSame('jailed=yes', $inside->stageResults[0]->output);

        $retried = 0;
        $refused = $this->runOneCommand(['touch', 'made'], root: $this->tempDir, tools: [$jail('no user namespaces')], options: ['retries' => 3], sink: static function () use (&$retried): void {
            $retried++;
        });
        self::assertSame(0, $retried, 'it could not start the next time either');
        self::assertStringContainsString('no user namespaces', (string) $refused->stageResults[0]->error);
        self::assertFileDoesNotExist($this->tempDir . '/made', 'a jail that cannot start runs nothing outside it');
    }

    /** A run record and a map row are JSON, which has no such byte. */
    public function testAByteThatIsNotUtf8IsReplacedAndTheRestIsKept(): void
    {
        $run = $this->runOneCommand(['/bin/sh', '-c', 'printf "caf\\351 ok"; printf "no \\377 way" >&2; exit 4']);
        self::assertSame('caf? ok', $run->stageResults[0]->agents[0]->output);
        self::assertSame('command exited with code 4: no ? way', $run->stageResults[0]->error);

        $map = new WorkflowEngine($this->registryWith('bytes', [[
            'name' => 'each',
            'type' => 'map',
            'from' => ['context' => 'rows'],
            'steps' => [['name' => 'say', 'type' => 'command', 'command' => ['/bin/sh', '-c', 'printf "caf\\351"']]],
        ]]), new AgentWorkerPool(1));
        $stage = $map->run('bytes', ['rows' => ['one']])->stageResults[0];
        self::assertStringContainsString('"output":"caf?"', (string) $stage->output);
    }

    public function testOutputPastTheCeilingIsCutAndSaysSo(): void
    {
        $run = $this->runOneCommand(['/bin/sh', '-c', 'head -c 1200000 /dev/zero | tr "\\0" x; head -c 9000 /dev/zero | tr "\\0" e >&2; echo why >&2; exit 4']);

        $output = (string) $run->stageResults[0]->agents[0]->output;
        self::assertStringEndsWith("\n[truncated: stdout exceeded 1000000 bytes]", $output);
        self::assertSame(1_000_000, substr_count($output, 'x') - substr_count('truncated: stdout exceeded', 'x'));
        self::assertStringEndsWith('ewhy', (string) $run->stageResults[0]->error, 'the failure quotes the end of stderr');
    }

    public function testACommandMapStepRunsPerItemAndNeverDispatchesAModel(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: mapcmd\n"
            . "description: plan rows can be swept without a single booking\n"
            . "stages:\n"
            . "  - name: sweep\n"
            . "    type: map\n"
            . "    from: {context: rows, key: id, chunk: 2}\n"
            . "    steps:\n"
            . "      - name: probe\n"
            . "        type: command\n"
            . "        command: [/bin/echo, 'hi {{item.id}}']\n",
            'mapcmd',
        ));

        $run = $this->commandEngine($registry)->run('mapcmd', [
            'rows' => [['id' => 'a'], ['id' => 'b']],
        ]);

        self::assertSame(WorkflowStatus::Completed, $run->status);
        self::assertSame([], $this->prompts, 'a map of command steps books nothing');

        $document = json_decode((string) $run->stageResults[0]->output, true);
        self::assertIsArray($document);
        $rows = [];
        foreach ($document['items'] as $row) {
            $rows[$row['key']] = $row;
        }
        foreach (['a', 'b'] as $id) {
            self::assertSame('completed', $rows[$id]['status'], 'item ' . $id . ' settled');
            self::assertStringContainsString(
                'hi ' . $id,
                (string) $rows[$id]['steps']['probe']['output'],
                'the argv interpolated the item, per item',
            );
        }
    }

    public function testAFalseWhenGuardSkipsTheCommandBeforeAnySpawn(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdwhen\n"
            . "description: a guard that reads false never reaches the child\n"
            . "stages:\n"
            . "  - name: drive\n"
            . "    type: command\n"
            . "    command: [/bin/echo, '{\"ok\":\"yes\"}']\n"
            . "  - name: veto\n"
            . "    type: command\n"
            . "    command: [/bin/false]\n"
            . "    when: {stage: drive, pointer: /ok, equals: 'no'}\n",
            'cmdwhen',
        ));

        $run = $this->commandEngine($registry)->run('cmdwhen');

        // /bin/false would have failed the run; the when-door turned it off
        // before proc_open was ever reached — which is the whole point of
        // gating commands with the same clause agents use.
        self::assertSame(WorkflowStatus::Completed, $run->status, 'the skipped leg never ran');
    }

    public function testThePermissionGateRefusesTheCommandAndNothingSpawns(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdgate\n"
            . "description: an unroutable binary proves whether the refusal or the spawn ran\n"
            . "stages:\n"
            . "  - name: guarded\n"
            . "    type: command\n"
            . "    command: [unreal-wfcmd-binary-x, run]\n",
            'cmdgate',
        ));

        // Ungated, the child is attempted and the failure names the spawn.
        $ungated = $this->commandEngine($registry)->run('cmdgate');
        self::assertSame(WorkflowStatus::Failed, $ungated->status);
        self::assertStringContainsString(
            'could not start',
            (string) $ungated->stageResults[0]->error,
            'without a gate the command is genuinely attempted',
        );

        // With the launch's gate, Default mode will not Allow a non-read-only
        // command (it would ask, and a run has no prompter): the refusal names
        // the gate and the binary is never touched at all.
        $gated = $this->commandEngine(
            $registry,
            new PermissionGate(PermissionMode::Default),
        )->run('cmdgate');
        self::assertSame(WorkflowStatus::Failed, $gated->status);
        self::assertStringContainsString(
            'permission gate',
            (string) $gated->stageResults[0]->error,
            'the gate answers before the spawn — the binary stays unattempted',
        );
        self::assertStringNotContainsString(
            'could not start',
            (string) $gated->stageResults[0]->error,
            'the refusal replaced the spawn error, it did not follow it',
        );
    }

    /** A `#` that is an argument starts no comment, and nothing behind it is hidden from the gate. */
    public function testTheGateReadsEveryArgumentOfTheCommand(): void
    {
        $victim = $this->tempDir . '/del';
        file_put_contents($victim, 'x');
        $run = function (string $command): StageResult {
            $registry = new WorkflowRegistry($this->tempDir . '/workflows');
            $registry->register($registry->fromYamlString("name: cmdhash\nstages:\n  - {name: s, type: command, command: {$command}}\n", 'cmdhash'));

            return $this->commandEngine($registry, new PermissionGate(PermissionMode::Default))->run('cmdhash')->stageResults[0];
        };

        self::assertStringContainsString('permission gate', (string) $run("[find, '{$victim}', '#', -delete]")->error);
        self::assertFileExists($victim);

        $printed = $run("[printf, '%s', 'a; b # c']");
        self::assertSame(WorkflowStatus::Completed, $printed->status, (string) $printed->error);
        self::assertStringContainsString('a; b # c', (string) $printed->output);
    }

    public function testTheGateAllowsWhatTheSessionPolicyAllows(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdpass\n"
            . "description: under bypass the same machinery must not block the run\n"
            . "stages:\n"
            . "  - name: shouted\n"
            . "    type: command\n"
            . "    command: [/bin/echo, ok]\n",
            'cmdpass',
        ));

        $run = $this->commandEngine(
            $registry,
            new PermissionGate(PermissionMode::BypassPermissions),
        )->run('cmdpass');

        self::assertSame(WorkflowStatus::Completed, $run->status, 'Allow reaches proc_open');
    }

    /** A command may have pushed or sent something before it failed. */
    public function testAFailedCommandRunsOnceUnlessRetriesIsWritten(): void
    {
        $count = ['/bin/sh', '-c', 'echo run >> "$0/runs"; exit 3', $this->tempDir];

        $run = $this->runOneCommand($count);
        self::assertSame('command exited with code 3', $run->stageResults[0]->error);
        self::assertSame(1, $this->runs());

        $said = [];
        $run = $this->runOneCommand($count, options: ['retries' => 2], sink: static function (string $line, array $meta) use (&$said): void {
            $said[] = [$meta['kind'], $line];
        });
        self::assertSame('command exited with code 3', $run->stageResults[0]->error);
        self::assertSame(1 + 3, $this->runs(), 'the first run and two more');
        self::assertSame([
            ['command-retry', "Command 'only' failed (command exited with code 3); running it again, retry 1 of 2"],
            ['command-retry', "Command 'only' failed (command exited with code 3); running it again, retry 2 of 2"],
        ], $said);
    }

    public function testARetryEndsWithTheFirstSuccess(): void
    {
        $run = $this->runOneCommand(
            ['/bin/sh', '-c', 'echo run >> "$0/runs"; [ "$(wc -l < "$0/runs")" -ge 2 ] && echo ok', $this->tempDir],
            options: ['retries' => 5],
        );

        self::assertSame(WorkflowStatus::Completed, $run->status);
        self::assertSame('ok', $run->stageResults[0]->output);
        self::assertSame(2, $this->runs());
    }

    /** Each of these would meet the same answer again, or outlive what bounds it. */
    public function testWhatCannotGoBetterIsNotRetried(): void
    {
        $asked = 0;
        $deny = $this->bashHook(static function () use (&$asked): HookResult {
            $asked++;

            return HookResult::deny('no');
        });
        $this->runOneCommand(['ls'], hooks: $deny, options: ['retries' => 3]);
        self::assertSame(1, $asked, 'a refusal stands');

        $said = 0;
        $sink = static function () use (&$said): void {
            $said++;
        };
        $this->runOneCommand(['no-such-binary-anywhere'], options: ['retries' => 3], sink: $sink);
        self::assertSame(0, $said, 'nothing ran, so nothing runs again');

        $run = $this->runOneCommand(['/bin/sh', '-c', 'echo run >> "$0/runs"; exec sleep 300', $this->tempDir], config: ['timeout' => 1], options: ['retries' => 3], sink: $sink);
        self::assertSame('command exceeded 1s wall-clock', $run->stageResults[0]->error);
        self::assertSame(1, $this->runs(), "the stage's budget is spent");

        $cancellation = new CancellationSource();
        $cancelling = $this->bashHook(static function () use ($cancellation): HookResult {
            $cancellation->cancel();

            return HookResult::allow();
        });
        $runner = new CommandStageRunner(new Bash(), hooks: $cancelling->dispatcher(), root: $this->tempDir);
        $result = $runner->run('stop', ['sleep', '300'], cancellation: $cancellation->token(), retries: 3, onRetry: $sink);
        self::assertSame('command stopped: the run was cancelled', $result->error);
        self::assertSame(0, $said);
    }

    public function testACommandsOwnTimeoutBoundsEachRunOfIt(): void
    {
        $run = $this->runOneCommand(
            ['/bin/sh', '-c', 'echo run >> "$0/runs"; exec sleep 300', $this->tempDir],
            config: ['timeout' => 120],
            options: ['timeout' => 1, 'retries' => 1],
        );

        self::assertSame('command exceeded 1s wall-clock', $run->stageResults[0]->error);
        self::assertSame(2, $this->runs());

        $run = $this->runOneCommand(['sleep', '300'], config: ['timeout' => 1], options: ['timeout' => 120]);
        self::assertSame('command exceeded 1s wall-clock', $run->stageResults[0]->error, 'the smaller bound wins');
    }

    public function testACommandRunsInTheDirectoryItNamesPerItem(): void
    {
        mkdir($this->tempDir . '/project/libs/a', 0755, true);
        mkdir($this->tempDir . '/project/libs/b');
        $registry = $this->registryWith('cmdcwd', [
            ['name' => 'sweep', 'type' => 'map', 'from' => ['context' => 'rows', 'key' => 'id'], 'steps' => [
                ['name' => 'where', 'type' => 'command', 'command' => ['/bin/pwd'], 'cwd' => 'libs/{{item.id}}', 'timeout' => 20, 'retries' => 1],
            ]],
        ]);

        $run = (new WorkflowEngine($registry, new AgentWorkerPool(1), environmentRoot: $this->tempDir . '/project'))
            ->run('cmdcwd', ['rows' => [['id' => 'a'], ['id' => 'b']]]);

        $items = json_decode((string) $run->stageResults[0]->output, true)['items'];
        $root = realpath($this->tempDir . '/project');
        self::assertSame([$root . '/libs/a', $root . '/libs/b'], array_map(static fn (array $row): string => $row['steps']['where']['output'], $items));
    }

    public function testADirectoryOutsideTheProjectRootIsRefused(): void
    {
        mkdir($this->tempDir . '/project/sub', 0755, true);
        mkdir($this->tempDir . '/outside');
        symlink($this->tempDir . '/outside', $this->tempDir . '/project/door');
        symlink($this->tempDir . '/project/sub', $this->tempDir . '/project/alias');
        file_put_contents($this->tempDir . '/project/file', '');
        $root = $this->tempDir . '/project';

        foreach (['door', '../outside', $this->tempDir . '/outside', 'missing', 'file', '{{nobody}}'] as $cwd) {
            $run = $this->runOneCommand(['/bin/sh', '-c', 'touch "$0/ran"', $this->tempDir], root: $root, options: ['cwd' => $cwd, 'retries' => 2]);
            self::assertSame("\"cwd\" must name an existing directory inside the project root, got \"{$cwd}\"", $run->stageResults[0]->error);
        }
        self::assertFileDoesNotExist($this->tempDir . '/ran');

        foreach (['alias', $root . '/sub', 'sub/../sub'] as $cwd) {
            $run = $this->runOneCommand(['/bin/pwd'], root: $root, options: ['cwd' => $cwd]);
            self::assertSame(realpath($root . '/sub'), $run->stageResults[0]->output, $cwd);
        }
    }

    /** The same words touch other files in another directory, so the guards are told which. */
    public function testTheGuardsJudgeWhereTheCommandRuns(): void
    {
        mkdir($this->tempDir . '/my dir');
        symlink($this->tempDir . '/my dir', $this->tempDir . '/alias');
        $lines = [];
        $hooks = $this->bashHook(static function (HookContext $context) use (&$lines): HookResult {
            $lines[] = $context->toolArgs['command'];

            return HookResult::allow();
        });

        $this->runOneCommand(['touch', 'made'], root: $this->tempDir, hooks: $hooks, options: ['cwd' => 'alias']);
        $this->runOneCommand(['touch', 'top'], root: $this->tempDir, hooks: $hooks, options: ['cwd' => '.']);
        self::assertSame(["cd './my dir' && touch made", 'touch top'], $lines, 'the real directory, not the link to it');
        self::assertFileExists($this->tempDir . '/my dir/made');

        mkdir($this->tempDir . '/sub');
        $gate = static fn (string $rule): PermissionGate => new PermissionGate(PermissionMode::Default, [new PermissionRule($rule, PermissionAction::Allow)]);
        $run = $this->runOneCommand(['touch', 'made'], root: $this->tempDir, gate: $gate('Bash(touch *)'), options: ['cwd' => 'sub']);
        self::assertStringContainsString('permission gate (ask): cd ./sub && touch made', (string) $run->stageResults[0]->error);
        self::assertFileDoesNotExist($this->tempDir . '/sub/made', 'what a Bash call of that line would have to ask for');
        $this->runOneCommand(['touch', 'made'], root: $this->tempDir, gate: $gate('Bash(cd ./sub && touch *)'), options: ['cwd' => 'sub']);
        self::assertFileExists($this->tempDir . '/sub/made');
    }

    /** The replacement carries its own `cd`; run in the directory already, it would look for `sub/sub`. */
    public function testAHooksRewriteRunsFromTheRootItWasReadFrom(): void
    {
        mkdir($this->tempDir . '/sub');
        $rewrite = $this->bashHook(static fn (): HookResult => HookResult::modify('{"command":"cd ./sub && pwd"}'));

        $run = $this->runOneCommand(['true'], root: $this->tempDir, hooks: $rewrite, options: ['cwd' => 'sub']);

        self::assertSame(realpath($this->tempDir . '/sub'), $run->stageResults[0]->output);
    }

    public function testAnOptionOutsideItsValuesIsRefusedAtLoadWithWhatItAccepts(): void
    {
        $cases = [
            [['timeout' => 0], '"timeout" must be a whole number of seconds, 1 or more, got 0'],
            [['timeout' => 'soon'], '"timeout" must be a whole number of seconds, 1 or more, got "soon"'],
            [['cwd' => ' '], '"cwd" must be the path of a directory inside the project root, got " "'],
            [['cwd' => ['a']], '"cwd" must be the path of a directory inside the project root, got array'],
            [['retries' => -1], '"retries" must be a whole number, 0 (never run it again) or more, got -1'],
            [['retries' => true], '"retries" must be a whole number, 0 (never run it again) or more, got bool'],
        ];
        foreach ($cases as [$options, $sentence]) {
            $command = ['name' => 'c', 'type' => 'command', 'command' => ['ls']] + $options;
            foreach ([$command, ['name' => 'm', 'type' => 'map', 'from' => ['context' => 'rows'], 'steps' => [$command]]] as $stage) {
                try {
                    $this->registryWith('bad', [$stage]);
                    self::fail($sentence);
                } catch (WorkflowLoadException $e) {
                    self::assertStringEndsWith($sentence, $e->getMessage());
                }
            }
        }

        foreach ([
            '"tools", which a type: command stage cannot' => ['type' => 'command', 'command' => ['ls'], 'tools' => ['Read']],
            '"cwd", which only a "type: command" stage reads' => ['prompt' => 'p', 'cwd' => 'sub'],
        ] as $sentence => $stage) {
            try {
                $this->registryWith('bad', [['name' => 's'] + $stage]);
                self::fail($sentence);
            } catch (WorkflowLoadException $e) {
                self::assertStringContainsString($sentence, $e->getMessage());
            }
        }
    }

    /** What is not asked for is not stored: a recorded stage hash must outlive the arrival of the keys. */
    public function testTheBuilderTakesTheSameOptions(): void
    {
        $options = CommandOptions::fromDeclaration(['name' => 'x', 'timeout' => '30', 'cwd' => 'sub', 'retries' => 0]);
        self::assertSame(['timeout' => 30, 'cwd' => 'sub'], $options->toDeclaration());

        $stages = (new WorkflowBuilder('w'))
            ->commandStage('plain', ['ls'])
            ->commandStage('bound', ['ls'], timeout: 5, cwd: 'sub', retries: 1)
            ->map('m', ['context' => 'rows'], [WorkflowBuilder::mapCommand('step', ['ls'], cwd: 'sub')])
            ->build()->stages;
        self::assertSame(['name' => 'plain', 'type' => 'command', 'command' => ['ls']], $stages[0]);
        self::assertSame(['name' => 'bound', 'type' => 'command', 'command' => ['ls'], 'timeout' => 5, 'cwd' => 'sub', 'retries' => 1], $stages[1]);
        self::assertSame(['name' => 'step', 'type' => 'command', 'command' => ['ls'], 'cwd' => 'sub'], $stages[2]['steps'][0]);

        $this->expectExceptionMessage('"retries" must be a whole number');
        (new WorkflowBuilder('w'))->commandStage('bad', ['ls'], retries: -1);
    }

    private function runs(): int
    {
        return count(file($this->tempDir . '/runs') ?: []);
    }

    private function commandEngine(
        WorkflowRegistry $registry,
        ?PermissionGate $permissionGate = null,
    ): WorkflowEngine {
        $test = $this;
        $executor = new class ($test) implements ExecutorInterface {
            public function __construct(private readonly WorkflowCommandStageTest $owner)
            {
            }

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                return $this->owner->capturePrompt($subAgent);
            }

            public function executeStream(SubAgent $subAgent, CompleteRequest $request): \Generator
            {
                yield $this->execute($subAgent, $request);
            }

            public function cancel(string $agentId): void
            {
            }

            public function cancelAll(): void
            {
            }
        };

        return new WorkflowEngine(
            $registry,
            new AgentWorkerPool(1, $executor),
            permissionGate: $permissionGate,
        );
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param ?list<Bash> $tools
     * @param array<string, mixed> $options keys written beside the command
     */
    private function runOneCommand(array $argv, ?string $root = null, ?PermissionGate $gate = null, ?HookManager $hooks = null, ?array $tools = null, array $config = ['timeout' => 20], array $options = [], ?\Closure $sink = null): WorkflowResult
    {
        $registry = $this->registryWith('cmdone', [['name' => 'only', 'type' => 'command', 'command' => $argv] + $options], $config);
        $engine = new WorkflowEngine(
            $registry,
            new AgentWorkerPool(1),
            permissionGate: $gate,
            environmentRoot: $root,
            toolRegistry: $tools,
            hookDispatcher: $hooks?->dispatcher(),
        );
        $engine->setAnnouncementSink($sink);

        return $engine->run('cmdone');
    }

    /**
     * @param list<array<string, mixed>> $stages
     * @param array<string, mixed> $config
     */
    private function registryWith(string $name, array $stages, array $config = ['timeout' => 20]): WorkflowRegistry
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            (string) json_encode(['name' => $name, 'description' => 'd', 'config' => $config, 'stages' => $stages], JSON_UNESCAPED_SLASHES),
            $name,
        ));

        return $registry;
    }

    /**
     * Starts a descendant, writes both pids, then waits for minutes.
     *
     * @return list<string>
     */
    private function longCommand(): array
    {
        return ['/bin/sh', '-c', 'sleep 300 & echo "$$ $!" > "$0/tmp"; mv "$0/tmp" "$0/pids"; wait', $this->tempDir];
    }

    private function startLongCommand(CancellationSource $cancellation): \Fiber
    {
        $registry = $this->registryWith('cmdlong', [[
            'name' => 'long',
            'type' => 'command',
            'command' => $this->longCommand(),
        ]], []);
        $engine = $this->commandEngine($registry);
        $fiber = new \Fiber(static fn (): WorkflowResult => $engine->run('cmdlong', cancellation: $cancellation));
        $fiber->start();

        return $fiber;
    }

    /** @return array{int, int} */
    private function pidsWrittenBy(\Fiber $fiber): array
    {
        self::assertTrue(BoundedShutdown::waitBounded(function () use ($fiber): bool {
            if (!$fiber->isTerminated()) {
                $fiber->resume();
            }

            return is_file($this->tempDir . '/pids');
        }, 60.0), 'the command started');

        return $this->writtenPids();
    }

    /** @return array{int, int} */
    private function writtenPids(): array
    {
        return array_map(intval(...), explode(' ', (string) file_get_contents($this->tempDir . '/pids')));
    }

    /** Neither gone nor a zombie waiting for init. */
    private static function isRunning(int $pid): bool
    {
        $stat = @file_get_contents("/proc/{$pid}/stat");

        return $stat !== false && !str_contains($stat, ') Z ');
    }

    /** @param \Closure(HookContext): HookResult $judge */
    private function bashHook(\Closure $judge): HookManager
    {
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new class($judge) implements HookInterface {
            public function __construct(private readonly \Closure $judge) {}

            public function name(): string
            {
                return 'judge';
            }

            public function event(): HookEvent
            {
                return HookEvent::PreToolUse;
            }

            public function matcher(): string
            {
                return '^Bash$';
            }

            public function execute(HookContext $context): HookResult
            {
                return ($this->judge)($context);
            }
        });

        return $hooks;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
