<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\App\AgentViewTail;
use SugarCraft\Code\App\AnimationTickMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Chat\AnimationClock;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tui\Hover\HoverFrame;
use SugarCraft\Core\Msg\WindowSizeMsg;

/** An open Agent View reads its run's log on the one clock everything moves by, and only as long as there is something to read. */
final class AgentViewTailTest extends TestCase
{
    private float $now = 1000.0;

    private SubAgentTranscriptLog $log;

    private AgentLiveRegistry $live;

    protected function setUp(): void
    {
        HoverFrame::reset();
        $this->log = SubAgentTranscriptLog::forRun('tail-' . bin2hex(random_bytes(4)), 'run-1');
        $this->log->assistant('one');
    }

    protected function tearDown(): void
    {
        HoverFrame::reset();
        @unlink($this->log->path());
        @rmdir(\dirname($this->log->path()));
    }

    public function testARunningRunsLogIsReadFiveTimesASecondWithNoTimerOfItsOwn(): void
    {
        $app = $this->app();
        $view = $app->openAgentView('run-1');
        self::assertSame(array_keys($app->subscriptions()?->all() ?? []), array_keys($view->subscriptions()?->all() ?? []));
        $view = $this->tick($view, 0.0);

        $this->log->assistant('two');
        self::assertSame($view, $this->tick($view, 0.1), 'not on every tick');
        $view = $this->tick($view, 0.1);
        self::assertSame(['one', 'two'], self::said($view));
        self::assertSame($view, $this->tick($view, 1.0), 'a read that gained nothing is no new frame');
    }

    /** The end of a run is read in full, whatever the clock says, and then the clock stops. */
    public function testTheLastLinesOfARunAreRead(): void
    {
        $view = $this->tick($this->app()->openAgentView('run-1'), 0.0);
        $this->log->assistant('two');
        $this->finish();
        $this->log->assistant('three');
        self::assertTrue($view->subscriptions()?->has(AnimationClock::SUBSCRIPTION), 'nothing runs, but the log was not read to its end');

        $view = $this->tick($view, 0.1);
        self::assertSame(['one', 'two', 'three'], self::said($view));
        self::assertTrue(AgentViewTail::behind($this->live, 'run-1'));
        $view = $this->tick($view, 0.2);
        self::assertFalse($view->subscriptions()?->has(AnimationClock::SUBSCRIPTION) ?? false);

        $this->log->assistant('nobody writes any more');
        self::assertSame(['one', 'two', 'three'], self::said($this->tick($view, 5.0)));
    }

    public function testAFinishedRunOpenedAgainIsLookedAtAgain(): void
    {
        $app = $this->app();
        $this->finish();
        $view = $this->tick($app->openAgentView('run-1'), 0.0);
        self::assertFalse(AgentViewTail::due($this->live, 'run-1'));

        $view->closeAgentView()->openAgentView('run-1');
        self::assertTrue(AgentViewTail::due($this->live, 'run-1'));
    }

    private function app(): App
    {
        $inbox = new \ArrayObject();
        $this->live = AgentLiveRegistry::of($inbox, fn (): float => $this->now);
        $this->live->apply(new SubAgentActivity(SubAgentActivity::OP_STARTED, 'run-1', 'explore', 'a task', 1, '', parentCallId: 'call_1', transcriptLog: $this->log->path()));
        $chat = new Chat(backend: new EchoBackend(), liveToolEvents: $inbox, backgroundSupervisor: new BackgroundSupervisor());

        return App::new($this->createMock(ProviderInterface::class), 'm')->withChat($chat)->update(new WindowSizeMsg(120, 40))[0];
    }

    private function finish(): void
    {
        $this->live->apply(new SubAgentActivity(SubAgentActivity::OP_FINISHED, 'run-1', 'explore', 'a task', 2, '', parentCallId: 'call_1'));
    }

    private function tick(App $app, float $seconds): App
    {
        $this->now += $seconds;

        return $app->update(new AnimationTickMsg())[0];
    }

    /** @return list<string> */
    private static function said(App $app): array
    {
        return array_map(static fn ($row): string => $row->content, $app->agentViewRows);
    }
}
