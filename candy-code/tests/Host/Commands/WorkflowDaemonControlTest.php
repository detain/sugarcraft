<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Commands;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\BackgroundSessionSpawnedMsg;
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
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tests\Support\SleeperChild;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\ResumableRuns;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResumeRequest;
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

    /** A saved workflow's run the daemon had is found by the workflow's name, and goes back to the daemon. */
    public function testANameTakesUpTheRunTheDaemonHadOfThatWorkflow(): void
    {
        $engine = $this->engine();
        $runId = $engine->claimPlanRun("name: ship\nstages:\n  - name: a\n    prompt: go\n", saved: 'ship');
        $directory = $engine->runRecordDirectory();
        WorkflowProgressJournal::forRun($directory, $runId)->runStarted($runId, 'ship', ['a'], 'conv-1', ResumableRuns::place(null));
        file_put_contents($directory . '/' . $runId . '.json', json_encode(['workflowId' => $runId, 'planRun' => true, 'status' => 'failed']));

        $context = $this->context(new BackgroundSupervisor(tempRoot: $this->dir));
        file_put_contents($this->workflows . '/ship.yaml', "name: ship\nstages:\n  - name: a\n    prompt: go\n");
        $result = (new WorkflowCommand())->run($context, '/workflow resume ship');

        self::assertSame(Lang::t('host.workflow.resume_background', ['id' => $runId]), self::lastRow($result));

        $edited = "name: ship\nstages:\n  - name: a\n    prompt: go on\n";
        file_put_contents($this->workflows . '/ship.yaml', $edited);
        $context = $this->context(new BackgroundSupervisor(tempRoot: $this->dir));
        $result = (new WorkflowCommand())->run($context, '/workflow resume ship');

        self::assertSame(Lang::t('host.workflow.resume_background', ['id' => $runId]) . ' ' . Lang::t('host.workflow.resume_edited', ['name' => 'ship']), self::lastRow($result));
        $token = json_decode((string) file_get_contents(WorkflowResumeRequest::pathFor($directory, $runId)), true)['token'];
        self::assertSame(['plan' => $edited, 'saved' => 'ship', 'context' => null], WorkflowResumeRequest::take($directory, $runId, $token), 'what the daemon is handed');

        unlink($this->workflows . '/ship.yaml');
        $context = $this->context(new BackgroundSupervisor(tempRoot: $this->dir));
        $result = (new WorkflowCommand())->run($context, '/workflow resume ship');
        self::assertStringContainsString('its workflow\'s file was called "ship", and no workflow has that name here any more', self::lastRow($result));
        self::assertSame([], $result->effects);
    }

    /** The daemon asked for first has no session and no lease yet. */
    public function testASecondResumeIsRefusedWhileTheFirstOnesDaemonStarts(): void
    {
        $runId = $this->claim();
        $supervisor = new BackgroundSupervisor(tempRoot: $this->dir);
        $context = $this->context($supervisor);
        $first = (new WorkflowCommand())->run($context, '/workflow resume ' . $runId);
        $settled = null;
        ($first->effects[0]->run())()->then(static function (mixed $msg) use (&$settled): void {
            $settled = $msg;
        });
        try {
            $second = (new WorkflowCommand())->run($context, '/workflow resume ' . $runId);

            self::assertMatchesRegularExpression("/Workflow '{$runId}' is being resumed in the background already, as session sess_\\w+/", self::lastRow($second));
            self::assertSame([], $second->effects);
        } finally {
            $supervisor->teardown();
        }
        self::assertInstanceOf(BackgroundSessionSpawnedMsg::class, $settled);
        $third = (new WorkflowCommand())->run($context, '/workflow resume ' . $runId);
        self::assertSame(CommandEffectKind::Async, $third->effects[0]->kind ?? null, 'one that did not start is in nobody\'s way');
    }

    /** Two clients of a server ask in one instant: the daemon is launched after both were answered. */
    public function testOnlyOneOfTheResumesOfOneInstantGoesAhead(): void
    {
        $runId = $this->claim();
        $supervisor = new BackgroundSupervisor(tempRoot: $this->dir);
        $answers = array_map(
            fn (): CommandResult => (new WorkflowCommand())->run($this->context($supervisor), '/workflow resume ' . $runId),
            [1, 2, 3],
        );

        self::assertSame(Lang::t('host.workflow.resume_background', ['id' => $runId]), self::lastRow($answers[0]));
        self::assertCount(1, $answers[0]->effects);
        foreach ([$answers[1], $answers[2]] as $answer) {
            self::assertStringContainsString("Workflow '{$runId}' is being resumed in the background already", self::lastRow($answer));
            self::assertSame([], $answer->effects);
        }
        self::assertSame(CommandEffectKind::Async, (new WorkflowCommand())->run($this->context($supervisor), '/workflow resume ' . $this->claim())->effects[0]->kind ?? null, 'another run is not in question');
    }

    /** An answer whose launch never ran (its client went away) is in nobody's way. */
    public function testAResumeThatNeverLaunchedCanBeAskedForAgainAtOnce(): void
    {
        $runId = $this->claim();
        $supervisor = new BackgroundSupervisor(tempRoot: $this->dir);
        $ask = fn (): CommandResult => (new WorkflowCommand())->run($this->context($supervisor), '/workflow resume ' . $runId);

        $dropped = $ask();
        self::assertSame([], $ask()->effects, 'while it may still launch, one is enough');
        unset($dropped);

        self::assertSame(CommandEffectKind::Async, $ask()->effects[0]->kind ?? null);
    }

    /** What the user has to put right first is said where the resume is offered. */
    public function testTheStatusSaysWhenTheFileOfTheWorkflowIsGone(): void
    {
        $engine = $this->engine();
        $runId = $engine->claimPlanRun("name: ship\nstages:\n  - name: a\n    prompt: go\n", saved: 'ship');
        file_put_contents($engine->runRecordDirectory() . '/' . $runId . '.json', json_encode(['workflowId' => $runId, 'planRun' => true, 'savedAs' => 'ship', 'status' => 'failed']));
        $status = fn (): string => self::lastRow((new WorkflowCommand())->run($this->context(new BackgroundSupervisor(tempRoot: $this->dir)), '/workflow status ship'));
        self::assertStringEndsWith("\nWorkflow run {$runId} cannot go on: its workflow's file was called \"ship\", and no workflow has that name here any more. The run is kept: put the file back, or give it that name again, and resume then", $status());

        file_put_contents($this->workflows . '/ship.yaml', "name: ship\nstages:\n  - name: a\n    prompt: go\n");
        self::assertStringEndsWith("\n" . Lang::t('host.workflow.report.continue', ['id' => $runId]), $status());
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
        self::assertStringStartsWith('The workflow runs in this turn, not in the background: stage "a" ', self::lastRow($result));
    }

    /** The turn is free at once: the run is claimed with its context and handed to the daemon. */
    public function testARunOfAYamlWorkflowGoesToTheDaemon(): void
    {
        $this->saved('ship.yaml', "name: ship\nstages:\n  - {name: each, type: map, from: {context: rows}, steps: [{name: s, prompt: 'do {{item}} {{missing}}'}]}\n");
        file_put_contents($this->dir . '/rows.json', '["a", "b"]');

        $result = (new WorkflowCommand())->run($this->context(new BackgroundSupervisor(tempRoot: $this->dir)), '/workflow run ship rows:=@rows.json who=me');

        self::assertSame([CommandEffectKind::Async], array_map(static fn ($effect): CommandEffectKind => $effect->kind, $result->effects));
        self::assertTrue($result->effects[0]->armsBackgroundPoll());
        $plans = glob($this->savedWorkflows() . '/.running/*.plan') ?: [];
        self::assertCount(1, $plans);
        $runId = basename($plans[0], '.plan');
        self::assertStringStartsWith(Lang::t('host.workflow.run_background', ['name' => 'ship', 'id' => $runId]) . "\n\n1 lint warning:\n", self::lastRow($result));
        $stored = json_decode((string) file_get_contents($plans[0]), true);
        self::assertSame(['rows' => ['a', 'b'], 'who' => 'me'], $stored['context']);
        self::assertSame('conv-1', $stored['session'], 'the summary comes back to this conversation');
        self::assertStringContainsString('name: ship', $stored['plan']);
        self::assertTrue($stored['saved'], 'the user\'s own workflow, so no agent\'s lists hold its stages');
        self::assertTrue($stored['byUser']);
    }

    /** The engine a slash command gets has no session of its own; the run is the conversation's all the same, so its lists show it. */
    public function testARunAndAResumeNameTheConversationTheyWereTypedIn(): void
    {
        $this->saved('ship.yaml', "name: ship\nstages:\n  - {name: a, prompt: go}\n");
        foreach (['/workflow run ship', '/workflow resume ' . $this->claim()] as $command) {
            $result = (new WorkflowCommand())->run($this->context(new BackgroundSupervisor(tempRoot: $this->dir), engineSession: null), $command);

            $spawn = ($result->effects[0] ?? self::fail($command))->run();
            $arguments = (new \ReflectionFunction($spawn))->getStaticVariables()['arguments'] ?? [];
            self::assertContains(BackgroundSession::PARENT_TAG_PREFIX . 'conv-1', $arguments['tags'] ?? [], $command);
            self::assertSame('conv-1', $arguments['delegation']['scope'] ?? null, $command);
        }
    }

    /** @return iterable<string, array{string, bool, bool, string}> the command, whether the plan could ask, whether the setting is off, the end of the last row */
    public static function runsInTheTurn(): iterable
    {
        yield 'asked to wait' => ['/workflow run --wait ship', false, false, '/workflow run --wait ship'];
        yield 'asked to wait, after the name' => ['/workflow run ship --wait', false, false, '/workflow run ship --wait'];
        yield 'a plan that could ask' => ['/workflow run ship', true, false, 'stage "a" may ask: Bash.'];
        yield 'the setting off' => ['/workflow run ship', false, true, '/workflow run ship'];
        yield 'a PHP workflow' => ['/workflow run code', false, false, 'not in the background: a PHP workflow has no text to store for a resume.'];
        yield 'a PHP workflow with a YAML one beside it' => ['/workflow run both', false, false, 'not in the background: a PHP workflow has no text to store for a resume.'];
    }

    /** @dataProvider runsInTheTurn */
    public function testARunThatCannotLeaveTheTurnStaysInItAndSaysWhy(string $command, bool $couldAsk, bool $off, string $says): void
    {
        $yaml = "name: ship\nstages:\n  - {name: a, prompt: go}\n";
        $php = "<?php\nreturn SugarCraft\\Code\\Workflows\\WorkflowBuilder::new('code')->stage('a', new SugarCraft\\Code\\Workflows\\WorkflowTask('coder', 'go'));\n";
        $this->saved('ship.yaml', $yaml);
        $this->saved('both.yaml', $yaml);
        $this->saved('both.php', $php);
        $this->saved('code.php', $php);
        if ($off) {
            file_put_contents(\dirname($this->savedWorkflows()) . '/config.json', '{"workflow": {"background": false}, "workflow.background": false}');
        }

        $result = (new WorkflowCommand())->run($this->context(new BackgroundSupervisor(tempRoot: $this->dir), $couldAsk ? [self::probe('Bash')] : []), $command);

        self::assertSame([CommandEffectKind::OccupyTurn], array_map(static fn ($effect): CommandEffectKind => $effect->kind, $result->effects), self::lastRow($result));
        self::assertSame([], glob($this->savedWorkflows() . '/.running/*.plan') ?: [], 'no plan run was claimed');
        self::assertStringEndsWith($says, self::lastRow($result));
    }

    /** @return iterable<string, array{string, ?PermissionMode, CommandEffectKind, string}> the user's config, the mode a server admits its sessions in, where the run goes, what is said */
    public static function configuredModes(): iterable
    {
        yield 'none configured' => ['{}', null, CommandEffectKind::Async, 'Workflow `ship` runs in the background'];
        yield 'one that asks, which the session was switched from' => ['{"permissionMode": "default"}', null, CommandEffectKind::Async, 'Workflow `ship` runs in the background'];
        yield 'a server that names one that asks' => ['{}', PermissionMode::Default, CommandEffectKind::OccupyTurn, 'The workflow runs in this turn, not in the background: stage "a" runs `make test`, which only this session\'s auto mode, not the background\'s default, allows.'];
    }

    /**
     * A session switched to auto runs `make`, and so does its daemon; one that would refuse it is not given the run.
     *
     * @dataProvider configuredModes
     */
    public function testACommandTheDaemonWouldRefuseIsRunHere(string $config, ?PermissionMode $admitted, CommandEffectKind $where, string $says): void
    {
        $this->saved('ship.yaml', "name: ship\nstages:\n  - {name: a, type: command, command: [make, test]}\n");
        file_put_contents(\dirname($this->savedWorkflows()) . '/config.json', $config);
        $supervisor = new BackgroundSupervisor(tempRoot: $this->dir);
        $supervisor->setSpawnPermissionMode($admitted);
        $context = $this->context($supervisor, gate: new PermissionGate(PermissionMode::Auto, [], new SafetyClassifier()));

        $result = (new WorkflowCommand())->run($context, '/workflow run ship');

        self::assertSame($where, $result->effects[0]->kind ?? null, self::lastRow($result));
        self::assertStringStartsWith($says, self::lastRow($result));
    }

    private function savedWorkflows(): string
    {
        return $this->dir . '/home/.candy-code/workflows';
    }

    private function saved(string $file, string $text): void
    {
        if (!is_dir($this->savedWorkflows())) {
            mkdir($this->savedWorkflows(), 0o700, true);
        }
        file_put_contents($this->savedWorkflows() . '/' . $file, $text);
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
    private function context(BackgroundSupervisor $supervisor, array $tools = [], ?PermissionGate $gate = null, ?string $engineSession = 'conv-1'): CommandContext
    {
        $backend = EngineBackend::new(new ScriptedProvider([]), 'm')->withTools($tools)->withSessionId($engineSession);

        return CommandContext::new(
            sessionId: 'conv-1',
            root: $this->dir,
            backend: $gate === null ? $backend : $backend->withPermissionGate($gate),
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
