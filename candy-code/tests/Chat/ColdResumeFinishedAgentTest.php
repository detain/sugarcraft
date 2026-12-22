<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Code\App\AgentControlMsg;
use SugarCraft\Code\App\AgentMessageSentMsg;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\AgentResume;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;

/**
 * Roadmap P-D2 "cold resume" (Appendix P §5.3): a message to a FINISHED run
 * continues it — a follow-up run of the same conversation, detached from any
 * parent turn — instead of going to a mailbox nobody reads any more.
 */
final class ColdResumeFinishedAgentTest extends TestCase
{
    private string $storeDir;

    private SuspendedDelegations $store;

    protected function setUp(): void
    {
        $this->storeDir = sys_get_temp_dir() . '/sc_cold_resume_' . bin2hex(random_bytes(6));
        $this->store = new SuspendedDelegations($this->storeDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storeDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storeDir);
    }

    public function testAResumerContinuesTheFinishedRunsConversation(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: 'found two bugs'),
            new CompleteResponse(content: 'fixed both'),
        ]);
        [$engine, $registry] = $this->finishedRun($provider, 'resume-unit');
        $state = $registry->all()[0];
        $this->assertNotNull($state->resumeId, 'fixture: the finished run named a resume id');

        $frames = [];
        $result = null;
        AgentResume::new($engine)->withoutFork()
            ->run('coder', (string) $state->resumeId, 'now fix what you found', 'audit', static function (SubAgentActivity $a) use (&$frames): void {
                $frames[] = $a;
            })
            ->then(static function (ToolResult $r) use (&$result): void {
                $result = $r;
            });

        $this->assertInstanceOf(ToolResult::class, $result);
        $this->assertFalse($result->isError(), $result->content());
        $this->assertStringContainsString('fixed both', $result->content());
        $this->assertStringContainsString('resumed 1 time)', $result->content(), 'the same delegation, continued');

        $turns = array_map(static fn ($m): array => [$m->role(), $m->content()], \SugarCraft\Code\Context\TurnContextBlock::strip($provider->requests[1]->messages));
        $this->assertSame(['assistant', 'found two bugs'], $turns[\count($turns) - 2], 'the follow-up sees its own report');
        $this->assertSame(['user', 'now fix what you found'], $turns[\count($turns) - 1]);

        $ops = array_map(static fn (SubAgentActivity $a): string => $a->op, $frames);
        $this->assertSame(SubAgentActivity::OP_STARTED, $ops[0], 'its beats reach the caller');
        $this->assertSame(SubAgentActivity::OP_FINISHED, $ops[\count($ops) - 1]);
        $this->assertStringStartsWith(AgentResume::CALL_PREFIX, $frames[0]->parentCallId, 'under a follow-up call id, not a parent turn\'s');
    }

    public function testNothingToSayMeansContinue(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: 'part one'),
            new CompleteResponse(content: 'part two'),
        ]);
        [$engine, $registry] = $this->finishedRun($provider, 'resume-continue');

        AgentResume::new($engine)->withoutFork()->run('coder', (string) $registry->all()[0]->resumeId, '  ');

        $last = \SugarCraft\Code\Context\TurnContextBlock::strip($provider->requests[1]->messages);
        $this->assertSame(AgentResume::CONTINUE_TEXT, end($last)->content());
    }

    /**
     * Roadmap 4.1-1, relaxed: a preset model the session's provider cannot
     * serve fails neither the first run nor its follow-up — both run on the
     * session's model, and the follow-up's result says so again.
     */
    public function testAFollowUpOfARunWhosePresetModelIsNotServedRunsOnTheSessionModel(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: 'found two bugs'),
            new CompleteResponse(content: 'fixed both'),
        ]);
        [$engine, $registry] = $this->finishedRun($provider, 'resume-fallback', RosterAgent::named('coder', [], maxTurns: 5)->withModel('sonnet'));

        $result = null;
        AgentResume::new($engine)->withoutFork()
            ->run('coder', (string) $registry->all()[0]->resumeId, 'now fix what you found')
            ->then(static function (ToolResult $r) use (&$result): void {
                $result = $r;
            });

        $this->assertInstanceOf(ToolResult::class, $result);
        $this->assertFalse($result->isError(), $result->content());
        $this->assertStringContainsString('fixed both', $result->content());
        $this->assertSame(['m', 'm'], array_map(static fn ($r): string => $r->model, $provider->requests));
        $this->assertStringContainsString('[model: m (agent "coder" asked for "sonnet", a Claude Code tier name', $result->content());
    }

    public function testAnEngineWithoutATaskToolCannotResume(): void
    {
        $resume = AgentResume::new(EngineBackend::new(new ScriptedProvider([]), 'm'))->withoutFork();
        $this->assertFalse($resume->available());

        $result = null;
        $resume->run('coder', 'abc', 'go')->then(static function (ToolResult $r) use (&$result): void {
            $result = $r;
        });
        $this->assertInstanceOf(ToolResult::class, $result);
        $this->assertTrue($result->isError());
    }

    /**
     * The whole path, through the Agent View's composer: Enter on a finished
     * run starts a follow-up in a forked child, the view's row walks from
     * "follow-up running" to "replied", and the main transcript keeps one
     * ui-only row.
     */
    public function testTheComposerContinuesAFinishedRunInTheBackground(): void
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('the detached follow-up forks; without ext-pcntl it runs in-process (covered above)');
        }

        $session = 'cold-' . bin2hex(random_bytes(4));
        $provider = new ScriptedProvider([
            new CompleteResponse(content: 'found two bugs'),
            new CompleteResponse(content: 'fixed both'),
        ]);
        [$engine, $registry, $manager] = $this->finishedRun($provider, $session);
        $runId = $registry->all()[0]->id;

        $chat = (new Chat(history: [Message::user('audit')], backend: $engine, agentManager: $manager))
            ->withCurrentSessionId($session)
            // 200 (not the family's 100) cols: since 8013e0f20 (CL-2 F1)
            // WindowSizeMsg crosses the pane auto-enable choke, so at 100 the
            // docked files/agents bands leave the chat column ~24 wide and
            // fitToPane WRAPS (never truncates) the notice row — the label
            // survives, just split across rows, so the single-row pins below
            // need a band wide enough to hold it.
            ->withSize(200, 24);
        foreach ($registry->all() as $state) {
            // The chat's own registry gets the same beats the fixture saw.
            $chat->agentLive()->apply(new SubAgentActivity(
                SubAgentActivity::OP_FINISHED,
                $state->id,
                $state->name,
                '',
                99,
                'found two bugs',
                parentCallId: $state->parentCallId,
                outcome: SubAgentActivity::OUTCOME_COMPLETE,
                resumeId: $state->resumeId,
            ));
        }
        // P-AGENT.b (W17) window semantics: the view's composer is its own
        // window's draft — opening the view stashes the main draft and
        // restores the view window's (empty) one. The production shape is
        // therefore open-first-then-type, so the runes ride App::update and
        // land in the view's composer.
        [$app] = App::new($this->createMock(ProviderInterface::class), 'm')
            ->withChat($chat)
            ->update(new WindowSizeMsg(200, 24));
        $app = $app->openAgentView($runId);
        foreach (mb_str_split('now fix them') as $rune) {
            [$app] = $app->update(new KeyMsg(KeyType::Char, $rune));
        }

        [$app, $cmd] = $app->update(new KeyMsg(KeyType::Enter));
        $this->assertSame('', $app->chat?->inputBuf, 'the draft was taken');
        $history = $app->chat->history;
        $row = $history[array_key_last($history)];
        $this->assertStringContainsString('you → coder · now fix them', $row->content, 'the main transcript keeps a row');
        $this->assertTrue($row->uiOnly, 'that the main model is never shown');

        $this->assertInstanceOf(\Closure::class, $cmd);
        $batch = $cmd();
        $this->assertInstanceOf(BatchMsg::class, $batch);
        [$starting, $async] = array_map(static fn (\Closure $c): mixed => $c(), $batch->cmds);
        $this->assertInstanceOf(AgentMessageSentMsg::class, $starting);
        $this->assertSame(AgentMessageSentMsg::RESUMING, $starting->status);
        [$app] = $app->update($starting);
        $this->assertStringContainsString('↻ follow-up running', self::plain($app));

        $this->assertInstanceOf(AsyncCmd::class, $async);
        $settled = null;
        $guard = Loop::addTimer(30.0, static fn () => Loop::stop());
        $async->promise->then(static function ($msg) use (&$settled): void {
            $settled = $msg;
            Loop::stop();
        });
        Loop::run();
        Loop::cancelTimer($guard);

        $this->assertInstanceOf(AgentMessageSentMsg::class, $settled, 'the follow-up settled');
        $this->assertSame(AgentMessageSentMsg::REPLIED, $settled->status, (string) $settled->detail);
        [$app] = $app->update($settled);
        $frame = self::plain($app);
        $this->assertStringContainsString('↩ replied', $frame);
        $this->assertStringNotContainsString('↻ follow-up running', $frame, 'one row per message');

        $followUps = array_filter(
            $app->chat->agentLive()->all(),
            static fn ($s): bool => str_starts_with($s->parentCallId, AgentResume::CALL_PREFIX),
        );
        $this->assertCount(1, $followUps, 'the follow-up\'s beats came back from the child');
        $this->assertTrue(array_values($followUps)[0]->isFinished());
    }

    /**
     * A follow-up whose process dies mid-run reports no end, so its result
     * settling is what ends its run; otherwise it reads "running", and keeps
     * the animation clock going, for the rest of the session.
     */
    public function testAFollowUpThatDiesWithoutAFinishedFrameStillEndsItsRun(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('the follow-up runs in a forked child, which this test kills');
        }

        $session = 'cold-' . bin2hex(random_bytes(4));
        $suite = getmypid();
        $provider = new ScriptedProvider([
            new CompleteResponse(content: 'found two bugs'),
            static function () use ($suite): CompleteResponse {
                if (getmypid() === $suite) {
                    throw new \LogicException('the follow-up did not run in a child');
                }
                posix_kill(getmypid(), SIGKILL);

                return new CompleteResponse(content: 'never sent');
            },
        ]);
        [$engine, $registry, $manager] = $this->finishedRun($provider, $session);
        $inbox = new \ArrayObject();
        $live = AgentLiveRegistry::of($inbox);
        $first = $registry->all()[0];
        $live->apply(new SubAgentActivity(
            SubAgentActivity::OP_FINISHED,
            $first->id,
            $first->name,
            '',
            99,
            'found two bugs',
            parentCallId: $first->parentCallId,
            outcome: SubAgentActivity::OUTCOME_COMPLETE,
            resumeId: $first->resumeId,
        ));
        $chat = (new Chat(history: [Message::user('audit')], backend: $engine, agentManager: $manager, liveToolEvents: $inbox))
            ->withCurrentSessionId($session);

        [, $cmd] = $chat->update(new AgentControlMsg(AgentControlMsg::RESUME, [$first->id], 'now fix them'));
        $this->assertInstanceOf(\Closure::class, $cmd);
        $batch = $cmd();
        $this->assertInstanceOf(BatchMsg::class, $batch);
        [, $async] = array_map(static fn (\Closure $c): mixed => $c(), $batch->cmds);
        $this->assertInstanceOf(AsyncCmd::class, $async);
        $settled = null;
        $guard = Loop::addTimer(30.0, static fn () => Loop::stop());
        $async->promise->then(static function ($msg) use (&$settled): void {
            $settled = $msg;
            Loop::stop();
        });
        Loop::run();
        Loop::cancelTimer($guard);

        $this->assertInstanceOf(AgentMessageSentMsg::class, $settled, 'the follow-up settled');
        $this->assertSame(AgentMessageSentMsg::FAILED, $settled->status);
        $followUps = array_values(array_filter(
            $live->all(),
            static fn ($s): bool => str_starts_with($s->parentCallId, AgentResume::CALL_PREFIX),
        ));
        $this->assertCount(1, $followUps, 'fixture: the child had reported its run before it died');
        $this->assertSame(SubAgentActivity::OUTCOME_FAILED, $followUps[0]->outcome);
        $this->assertSame($settled->detail, $followUps[0]->error);
        $this->assertFalse($live->hasRunGoing(), 'so nothing keeps the clock going');
    }

    /**
     * A run of agent `coder` that finished with "found two bugs", through a
     * bound Task tool on session $session: the engine (carrying the unbound
     * tool, as a session's does), the registry its beats folded into, and
     * the manager.
     *
     * @return array{0: EngineBackend, 1: AgentLiveRegistry, 2: AgentManager}
     */
    private function finishedRun(ScriptedProvider $provider, string $session, ?\SugarCraft\Code\Agents\Agent $coder = null): array
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [], toolUniverse: []);
        $manager->register($coder ?? RosterAgent::named('coder', [], maxTurns: 5));
        $task = new TaskTool($manager, suspended: $this->store);
        $engine = EngineBackend::new($provider, 'm')->withTools([$task])->withSessionId($session);

        $registry = AgentLiveRegistry::new();
        $first = $task->withEngine($engine, null, static function (SubAgentActivity $a) use ($registry): void {
            $registry->apply($a);
        })->execute(['id' => 'call_1', 'agent' => 'coder', 'prompt' => 'audit sugar-core', 'description' => 'audit']);
        $this->assertFalse($first->isError(), $first->content());

        return [$engine, $registry, $manager];
    }

    private static function plain(App $app): string
    {
        $view = $app->view();

        return (string) preg_replace('/\x{E000}[^\x{E001}]*\x{E001}|[\x{E000}-\x{F8FF}]/u', '', \SugarCraft\Core\Util\Ansi::strip(\is_string($view) ? $view : $view->body));
    }
}
