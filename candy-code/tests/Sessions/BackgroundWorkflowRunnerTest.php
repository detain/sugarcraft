<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Sessions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSessionRunner;
use SugarCraft\Code\Background\DelegatedPermissionGate;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\BackgroundWorkflowRun;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowResumeRequest;
use SugarCraft\Code\Workflows\WorkflowRunId;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowRunSidecars;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Code\Workflows\WorkflowStepFeed;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Tests\Support\SleeperChild;
use SugarCraft\Code\Tests\Support\SupervisorPump;

/**
 * The daemon half of a background `Workflow` run, driven against a run the
 * host claimed: it executes the plan the caller sent, under the delegating
 * session's permission mode, keeps the progress journal and the stage
 * agents' transcripts, writes the full report beside the record and settles
 * a budget stop as `stopped`, resumable.
 */
final class BackgroundWorkflowRunnerTest extends TestCase
{
    use HomeSandboxTrait;

    private string $dir;
    private string $workflows;
    private ?string $pinnedTranscripts = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cc_bg_wf_' . bin2hex(random_bytes(4));
        $this->workflows = $this->dir . '/workflows';
        mkdir($this->workflows, 0o700, true);
        $this->useHomeSandbox($this->dir . '/home');
        $this->pinnedTranscripts = SubAgentTranscriptLog::defaultRoot();
        SubAgentTranscriptLog::pinDefaultRoot($this->dir . '/subagents');
    }

    protected function tearDown(): void
    {
        SubAgentTranscriptLog::pinDefaultRoot($this->pinnedTranscripts);
        $this->restoreHomeSandbox();
        $this->removeTree($this->dir);
    }

    public function testAClaimedRunExecutesAndLeavesItsJournalTranscriptsReportAndSummary(): void
    {
        $plan = "name: survey\nstages:\n  - name: look\n    prompt: look around\n";
        $runId = $this->claim($plan);
        $provider = new ScriptedProvider([new CompleteResponse(content: 'looked: all fine', tokensUsed: 40)]);

        $exit = $this->runner(['kind' => 'workflow', 'workflowRun' => $runId, 'workflowsPath' => $this->workflows])
            ->executeTask($this->backend($provider));

        $buffer = $this->buffer();
        self::assertSame(0, $exit, $buffer);
        $report = WorkflowRunSidecars::reportPath($this->recordDir(), $runId);
        self::assertStringContainsString("Workflow 'survey' completed: 1 of 1 stage succeeded", $buffer);
        self::assertStringContainsString('  look: completed · 1/1 agents ok', $buffer);
        self::assertStringContainsString('Full report (every stage row; each stage\'s whole output is in its capture file): ' . $report, $buffer);
        self::assertStringEndsWith("[session:task:complete]\n", $buffer);

        self::assertFileExists($report);
        self::assertSame(0o600, fileperms($report) & 0o777, 'the report is private');
        self::assertStringContainsString('looked: all fine', (string) file_get_contents($report));

        $events = array_map(
            static fn (string $line): string => (string) (json_decode($line, true)['e'] ?? ''),
            array_values(array_filter(explode("\n", (string) file_get_contents(WorkflowProgressJournal::pathFor($this->recordDir(), $runId))))),
        );
        self::assertSame(['run', 'stage', 'agent', 'agent', 'stage', 'end'], $events, 'run, stage start, agent start and settle, stage end, run end');

        $transcripts = glob($this->dir . '/subagents/' . $runId . '/*') ?: [];
        self::assertCount(1, $transcripts, 'the stage agent kept a transcript under the run: ' . implode(', ', array_map('basename', $transcripts)));
        self::assertStringContainsString('look around', (string) file_get_contents($transcripts[0]));
    }

    /** Nobody watches a daemon's engine, so what it announces goes to the journal at once and into the summary. */
    public function testWhatTheRunAnnouncesIsInTheJournalAndTheSummary(): void
    {
        $runId = $this->claim("name: loud\nstages:\n  - {name: a, prompt: go, announce: 'a said {{a.output}}'}\n  - {name: b, prompt: go}\n");
        $provider = new ScriptedProvider([new CompleteResponse(content: 'yes', tokensUsed: 100), new CompleteResponse(content: 'no', tokensUsed: 100)]);

        $this->runner(['kind' => 'workflow', 'workflowRun' => $runId, 'workflowsPath' => $this->workflows, 'budget' => '50'])
            ->executeTask($this->backend($provider));

        $announced = WorkflowStepFeed::forRun($this->recordDir(), $runId)->drain()->announcements();
        self::assertSame(['announce', 'budget'], array_column($announced, 'kind'));
        self::assertSame(['line' => 'a said yes', 'kind' => 'announce', 'stage' => 'a'], $announced[0]);
        self::assertStringContainsString("Announcements:\n  - a said yes\n  - Stage 'b': budget exhausted", $this->buffer());
    }

    public function testTheSummaryListsTheNewestAnnouncementsAndCountsTheRest(): void
    {
        $workflow = (new WorkflowRegistry())->fromYamlString("name: w\nstages:\n  - {name: a, prompt: go}\n");
        $result = new WorkflowResult('plan-00000001-1', WorkflowStatus::Completed, announcements: array_map(static fn (int $n): string => "line {$n}", range(1, 13)));

        $summary = BackgroundWorkflowRun::summary($workflow, $result, null, '/records');

        self::assertStringContainsString("Announcements:\n  - (3 earlier ones are in the full report)\n  - line 4\n", $summary);
        self::assertStringContainsString("  - line 13\n", $summary);
    }

    public function testAResumeRunsTheEditedPlanTheCallerStagedNotTheStoredOne(): void
    {
        $runId = $this->claim("name: edit\nstages:\n  - name: a\n    prompt: alpha task\n");
        $token = WorkflowResumeRequest::write($this->recordDir(), $runId, "name: edit\nstages:\n  - name: a\n    prompt: beta task\n", null);
        $provider = new ScriptedProvider([new CompleteResponse(content: 'ok')]);

        $exit = $this->runner(['kind' => 'workflow', 'workflowRun' => $runId, 'resumeToken' => $token, 'workflowsPath' => $this->workflows])
            ->executeTask($this->backend($provider));

        self::assertSame(0, $exit, $this->buffer());
        $sent = implode("\n", array_map(static fn ($message): string => (string) $message->content(), $provider->requests[0]->messages));
        self::assertStringContainsString('beta task', $sent, 'the edit is what ran');
        self::assertStringNotContainsString('alpha task', $sent);
        self::assertFileDoesNotExist(WorkflowResumeRequest::pathFor($this->recordDir(), $runId), 'the request is consumed');
    }

    /**
     * A daemon whose run another live process is already driving is refused
     * before it touches anything: the edit staged for it stays staged, and
     * the live run's journal gets no line from it.
     */
    public function testARefusedSecondDriverLeavesTheStagedEditAndTheJournalAlone(): void
    {
        $runId = $this->claim("name: two\nstages:\n  - name: a\n    prompt: alpha\n");
        $other = SleeperChild::start();
        try {
            $started = BackgroundSupervisor::procStartTime($other->pid);
            if ($started === null) {
                self::markTestSkipped('no /proc start time to prove the holder with');
            }
            file_put_contents(WorkflowRunLease::pathFor($this->recordDir(), $runId), (string) json_encode(['runId' => $runId, 'pid' => $other->pid, 'pidStartedAt' => $started]));
            $journal = WorkflowProgressJournal::forRun($this->recordDir(), $runId);
            $journal->runStarted($runId, 'two', ['a']);
            $journal->agentStarted('a-1', 'coder');
            $before = (string) file_get_contents($journal->path());
            $token = WorkflowResumeRequest::write($this->recordDir(), $runId, "name: two\nstages:\n  - name: a\n    prompt: beta\n", null);
            $provider = new ScriptedProvider([new CompleteResponse(content: 'ok')]);

            $exit = $this->runner(['kind' => 'workflow', 'workflowRun' => $runId, 'resumeToken' => $token, 'workflowsPath' => $this->workflows])
                ->executeTask($this->backend($provider));

            self::assertSame(1, $exit);
            self::assertStringContainsString('is running in another process (pid ' . $other->pid . ')', $this->buffer());
            self::assertFileExists(WorkflowResumeRequest::pathFor($this->recordDir(), $runId), 'the loser did not eat the edit');
            self::assertSame($before, (string) file_get_contents($journal->path()), 'the loser wrote nothing into the live run\'s journal');
            self::assertSame([], $provider->requests);
        } finally {
            $other->stop();
        }
    }

    /**
     * An edit staged for an earlier daemon that never took it is not run by
     * a later id-only resume: that daemon runs the stored plan, and the stale
     * edit is gone.
     */
    public function testALaterDaemonNeverRunsAnEditStagedForAnother(): void
    {
        $runId = $this->claim("name: stale\nstages:\n  - name: a\n    prompt: stored plan\n");
        WorkflowResumeRequest::write($this->recordDir(), $runId, "name: stale\nstages:\n  - name: a\n    prompt: STALE edit\n", null);
        $provider = new ScriptedProvider([new CompleteResponse(content: 'ok')]);

        $exit = $this->runner(['kind' => 'workflow', 'workflowRun' => $runId, 'workflowsPath' => $this->workflows])
            ->executeTask($this->backend($provider));

        self::assertSame(0, $exit, $this->buffer());
        $sent = implode("\n", array_map(static fn ($message): string => (string) $message->content(), $provider->requests[0]->messages));
        self::assertStringContainsString('stored plan', $sent);
        self::assertStringNotContainsString('STALE edit', $sent);
        self::assertFileDoesNotExist(WorkflowResumeRequest::pathFor($this->recordDir(), $runId));
    }

    /** A spawn whose run id climbs out of the record directory is refused before any path is built. */
    public function testARunIdThatClimbsIsRefusedBeforeAnyFileIsWritten(): void
    {
        $exit = $this->runner(['kind' => 'workflow', 'workflowRun' => '../../outside/evil', 'workflowsPath' => $this->workflows])
            ->executeTask($this->backend(new ScriptedProvider([])));

        self::assertSame(1, $exit);
        self::assertStringContainsString('[session:task:failed] background workflow: the spawn named no valid Workflow-tool run ID', $this->buffer());
        self::assertDirectoryDoesNotExist($this->dir . '/outside');
        self::assertDirectoryDoesNotExist($this->dir . '/workflows/outside');
        self::assertFalse(WorkflowRunId::isValid('../../outside/evil'));
    }

    /**
     * SIGTERM — how `/bg stop`, `Subagents cancel` and `/workflow pause`
     * reach a daemon run — mid-stage writes a clean pause record, puts the
     * resume line in the session buffer and exits with the stopped code,
     * instead of killing the run with nothing recorded.
     */
    public function testSigtermMidStagePausesTheRunResumably(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill') || !\function_exists('proc_open')) {
            self::markTestSkipped('needs ext-pcntl, ext-posix and proc_open');
        }
        $runId = $this->claim("name: sig\nstages:\n  - name: a\n    prompt: grep it\n");
        $script = $this->dir . '/daemon.php';
        file_put_contents($script, self::sigtermChild());
        $log = $this->dir . '/daemon.log';
        $child = proc_open(
            [PHP_BINARY, $script, \dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php', $this->dir, $runId],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            ['HOME' => $this->dir . '/home'] + getenv(),
        );
        self::assertIsResource($child);
        fclose($pipes[0]);
        $pid = (int) proc_get_status($child)['pid'];
        $exit = null;
        try {
            for ($i = 0; $i < 2000 && !is_file($this->dir . '/in-stage'); $i++) {
                if (!proc_get_status($child)['running']) {
                    break;
                }
                SupervisorPump::pace(0.01);
            }
            self::assertFileExists($this->dir . '/in-stage', (string) @file_get_contents($log));

            posix_kill($pid, SIGTERM);
            for ($i = 0; $i < 2000; $i++) {
                $status = proc_get_status($child);
                if (!$status['running']) {
                    $exit = $status['signaled'] ? -$status['termsig'] : $status['exitcode'];
                    break;
                }
                SupervisorPump::pace(0.01);
            }
        } finally {
            if (proc_get_status($child)['running']) {
                posix_kill($pid, SIGKILL);
            }
            proc_close($child);
        }

        self::assertSame(3, $exit, 'the stopped exit, not a signal death: ' . (string) @file_get_contents($log));
        $buffer = $this->buffer();
        self::assertStringContainsString('[session:task:stopped] workflow run ' . $runId . ' was stopped by signal and stays resumable', $buffer);
        self::assertStringContainsString('resumeFrom ' . $runId, $buffer);
        $record = json_decode((string) @file_get_contents($this->recordDir() . '/' . $runId . '.json'), true);
        self::assertIsArray($record, 'a pause record was written');
        self::assertTrue($record['pausedCleanly'] ?? null);
    }

    public function testABudgetStopSettlesStoppedAndResumable(): void
    {
        $plan = "name: tri\nstages:\n  - name: a\n    prompt: do a\n  - name: b\n    prompt: do b\n  - name: c\n    prompt: do c\n";
        $runId = $this->claim($plan);
        $provider = new ScriptedProvider([
            new CompleteResponse(content: 'a done', tokensUsed: 100),
            new CompleteResponse(content: 'b done', tokensUsed: 100),
            new CompleteResponse(content: 'c done', tokensUsed: 100),
        ]);

        $exit = $this->runner(['kind' => 'workflow', 'workflowRun' => $runId, 'workflowsPath' => $this->workflows, 'budget' => '150'])
            ->executeTask($this->backend($provider));

        $buffer = $this->buffer();
        self::assertSame(3, $exit, $buffer);
        self::assertStringContainsString("Workflow 'tri' paused", $buffer);
        self::assertStringContainsString('[session:task:stopped] workflow run ' . $runId . ' paused', $buffer);
        self::assertStringContainsString('resumeFrom ' . $runId, $buffer);
        self::assertStringNotContainsString('[session:task:failed]', $buffer);
    }

    /**
     * The daemon's own gate is bypass here; the session that launched the run
     * was in plan mode, so no stage may write.
     */
    public function testTheRunExecutesUnderTheDelegatingSessionsStricterMode(): void
    {
        foreach (['plan' => 0, '' => 1] as $sessionMode => $writes) {
            $runId = $this->claim("name: w{$writes}\nstages:\n  - name: a\n    prompt: write x\n");
            $write = self::probe('Write');
            $provider = new ScriptedProvider([
                new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Write', ['file_path' => 'x.txt', 'content' => 'x'])]),
                new CompleteResponse(content: 'done'),
            ]);
            $delegation = ['kind' => 'workflow', 'workflowRun' => $runId, 'workflowsPath' => $this->workflows];
            if ($sessionMode !== '') {
                $delegation['permissionMode'] = $sessionMode;
            }

            $this->runner($delegation)->executeTask($this->backend($provider, [$write]));

            self::assertCount($writes, $write->calls, $sessionMode === ''
                ? 'with no session mode the daemon\'s own gate decides (control)'
                : 'a plan-mode session\'s background workflow cannot write');
            @unlink($this->dir . '/session.buffer');
        }
    }

    /**
     * A stop reaches a daemon run as SIGTERM. The run must be holding its
     * pause handler then — otherwise the default action kills the worker with
     * no pause record, and the run cannot resume from where it stood.
     */
    public function testTheDaemonRunHoldsItsPauseHandlerWhileStagesExecute(): void
    {
        if (!\function_exists('pcntl_signal_get_handler')) {
            self::markTestSkipped('needs ext-pcntl');
        }
        $before = pcntl_signal_get_handler(SIGTERM);
        $runId = $this->claim("name: sig\nstages:\n  - name: a\n    prompt: grep it\n");
        $grep = self::probe('Grep');
        $seen = null;
        $grep->during = static function () use (&$seen): void {
            $seen = pcntl_signal_get_handler(SIGTERM);
        };
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Grep', ['pattern' => 'x'])]),
            new CompleteResponse(content: 'done'),
        ]);

        $exit = $this->runner(['kind' => 'workflow', 'workflowRun' => $runId, 'workflowsPath' => $this->workflows])
            ->executeTask($this->backend($provider, [$grep]));

        self::assertSame(0, $exit, $this->buffer());
        self::assertInstanceOf(\Closure::class, $seen, 'SIGTERM pauses the run instead of killing it');
        self::assertSame($before, pcntl_signal_get_handler(SIGTERM), 'and the handler is put back after');
    }

    /**
     * Stopping a daemon's worker ends the processes the worker started too —
     * a forked stage agent or a command it ran is not left working alone.
     */
    public function testStoppingTheWorkerEndsWhatItLeftRunning(): void
    {
        if (!\function_exists('posix_kill') || !\function_exists('pcntl_waitpid') || !is_dir('/proc/self')) {
            self::markTestSkipped('needs ext-posix, ext-pcntl and /proc');
        }
        $worker = proc_open(['sh', '-c', 'sleep 30 & wait'], [], $pipes);
        self::assertIsResource($worker);
        $workerPid = (int) proc_get_status($worker)['pid'];
        $orphan = null;
        for ($i = 0; $i < 200 && $orphan === null; $i++) {
            $orphan = \SugarCraft\Code\Support\ProcessTree::descendants($workerPid)[0] ?? null;
            if ($orphan === null) {
                \SugarCraft\Code\Tests\Support\SupervisorPump::pace(0.01);
            }
        }
        if ($orphan === null) {
            proc_terminate($worker, 9);
            proc_close($worker);
            self::markTestSkipped('the worker\'s child never appeared');
        }

        try {
            (new \ReflectionMethod(BackgroundSessionRunner::class, 'stopWorker'))
                ->invoke($this->runner(['kind' => 'workflow']), $workerPid);

            $gone = false;
            for ($i = 0; $i < 300 && !$gone; $i++) {
                $stat = \SugarCraft\Code\Support\ProcessTree::stat($orphan);
                $gone = $stat === null || $stat['state'] === 'Z' || $stat['state'] === 'X';
                if (!$gone) {
                    \SugarCraft\Code\Tests\Support\SupervisorPump::pace(0.01);
                }
            }
            self::assertTrue($gone, 'the worker\'s child did not outlive the stop');
            self::assertStringContainsString('[session:task:orphans] stopped 1 process(es) the worker left running', $this->buffer());
        } finally {
            @posix_kill($orphan, 9);
            proc_close($worker);
        }
    }

    public function testTheClampNeverWidensExceptToInheritBypass(): void
    {
        $at = static fn (PermissionMode $mode): EngineBackend => EngineBackend::new(new ScriptedProvider([]), 'm')->withPermissionGate(new PermissionGate($mode));

        self::assertSame(PermissionMode::Plan, DelegatedPermissionGate::clamp($at(PermissionMode::BypassPermissions), 'plan', 'x')->permissionGate()?->mode(), 'a stricter session governs');
        self::assertSame(PermissionMode::Plan, DelegatedPermissionGate::clamp($at(PermissionMode::Plan), 'default', 'x')->permissionGate()?->mode(), 'a looser session does not widen');
        self::assertSame(PermissionMode::BypassPermissions, DelegatedPermissionGate::clamp($at(PermissionMode::Default), 'bypass-permissions', 'x')->permissionGate()?->mode(), 'bypass is inherited');
        $auto = DelegatedPermissionGate::clamp(EngineBackend::new(new ScriptedProvider([]), 'm')->withPermissionGate(
            new PermissionGate(PermissionMode::BypassPermissions, [], new \SugarCraft\Code\Permissions\SafetyClassifier()),
        ), 'auto', 'x')->permissionGate();
        self::assertSame(PermissionMode::Auto, $auto?->mode());
        self::assertNull($auto->toggledFrom(), 'there is no looser mode to go back to');
        $make = new \SugarCraft\Code\ToolCall('Bash', ['command' => 'make test']);
        self::assertSame(\SugarCraft\Code\Permissions\PermissionDecision::Allow, $auto->evaluate($make), 'auto judges with its classifier');
        self::assertSame(\SugarCraft\Code\Permissions\PermissionDecision::Allow, DelegatedPermissionGate::foresee(new PermissionGate(PermissionMode::Auto, [], new \SugarCraft\Code\Permissions\SafetyClassifier()))->evaluate($make));
        $unchanged = $at(PermissionMode::Default);
        self::assertSame($unchanged, DelegatedPermissionGate::clamp($unchanged, '', 'x'), 'no session mode changes nothing');
    }

    private function claim(string $plan): string
    {
        $engine = WorkflowTool::backgroundEngine(EngineBackend::new(new ScriptedProvider([]), 'm'), '', new WorkflowRegistry($this->workflows));

        return $engine->claimPlanRun($plan);
    }

    /** @param list<Tool> $tools */
    private function backend(ScriptedProvider $provider, array $tools = []): EngineBackend
    {
        return EngineBackend::new($provider, 'm')
            ->withoutHooks()
            ->withTools($tools)
            ->withRoot($this->dir)
            ->withPermissionGate(new PermissionGate(PermissionMode::BypassPermissions));
    }

    /** @param array<string, string> $delegation */
    private function runner(array $delegation): BackgroundSessionRunner
    {
        return new BackgroundSessionRunner(
            sessionId: 'sess_20261218120000_abcdef01',
            socketPath: $this->dir . '/s.sock',
            bufferPath: $this->dir . '/session.buffer',
            task: 'Run the stored workflow plan',
            workingDirectory: $this->dir,
            delegation: $delegation,
        );
    }

    private function recordDir(): string
    {
        return $this->workflows . '/.running';
    }

    private function buffer(): string
    {
        return (string) @file_get_contents($this->dir . '/session.buffer');
    }

    /** @return Tool&object{calls: list<array<string, mixed>>, during: ?\Closure} */
    private static function probe(string $name): Tool
    {
        return new class ($name) implements Tool {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            /** Run while the call executes, to look at the run from inside a step. */
            public ?\Closure $during = null;

            public function __construct(private string $name)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function description(): string
            {
                return 'records its calls';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                $id = (string) ($args['id'] ?? '');
                unset($args['id']);
                $this->calls[] = $args;
                if ($this->during !== null) {
                    ($this->during)();
                }

                return new ToolResult(toolCallId: $id, content: 'wrote it');
            }
        };
    }

    /**
     * The daemon side of the SIGTERM test, as its own process: it runs the
     * claimed plan through the runner with a `Grep` that marks the stage as
     * under way and then waits to be signalled. Its own alarm is a second
     * leash, so a child the test lost can never outlive the run.
     */
    private static function sigtermChild(): string
    {
        return <<<'PHP'
            <?php

            declare(strict_types=1);

            require $argv[1];

            use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
            use SugarCraft\Code\Backend\EngineBackend;
            use SugarCraft\Code\Background\BackgroundSessionRunner;
            use SugarCraft\Code\Permissions\PermissionGate;
            use SugarCraft\Code\Permissions\PermissionMode;
            use SugarCraft\Code\Providers\CompleteResponse;
            use SugarCraft\Code\Tests\Support\ScriptedProvider;
            use SugarCraft\Code\Tests\Support\SupervisorPump;
            use SugarCraft\Code\Tools\Tool;
            use SugarCraft\Code\Tools\ToolCall;
            use SugarCraft\Code\Tools\ToolResult;

            [, , $dir, $runId] = $argv;
            pcntl_alarm(60);
            SubAgentTranscriptLog::pinDefaultRoot($dir . '/subagents');
            $grep = new class ($dir) implements Tool {
                public function __construct(private string $dir)
                {
                }

                public function name(): string
                {
                    return 'Grep';
                }

                public function description(): string
                {
                    return 'waits';
                }

                public function inputSchema(): array
                {
                    return ['type' => 'object', 'properties' => []];
                }

                public function execute(array $args): ToolResult
                {
                    touch($this->dir . '/in-stage');
                    for ($i = 0; $i < 6000; $i++) {
                        SupervisorPump::pace(0.01);
                    }

                    return new ToolResult(toolCallId: (string) ($args['id'] ?? ''), content: 'never signalled');
                }
            };
            $provider = new ScriptedProvider([
                new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Grep', ['pattern' => 'x'])]),
                new CompleteResponse(content: 'done'),
            ]);
            $backend = EngineBackend::new($provider, 'm')->withoutHooks()->withTools([$grep])->withRoot($dir)
                ->withPermissionGate(new PermissionGate(PermissionMode::BypassPermissions));
            $runner = new BackgroundSessionRunner(
                sessionId: 'sess_20261218120000_abcdef01',
                socketPath: $dir . '/s.sock',
                bufferPath: $dir . '/session.buffer',
                task: 'Run the stored workflow plan',
                workingDirectory: $dir,
                delegation: ['kind' => 'workflow', 'workflowRun' => $runId, 'workflowsPath' => $dir . '/workflows'],
            );
            exit($runner->executeTask($backend));
            PHP;
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);

            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }
}
