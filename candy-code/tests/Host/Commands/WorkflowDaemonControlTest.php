<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Commands;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\BackgroundSessionStoppedMsg;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundStopOutcome;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandEffectKind;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
use SugarCraft\Code\Host\Commands\WorkflowDaemonControl;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tests\Support\SleeperChild;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowRunRetention;

/**
 * `/workflow pause|resume <runId>` reach runs the session daemon executes: a
 * pause stops the run's daemon session (which records a resumable pause), a
 * resume of an ask-free plan run hands it back to the daemon, and a resume of
 * a run the daemon still drives is refused rather than run twice.
 */
final class WorkflowDaemonControlTest extends TestCase
{
    use HomeSandboxTrait;

    private string $dir;
    private string $workflows;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cc_wf_ctl_' . bin2hex(random_bytes(4));
        $this->workflows = $this->dir . '/workflows';
        mkdir($this->workflows, 0o700, true);
        $this->useHomeSandbox($this->dir . '/home');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        $this->removeTree($this->dir);
    }

    public function testPauseStopsTheDaemonSessionThatRunsTheRun(): void
    {
        if (!\function_exists('posix_getuid')) {
            self::markTestSkipped('the session index needs ext-posix');
        }
        $daemon = SleeperChild::start();
        $pid = $daemon->pid;
        try {
            $supervisor = new BackgroundSupervisor(tempRoot: $this->dir);
            $this->indexRecord('sess_20261218120000_cafe0001', 'plan-0000000a-1', $pid);

            $result = (new WorkflowCommand())->run($this->context($supervisor), '/workflow pause plan-0000000a-1');

            self::assertSame(
                Lang::t('host.workflow.pause_background', ['id' => 'plan-0000000a-1', 'session' => 'sess_20261218120000_cafe0001']),
                self::lastRow($result),
            );
            $effect = $result->effects[0] ?? null;
            self::assertNotNull($effect);
            self::assertSame(CommandEffectKind::Async, $effect->kind);
            self::assertTrue($effect->armsBackgroundPoll());
            $stopped = null;
            ($effect->run())()->then(static function (mixed $msg) use (&$stopped): void {
                $stopped = $msg;
            });
            self::assertInstanceOf(BackgroundSessionStoppedMsg::class, $stopped);
            self::assertSame(BackgroundStopOutcome::StoppedViaSignal, $stopped->outcome);
            self::assertSame(SIGTERM, $daemon->endedBySignal(), 'the daemon received the stop');
        } finally {
            $daemon->stop();
        }
    }

    public function testPauseOfARunNoDaemonHoldsKeepsTheEnginesPause(): void
    {
        $result = (new WorkflowCommand())->run($this->context(new BackgroundSupervisor(tempRoot: $this->dir)), '/workflow pause plan-0000000b-1');

        self::assertSame([], array_filter($result->effects, static fn ($effect): bool => $effect->kind === CommandEffectKind::Async));
    }

    public function testResumeOfAnAskFreePlanRunGoesBackToTheDaemon(): void
    {
        $runId = $this->claim();
        touch($this->workflows . '/.running/' . $runId . '.plan', time() - 30 * 86_400);

        $result = (new WorkflowCommand())->run($this->context(new BackgroundSupervisor(tempRoot: $this->dir)), '/workflow resume ' . $runId);

        self::assertSame(Lang::t('host.workflow.resume_background', ['id' => $runId]), self::lastRow($result));
        self::assertSame(CommandEffectKind::Async, $result->effects[0]->kind ?? null);
        self::assertTrue($result->effects[0]->armsBackgroundPoll());
        self::assertSame([], WorkflowRunRetention::in($this->workflows . '/.running', 0, static fn (): bool => false)->prune('another'), 'an old run stays while its daemon starts');
    }

    public function testResumeIsRefusedWhileTheDaemonStillRunsTheRun(): void
    {
        $runId = $this->claim();
        $supervisor = new BackgroundSupervisor(tempRoot: $this->dir);
        $supervisor->addSession(new BackgroundSession(
            id: 'sess_20261218120000_cafe0002',
            name: 'workflow: ctl',
            agent: new Agent(name: 'workflow', description: 'd', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'run it',
            workingDirectory: $this->dir,
            tags: ['workflow', 'workflow-run:' . $runId],
            status: BackgroundSessionStatus::Running,
        ));

        $result = (new WorkflowCommand())->run($this->context($supervisor), '/workflow resume ' . $runId);

        self::assertStringContainsString('is already running in the background as session sess_20261218120000_cafe0002', self::lastRow($result));
        self::assertSame([], $result->effects, 'nothing was started');
    }

    public function testResumeOfAPlanThatCouldAskStaysInTheForeground(): void
    {
        $runId = $this->claim();

        $result = (new WorkflowCommand())->run($this->context(new BackgroundSupervisor(tempRoot: $this->dir), [self::probe('Bash')]), '/workflow resume ' . $runId);

        self::assertSame(CommandEffectKind::OccupyTurn, $result->effects[0]->kind ?? null, 'it resumes here, where a question can be asked');
    }

    /**
     * The control answers null — the command keeps its in-process path — for
     * what is not a daemon's business: no run id to pause, or a resume id
     * that is not a plan run's (one that climbs out of the record directory
     * among them, which never reaches a daemon spawn).
     */
    public function testTheControlLeavesWhatIsNotADaemonRunToTheCommand(): void
    {
        $context = $this->context(new BackgroundSupervisor(tempRoot: $this->dir));
        $registry = new WorkflowRegistry($this->workflows);

        self::assertNull(WorkflowDaemonControl::pause($context, '/workflow pause', ''));
        self::assertNull(WorkflowDaemonControl::resume($context, '/workflow resume x', 'plan-00000001-1/../../evil', $registry));
        self::assertNull(WorkflowDaemonControl::resume($context, '/workflow resume x', 'deploy-1', $registry));
        self::assertInstanceOf(CommandResult::class, WorkflowDaemonControl::resume($context, '/workflow resume x', $this->claim(), $registry));
    }

    private function claim(): string
    {
        return $this->engine()->claimPlanRun("name: ctl\nstages:\n  - name: a\n    prompt: go\n");
    }

    private function engine(): WorkflowEngine
    {
        return WorkflowTool::backgroundEngine(EngineBackend::new(new ScriptedProvider([]), 'm'), '', new WorkflowRegistry($this->workflows));
    }

    /** @param list<Tool> $tools */
    private function context(BackgroundSupervisor $supervisor, array $tools = []): CommandContext
    {
        return CommandContext::new(
            sessionId: 'conv-1',
            root: $this->dir,
            backend: EngineBackend::new(new ScriptedProvider([]), 'm')->withTools($tools)->withSessionId('conv-1'),
            workflowEngine: $this->engine(),
            backgroundSupervisor: $supervisor,
        );
    }

    private function indexRecord(string $id, string $runId, int $pid): void
    {
        $dir = $this->dir . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . posix_getuid() . BackgroundSupervisor::INDEX_DIR_SUFFIX;
        if (!is_dir($dir)) {
            mkdir($dir, 0o700);
        }
        $startTime = BackgroundSupervisor::procStartTime($pid);
        if ($startTime === null) {
            self::markTestSkipped('no /proc start time to prove liveness with');
        }
        file_put_contents($dir . '/' . $id . '.json', (string) json_encode([
            'id' => $id,
            'name' => 'workflow: ctl',
            'tags' => ['workflow', 'workflow-run:' . $runId, BackgroundSession::PARENT_TAG_PREFIX . 'conv-1'],
            'createdAt' => 1_766_000_000,
            'pid' => $pid,
            'startTime' => $startTime,
        ]));
    }

    private static function lastRow(CommandResult $result): string
    {
        $rows = $result->rows;
        $last = end($rows);

        return $last === false ? '' : $last->content;
    }

    private static function probe(string $name): Tool
    {
        return new class ($name) implements Tool {
            public function __construct(private string $toolName)
            {
            }

            public function name(): string
            {
                return $this->toolName;
            }

            public function description(): string
            {
                return 'probe';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                return new ToolResult('', 'ok');
            }
        };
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
