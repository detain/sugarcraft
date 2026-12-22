<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\BackgroundRunProjection;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\App\AgentControlMsg;
use SugarCraft\Code\App\AgentMessageSentMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\BackgroundSessionStoppedMsg;
use SugarCraft\Code\App\BackgroundTickMsg;
use SugarCraft\Code\App\DockPaneMsg;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Chat\AnimationClock;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tui\AgentStrip;
use SugarCraft\Code\Tui\KeyboardHandler;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\Renderer;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * A background `Task` run is an agent on screen while it works: the
 * background poll reads its transcript log into the live registry, so it gets
 * a strip chip, a tile in the live-agent column and an Agent View, ends when
 * its session reports its result, and its stop is the background session's
 * own. Nothing of it is read while a frame paints.
 *
 * Before this, a background run reached the registry not at all, and its
 * session printed nothing until its result: no chip, no tile, no view.
 */
final class BackgroundAgentRunsTest extends TestCase
{
    private string $root = '';

    private string $id = '';

    private BackgroundSupervisor $supervisor;

    private SubAgentTranscriptLog $log;

    protected function setUp(): void
    {
        parent::setUp();
        Renderer::resetSizeCache();
        $this->root = sys_get_temp_dir() . '/cc-bgruns-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o700, true);
        $this->id = 'sess_20261216222328_' . bin2hex(random_bytes(4));
        $this->supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $this->supervisor->addSession($this->session(BackgroundSessionStatus::Running));
        $this->log = SubAgentTranscriptLog::forRun($this->id, 'subagent_9_' . bin2hex(random_bytes(3)));
        $this->log->user('port the renderer');
        $this->log->toolCall('c1', 'Bash', ['command' => 'git status']);
    }

    protected function tearDown(): void
    {
        @unlink($this->log->path());
        @rmdir(\dirname($this->log->path()));
        $inbox = AgentInbox::directoryFor($this->id, (string) AgentInbox::defaultRoot());
        foreach (glob($inbox . '/*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach ([...(glob($inbox . '/*') ?: []), $inbox] as $dir) {
            @rmdir($dir);
        }
        @rmdir($this->root);
        Renderer::resetSizeCache();
        parent::tearDown();
    }

    public function testTheBackgroundPollPutsARunningBackgroundTaskInTheStripAndTheColumn(): void
    {
        $app = $this->app();
        self::assertSame([], AgentStrip::items($app->chat->agentLive()));

        [$app] = $app->update(new BackgroundTickMsg());

        $items = AgentStrip::items($app->chat->agentLive());
        self::assertSame([$this->id], array_map(static fn ($s): string => $s->id, $items));
        self::assertTrue($items[0]->isRunning());

        $frame = Ansi::strip(Renderer::renderView($app, 160, 40)->body);
        self::assertStringContainsString('agents:', $frame, 'the strip lists it');
        self::assertStringContainsString('⇣ bg Port it (@coder)', $frame, 'a running background Task gets a tile though its session printed nothing');
        self::assertStringContainsString('Bash git status', $frame, 'the tile shows what the log said it is doing');
    }

    public function testANewLogLineMovesTheRunOnTheNextPoll(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        self::assertSame(1, $app->chat->agentLive()->get($this->id)?->toolCount);

        $this->log->toolResult('c1', 'Bash', true, 'clean');
        $this->log->toolCall('c2', 'Read', ['file_path' => 'src/Renderer.php']);
        [$app] = $app->update(new BackgroundTickMsg());

        $state = $app->chat->agentLive()->get($this->id);
        self::assertSame(2, $state?->toolCount);
        self::assertSame('Read', $state?->currentCall()?->tool);
    }

    public function testTheRunFinishesWhenItsSessionReportsItsResult(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        $this->log->status('complete', SubAgentActivity::OUTCOME_COMPLETE, null);
        $this->supervisor->addSession($this->session(BackgroundSessionStatus::Completed));

        [$app] = $app->update(new BackgroundTickMsg());

        $state = $app->chat->agentLive()->get($this->id);
        self::assertTrue($state?->isFinished());
        self::assertSame(SubAgentActivity::OUTCOME_COMPLETE, $state?->outcome);
    }

    /** `/bg stop` settles the session between two polls, and the poll is what ends its run. */
    public function testAStopBetweenTwoPollsStillEndsTheRunAndTheClock(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        self::assertNotNull(self::producer($app->subscriptions(), AnimationClock::SUBSCRIPTION), 'fixture: the run drives the clock');

        $this->supervisor->addSession($this->session(BackgroundSessionStatus::Stopped));
        self::assertFalse($this->supervisor->hasActiveSessions(), 'fixture: no session is left to poll for');
        $poll = self::producer($app->subscriptions(), 'code.background-poll');
        self::assertNotNull($poll, 'one more poll is due for the run');

        [$app] = $app->update($poll());
        self::assertTrue($app->chat->agentLive()->get($this->id)?->isFinished());
        self::assertNull(self::producer($app->subscriptions(), 'code.background-poll'));
        self::assertNull(self::producer($app->subscriptions(), AnimationClock::SUBSCRIPTION));
    }

    /** Nothing on screen counts for a stalled session, so nothing ticks for it. */
    public function testAStalledSessionLeavesTheScreenStill(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        $silent = $this->supervisor->session($this->id);
        (new \ReflectionProperty($silent, 'lastHeartbeat'))->setValue($silent, time() - 2 * BackgroundSupervisor::HEARTBEAT_TIMEOUT_SECS);
        [$app] = $app->update(new BackgroundTickMsg());
        self::assertSame(BackgroundSessionStatus::Stalled, $this->supervisor->session($this->id)?->status, 'fixture: no sign of life');
        [$app] = $app->update(new WindowSizeMsg(500, 50));
        foreach ([Pane::Agents, Pane::Tasks] as $pane) {
            [$app] = $app->update(new DockPaneMsg('left', $pane->value));
            $app->view();
            self::assertNull(self::producer($app->subscriptions(), AnimationClock::SUBSCRIPTION), $pane->value);
        }
    }

    public function testTheAgentViewOpensOnTheRunsOwnLog(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());

        $frame = $app->openAgentView($this->id)->agentViewFrame();

        self::assertNotNull($frame);
        self::assertSame($this->log->path(), $frame['state']?->transcriptLog);
        self::assertTrue($frame['transcript'], 'the view tails the run\'s transcript');
        self::assertNotSame([], $frame['rows']);
    }

    public function testStopIsTheBackgroundSessionsOwnStop(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        $history = $app->chat->history;

        [$stopping, $cmd] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::CANCEL, [$this->id]));

        self::assertSame(Lang::t('tui.app.bg_agent.stopping', ['names' => 'coder']), $stopping->status);
        self::assertSame($history, $stopping->chat->history, 'the chat wrote no mailbox cancel and no refusal');
        self::assertInstanceOf(\Closure::class, $cmd);
        $stopped = $this->stopMsgFrom($cmd);
        self::assertInstanceOf(BackgroundSessionStoppedMsg::class, $stopped, 'the cmd runs the /bg stop of this session');
        self::assertSame($this->id, $stopped->sessionId);
    }

    public function testTheStripsStopKeyAsksTheBackgroundStop(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        $state = $app->chat->agentLive()->get($this->id);
        self::assertNotNull($state);

        $msg = (new \ReflectionMethod(KeyboardHandler::class, 'stripCancel'))->invoke(null, $state);

        self::assertInstanceOf(AgentControlMsg::class, $msg);
        self::assertSame([AgentControlMsg::CANCEL, [$this->id]], [$msg->verb, $msg->agentIds]);
    }

    public function testAMessageReachesTheDaemonsRunAsTheUsers(): void
    {
        $this->startedHere();
        [$app] = $this->app()->update(new BackgroundTickMsg());

        [, $cmd] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::MESSAGE, [$this->id], 'skip the changelog'));

        $sent = $cmd === null ? null : $cmd();
        self::assertInstanceOf(AgentMessageSentMsg::class, $sent);
        self::assertSame([AgentMessageSentMsg::QUEUED, null], [$sent->status, $sent->detail]);
        $read = $this->daemonInbox()->drain($this->runId());
        self::assertSame([['user', 'skip the changelog']], array_map(static fn (AgentMessage $m): array => [$m->from, $m->text], $read));
    }

    /** Its row said `queued`; now that the run is over it says so there, and in the conversation for whoever has the view closed. */
    public function testAMessageAKilledRunDidNotReadIsReportedAsNotDelivered(): void
    {
        $this->startedHere();
        [$app] = $this->app()->update(new BackgroundTickMsg());
        [$app, $cmd] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::MESSAGE, [$this->id], 'skip the changelog'));
        [$app] = $app->update($cmd === null ? self::fail() : $cmd());
        self::assertStringContainsString('⧗ queued', self::sentRow($app, $this->id));

        $this->supervisor->addSession($this->session(BackgroundSessionStatus::Stopped));
        for ($poll = 0; $poll < 2; $poll++) {
            self::assertNotNull(self::producer($app->subscriptions(), 'code.background-poll'), 'a poll is due until the user was told');
            [$app, $cmd] = $app->update(new BackgroundTickMsg());
        }
        $sent = null;
        for ($pending = [$cmd ?? self::fail()]; $pending !== [] && $sent === null;) {
            $msg = array_shift($pending)();
            $sent = $msg instanceof AgentMessageSentMsg ? $msg : null;
            array_push($pending, ...($msg instanceof \SugarCraft\Core\BatchMsg ? $msg->cmds : []));
        }
        self::assertInstanceOf(AgentMessageSentMsg::class, $sent);
        [$app] = $app->update($sent);

        self::assertStringContainsString('✗ ' . Lang::t('host.runs.message_unread'), self::sentRow($app, $this->id));
        $said = Lang::t('host.runs.message_lost', ['name' => 'coder', 'text' => 'skip the changelog']);
        self::assertCount(1, array_filter($app->chat->history, static fn (\SugarCraft\Code\Message $row): bool => $row->content === $said));
        self::assertNull(self::producer($app->subscriptions(), 'code.background-poll'));
    }

    /** The one row the view draws for what the user sent run $id. */
    private static function sentRow(App $app, string $id): string
    {
        $rows = array_filter($app->openAgentView($id)->agentViewFrame()['rows'] ?? [], static fn (\SugarCraft\Code\Message $row): bool => str_starts_with($row->content, 'you → '));
        self::assertCount(1, $rows);

        return array_values($rows)[0]->content;
    }

    /** Nobody here has the key of a daemon an earlier launch started, so the message claims nothing it cannot prove. */
    public function testAMessageToARunOfAnEarlierLaunchGoesAsTheMainAgentsAndSaysSo(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());

        [$after, $cmd] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::MESSAGE, [$this->id], 'skip the changelog'));

        self::assertSame(Lang::t('tui.app.bg_agent.as_parent', ['names' => 'coder']), $after->status);
        $sent = $cmd === null ? null : $cmd();
        self::assertInstanceOf(AgentMessageSentMsg::class, $sent);
        self::assertSame(Lang::t('tui.agent_view.sent.as_parent'), $sent->detail);
        $rejected = 0;
        $read = $this->daemonInbox()->drain($this->runId(), static function () use (&$rejected): void {
            $rejected++;
        });
        self::assertSame([['parent', 'skip the changelog']], array_map(static fn (AgentMessage $m): array => [$m->from, $m->text], $read));
        self::assertSame(0, $rejected);
    }

    public function testAnInterruptPauseAndResumeReachItToo(): void
    {
        $this->startedHere();
        [$app] = $this->app()->update(new BackgroundTickMsg());

        [$app] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::INTERRUPT, [$this->id], 'stop testing'));
        self::assertTrue($this->daemonInbox()->pending($this->runId()), 'the step skips the calls it has not started');
        [$app] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::PAUSE, [$this->id]));
        self::assertTrue($app->isAgentPaused($this->id));
        [$app] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::RESUME, [$this->id]));
        self::assertFalse($app->isAgentPaused($this->id));

        $verbs = array_map(static fn (AgentMessage $m): string => $m->text, $this->daemonInbox()->takeControls($this->runId()));
        self::assertSame(['pause', 'resume'], $verbs);
    }

    public function testWhatABackgroundRunDoesNotTakeIsRefusedWithTheReason(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());

        foreach ([AgentControlMsg::BACKGROUND => 'host.runs.in_background', AgentControlMsg::OPEN_SESSION => 'host.runs.no_session'] as $verb => $why) {
            [$refused, $cmd] = $app->deliverAgentControl(new AgentControlMsg($verb, [$this->id]));
            self::assertSame(Lang::t('tui.app.bg_agent.refused', ['names' => 'coder', 'reason' => Lang::t($why)]), $refused->status, $verb);
            self::assertNull($cmd, $verb);
        }
    }

    public function testARunThatHasNotStartedItsLogYetSaysSo(): void
    {
        unlink($this->log->path());
        [$app] = $this->app()->update(new BackgroundTickMsg());

        [$refused, $cmd] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::MESSAGE, [$this->id], 'hello'));

        self::assertSame(Lang::t('tui.app.bg_agent.refused', ['names' => 'coder', 'reason' => Lang::t('host.runs.refused.starting')]), $refused->status);
        self::assertNull($cmd, 'the draft stays in the composer');
    }

    /** A finished run is no refusal: the message goes on to the follow-up that continues it, which needs a Task tool. */
    public function testAMessageToAFinishedRunGoesToItsFollowUp(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        $app->chat->agentLive()->apply(new SubAgentActivity(SubAgentActivity::OP_FINISHED, $this->id, 'coder', '', 99, '', 0, 0.0, outcome: SubAgentActivity::OUTCOME_COMPLETE, resumeId: '0123456789abcdef'));

        [$after, $cmd] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::MESSAGE, [$this->id], 'and the tests'));

        self::assertNotSame(Lang::t('tui.app.bg_agent.refused', ['names' => 'coder', 'reason' => Lang::t('host.runs.refused.finished')]), $after->status);
        $sent = $cmd === null ? null : $cmd();
        self::assertInstanceOf(AgentMessageSentMsg::class, $sent);
        self::assertSame(Lang::t('chat.agents.followup.needs_engine'), $sent->detail);
    }

    public function testAFinishedRunsStopSaysItIsFinished(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        $this->supervisor->addSession($this->session(BackgroundSessionStatus::Completed));
        [$app] = $app->update(new BackgroundTickMsg());

        [$after, $cmd] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::CANCEL, [$this->id]));

        self::assertSame(Lang::t('tui.app.bg_agent.finished', ['names' => 'coder']), $after->status);
        self::assertNull($cmd);
    }

    public function testAPaintReadsNoFile(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        $projection = BackgroundRunProjection::of($app->chat->agentLive());
        $reads = $projection->reads();
        self::assertGreaterThan(0, $reads, 'the poll read the log');

        for ($i = 0; $i < 3; $i++) {
            Renderer::renderView($app, 160, 40);
        }
        $app->openAgentView($this->id)->view();

        self::assertSame($reads, $projection->reads(), 'frames read only what the poll held');
    }

    public function testABackgroundRunIsReadDuringABusyTurn(): void
    {
        $provider = $this->createMock(ProviderInterface::class);
        $app = App::new($provider, 'test-model')->withChat(new Chat(backgroundSupervisor: $this->supervisor, inFlight: true));

        // The turn's own Msgs keep arriving between polls.
        [$app] = $app->update(new \SugarCraft\Core\Msg\WindowSizeMsg(160, 40));
        [$app] = $app->update(new BackgroundTickMsg());
        [$app] = $app->update(new \SugarCraft\Core\Msg\WindowSizeMsg(161, 40));
        $this->log->toolCall('c2', 'Grep', ['pattern' => 'Renderer']);
        [$app] = $app->update(new BackgroundTickMsg());

        self::assertTrue($app->chat->inFlight);
        self::assertSame('Grep', $app->chat->agentLive()->get($this->id)?->currentCall()?->tool, 'each mid-turn poll reads what the log gained');
    }

    /**
     * Program tells subscriptions apart by their producer's object id, so a
     * producer built afresh on every subscriptions() call re-armed its timer
     * after every Msg: with a turn's events arriving every 0.1 s, the Agent
     * View's 0.2 s tail tick never fired and the window stood still.
     */
    public function testTheAgentViewTailTickKeepsItsTimerWhileMsgsArrive(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        $app = $app->openAgentView($this->id);
        $id = App::AGENT_VIEW_SUBSCRIPTION . $this->id;

        $program = $this->program();
        $reconcile = new \ReflectionMethod(\SugarCraft\Core\Program::class, 'reconcileSubscriptions');
        $active = new \ReflectionProperty(\SugarCraft\Core\Program::class, 'activeSubscriptions');
        $reconcile->invoke($program, $app->subscriptions());
        $timer = $active->getValue($program)[$id][0] ?? null;
        self::assertNotNull($timer);
        $producer = self::producer($app->subscriptions(), $id);

        for ($i = 0; $i < 3; $i++) {
            [$app] = $app->update(new \SugarCraft\Core\Msg\WindowSizeMsg(160 + $i, 40));
            self::assertSame($producer, self::producer($app->subscriptions(), $id), 'the same producer on every call');
            $reconcile->invoke($program, $app->subscriptions());
            self::assertSame($timer, $active->getValue($program)[$id][0] ?? null, 'the live timer is kept, so it fires on its cadence');
        }
    }

    public function testTheIdleCompactTickKeepsOneProducer(): void
    {
        $provider = $this->createMock(ProviderInterface::class);
        $app = App::new($provider, 'm')->withChat(new Chat(
            compactorConfig: \SugarCraft\Code\Context\CompactorConfig::new()->withIdleAuto(true),
        ));
        $first = self::producer($app->subscriptions(), App::IDLE_COMPACT_SUBSCRIPTION);
        [$app] = $app->update(new \SugarCraft\Core\Msg\WindowSizeMsg(120, 40));

        self::assertNotNull($first);
        self::assertSame($first, self::producer($app->subscriptions(), App::IDLE_COMPACT_SUBSCRIPTION));
    }

    public function testAParkedTabsTicksKeepTheirProducerWhileTheirOwnStays(): void
    {
        $inner = static fn (): ?\SugarCraft\Core\Msg => null;
        $subs = (new \SugarCraft\Core\Subscriptions())->withTick('pump', 0.1, $inner);

        $first = self::producer(\SugarCraft\Code\App\Tabs\TabScope::subscriptions('t2', $subs), \SugarCraft\Code\App\Tabs\TabScope::ID_PREFIX . 't2:pump');
        $again = self::producer(\SugarCraft\Code\App\Tabs\TabScope::subscriptions('t2', $subs), \SugarCraft\Code\App\Tabs\TabScope::ID_PREFIX . 't2:pump');
        $other = self::producer(
            \SugarCraft\Code\App\Tabs\TabScope::subscriptions('t2', (new \SugarCraft\Core\Subscriptions())->withTick('pump', 0.1, static fn (): ?\SugarCraft\Core\Msg => null)),
            \SugarCraft\Code\App\Tabs\TabScope::ID_PREFIX . 't2:pump',
        );

        self::assertSame($first, $again, 'the same inner producer keeps one wrapper');
        self::assertNotSame($first, $other, 'a new inner producer is a new subscription');
    }

    private static function producer(?\SugarCraft\Core\Subscriptions $subscriptions, string $id): ?\Closure
    {
        foreach ($subscriptions?->all() ?? [] as $subscription) {
            if ($subscription->id === $id) {
                return $subscription->produce;
            }
        }

        return null;
    }

    private function program(): \SugarCraft\Core\Program
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        $output = fopen('php://memory', 'w+');
        self::assertNotFalse($output);

        return new \SugarCraft\Core\Program($this->app(), new \SugarCraft\Core\ProgramOptions(
            useAltScreen: false,
            catchInterrupts: false,
            input: $sockets[0],
            output: $output,
            loop: new \React\EventLoop\StreamSelectLoop(),
        ));
    }

    private function app(): App
    {
        $provider = $this->createMock(ProviderInterface::class);
        $provider->method('name')->willReturn('TestProvider');

        return App::new($provider, 'test-model')->withChat(new Chat(backgroundSupervisor: $this->supervisor));
    }

    private function session(BackgroundSessionStatus $status): BackgroundSession
    {
        return new BackgroundSession(
            id: $this->id,
            name: 'Port it (@coder)',
            agent: new Agent(name: 'coder', description: 'codes', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: false),
            task: 'port the renderer',
            workingDirectory: '/tmp',
            tags: ['task', 'agent:coder'],
            status: $status,
        );
    }

    /** Give the session the key note a daemon started by this launch has. */
    private function startedHere(): void
    {
        $ipc = new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc');
        $ipc->setValue($this->supervisor, [$this->id => [
            'socketPath' => $this->root . '/s.sock', 'bufferPath' => $this->root . '/s.buffer', 'pid' => (int) getmypid(),
            'inboxKeyId' => AgentInbox::keyId(AgentInbox::daemonKey($this->id)),
        ]]);
    }

    private function runId(): string
    {
        return basename($this->log->path(), '.jsonl');
    }

    /** The mailbox as the daemon reads it, with the key it was handed. */
    private function daemonInbox(): AgentInbox
    {
        $inbox = AgentInbox::forSession($this->id, AgentInbox::daemonKey($this->id));
        self::assertNotNull($inbox);

        return $inbox;
    }

    /** Run $cmd's batch and settle the promise its stop starts. */
    private function stopMsgFrom(\Closure $cmd): ?object
    {
        $pending = [$cmd];
        while ($pending !== []) {
            $next = array_shift($pending)();
            if ($next instanceof \SugarCraft\Core\BatchMsg) {
                array_push($pending, ...$next->cmds);

                continue;
            }
            if ($next instanceof \SugarCraft\Core\AsyncCmd) {
                $found = null;
                $next->promise->then(static function (mixed $msg) use (&$found): void {
                    $found = $msg;
                });

                return $found;
            }
        }

        return null;
    }
}
