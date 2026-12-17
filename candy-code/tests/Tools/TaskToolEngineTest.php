<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Message;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\Skill;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;

/**
 * The Task tool's ENGINE path: a delegated sub-agent is a whole agentic run
 * through the engine that is running the calling turn, not one completion.
 *
 * The regression behind this file was measured in a live session: the pool
 * path makes a single provider call that advertises the grant and executes
 * nothing, so every sub-agent whose first move was a tool call — ten audit
 * delegations in a row — came back "completed without any output text" in
 * seconds. Every test here therefore scripts a sub-agent that CALLS A TOOL
 * FIRST, and asserts on what the provider was actually sent, not only on the
 * returned string.
 */
final class TaskToolEngineTest extends TestCase
{
    private string $storeDir;

    private SuspendedDelegations $store;

    protected function setUp(): void
    {
        $this->storeDir = sys_get_temp_dir() . '/sc_task_resume_' . bin2hex(random_bytes(6));
        $this->store = new SuspendedDelegations($this->storeDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storeDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storeDir);
    }

    public function testABoundTaskRunsTheSubAgentThroughAToolLoopUntilItReports(): void
    {
        $probe = self::probe('probe');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'probe', ['path' => 'sugar-core'])]),
            new CompleteResponse(content: 'the audit report'),
        ]);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe'], maxTurns: 5));
        $engine = EngineBackend::new($provider, 'm')->withTools([$probe, new TaskTool($manager)]);

        $result = (new TaskTool($manager))->withEngine($engine)->execute(self::call());

        $this->assertFalse($result->isError(), $result->content());
        $this->assertStringStartsWith(\SugarCraft\Code\Context\DelegatedOutputFence::wrap('the audit report') . "\n\n[sub-agent \"coder\" finished;", $result->content());
        $this->assertSame([['path' => 'sugar-core']], $probe->calls, 'the sub-agent\'s tool call was executed');
        $this->assertCount(2, $provider->requests, 'one step for the tool call, one for the report');

        $first = $provider->requests[0];
        $this->assertSame(['probe'], self::toolNames($first), 'the preset grant, and no Task');
        $this->assertContains(['system', 'You are coder.'], self::turns($first));
        $this->assertContains(['user', 'Audit sugar-core and report the findings'], self::turns($first));
        $this->assertContains('tool', array_column(self::turns($provider->requests[1]), 0), 'the tool result was fed back');
    }

    /**
     * Roadmap 4.7-3: the sub-agent inherits Task one level down — this used
     * to pin "minus Task", when delegation was one level deep — and under a
     * depth cap of 1 it does not.
     */
    public function testEachSubAgentHashesItsOwnAffinityKeyWhileTheSessionStaysTheParents(): void
    {
        $session = 'affinity-' . bin2hex(random_bytes(5));
        $probe = self::probe('probe');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: 'parent done'),
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'probe', ['path' => 'a'])]),
            new CompleteResponse(content: 'first report'),
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'probe', ['path' => 'b'])]),
            new CompleteResponse(content: 'second report'),
        ]);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe'], maxTurns: 5));
        $engine = EngineBackend::new($provider, 'm')->withSessionId($session)->withTools([$probe, new TaskTool($manager)]);
        $task = (new TaskTool($manager))->withEngine($engine);

        $engine->complete([Message::user('parent turn')]);
        $this->assertFalse($task->execute(self::call())->isError());
        $this->assertFalse($task->execute(self::call())->isError());

        $this->assertCount(5, $provider->requests);
        $this->assertSame(array_fill(0, 5, $session), array_map(static fn (CompleteRequest $r): ?string => $r->sessionId, $provider->requests), 'every request still names the parent session');

        [$parent, $firstA, $firstB, $secondA, $secondB] = $provider->requests;
        $this->assertNull($parent->affinityKey, 'the parent turn keeps hashing its own session id');
        $this->assertSame($session, $parent->affinitySeed());

        $this->assertNotNull($firstA->affinityKey);
        $this->assertSame($firstA->affinityKey, $firstB->affinityKey, 'one sub-agent sends one value on every request');
        $this->assertSame($secondA->affinityKey, $secondB->affinityKey);
        $this->assertNotSame($firstA->affinityKey, $secondA->affinityKey, 'siblings send different values');
        $this->assertNotSame($session, $firstA->affinitySeed());

        $ids = array_map(static fn ($row): string => $row->id, $manager->runs());
        $this->assertCount(2, $ids);
        $this->assertSame(
            [TaskTool::subAgentAffinityKey($session, $ids[0]), TaskTool::subAgentAffinityKey($session, $ids[1])],
            [$firstA->affinityKey, $secondA->affinityKey],
            'the value derives from the parent session and the sub-agent id alone',
        );
    }

    public function testTheSubAgentAffinityKeyIsDeterministicAndAbsentWithoutASession(): void
    {
        $this->assertSame("parent\0agent-1", TaskTool::subAgentAffinityKey('parent', 'agent-1'));
        $this->assertSame(TaskTool::subAgentAffinityKey('parent', 'agent-1'), TaskTool::subAgentAffinityKey('parent', 'agent-1'));
        $this->assertNotSame(TaskTool::subAgentAffinityKey('parent', 'agent-1'), TaskTool::subAgentAffinityKey('parent', 'agent-2'));
        $this->assertNull(TaskTool::subAgentAffinityKey(null, 'agent-1'), 'no parent session, no header');
        $this->assertNull(TaskTool::subAgentAffinityKey('', 'agent-1'));
    }

    public function testTheSubAgentInheritsTaskBelowTheDepthCapAndNotAtIt(): void
    {
        foreach ([TaskTool::MAX_DELEGATION_DEPTH => ['probe', 'Task'], 1 => ['probe']] as $maxDepth => $expected) {
            $probe = self::probe('probe');
            $provider = new ScriptedProvider([new CompleteResponse(content: 'nothing to delegate')]);
            // No registry: the preset's grant resolves to "no narrowing", so
            // the sub-agent inherits the engine's own tools.
            $manager = self::manager([], RosterAgent::named('coder'));
            $engine = EngineBackend::new($provider, 'm')->withTools([$probe, new TaskTool($manager)]);

            (new TaskTool($manager))->withDelegationLimits($maxDepth, 8)->withEngine($engine)->execute(self::call());

            $this->assertSame($expected, self::toolNames($provider->requests[0]), "depth cap {$maxDepth}");
        }
    }

    public function testASubAgentThatEndsWithoutAReportIsRefusedNamingTheStepCap(): void
    {
        $probe = self::probe('probe');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'probe', [])]),
        ]);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe'], maxTurns: 1));
        $engine = EngineBackend::new($provider, 'm')->withTools([$probe]);

        $result = (new TaskTool($manager, suspended: $this->store))->withEngine($engine)->execute(self::call());

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('ended without a final report (step cap 1)', $result->content());
        $this->assertStringContainsString('blank-return stall', $result->content(), 'wf-g4: the give-up now names the stall that preceded it');
        $this->assertCount(10, $probe->calls, 'the work it did still happened — and the same tool repeated on every continue-resume, because a step-capped silent turn replays its transcript');
    }

    public function testAStepCappedSubAgentReportsItsSummaryAndKeepsItsResumeId(): void
    {
        // WAVE_PLAN_2 §5: the capped run's engine makes one summary request
        // that says not to call tools. Its answer is the report — and the run, still unfinished,
        // stays resumable instead of the summary silently costing it that.
        $probe = self::probe('probe');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'probe', [])]),
            new CompleteResponse(content: 'done: probed once; remaining: everything else'),
        ]);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe'], maxTurns: 1));
        $engine = EngineBackend::new($provider, 'm')->withTools([$probe]);

        $frames = [];
        $emitter = static function (mixed $frame) use (&$frames): void {
            $frames[] = $frame;
        };
        $result = (new TaskTool($manager, suspended: $this->store))->withEngine($engine, null, $emitter)->execute(self::call());

        $this->assertFalse($result->isError(), $result->content());
        $this->assertStringStartsWith(\SugarCraft\Code\Context\DelegatedOutputFence::wrap('done: probed once; remaining: everything else'), $result->content());
        $this->assertStringContainsString('stopped at its step cap (1)', $result->content());
        // Report G: a capped run is not recorded as done — its finished frame
        // and its row both say it stopped at the cap.
        $finished = array_values(array_filter(
            $frames,
            static fn (mixed $f): bool => $f instanceof \SugarCraft\Code\Events\SubAgentActivity && $f->op === \SugarCraft\Code\Events\SubAgentActivity::OP_FINISHED,
        ));
        $this->assertCount(1, $finished);
        $this->assertSame(\SugarCraft\Code\Events\SubAgentActivity::OUTCOME_STEP_CAP, $finished[0]->outcome);
        $rows = $manager->subAgentsOf('coder');
        $this->assertTrue($rows[0]->stepCapped, 'the Agents pane reads the cap off the row');
        // Roadmap 2.4-1: the summary keeps the step's tool block (a cached
        // prefix) and is answered before any call could run.
        $this->assertSame($provider->requests[0]->tools, $provider->requests[1]->tools, 'the summary request keeps the step\'s tool block');
        $this->assertNotNull($this->store->load(self::resumeId($result->content())), 'the capped run was saved for a resume');
    }

    public function testTheSessionHookChainGovernsTheSubAgentsCalls(): void
    {
        // Named `Read` so the built-in ProtectFilesHook judges its file_path.
        $read = self::probe('Read');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'Read', ['file_path' => '.env'])]),
            new CompleteResponse(content: 'could not read it'),
        ]);
        $manager = self::manager([$read], RosterAgent::named('coder', ['Read']));
        $engine = EngineBackend::new($provider, 'm')->withTools([$read]);

        $result = (new TaskTool($manager))->withEngine($engine)->execute(self::call());

        $this->assertStringStartsWith(\SugarCraft\Code\Context\DelegatedOutputFence::wrap('could not read it') . "\n\n[sub-agent \"coder\" finished;", $result->content());
        $this->assertSame([], $read->calls, 'ProtectFilesHook denied .env inside the sub-agent too');
        $toolTurns = array_values(array_filter(
            self::turns($provider->requests[1]),
            static fn (array $turn): bool => $turn[0] === 'tool',
        ));
        $this->assertStringContainsString('Hook denied', $toolTurns[0][1] ?? '', 'the sub-agent was told why');
    }

    public function testConcurrencyIsOfferedOnlyOnTheSelfBoundingEnginePath(): void
    {
        $manager = self::manager([], RosterAgent::named('coder'));
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm');

        $this->assertFalse((new TaskTool())->isParallelSafe());
        $this->assertFalse((new TaskTool($manager))->isParallelSafe(), 'the pool path stays a barrier');
        $this->assertTrue((new TaskTool($manager))->withEngine($engine)->isParallelSafe());
    }

    public function testTheRunningEngineBindsItselfIntoTheTaskToolEveryTurn(): void
    {
        // One scripted provider serves both levels, in call order: the caller
        // delegates, the sub-agent answers, the caller wraps up.
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_task', 'Task', self::call())]),
            new CompleteResponse(content: 'sub-agent report'),
            new CompleteResponse(content: 'all done'),
        ]);
        $manager = self::manager([], RosterAgent::named('coder'));
        $engine = EngineBackend::new($provider, 'm')->withTools([new TaskTool($manager)]);

        $reply = $engine->complete([Message::user('delegate the audit')]);

        $this->assertSame('all done', $reply->content);
        $this->assertCount(3, $provider->requests);
        $this->assertSame(['Task'], self::toolNames($provider->requests[1]), 'the sub-agent was handed Task one level down (4.7-3)');
        $toolTurns = array_values(array_filter(
            self::turns($provider->requests[2]),
            static fn (array $turn): bool => $turn[0] === 'tool',
        ));
        $this->assertStringStartsWith(\SugarCraft\Code\Context\DelegatedOutputFence::wrap('sub-agent report') . "\n\n[sub-agent \"coder\" finished;", $toolTurns[0][1] ?? '', 'the caller received the sub-agent\'s report');
    }

    public function testTheEngineExposesItsToolsUnbound(): void
    {
        $task = new TaskTool(self::manager([], RosterAgent::named('coder')));
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm')->withTools([$task]);

        $this->assertSame([$task], $engine->tools(), 'binding happens per turn, never on the stored list');
    }

    // =========================================================================
    // Resume — a run that ended without a report continues, it does not restart
    // =========================================================================

    public function testARunThatHitItsStepCapResumesWithItsOwnTranscript(): void
    {
        $probe = self::probe('probe');
        // The capped run's no-tools summary request (WAVE_PLAN_2 §5) comes
        // back empty — and wf-g4 re-asks that silence on the SAME
        // conversation (nine continue-resumes) before the stall refusal
        // fires. The point of the test is unchanged: what a later resume
        // rides is the transcript, so the report only lands once the
        // caller speaks.
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'probe', ['step' => 1])]),
            new CompleteResponse(content: ''),
        ]);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe'], maxTurns: 1));
        $task = (new TaskTool($manager, suspended: $this->store))
            ->withEngine(EngineBackend::new($provider, 'm')->withTools([$probe]));

        $first = $task->execute(self::call());
        $this->assertStringContainsString('blank-return stall', $first->content(), 'the reportless capped run now ends as the named stall');
        $this->assertGreaterThanOrEqual(10, count($provider->requests), 'each silent turn was re-asked before the give-up');
        $id = self::resumeId($first->content());

        $provider->then(new CompleteResponse(content: 'the report, finished'));
        $resumed = $task->execute(self::call(['resume' => $id, 'prompt' => 'carry on and report']));

        $this->assertFalse($resumed->isError(), $resumed->content());
        $this->assertStringStartsWith(\SugarCraft\Code\Context\DelegatedOutputFence::wrap('the report, finished') . "\n\n[sub-agent \"coder\" finished;", $resumed->content());
        $this->assertCount(1, $probe->calls, 'the resumed run did not redo the finished step');

        $finalRequest = $provider->requests[array_key_last($provider->requests)];
        $turns = self::turns($finalRequest);
        $this->assertSame(['system', 'You are coder.'], $turns[0], 'the preset prompt was carried, not re-added');
        $this->assertSame(['user', 'Audit sugar-core and report the findings'], $turns[1]);
        $this->assertSame('assistant', $turns[2][0]);
        $this->assertSame(['tool', 'probe ok'], $turns[3], 'the earlier tool result is in the resumed context');
        $this->assertSame('user', $turns[4][0]);
        $this->assertStringContainsString('whole budget of 1 tool steps', $turns[4][1], 'the summary exchange is part of the saved transcript');
        $this->assertSame(['user', 'carry on and report'], $turns[array_key_last($turns)]);
        $this->assertNotNull(
            // Indexed past the persisted `<turn-context>` rows (step 1.A-2).
            \SugarCraft\Code\Context\TurnContextBlock::strip($finalRequest->messages)[2]->toArray()['tool_calls'] ?? null,
            'the earlier assistant step kept its tool call across the disk round-trip',
        );
        $this->assertSame($id, self::resumeId($resumed->content()), 'a report keeps the run resumable under the same id (step 4.7-1)');
        $this->assertNotNull($this->store->load($id), 'the finished run is still on disk for a follow-up');
    }

    public function testARunInterruptedPartWayResumesFromItsLastCompletedStep(): void
    {
        $probe = self::probe('probe');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'probe', ['step' => 1])]),
            new \RuntimeException('connection reset by peer'),
        ]);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe']));
        $task = (new TaskTool($manager, suspended: $this->store))
            ->withEngine(EngineBackend::new($provider, 'm')->withTools([$probe]));

        $first = $task->execute(self::call());

        $this->assertTrue($first->isError());
        $this->assertStringContainsString('failed: connection reset by peer', $first->content());
        $id = self::resumeId($first->content());

        $provider->then(new CompleteResponse(content: 'recovered report'));
        $resumed = $task->execute(self::call(['resume' => $id]));

        $this->assertStringStartsWith(\SugarCraft\Code\Context\DelegatedOutputFence::wrap('recovered report') . "\n\n[sub-agent \"coder\" finished;", $resumed->content());
        $this->assertSame(
            ['system', 'user', 'assistant', 'tool', 'user'],
            array_column(self::turns($provider->requests[2]), 0),
            'the completed step survived the failure; the failed call did not leave a half step behind',
        );
    }

    public function testRepeatedResumesKeepOneIdAndCountThemselves(): void
    {
        $probe = self::probe('probe');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'probe', [])]),
        ]);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe'], maxTurns: 1));
        $task = (new TaskTool($manager, suspended: $this->store))
            ->withEngine(EngineBackend::new($provider, 'm')->withTools([$probe]));

        $id = self::resumeId($task->execute(self::call())->content());
        $second = $task->execute(self::call(['resume' => $id]));
        $third = $task->execute(self::call(['resume' => $id]));

        $this->assertSame($id, self::resumeId($second->content()));
        $this->assertStringContainsString('resumed 1 time)', $second->content());
        $this->assertSame($id, self::resumeId($third->content()));
        $this->assertStringContainsString('resumed 2 times)', $third->content());
    }

    public function testAnUnknownResumeIdSaysPlainlyThatItCannotBeResumed(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'unreachable')]);
        $task = (new TaskTool(self::manager([], RosterAgent::named('coder')), suspended: $this->store))
            ->withEngine(EngineBackend::new($provider, 'm'));

        foreach (['0123456789abcdef', '../../etc/passwd'] as $id) {
            $result = $task->execute(self::call(['resume' => $id]));

            $this->assertTrue($result->isError());
            $this->assertStringContainsString('CANNOT be resumed', $result->content());
        }
        $this->assertSame([], $provider->requests);
    }

    public function testAResumeMustNameTheAgentThatWasSuspended(): void
    {
        $id = $this->store->save('reviewer', [new UserMessage('the task')], 0);
        $provider = new ScriptedProvider([new CompleteResponse(content: 'unreachable')]);
        $task = (new TaskTool(self::manager([], RosterAgent::named('coder')), suspended: $this->store))
            ->withEngine(EngineBackend::new($provider, 'm'));

        $result = $task->execute(self::call(['resume' => $id]));

        $this->assertStringContainsString('belongs to agent "reviewer", not "coder"', $result->content());
        $this->assertSame([], $provider->requests);
    }

    public function testTheUnboundPoolPathRefusesToResume(): void
    {
        $result = (new TaskTool(self::manager([], RosterAgent::named('coder')), suspended: $this->store))
            ->execute(self::call(['resume' => '0123456789abcdef']));

        $this->assertStringContainsString('resume needs the engine-bound Task path', $result->content());
    }

    public function testAnUnresolvableGrantIsRefusedBeforeAnyProviderCall(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'unreachable')]);
        $manager = self::manager([self::probe('probe')], RosterAgent::named('coder', ['Reed']));
        $engine = EngineBackend::new($provider, 'm');

        $result = (new TaskTool($manager))->withEngine($engine)->execute(self::call());

        $this->assertTrue($result->isError());
        $this->assertStringStartsWith('Error: Task refused', $result->content());
        $this->assertSame([], $provider->requests);
    }

    /**
     * C-EXT-2.c: the Task-level refusals of {@see TaskTool::runForkedSkill()}
     * — the fork path refuses loudly rather than faking a detached run when
     * a turn never bound it. Wording is deliberately distinct from
     * execute()'s refusals (a transcript line must say a SKILL asked for
     * this run, not a model tool call), and SkillToolForkTest owns the
     * success leg end-to-end; these two pin the seams this class exists at.
     */
    public function testRunForkedSkillRefusesWhenNoAgentManagerIsWired(): void
    {
        $result = (new TaskTool(null))->withEngine(EngineBackend::new(new ScriptedProvider([]), 'm'))
            ->runForkedSkill($this->forkRow(), 'composed task', 'call_f1');

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('cannot run a forked skill', $result->content());
        $this->assertStringNotContainsString('so it cannot delegate', $result->content(), 'the fork refusal never reuses execute()\'s delegation wording');
    }

    public function testRunForkedSkillRefusesWhenTheTurnHasBoundNoEngine(): void
    {
        $manager = self::manager([], RosterAgent::named('coder'));

        $result = (new TaskTool($manager))->runForkedSkill($this->forkRow(), 'composed task', 'call_f2');

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('no engine is bound to the Task tool', $result->content());
    }

    private function forkRow(): Skill
    {
        return new Skill(
            name: 'deep-dive',
            description: 'Deep parser work',
            userInvocable: true,
            disableModelInvocation: false,
            allowedTools: null,
            disallowedTools: null,
            model: null,
            effort: null,
            context: 'fork',
            paths: [],
            content: 'Read the whole tree first.',
            sourcePath: '',
        );
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private static function call(array $overrides = []): array
    {
        return $overrides + [
            'description' => 'Audit sugar-core',
            'prompt' => 'Audit sugar-core and report the findings',
            'agent' => 'coder',
        ];
    }

    private static function resumeId(string $refusal): string
    {
        self::assertMatchesRegularExpression('/"resume": "([0-9a-f]{16})"/', $refusal, 'the refusal names a resume id');
        preg_match('/"resume": "([0-9a-f]{16})"/', $refusal, $m);

        return $m[1];
    }

    /**
     * @param list<Tool> $registry
     */
    private static function manager(array $registry, Agent $agent): AgentManager
    {
        $manager = new AgentManager(
            new ScriptedProvider([]),
            new SkillRegistry(),
            toolRegistry: $registry === [] ? null : $registry,
            toolUniverse: $registry === [] ? null : $registry,
        );
        $manager->register($agent);

        return $manager;
    }

    /**
     * @return list<string>
     */
    private static function toolNames(CompleteRequest $request): array
    {
        return array_map(static fn (Tool $tool): string => $tool->name(), $request->tools ?? []);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private static function turns(CompleteRequest $request): array
    {
        // Without the `<turn-context>` row (step 1.A-1): it carries the host
        // checkout's git state, not the conversation these tests pin.
        return array_map(
            static fn (TypedMessage $message): array => [$message->role(), $message->content()],
            \SugarCraft\Code\Context\TurnContextBlock::strip($request->messages),
        );
    }

    /**
     * @return Tool&object{calls: list<array<string, mixed>>}
     */
    private static function probe(string $name): Tool
    {
        return new class ($name) implements Tool {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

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

                return new ToolResult(toolCallId: $id, content: $this->name . ' ok');
            }
        };
    }
}
