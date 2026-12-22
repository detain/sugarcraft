<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;
use SugarCraft\Code\Workflows\WorkflowBackgroundLaunch;
use SugarCraft\Code\Workflows\WorkflowResumeRequest;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowRunRetention;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use PHPUnit\Framework\TestCase;

/**
 * The background dispatch decisions of the Workflow tool: what may leave the
 * turn, what must not, and how a run that cannot leave is reported. No test
 * here forks a daemon: the cases that reach the spawn hand it to a recording
 * spawner ({@see WorkflowTool::withBackgroundSpawner()}) and assert the claim
 * and the delegation the daemon would have been given.
 */
final class WorkflowToolBackgroundTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::removeDirectory($root);
        }

        parent::tearDown();
    }

    public function testTheBackgroundInputMustBeABoolean(): void
    {
        $result = $this->tool(new ScriptedProvider([]))->execute(['background' => 'yes', 'plan' => "stages:\n  - name: a\n    prompt: go\n"]);

        self::assertTrue($result->isError());
        self::assertStringContainsString('"background" must be true or false.', $result->content());
    }

    public function testAResumeWithoutItsPlanNeedsTheDaemon(): void
    {
        $result = $this->tool(new ScriptedProvider([]))->execute(['resumeFrom' => 'plan-whatever']);

        self::assertTrue($result->isError());
        self::assertStringContainsString('runs in the background only', $result->content());
    }

    public function testExplicitFalseKeepsTheRunInTheTurnEvenWithADaemonBound(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $result = $this->tool($provider)->withBackgroundSupervisor($this->supervisor())
            ->execute(['background' => false, 'plan' => "stages:\n  - name: a\n    prompt: go\n"]);

        self::assertFalse($result->isError());
        self::assertStringContainsString("Workflow 'plan' completed", $result->content());
        self::assertCount(1, $provider->requests, 'the stage ran in this turn');
    }

    public function testAPlanThatCouldAskRunsInlineWithTheReasonNamed(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $result = $this->tool($provider, [$this->probe('Bash')])->withBackgroundSupervisor($this->supervisor())
            ->execute(['plan' => "stages:\n  - name: build\n    prompt: go\n"]);

        self::assertFalse($result->isError(), 'the run still happens — in the foreground');
        self::assertStringStartsWith('Foreground note: stage "build" may ask', $result->content());
        self::assertStringContainsString('The run executes here instead.', $result->content());
        self::assertCount(1, $provider->requests, 'no daemon was asked to hold the ask');
    }

    public function testADryRunNeverLeavesTheTurn(): void
    {
        $result = $this->tool(new ScriptedProvider([]))->withBackgroundSupervisor($this->supervisor())
            ->execute(['dryRun' => true, 'plan' => "stages:\n  - name: a\n    prompt: go\n"]);

        self::assertStringStartsWith('Dry run of workflow', $result->content(), 'the gate stayed closed for the preview');
    }

    public function testAPlanlessResumeWithADaemonRefusesWithTheReasonInsteadOfCrashing(): void
    {
        $provider = new ScriptedProvider([]);
        $result = $this->tool($provider)->withBackgroundSupervisor($this->supervisor())
            ->execute(['resumeFrom' => 'plan-fake']);

        self::assertTrue($result->isError(), 'a default-mode planless resume never runs inline and never fatalled');
        self::assertStringContainsString('background only', $result->content());
        self::assertStringContainsString('does not bypass permission prompts', $result->content(), 'the reason is named');
        self::assertSame([], $provider->requests, 'no stage was dispatched');
    }

    public function testTheSettingCanOptEveryUnstatedCallOutOfTheDaemon(): void
    {
        // The same call the shipped default sends to the daemon (test above):
        // with `workflow.background` off it is no longer a background call,
        // and the resume-only refusal names the real reason.
        $provider = new ScriptedProvider([]);
        $result = $this->tool($provider)->withBackgroundSupervisor($this->supervisor())
            ->withBackgroundDefault(false)
            ->execute(['resumeFrom' => 'plan-fake']);

        self::assertTrue($result->isError());
        self::assertStringContainsString('runs in the background only', $result->content(), 'the opt-out took the daemon path away');
        self::assertStringNotContainsString('does not bypass permission prompts', $result->content(), 'the default-on reason never formed');
        self::assertSame([], $provider->requests, 'no stage was dispatched');
    }

    public function testTheOptOutNeverFormsAForegroundReason(): void
    {
        // A plan that could ask names its reason when the daemon was asked at
        // all (the test above). With `workflow.background` off the daemon is
        // never asked, so no reason forms and the run simply happens here.
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $result = $this->tool($provider, [$this->probe('Bash')])->withBackgroundSupervisor($this->supervisor())
            ->withBackgroundDefault(false)
            ->execute(['plan' => "stages:\n  - name: build\n    prompt: go\n"]);

        self::assertFalse($result->isError());
        self::assertStringNotContainsString('Foreground note:', $result->content(), 'the daemon was never asked, so no reason was formed');
        self::assertStringContainsString("Workflow 'plan' completed", $result->content());
        self::assertCount(1, $provider->requests, 'the opt-out ran it here, not in the daemon');
    }

    public function testTheSuccessArmClaimsTheRunAndHandsTheDaemonItsDelegation(): void
    {
        $provider = new ScriptedProvider([]);
        $workflows = $this->root();
        $spawned = [];
        $result = $this->daemonTool($provider, $workflows, $spawned)
            ->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: go\n", 'budget' => 5000]);

        self::assertFalse($result->isError(), $result->content());
        self::assertCount(1, $spawned, 'one daemon session was asked for');
        $named = $spawned[0];
        $runId = $named['delegation']['workflowRun'] ?? '';
        self::assertMatchesRegularExpression('/^plan-[0-9a-f]{8}-\d+$/', $runId);
        self::assertFileExists($workflows . '/.running/' . $runId . '.plan', 'the run was claimed before the spawn');
        self::assertSame('sess-parent', WorkflowRunCatalog::in($workflows . '/.running')->runs()[0]->session, 'the daemon reads whose run it is from the plan');
        self::assertSame([
            'kind' => 'workflow',
            'workflowRun' => $runId,
            'workflowsPath' => $workflows,
            'budget' => '5000',
            'scope' => 'sess-parent',
        ], $named['delegation']);
        self::assertNull($named['timeoutSeconds'], 'each agent is bounded by its stage timeout, the run is not');
        self::assertSame([
            'workflow',
            'workflow-run:' . $runId,
            'workflow-journal:' . WorkflowProgressJournal::pathFor($workflows . '/.running', $runId),
            BackgroundSession::PARENT_TAG_PREFIX . 'sess-parent',
        ], $named['tags']);
        self::assertSame('workflow: bg', $named['name']);
        self::assertStringContainsString('Workflow run ' . $runId . ' is executing in the background as sess_20261218120000_0badcafe', $result->content());
        self::assertSame([], $provider->requests, 'nothing ran in the turn');
    }

    public function testAResumeWithAnEditedPlanStagesTheEditForTheDaemon(): void
    {
        $workflows = $this->root();
        $spawned = [];
        $tool = $this->daemonTool(new ScriptedProvider([]), $workflows, $spawned);
        $tool->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: first\n"]);
        $runId = $spawned[0]['delegation']['workflowRun'];
        $edited = "name: bg\nstages:\n  - name: a\n    prompt: second\n";

        $result = $tool->execute(['plan' => $edited, 'resumeFrom' => $runId]);

        self::assertFalse($result->isError(), $result->content());
        self::assertCount(2, $spawned);
        self::assertSame($runId, $spawned[1]['delegation']['workflowRun'], 'the same run resumes');
        $token = $spawned[1]['delegation']['resumeToken'] ?? '';
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token, 'the daemon is told which staged edit is its own');
        self::assertSame(['plan' => $edited, 'saved' => false, 'context' => null], WorkflowResumeRequest::take($workflows . '/.running', $runId, $token), 'the daemon will run the edit');
    }

    /**
     * A foreground resume of a run a daemon has been handed is refused too —
     * even before the daemon took the lease — so the two never race for it.
     */
    public function testAForegroundResumeIsRefusedWhileTheDaemonHoldsTheRun(): void
    {
        $workflows = $this->root();
        $spawned = [];
        $supervisor = $this->supervisor();
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $tool = $this->daemonTool($provider, $workflows, $spawned, $supervisor);
        $tool->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: go\n"]);
        $runId = $spawned[0]['delegation']['workflowRun'];
        $supervisor->addSession(self::session($spawned[0], BackgroundSessionStatus::Running));

        $result = $tool->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: go\n", 'resumeFrom' => $runId, 'background' => false]);

        self::assertTrue($result->isError());
        self::assertStringContainsString('the plan was not resumed', $result->content());
        self::assertStringContainsString('is already running in the background as session sess_20261218120000_0badcafe', $result->content());
        self::assertSame([], $provider->requests, 'nothing ran in the turn');
    }

    /** A run this very process is driving is refused up front with that reason, not handed to a daemon that would only be refused. */
    public function testTheLaunchRefusesARunThisProcessIsDriving(): void
    {
        $records = $this->root();
        file_put_contents($records . '/plan-00000002-1.plan', '{}');
        WorkflowRunLease::acquire($records, 'plan-00000002-1');

        $refusal = (string) (new WorkflowBackgroundLaunch($this->supervisor()))->resumeRefusal($records, 'plan-00000002-1');

        self::assertStringContainsString("Workflow 'plan-00000002-1' is already running in this session", $refusal);
        WorkflowRunLease::release($records, 'plan-00000002-1');
        self::assertNull((new WorkflowBackgroundLaunch($this->supervisor()))->resumeRefusal($records, 'plan-00000002-1'));
    }

    public function testAResumeIsRefusedWhileTheDaemonStillRunsIt(): void
    {
        $workflows = $this->root();
        $spawned = [];
        $supervisor = $this->supervisor();
        $tool = $this->daemonTool(new ScriptedProvider([]), $workflows, $spawned, $supervisor);
        $tool->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: go\n"]);
        $runId = $spawned[0]['delegation']['workflowRun'];
        $supervisor->addSession(self::session($spawned[0], BackgroundSessionStatus::Running));

        $result = $tool->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: go\n", 'resumeFrom' => $runId]);

        self::assertTrue($result->isError());
        self::assertStringContainsString('is already running in the background as session sess_20261218120000_0badcafe', $result->content());
        self::assertCount(1, $spawned, 'no second driver was started');
        self::assertFileDoesNotExist(WorkflowResumeRequest::pathFor($workflows . '/.running', $runId));
    }

    /** Until the daemon is up and holds the lease, only its files say that somebody wants the run. */
    public function testAnAcceptedResumeKeepsAnOldRunWhileItsDaemonStarts(): void
    {
        $workflows = $this->root();
        $spawned = [];
        $tool = $this->daemonTool(new ScriptedProvider([]), $workflows, $spawned);
        $tool->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: go\n"]);
        $runId = $spawned[0]['delegation']['workflowRun'];
        $records = $workflows . '/.running';
        $retention = WorkflowRunRetention::in($records, 0, static fn (): bool => false);
        touch($records . '/' . $runId . '.plan', time() - 30 * 86_400);
        $pruned = null;

        $tool->withBackgroundSpawner(function (array $named) use ($retention, &$pruned): BackgroundSession {
            $pruned = $retention->prune('another');

            return self::session($named, BackgroundSessionStatus::Running);
        })->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: go\n", 'resumeFrom' => $runId]);

        self::assertSame([], $pruned);
        self::assertFileExists($records . '/' . $runId . '.plan');
        self::assertNull(WorkflowRunLease::liveHolder($records, $runId, true), 'the daemon is to take it');

        touch($records . '/' . $runId . '.plan', time() - 30 * 86_400);
        @unlink(WorkflowResumeRequest::pathFor($records, $runId));
        self::assertSame([$runId], $retention->prune('another'), 'without a resume it goes');
        self::assertStringContainsString('was pruned', (string) (new WorkflowBackgroundLaunch($this->supervisor()))->acceptResume($records, $runId));
    }

    public function testAFailedSpawnWithdrawsTheStagedEdit(): void
    {
        $workflows = $this->root();
        $spawned = [];
        $tool = $this->daemonTool(new ScriptedProvider([]), $workflows, $spawned);
        $tool->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: go\n"]);
        $runId = $spawned[0]['delegation']['workflowRun'];

        $result = $tool->withBackgroundSpawner(static fn (array $named): BackgroundSession => throw new \RuntimeException('no fork today'))
            ->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: edited\n", 'resumeFrom' => $runId]);

        self::assertTrue($result->isError());
        self::assertStringContainsString('the background daemon could not be started (no fork today)', $result->content());
        self::assertFileDoesNotExist(WorkflowResumeRequest::pathFor($workflows . '/.running', $runId), 'a later resume does not pick up a stale edit');
    }

    public function testTheLaunchRefusesWhatIsNotAResumablePlanRun(): void
    {
        $records = $this->root();
        $launch = new WorkflowBackgroundLaunch($this->supervisor());

        self::assertStringContainsString('is not a Workflow-tool run ID', (string) $launch->resumeRefusal($records, 'deploy-1'));
        self::assertStringContainsString('no Workflow-tool run found', (string) $launch->resumeRefusal($records, 'plan-00000001-1'));

        file_put_contents($records . '/plan-00000001-1.plan', '{}');
        self::assertNull($launch->resumeRefusal($records, 'plan-00000001-1'));
        $holder = posix_getppid();
        file_put_contents(WorkflowRunLease::pathFor($records, 'plan-00000001-1'), (string) json_encode([
            'pid' => $holder,
            'pidStartedAt' => BackgroundSupervisor::procStartTime($holder),
        ]));
        self::assertStringContainsString('is running in another process (pid ' . $holder . ')', (string) $launch->resumeRefusal($records, 'plan-00000001-1'));
    }

    /**
     * The daemon rebuilds its backend from the agent's provider, so the agent
     * must carry the CONFIGURED name the session's engine was built from. The
     * type alone (`sglang`) resolved the built-in default's localhost server
     * for a `dev-sglang` session, and every stage 404'd.
     */
    public function testTheDaemonAgentCarriesTheConfiguredProviderNameNotTheType(): void
    {
        $launch = new WorkflowBackgroundLaunch($this->supervisor());
        $records = $this->root();
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm');

        $typed = $launch->arguments('plan-00000001-1', 'fix-round', $engine, $records, $records);
        self::assertSame('scripted', $typed['agent']->provider, 'a bare engine still names its type');

        $named = $launch->arguments('plan-00000001-1', 'fix-round', $engine->withProviderName('dev-sglang'), $records, $records);
        self::assertSame('dev-sglang', $named['agent']->provider);
    }

    /**
     * A tool whose daemon spawns are recorded into $spawned instead of forked.
     *
     * @param list<array<string, mixed>> $spawned
     */
    private function daemonTool(ScriptedProvider $provider, string $workflows, array &$spawned, ?BackgroundSupervisor $supervisor = null): WorkflowTool
    {
        return (new WorkflowTool($this->root(), workflowsPath: $workflows))
            ->withEngine(EngineBackend::new($provider, 'm')->withSessionId('sess-parent'))
            ->withBackgroundSupervisor($supervisor ?? $this->supervisor())
            ->withBackgroundSpawner(static function (array $named) use (&$spawned): BackgroundSession {
                $spawned[] = $named;

                return self::session($named, BackgroundSessionStatus::Pending);
            });
    }

    /** @param array<string, mixed> $named */
    private static function session(array $named, BackgroundSessionStatus $status): BackgroundSession
    {
        $agent = $named['agent'];
        self::assertInstanceOf(Agent::class, $agent);

        return new BackgroundSession(
            id: 'sess_20261218120000_0badcafe',
            name: (string) $named['name'],
            agent: $agent,
            task: (string) $named['task'],
            workingDirectory: (string) $named['workingDirectory'],
            tags: $named['tags'],
            status: $status,
        );
    }

    private function supervisor(): BackgroundSupervisor
    {
        return new BackgroundSupervisor(tempRoot: $this->root());
    }

    /** Same engine shape the sibling tool tests use: scripted provider, no gate — non-read tools ask by the fork law. */
    private function tool(ScriptedProvider $provider, array $tools = []): WorkflowTool
    {
        return (new WorkflowTool($this->root()))->withEngine(EngineBackend::new($provider, 'm')->withTools($tools));
    }

    private function root(): string
    {
        $root = \sys_get_temp_dir() . '/candy_code_wf_bg_' . \uniqid('', true);
        \mkdir($root, 0o700);
        $this->roots[] = $root;

        return $root;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }

        foreach (\scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            \is_dir($path) ? self::removeDirectory($path) : @\unlink($path);
        }

        @\rmdir($dir);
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

            public function execute(array $args): \SugarCraft\Code\Tools\ToolResult
            {
                return new \SugarCraft\Code\Tools\ToolResult('', 'ok');
            }
        };
    }
}
