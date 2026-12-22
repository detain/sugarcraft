<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\App\AgentControlMsg;
use SugarCraft\Code\App\AgentViewTail;
use SugarCraft\Code\App\AnimationTickMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Chat\AnimationClock;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tests\Support\WorkflowRunOnDisk;
use SugarCraft\Code\Tui\Hover\HoverFrame;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;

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
        self::assertTrue(AgentViewTail::behind($this->live, 'run-1', true));
        $view = $this->tick($view, 0.2);
        self::assertSame([false, false], self::clocks($view), 'an agent does not go on');

        $this->log->assistant('nobody writes any more');
        self::assertSame(['one', 'two', 'three'], self::said($this->tick($view, 5.0)));
    }

    public function testAFinishedRunOpenedAgainIsLookedAtAgain(): void
    {
        $app = $this->app();
        $this->finish();
        $view = $this->tick($app->openAgentView('run-1'), 0.0);
        self::assertFalse(AgentViewTail::due($this->live, 'run-1', true));

        $view->closeAgentView()->openAgentView('run-1');
        self::assertTrue(AgentViewTail::due($this->live, 'run-1', true));
    }

    /** Another candy-code or a daemon runs it: this process has no row of it, and its files say how it goes. */
    public function testAWorkflowRunThisProcessDoesNotHoldIsFollowedToItsEnd(): void
    {
        $run = new WorkflowRunOnDisk(session: 'conversation');
        try {
            $run->start('step-1', 'plan', says: 'Planning.');
            $app = $this->app($run->engine());
            $this->finish();
            $view = $this->tick($app->openAgentView($run->runId), 0.0);
            self::assertNull($this->live->get($run->runId));
            for ($i = 0; $i < 3; $i++) {
                $view = $this->tick($view, 0.3);
                self::assertTrue($view->subscriptions()?->has(AnimationClock::SUBSCRIPTION), 'also after a look that gained nothing');
            }

            $run->logs['step-1']->assistant('Planned.');
            $view = $this->tick($view, 0.3);
            self::assertSame(['Planning.', 'Planned.'], self::said($view));

            $run->settle('step-1', 'plan');
            $run->start('step-2', 'build', says: 'Building.');
            $view = $this->tick($view, 0.3);
            self::assertSame(['step-2', ['Building.']], [$view->workflowView?->step()?->id, self::said($view)]);
            self::assertStringContainsString('release · ' . Lang::t('tui.agent.running'), self::plain($view));

            $run->settle('step-2', 'build');
            $run->journal->runEnded('completed', 0, 0.0);
            $view = $this->tick($this->tick($view, 0.3), 0.3);
            self::assertTrue($view->workflowView?->over);
            self::assertStringContainsString('release · completed', self::plain($view));
            self::assertFalse($view->subscriptions()?->has(AnimationClock::SUBSCRIPTION) ?? false, 'nothing is left to read');
        } finally {
            $run->remove();
        }
    }

    /**
     * The view stays on the run, which may go on under its id: from another
     * candy-code or a daemon this launch has no row of, or here in a new one.
     */
    #[TestWith(['paused', false])]
    #[TestWith(['paused', true])]
    #[TestWith(['completed', false])]
    #[TestWith(['completed', true])]
    public function testARunThatGoesOnAfterItsEndGoesOnInItsOpenView(string $ended, bool $here): void
    {
        $run = new WorkflowRunOnDisk(session: 'conversation');
        try {
            $run->start('step-1', 'plan', says: 'Planning.');
            $app = $this->app($run->engine());
            $this->finish();
            $run->openRow($this->live);
            $view = $this->tick($app->openAgentView($run->runId), 0.0);
            $run->end($this->live, $ended);
            for ($i = 0; $i < 3; $i++) {
                $view = $this->tick($view, 0.3);
            }
            self::assertTrue($view->workflowView?->over);
            self::assertSame([false, true], self::clocks($view), 'only a slow look is left');
            $reads = $view->workflowView->feed()->reads();
            self::assertSame($view, $this->tick($view, 5.0), 'and one that finds nothing is no new frame');
            self::assertSame($reads, $view->workflowView->feed()->reads(), 'nor a read');

            $run->goOn();
            $run->start('step-2', 'build', says: 'Building.');
            self::assertSame($view, $this->tick($view, 0.5));
            $view = $this->tick($view, 0.5);

            self::assertSame(['step-2', ['Building.'], false], [$view->workflowView?->step()?->id, self::said($view), $view->workflowView?->over]);
            self::assertMatchesRegularExpression('/main ▸ release .*' . Lang::t('tui.agent.running') . '/', self::plain($view));
            self::assertSame([true, false], self::clocks($view));
            if ($here) {
                // Its row may come after the journal's first line.
                $run->openRow($this->live);
                $view = $this->tick($view, 0.3);
            }
            [$stopped] = $view->deliverAgentControl(new AgentControlMsg(AgentControlMsg::CANCEL, [(string) $view->agentViewTarget]));
            self::assertSame($here
                ? [$run->runId . '#2', Lang::t('host.workflow.pause_requested', ['id' => $run->runId])]
                : [$run->runId, Lang::t('tui.workflow.driven_by', ['name' => 'release', 'pid' => (string) getmypid()])], [$view->agentViewTarget, $stopped->status]);
            $run->logs['step-2']->assistant('Built.');
            $view = $this->tick($view, 0.3);
            self::assertSame(['Building.', 'Built.'], self::said($view));

            // The row of the first leg does not say how the run ended.
            $run->settle('step-2', 'build', 'failed');
            $run->end($this->live, 'failed');
            for ($i = 0; $i < 3; $i++) {
                $view = $this->tick($view, 0.3);
            }
            self::assertTrue($view->workflowView?->over);
            self::assertStringContainsString('main ▸ release · ' . Lang::t('host.workflow.outcome.failed'), self::plain($view));
        } finally {
            $run->remove();
        }
    }

    /** @return array{bool, bool} whether $app's clock goes, and whether it looks at a run that is over */
    private static function clocks(App $app): array
    {
        $ticks = $app->subscriptions();

        return [$ticks?->has(AnimationClock::SUBSCRIPTION) === true, $ticks?->has(AnimationClock::WATCH_SUBSCRIPTION) === true];
    }

    private function app(?WorkflowEngine $engine = null): App
    {
        $inbox = new \ArrayObject();
        $this->live = AgentLiveRegistry::of($inbox, fn (): float => $this->now);
        $this->live->apply(new SubAgentActivity(SubAgentActivity::OP_STARTED, 'run-1', 'explore', 'a task', 1, '', parentCallId: 'call_1', transcriptLog: $this->log->path()));
        $chat = new Chat(backend: new EchoBackend(), liveToolEvents: $inbox, backgroundSupervisor: new BackgroundSupervisor(), currentSessionId: $engine === null ? null : 'conversation', workflowEngine: $engine);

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

    private static function plain(App $app): string
    {
        $view = $app->view();

        return Ansi::strip(\is_string($view) ? $view : $view->body);
    }

    /** @return list<string> */
    private static function said(App $app): array
    {
        return array_map(static fn ($row): string => $row->content, $app->agentViewRows);
    }
}
