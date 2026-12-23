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
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResumeRequest;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowRunRetention;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use PHPUnit\Framework\TestCase;

/**
 * The background dispatch decisions of the Workflow tool: what may leave the
 * turn, what must not ({@see \SugarCraft\Code\Workflows\PlanAskRisk}), and how a run
 * that cannot leave is reported. No test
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

    /** The daemon takes stored plans, and such a run has none. */
    public function testARunStartedFromAShellGoesOnInTheTurnWithTheReasonNamed(): void
    {
        $workflows = $this->root();
        file_put_contents($workflows . '/review.yaml', "name: review\nstages:\n  - {name: judge, type: command, command: [test, -f, mended]}\n");
        $runId = WorkflowTool::backgroundEngine(EngineBackend::new(new ScriptedProvider([]), 'm'), $workflows, new WorkflowRegistry($workflows))->run('review')->workflowId;
        $spawned = [];

        $result = $this->daemonTool(new ScriptedProvider([]), $workflows, $spawned)->execute(['resumeFrom' => $runId]);

        self::assertSame([], $spawned);
        self::assertStringStartsWith("Foreground note: this run was started from a shell or with `/workflow run --wait`, and such a run can only be resumed in the foreground. The run executes here instead. Workflow 'review' failed", $result->content());
    }

    /**
     * Under the default mode Bash asks and Read does not. Each shape is one
     * the check has to see into to tell the two apart.
     *
     * @return iterable<string, array{string, ?string}> the stage, and what the reason says when it holds the turn
     */
    public static function stageShapes(): iterable
    {
        $reader = '{prompt: go, tools: [Read]}';
        $shell = '{prompt: go, tools: [Bash]}';

        yield 'a reader' => ['{name: s, prompt: go, tools: [Read]}', null];
        yield 'no tools at all' => ['{name: s, prompt: go, tools: []}', null];
        yield 'a scoped shell grant' => ["{name: s, prompt: go, tools: ['Bash(git *)']}", 'stage "s" may ask: Bash'];
        yield 'a scoped grant a rule allows' => ["{name: s, prompt: go, tools: ['Bash(make *)']}", null];
        yield 'the session\'s tools' => ['{name: s, prompt: go}', 'stage "s" may ask: Bash'];
        yield 'map of readers' => ["{name: s, type: map, from: {context: xs}, steps: [{name: a, prompt: go, tools: [Read]}]}", null];
        yield 'map with one shell step' => ["{name: s, type: map, from: {context: xs}, steps: [{name: a, prompt: go, tools: [Read]}, {name: b, prompt: go, tools: [Bash]}]}", 'stage "s" may ask: Bash'];
        yield 'verification of readers' => ["{name: s, type: verification, task: {$reader}, verifier: {$reader}}", null];
        yield 'verification with a shell verifier' => ["{name: s, type: verification, task: {$reader}, verifier: {$shell}}", 'stage "s" may ask: Bash'];
        yield 'pipeline of readers' => ["{name: s, type: pipeline, stages: [{name: a, prompt: go, tools: [Read]}]}", null];
        yield 'pipeline with a shell step' => ["{name: s, type: pipeline, stages: [{name: a, prompt: go, tools: [Bash]}]}", 'stage "s" may ask: Bash'];
        yield 'review-fix of readers' => ["{name: s, type: review-fix, max: 2, reviewers: [{$reader}], fixer: {$reader}}", null];
        yield 'review-fix with a shell fixer' => ["{name: s, type: review-fix, max: 2, reviewers: [{$reader}], fixer: {$shell}}", 'stage "s" may ask: Bash'];
        yield 'parallel of readers' => ["{name: s, parallel: true, agents: [{$reader}, {$reader}]}", null];
        yield 'a command' => ['{name: s, type: command, command: [git, status]}', null];
        yield 'an included plan of readers' => ['{name: s, uses: readers}', null];
        yield 'an included plan with a shell' => ['{name: s, uses: shells}', 'stage "s" includes "shells", whose stage "inner" may ask: Bash'];
    }

    /** @dataProvider stageShapes */
    public function testEveryStageShapeIsJudgedByTheToolsItsAgentsGet(string $stage, ?string $reason): void
    {
        $workflows = $this->root();
        file_put_contents($workflows . '/readers.yaml', "name: readers\nstages:\n  - {name: inner, prompt: go, tools: [Read]}\n");
        file_put_contents($workflows . '/shells.yaml', "name: shells\nstages:\n  - {name: inner, prompt: go, tools: [Bash]}\n");
        $plan = "stages:\n  - {$stage}\n";
        $spawned = [];
        $gate = new PermissionGate(PermissionMode::Default, [new PermissionRule('Bash(make *)', PermissionAction::Allow)]);
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm')->withTools([self::probe('Read'), self::probe('Bash')])->withPermissionGate($gate);

        $registry = new WorkflowRegistry($workflows);
        self::assertSame($reason, WorkflowTool::backgroundEngine($engine, $workflows, $registry)->askFreeReason($registry->fromYamlString($plan)));
        if ($reason === null) {
            $result = $this->daemonTool(new ScriptedProvider([]), $workflows, $spawned)->withEngine($engine)->execute(['plan' => $plan, 'context' => ['xs' => [1]]]);
            self::assertFalse($result->isError(), $result->content());
            self::assertCount(1, $spawned, 'it left the turn');
        }
    }

    /** The daemon's gate has the user's rules, not the answers given in this session. */
    public function testACommandAllowedOnlyByThisSessionsAnswerStaysInTheTurn(): void
    {
        $gate = (new PermissionGate(PermissionMode::Default))->withSessionRules([new PermissionRule('Bash(make *)', PermissionAction::Allow)]);
        $engine = WorkflowTool::backgroundEngine(EngineBackend::new(new ScriptedProvider([]), 'm')->withPermissionGate($gate), $this->root());
        $reason = static fn (string $command): ?string => $engine->askFreeReason((new WorkflowRegistry())->fromYamlString("stages:\n  - {name: s, type: command, command: {$command}}\n"));

        self::assertSame('stage "s" runs `make all`, which only an answer you gave in this session allows', $reason('[make, all]'));
        self::assertStringContainsString('known only at run time', (string) $reason("[make, '{{target}}']"));
        self::assertNull($reason('[git, status]'), 'read-only, allowed everywhere');
        self::assertNull($reason('[touch, x]'), 'refused here and there');
    }

    /** @return iterable<string, array{PermissionMode, ?string, string, ?string}> the session's mode, what the supervisor names to its daemons, the command, why it stays */
    public static function daemonModes(): iterable
    {
        yield 'auto, a daemon of its own default' => [PermissionMode::Auto, null, '[make, test]', null];
        yield 'auto, a daemon that asks' => [PermissionMode::Auto, 'default', '[make, test]', "stage \"s\" runs `make test`, which only this session's auto mode, not the background's default, allows"];
        yield 'auto, a daemon that asks, a command that reads' => [PermissionMode::Auto, 'default', '[git, status]', null];
        yield 'auto, a daemon that asks, a line filled in later' => [PermissionMode::Auto, 'default', "[make, '{{t}}']", "stage \"s\" runs a command that is known only at run time, and this session's auto mode, not the background's default, may be what allows it"];
        yield 'bypass is taken over' => [PermissionMode::BypassPermissions, 'default', '[make, test]', null];
        yield 'default, a looser daemon' => [PermissionMode::Default, 'auto', '[make, test]', null];
    }

    /** @dataProvider daemonModes */
    public function testACommandTheDaemonsOwnModeRefusesStaysInTheTurn(PermissionMode $mode, ?string $spawnMode, string $command, ?string $why): void
    {
        $gate = new PermissionGate($mode, [], new SafetyClassifier());
        $engine = WorkflowTool::backgroundEngine(EngineBackend::new(new ScriptedProvider([]), 'm')->withPermissionGate($gate), $this->root());
        $plan = (new WorkflowRegistry())->fromYamlString("stages:\n  - {name: s, type: command, command: {$command}}\n");

        self::assertSame($why, $engine->askFreeReason($plan, $spawnMode));
    }

    public function testADryRunNeverLeavesTheTurn(): void
    {
        $result = $this->tool(new ScriptedProvider([]))->withBackgroundSupervisor($this->supervisor())
            ->execute(['dryRun' => true, 'plan' => "stages:\n  - name: a\n    prompt: go\n"]);

        self::assertStringStartsWith('Dry run of workflow', $result->content(), 'the gate stayed closed for the preview');
    }

    /** @return iterable<string, array{bool, bool}> whether a daemon is bound, and whether an unstated call goes to it */
    public static function daemons(): iterable
    {
        yield 'no daemon' => [false, true];
        yield 'a daemon' => [true, true];
        yield 'a daemon the setting keeps out' => [true, false];
    }

    /** @dataProvider daemons */
    public function testAResumeOfARunThatIsNotThereIsRefusedInEveryMode(bool $daemon, bool $default): void
    {
        $provider = new ScriptedProvider([]);
        $tool = $this->tool($provider)->withBackgroundDefault($default);
        $tool = $daemon ? $tool->withBackgroundSupervisor($this->supervisor()) : $tool;

        foreach (['plan-fake' => 'is not a run ID', 'plan-00000000-1' => 'No Workflow-tool run found'] as $id => $why) {
            foreach ([[], ['dryRun' => true]] as $also) {
                $result = $tool->execute(['resumeFrom' => $id] + $also);
                self::assertTrue($result->isError());
                self::assertStringStartsWith('Error: the plan was not resumed: ', $result->content());
                self::assertStringContainsString($why, $result->content());
            }
        }
        self::assertSame([], $provider->requests, 'no stage was dispatched');
    }

    /** The ID alone is enough: the stored plan is checked like any other, then goes where the call goes. */
    public function testAResumeByIdAloneRunsTheStoredPlan(): void
    {
        $workflows = $this->root();
        $spawned = [];
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $tool = $this->daemonTool($provider, $workflows, $spawned);
        $tool->execute(['plan' => "name: bg\nstages:\n  - name: a\n    prompt: 'go {{who}}'\n", 'context' => ['who' => 'on']]);
        $runId = $spawned[0]['delegation']['workflowRun'];

        $launched = $tool->execute(['resumeFrom' => $runId]);
        self::assertFalse($launched->isError(), $launched->content());
        self::assertCount(2, $spawned);
        self::assertStringContainsString('Resume: 0 of 1 stage carried; first live stage: `a`.', $launched->content());
        self::assertMatchesRegularExpression('#its plan is kept at \S+/plan\.yaml;#', $launched->content());

        $here = $tool->execute(['resumeFrom' => $runId, 'background' => false]);
        self::assertFalse($here->isError(), $here->content());
        self::assertStringContainsString("Workflow 'bg' completed", $here->content());
        self::assertCount(1, $provider->requests);
        self::assertStringContainsString('go on', print_r($provider->requests[0]->messages, true));

        // What the session has lost since is told before anything starts.
        $board = $workflows . '/.running/' . $runId . '.plan';
        $stored = json_decode((string) file_get_contents($board), true);
        file_put_contents($board, json_encode(['plan' => "stages:\n  - {name: a, prompt: 'go {{whom}}', tools: [Gone]}\n"] + $stored));
        $refused = $tool->execute(['resumeFrom' => $runId]);
        self::assertTrue($refused->isError());
        self::assertStringContainsString('lint found', $refused->content());
        self::assertCount(2, $spawned);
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

    /** The daemon does not lint, so a warning not in this message is never seen. */
    public function testTheLaunchMessageCarriesTheLintWarnings(): void
    {
        $spawned = [];
        $result = $this->daemonTool(new ScriptedProvider([]), $this->root(), $spawned)
            ->execute(['plan' => "name: bg\nstages:\n  - {name: a, prompt: 'go {{missing}}'}\n"]);

        self::assertFalse($result->isError(), $result->content());
        self::assertCount(1, $spawned);
        self::assertStringContainsString("Carry on with other work meanwhile.\n\n1 lint warning:\n- warning [a] {{missing}} matches no run-context seed", $result->content());
    }

    /** Found by the daemon instead, each of these ended a run three seconds after "is executing in the background". */
    public function testDataTheFanOutCannotUseIsRefusedBeforeARunIsClaimed(): void
    {
        $workflows = $this->root();
        $spawned = [];
        $tool = $this->daemonTool(new ScriptedProvider([]), $workflows, $spawned);
        $plan = "name: round\nstages:\n  - name: round\n    type: map\n    from: {context: steps, key: /id}\n    steps:\n      - {name: fix, prompt: 'Fix {{item.id}}'}\n";

        foreach ([['steps' => ['candy-STEP-32']], ['steps' => 'all'], ['other' => 1], []] as $context) {
            $refused = $tool->execute(['plan' => $plan, 'context' => $context]);
            self::assertTrue($refused->isError(), $refused->content());
            self::assertStringContainsString('the plan was not run: lint found 1 error', $refused->content());
            self::assertStringContainsString('steps', $refused->content());
        }
        self::assertSame([], $spawned);
        self::assertSame([], glob($workflows . '/.running/*') ?: [], 'no run id is claimed');

        self::assertFalse($tool->execute(['plan' => $plan, 'dryRun' => true])->isError(), 'a look at the plan needs no data yet');
        self::assertFalse($tool->execute(['plan' => $plan, 'context' => ['steps' => [['id' => 'a']]]])->isError());
        $runId = $spawned[0]['delegation']['workflowRun'];
        $resumed = $tool->execute(['plan' => $plan, 'resumeFrom' => $runId]);
        self::assertFalse($resumed->isError(), 'the run has its context already: ' . $resumed->content());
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
        self::assertSame(['plan' => $edited, 'saved' => null, 'context' => null], WorkflowResumeRequest::take($workflows . '/.running', $runId, $token), 'the daemon will run the edit');
    }

    /** Of a workflow the user saved the file counts, not the text it had when the run began. */
    public function testAResumeByIdAloneRunsTheFileOfASavedWorkflow(): void
    {
        $workflows = $this->root();
        $spawned = [];
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $tool = $this->daemonTool($provider, $workflows, $spawned);
        file_put_contents($workflows . '/ship.yaml', "name: bg\nstages:\n  - name: a\n    prompt: first\n");
        $tool->execute(['workflow' => 'ship']);
        $runId = $spawned[0]['delegation']['workflowRun'];
        self::assertStringNotContainsString('was edited since', $tool->execute(['resumeFrom' => $runId])->content());
        $edited = "name: bg\nstages:\n  - name: a\n    prompt: second\n";
        file_put_contents($workflows . '/ship.yaml', $edited);
        $note = 'The file of the workflow "ship" was edited since the run last started; it goes on with the file as it is now.';
        self::assertStringContainsString($note, $tool->execute(['resumeFrom' => $runId, 'dryRun' => true])->content());

        $launched = $tool->execute(['resumeFrom' => $runId]);

        self::assertStringContainsString($note, $launched->content());
        self::assertStringContainsString('(with the file of the workflow "ship" as it is then)', $launched->content());
        self::assertSame(['plan' => $edited, 'saved' => 'ship', 'context' => null], WorkflowResumeRequest::take($workflows . '/.running', $runId, $spawned[2]['delegation']['resumeToken'] ?? ''), 'the daemon will run the file');
        self::assertFalse($tool->execute(['resumeFrom' => $runId, 'background' => false])->isError());
        self::assertStringContainsString('second', print_r($provider->requests[0]->messages, true));
        unlink($workflows . '/ship.yaml');
        $refused = $tool->execute(['resumeFrom' => $runId]);
        self::assertTrue($refused->isError());
        self::assertStringContainsString('its workflow\'s file was called "ship", and no workflow has that name here any more', $refused->content());
        self::assertCount(3, $spawned);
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
