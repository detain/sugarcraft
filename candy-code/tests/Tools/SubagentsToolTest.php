<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\TurnInbox;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\InterruptAgentTool;
use SugarCraft\Code\Tools\BuiltIn\SendMessageTool;
use SugarCraft\Code\Tools\BuiltIn\SubagentsTool;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\Catalog\ToolCatalog;
use SugarCraft\Code\Tools\Catalog\ToolPermissionClass;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;

/**
 * Roadmap 4.4: `Subagents` (`list`, `wait`, `cancel`) and `InterruptAgent`
 * over the run cards every delegated run keeps — what the session's agent
 * launched, how each ended and the id that continues it, a wait that wakes
 * on a finish or a reply, a soft cancel that leaves the run resumable, and an
 * interrupt that skips the rest of the run's step.
 */
final class SubagentsToolTest extends TestCase
{
    private string $storeDir;

    private string $session;

    protected function setUp(): void
    {
        $this->storeDir = sys_get_temp_dir() . '/sc_subagents_' . bin2hex(random_bytes(6));
        $this->session = 'sa-' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storeDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storeDir);
        $daemon = $this->storeDir . '-daemon';
        if (is_dir($daemon)) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($daemon, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($daemon);
        }
    }

    public function testBothToolsAreNoAskCatalogTools(): void
    {
        self::assertSame(ToolPermissionClass::NoAsk, ToolCatalog::permissionOf(SubagentsTool::NAME));
        self::assertSame(ToolPermissionClass::NoAsk, ToolCatalog::permissionOf(InterruptAgentTool::NAME));
        self::assertTrue(SubagentsTool::new()->execute(['action' => 'list'])->isError(), 'unbound, it refuses');
        self::assertTrue(InterruptAgentTool::new()->execute(['to' => 'x', 'text' => 'y'])->isError());
    }

    public function testListNamesEachRunHowItEndedAndTheIdThatContinuesIt(): void
    {
        $engine = $this->engine(new ScriptedProvider([new CompleteResponse(content: 'all clear')]), []);
        $this->task($engine)->execute(['id' => 'c', 'agent' => 'coder', 'prompt' => 'audit auth', 'description' => 'Audit the auth layer']);
        $card = AgentRunCards::runs($this->session)[0];

        $listed = SubagentsTool::new()->withEngine($engine)->execute(['action' => 'list', 'status' => 'settled']);

        self::assertFalse($listed->isError(), $listed->content());
        self::assertStringContainsString(
            sprintf('- %s · agent "coder" · complete · "Audit the auth layer" · resume id %s', $card['runId'], $card['resumeId']),
            $listed->content(),
        );
    }

    public function testARunMarkedRunningWhoseProcessIsGoneIsListedLost(): void
    {
        $this->card('gone_1', ['pid' => 2_147_483_000]);
        $engine = $this->engine(new ScriptedProvider([]), []);

        $listed = SubagentsTool::new()->withEngine($engine)->execute(['action' => 'list', 'status' => 'all'])->content();

        self::assertStringContainsString('- gone_1 · agent "coder" · lost', $listed);
        $waited = SubagentsTool::new()->withEngine($engine)->execute(['action' => 'wait'])->content();
        self::assertStringStartsWith('Nothing to wait for', $waited, 'a lost run is not waited on');
    }

    /**
     * `list` shows the running runs by default under a count line, however
     * many finished ones are newer; the count says how many settled since
     * the previous `list`, and `status` reaches the finished ones.
     */
    public function testListShowsTheRunningOnesUnderACountOfWhatSettledSinceTheLastList(): void
    {
        $this->card('old_busy', ['startedAt' => 1]);
        for ($i = 1; $i <= SubagentsTool::MAX_LISTED + 2; $i++) {
            $this->card(sprintf('done_%02d', $i), ['status' => 'complete', 'startedAt' => 10 + $i, 'finishedAt' => 20 + $i]);
        }
        $tool = SubagentsTool::new()->withEngine($this->engine(new ScriptedProvider([]), []));

        $first = $tool->execute(['action' => 'list'])->content();
        self::assertStringStartsWith('Running 1 · settled 52.', $first, 'the first list has no mark to count from');
        self::assertStringContainsString('Your running sub-agents (1, oldest first):', $first);
        self::assertStringContainsString('- old_busy · agent "coder" · running', $first, 'an old running run is not buried by newer finished ones');
        self::assertStringNotContainsString('done_01', $first);
        self::assertStringContainsString(
            '`status: "settled"` lists the 52 finished runs with their resume ids.',
            $first,
            'a count of finished runs without this pointer is a number with no door'
        );

        AgentRunCards::updateRun($this->session, 'old_busy', static fn (array $card): array => ['status' => 'complete', 'finishedAt' => PHP_INT_MAX] + $card);
        $second = $tool->execute(['action' => 'list'])->content();
        self::assertStringStartsWith('Running 0 · settled since your last list 1 (53 in all).', $second);
        self::assertStringContainsString('None of your sub-agents is running; `status: "settled"` lists the others.', $second);
        self::assertStringNotContainsString('finished runs with their resume ids', $second, 'the empty list has its own pointer; the count must not carry a second one');

        $settled = $tool->execute(['action' => 'list', 'status' => 'settled'])->content();
        self::assertStringContainsString('Your settled sub-agents (53, oldest first, the newest 50 shown):', $settled);
        self::assertStringNotContainsString('finished runs with their resume ids', $settled, 'the pointer belongs to the running filter only');
        self::assertTrue($tool->execute(['action' => 'list', 'status' => 'finished'])->isError(), 'an unknown status is refused');
    }

    public function testACardThatDoesNotNameItsOwnDirectoryIsNotARun(): void
    {
        $this->card('real_1');
        $root = AgentInbox::defaultRoot();
        self::assertNotNull($root);
        $forged = $root . '/' . $this->session . '/forged_1';
        @mkdir($forged, 0o700, true);
        file_put_contents($forged . '/' . AgentRunCards::CARD_FILE, json_encode([
            'runId' => 'someone_else', 'parent' => 'main', 'inboxSession' => 'other-session',
        ]));

        self::assertSame(['real_1'], array_column(AgentRunCards::runs($this->session), 'runId'));
    }

    public function testWaitReturnsWhenAWaitedRunFinishes(): void
    {
        $this->card('busy_1');
        $engine = $this->engine(new ScriptedProvider([]), []);
        $now = 0.0;
        $looks = 0;
        $session = $this->session;
        $tool = SubagentsTool::new()->withEngine($engine)->withWaitClock(
            static function (float $seconds) use (&$now, &$looks, $session): void {
                $now += $seconds;
                if (++$looks === 3) {
                    AgentRunCards::updateRun($session, 'busy_1', static fn (array $card): array => ['status' => 'complete', 'resumeId' => '0123456789abcdef'] + $card);
                }
            },
            static function () use (&$now): float {
                return $now;
            },
        );

        $result = $tool->execute(['action' => 'wait', 'ids' => ['busy_1'], 'timeout_seconds' => 60]);

        self::assertFalse($result->isError(), $result->content());
        self::assertStringStartsWith('1 of the sub-agents you waited on finished.', $result->content());
        self::assertStringContainsString('busy_1 · agent "coder" · complete', $result->content());
        self::assertSame(3, $looks);
    }

    public function testWaitWakesOnAReplyAndOtherwiseStopsAtItsTimeout(): void
    {
        $this->card('busy_1');
        $engine = $this->engine(new ScriptedProvider([]), []);
        $now = 0.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $idle = SubagentsTool::new()->withEngine($engine)->withWaitClock(static function (float $s) use (&$now): void {
            $now += $s;
        }, $clock);

        $timedOut = $idle->execute(['action' => 'wait', 'timeout_seconds' => 2]);

        self::assertStringStartsWith('Waited 2 s; 1 sub-agent is still running.', $timedOut->content());
        self::assertSame(2.0, $now, 'it waited exactly the timeout, never past it');

        $inbox = AgentInbox::forSession($this->session);
        self::assertNotNull($inbox);
        $inbox->send(SendMessageTool::MAIN, AgentMessage::new('agent:busy_1', 'need the API key name', \SugarCraft\Code\Agents\Live\MessageMode::Note));
        $woken = $idle->execute(['action' => 'wait', 'timeout_seconds' => 60]);

        self::assertStringStartsWith('A sub-agent sent you a message.', $woken->content());
        self::assertStringContainsString("<subagent-message from=\"busy_1\">\nneed the API key name\n</subagent-message>", $woken->content());
    }

    /**
     * The hour ceiling is the clamp the loop enforces, not prose: a request of
     * 3601 s waits exactly 3600 s, and the description and the parameter schema
     * advertise the same number the clamp uses.
     */
    public function testARequestJustOverTheCeilingWaitsExactlyTheCeiling(): void
    {
        $this->card('busy_1');
        $engine = $this->engine(new ScriptedProvider([]), []);
        $now = 0.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $idle = SubagentsTool::new()->withEngine($engine)->withWaitClock(static function (float $s) use (&$now): void {
            $now += $s;
        }, $clock);

        $result = $idle->execute(['action' => 'wait', 'timeout_seconds' => 3601]);

        self::assertStringStartsWith('Waited 3600 s; 1 sub-agent is still running.', $result->content());
        self::assertSame(3600.0, $now, 'the ask was clamped to the ceiling, never granted past it');
        self::assertStringContainsString('at most 3600', SubagentsTool::new()->description());
        self::assertStringContainsString(
            '0 to 3600 seconds (default 30)',
            SubagentsTool::new()->inputSchema()['properties']['timeout_seconds']['description'],
        );
    }

    public function testCancelStopsARunningSubAgentResumably(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'probe', [])]),
            new CompleteResponse(content: 'never reached'),
        ]);
        $engine = null;
        $cancelled = null;
        $probe = self::probe(function () use (&$engine, &$cancelled): void {
            $cancelled = SubagentsTool::new()->withEngine($engine)->execute(['action' => 'cancel', 'ids' => [AgentRunCards::runs($this->session)[0]['runId']]]);
        });
        $engine = $this->engine($provider, [$probe]);

        $result = $this->task($engine)->execute(['id' => 'c', 'agent' => 'coder', 'prompt' => 'look', 'description' => 'look']);

        self::assertInstanceOf(ToolResult::class, $cancelled);
        self::assertStringContainsString('cancel sent', $cancelled->content());
        self::assertTrue($result->isError());
        self::assertStringContainsString('was cancelled', $result->content());
        self::assertMatchesRegularExpression('/"resume": "[0-9a-f]{16}"/', $result->content(), 'it stays resumable');
        self::assertCount(1, $provider->requests, 'the next step never went out');
        self::assertSame('cancelled', AgentRunCards::runs($this->session)[0]['status']);
    }

    public function testCancelRefusesAnIdThatIsNotTheCallersSubAgent(): void
    {
        $engine = $this->engine(new ScriptedProvider([]), []);

        $result = SubagentsTool::new()->withEngine($engine)->execute(['action' => 'cancel', 'ids' => ['nobody']]);

        self::assertTrue($result->isError());
        self::assertStringContainsString('"nobody" is not one of the sub-agents you launched', $result->content());
    }

    public function testAnInterruptSkipsTheRestOfTheStepAndIsReadFirst(): void
    {
        $engine = null;
        $interrupted = null;
        $first = self::probe(function () use (&$engine, &$interrupted): void {
            $interrupted = InterruptAgentTool::new()->withEngine($engine)->execute([
                'id' => 'i1',
                'to' => AgentRunCards::runs($this->session)[0]['runId'],
                'text' => 'stop: the spec changed',
            ]);
        });
        $second = self::probe(static function (): void {
            self::fail('an interrupted step must not start its next call');
        }, 'probe2');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'probe', []), new ToolCall('c2', 'probe2', [])]),
            new CompleteResponse(content: 'replanned'),
        ]);
        $engine = $this->engine($provider, [$first, $second]);

        $result = $this->task($engine)->execute(['id' => 'c', 'agent' => 'coder', 'prompt' => 'look', 'description' => 'look']);

        self::assertInstanceOf(ToolResult::class, $interrupted);
        self::assertFalse($interrupted->isError(), $interrupted->content());
        self::assertFalse($result->isError(), $result->content());
        $messages = $provider->requests[1]->messages;
        $skipped = array_values(array_filter($messages, static fn ($m): bool => $m instanceof ToolResultMessage && $m->content() === TurnInbox::SKIPPED));
        self::assertCount(1, $skipped, 'the unstarted call was skipped');
        $framed = array_values(array_filter($messages, static fn ($m): bool => $m instanceof UserMessage && str_starts_with($m->content(), '<parent-message from="main" mode="interrupt">')));
        self::assertCount(1, $framed);
        self::assertStringContainsString('stop: the spec changed', $framed[0]->content());
    }

    public function testAFinishedSubAgentCannotBeInterrupted(): void
    {
        $this->card('done_1', ['status' => 'complete']);
        $engine = $this->engine(new ScriptedProvider([]), []);

        $result = InterruptAgentTool::new()->withEngine($engine)->execute(['to' => 'done_1', 'text' => 'stop']);

        self::assertTrue($result->isError());
        self::assertStringContainsString('has complete, so there is no step to interrupt; SendMessage', $result->content());
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function testAWorkflowRunInTheDaemonAppearsInItsLaunchersListing(): void
    {
        $engine = $this->engine(new ScriptedProvider([]), []);
        $tool = SubagentsTool::new()
            ->withDaemon($this->daemonWith(self::workflowSession(parent: $this->session)))
            ->withEngine($engine);

        $listed = $tool->execute(['action' => 'list'])->content();

        self::assertFalse($listed === '', 'the listing answered');
        self::assertStringContainsString('Workflow runs in the daemon (1):', $listed);
        self::assertStringContainsString(
            '- sess_20261218120000_deadbeef · agent "workflow" · running · "workflow: demo" · run id wf-9'
            . ' · cancel by the session id or the run id; a stopped run resumes with `resumeFrom: "wf-9"`',
            $listed,
            'the row carries the id that cancels it and the door that continues it',
        );
    }

    public function testDaemonSessionsThatAreNotWorkflowsLeaveTheListingUntouched(): void
    {
        $engine = $this->engine(new ScriptedProvider([]), []);
        $stranger = self::workflowSession();
        $plain = new BackgroundSession(
            id: 'sess_20261218120000_feedface',
            name: 'some plain run',
            agent: new Agent(name: 'coder', description: 'codes', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: false),
            task: 'not a workflow',
            workingDirectory: '/tmp',
            tags: ['task', 'agent:coder'],
            status: BackgroundSessionStatus::Running,
        );

        $listed = SubagentsTool::new()
            ->withDaemon($this->daemonWith($stranger, $plain))
            ->withEngine($engine)
            ->execute(['action' => 'list'])->content();

        self::assertStringNotContainsString('Workflow runs in the daemon', $listed, 'foreign-owned and untagged sessions stay invisible to this session');

        $cardless = SubagentsTool::new()->withEngine($engine)->execute(['action' => 'list'])->content();
        self::assertSame($cardless, $listed, 'a listing with nothing to fold is byte-identical to the old one');
    }

    public function testCancelOfAnOwnedWorkflowRunGoesThroughTheDaemon(): void
    {
        $engine = $this->engine(new ScriptedProvider([]), []);

        $result = SubagentsTool::new()
            ->withDaemon($this->daemonWith(self::workflowSession(parent: $this->session)))
            ->withEngine($engine)
            ->execute(['action' => 'cancel', 'ids' => ['sess_20261218120000_deadbeef']]);

        self::assertStringNotContainsString('is not one of the sub-agents you launched', $result->content(), 'the daemon route replaced the old refusal');
        $spoken = $result->content();
        self::assertTrue(
            str_contains($spoken, 'stopped through the daemon at its current step')
                || str_contains($spoken, 'the run is not live; nothing to cancel')
                || str_contains($spoken, 'the daemon could not stop it'),
            'one of the daemon voices answered: ' . $spoken,
        );
    }

    public function testCancelRefusesAWorkflowSessionAnotherSessionLaunched(): void
    {
        $engine = $this->engine(new ScriptedProvider([]), []);

        $result = SubagentsTool::new()
            ->withDaemon($this->daemonWith(self::workflowSession()))
            ->withEngine($engine)
            ->execute(['action' => 'cancel', 'ids' => ['sess_20261218120000_deadbeef']]);

        self::assertTrue($result->isError());
        self::assertStringContainsString('"sess_20261218120000_deadbeef" is not one of the sub-agents you launched', $result->content());
    }

    public function testWaitWaitsOnABackgroundWorkflowRunByItsRunId(): void
    {
        $engine = $this->engine(new ScriptedProvider([]), []);
        $running = self::workflowSession(parent: $this->session);
        $daemon = $this->daemonWith($running);
        $supervisor = $daemon();
        $now = 0.0;
        $looks = 0;
        $tool = SubagentsTool::new()->withDaemon($daemon)->withEngine($engine)->withWaitClock(
            static function (float $seconds) use (&$now, &$looks, $supervisor, $running): void {
                $now += $seconds;
                if (++$looks === 2) {
                    $supervisor->addSession(new BackgroundSession(
                        id: $running->id,
                        name: $running->name,
                        agent: $running->agent,
                        task: $running->task,
                        workingDirectory: $running->workingDirectory,
                        tags: $running->tags,
                        status: BackgroundSessionStatus::Completed,
                    ));
                }
            },
            static function () use (&$now): float {
                return $now;
            },
        );

        $result = $tool->execute(['action' => 'wait', 'ids' => ['wf-9'], 'timeout_seconds' => 60]);

        self::assertFalse($result->isError(), $result->content());
        self::assertStringStartsWith('1 of the sub-agents you waited on finished.', $result->content());
        self::assertStringContainsString('Workflow runs you waited on (1):', $result->content());
        self::assertSame(2, $looks, 'it waited until the run settled, not a step longer');
    }

    public function testABareWaitWaitsOnTheRunningWorkflowRunsToo(): void
    {
        $engine = $this->engine(new ScriptedProvider([]), []);
        $now = 0.0;
        $tool = SubagentsTool::new()
            ->withDaemon($this->daemonWith(self::workflowSession(parent: $this->session)))
            ->withEngine($engine)
            ->withWaitClock(
                static function (float $seconds) use (&$now): void {
                    $now += $seconds;
                },
                static function () use (&$now): float {
                    return $now;
                },
            );

        $result = $tool->execute(['action' => 'wait', 'timeout_seconds' => 5]);

        self::assertStringStartsWith('Waited 5 s; 1 sub-agent is still running.', $result->content(), 'the running run was waited on, not reported as nothing to wait for');
    }

    public function testATimedOutWorkflowRunIsListedAsEndedNeverAsRunning(): void
    {
        $engine = $this->engine(new ScriptedProvider([]), []);
        $timedOut = new BackgroundSession(
            id: 'sess_20261218120000_deadbeef',
            name: 'workflow: demo',
            agent: new Agent(name: 'workflow', description: 'd', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'demo task',
            workingDirectory: '/tmp',
            tags: ['workflow', 'workflow-run:wf-9', BackgroundSession::PARENT_TAG_PREFIX . $this->session],
            status: BackgroundSessionStatus::TimedOut,
        );
        $tool = SubagentsTool::new()->withDaemon($this->daemonWith($timedOut))->withEngine($engine);

        $running = $tool->execute(['action' => 'list'])->content();
        $settled = $tool->execute(['action' => 'list', 'status' => 'settled'])->content();

        self::assertStringNotContainsString('Workflow runs in the daemon', $running);
        self::assertStringContainsString('- sess_20261218120000_deadbeef · agent "workflow" · timed_out · "workflow: demo" · resume id wf-9', $settled);
    }

    public function testAListedRunCarriesItsStageProgressFromItsJournal(): void
    {
        $journal = \SugarCraft\Code\Workflows\WorkflowProgressJournal::at($this->storeDir . '/plan-0000000a-1.progress.jsonl');
        $journal->runStarted('plan-0000000a-1', 'demo', ['scan', 'fix']);
        $journal->stage('scan', 'started');
        $journal->agentStarted('scan-1', 'coder', null);
        $journal->agentStarted('scan-2', 'coder', null);
        $journal->agentSettled('scan-1', 'coder', 'completed', 1200, 0.0, null, null);
        $session = new BackgroundSession(
            id: 'sess_20261218120000_deadbeef',
            name: 'workflow: demo',
            agent: new Agent(name: 'workflow', description: 'd', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'demo task',
            workingDirectory: '/tmp',
            tags: ['workflow', 'workflow-run:plan-0000000a-1', 'workflow-journal:' . $journal->path(), BackgroundSession::PARENT_TAG_PREFIX . $this->session],
            status: BackgroundSessionStatus::Running,
        );
        $list = fn (BackgroundSession $session): string => SubagentsTool::new()->withDaemon($this->daemonWith($session))->withEngine($this->engine(new ScriptedProvider([]), []))
            ->execute(['action' => 'list', 'status' => 'all'])->content();

        self::assertStringContainsString('running · scan 1/2 · 1 running · 1 ok · 1.2k tokens · "workflow: demo"', $list($session));
        // Its process was stopped, so the journal has no end for the agent that was working.
        self::assertStringContainsString('timed_out · scan 1/2 · 1 ok · 1.2k tokens · "workflow: demo"', $list($session->withStatus(BackgroundSessionStatus::TimedOut)));
    }

    /**
     * @param list<BackgroundSession> ...$sessions
     */
    private function daemonWith(BackgroundSession ...$sessions): \Closure
    {
        $supervisor = new BackgroundSupervisor(tempRoot: $this->storeDir . '-daemon');
        foreach ($sessions as $session) {
            $supervisor->addSession($session);
        }

        return static fn (): BackgroundSupervisor => $supervisor;
    }

    private static function workflowSession(string $runId = 'wf-9', ?string $parent = null): BackgroundSession
    {
        return new BackgroundSession(
            id: 'sess_20261218120000_deadbeef',
            name: 'workflow: demo',
            agent: new Agent(name: 'workflow', description: 'd', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'demo task',
            workingDirectory: '/tmp',
            tags: ['workflow', 'workflow-run:' . $runId, BackgroundSession::PARENT_TAG_PREFIX . ($parent ?? 'other-session')],
            status: BackgroundSessionStatus::Running,
        );
    }

    private function card(string $runId, array $fields = []): void
    {
        self::assertTrue(AgentRunCards::recordRun($this->session, $fields + [
            'runId' => $runId,
            'agent' => 'coder',
            'parent' => SendMessageTool::MAIN,
            'inboxSession' => $this->session,
            'status' => AgentRunCards::STATUS_RUNNING,
            'pid' => (int) getmypid(),
            'startedAt' => (int) floor(microtime(true) * 1000),
        ]));
    }

    /**
     * @param list<Tool> $extra
     */
    private function engine(ScriptedProvider $provider, array $extra): EngineBackend
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry());
        $manager->register(RosterAgent::named('coder', maxTurns: 5));

        return EngineBackend::new($provider, 'm')
            ->withTools([...$extra, new TaskTool($manager, suspended: new SuspendedDelegations($this->storeDir))])
            ->withSessionId($this->session);
    }

    private function task(EngineBackend $engine): TaskTool
    {
        foreach ($engine->tools() as $tool) {
            if ($tool instanceof TaskTool) {
                return $tool->withEngine($engine);
            }
        }
        self::fail('no Task tool');
    }

    private static function probe(\Closure $during, string $name = 'probe'): Tool
    {
        return new class ($during, $name) implements Tool {
            public function __construct(private \Closure $during, private string $name)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function description(): string
            {
                return 'acts while it runs';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                ($this->during)();

                return new ToolResult(toolCallId: (string) ($args['id'] ?? ''), content: 'probed');
            }
        };
    }
}
