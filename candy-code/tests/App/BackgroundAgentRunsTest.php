<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\BackgroundRunProjection;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\App\AgentControlMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\BackgroundSessionStoppedMsg;
use SugarCraft\Code\App\BackgroundTickMsg;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tui\AgentStrip;
use SugarCraft\Code\Tui\KeyboardHandler;
use SugarCraft\Code\Tui\Renderer;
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

    public function testAMessageOrPauseIsRefusedWithTheHintNotSilentlyDropped(): void
    {
        [$app] = $this->app()->update(new BackgroundTickMsg());
        $hint = Lang::t('tui.app.bg_agent.stop_only', ['names' => 'coder']);

        foreach ([AgentControlMsg::MESSAGE, AgentControlMsg::INTERRUPT, AgentControlMsg::PAUSE, AgentControlMsg::BACKGROUND] as $verb) {
            [$refused, $cmd] = $app->deliverAgentControl(new AgentControlMsg($verb, [$this->id], 'hello'));
            self::assertSame($hint, $refused->status, $verb);
            self::assertNull($cmd, $verb);
        }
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
