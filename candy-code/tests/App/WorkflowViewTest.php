<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\App\AgentControlMsg;
use SugarCraft\Code\App\AgentMessageSentMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\BackgroundTickMsg;
use SugarCraft\Code\App\OpenAgentViewMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tests\Support\WorkflowRunOnDisk;
use SugarCraft\Code\Tui\Workflow\WorkflowStepPane;
use SugarCraft\Code\Tui\Workflow\WorkflowViewState;
use SugarCraft\Code\Tui\WorkflowChip;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowStep;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;

/** An open workflow run: its steps, the one on screen, and what the keys and the box do to them. */
final class WorkflowViewTest extends TestCase
{
    private WorkflowRunOnDisk $run;

    protected function setUp(): void
    {
        self::forgetTheFrame();
        $this->run = new WorkflowRunOnDisk(session: 'conversation');
        $this->run->start('step-1', 'plan', says: 'The plan is ready.');
        $this->run->settle('step-1', 'plan');
        $this->run->start('step-2', 'build', 'login', 'Working on the login.');
    }

    protected function tearDown(): void
    {
        self::forgetTheFrame();
        $this->run->remove();
    }

    public function testItOpensOnTheStepThatRunsWithItsTranscriptAndFollowsTheNext(): void
    {
        $app = $this->open();
        $frame = self::plain($app);

        self::assertStringContainsString('main ▸ release', $frame);
        self::assertStringContainsString('✓ plan', $frame);
        // Any frame of the spinner: it goes by the clock, and a busy host may be past the first.
        self::assertMatchesRegularExpression('/▸ [⠋⠙⠹⠸⠼⠴⠦⠧⠇⠏] build · login/u', $frame);
        self::assertStringContainsString('Working on the login.', $frame);
        self::assertStringNotContainsString('The plan is ready.', $frame);
        self::assertStringContainsString('step 2 of 2 · following the run', $frame);

        $this->run->settle('step-2', 'build', item: 'login');
        $this->run->start('step-3', 'check', says: 'Checking it.');
        $next = $this->tick($app);

        self::assertSame('step-3', $next->workflowView?->step()?->id);
        self::assertStringContainsString('Checking it.', self::plain($next));
    }

    public function testTheTranscriptOfTheStepOnScreenGrows(): void
    {
        $app = $this->open();
        self::assertSame($app->workflowView, $this->tick($app)->workflowView, 'nothing was written');

        $this->run->logs['step-2']->assistant('Half way.');

        self::assertStringContainsString('Half way.', self::plain($this->tick($app)));
    }

    public function testAStepTheUserPickedStaysUntilTheRunningOneIsPickedAgain(): void
    {
        $app = self::press($this->open(), KeyType::Up);
        self::assertSame('step-1', $app->workflowView?->step()?->id);
        self::assertStringContainsString('The plan is ready.', $frame = self::plain($app));
        self::assertStringContainsString('step 1 of 2 · stays on this step', $frame);

        $this->run->start('step-3', 'build', 'logout', 'Working on the logout.');
        $app = $this->tick($app);
        self::assertSame('step-1', $app->workflowView?->step()?->id);

        $app = self::press($app, KeyType::Up);
        self::assertSame('step-3', $app->workflowView?->step()?->id, 'up from the first step is the last');
        self::assertTrue($app->workflowView->follows);
        self::assertSame('step-1', self::press($app, KeyType::Down)->workflowView?->step()?->id);
    }

    /** What is typed is for the step it was typed to, whatever the run does meanwhile. */
    public function testADraftStaysWithItsStep(): void
    {
        $app = $this->type($this->open(), 'mind the cookie');
        $this->run->start('step-3', 'check', says: 'Checking it.');
        $app = $this->tick($app);
        self::assertSame('step-2', $app->workflowView?->step()?->id, 'it does not follow away from a draft');

        [$other] = $app->update(new KeyMsg(KeyType::Char, 'n', alt: true));
        self::assertSame(['step-3', ''], [$other->workflowView?->step()?->id, $other->chat?->inputBuf]);
        [$back] = $other->update(new KeyMsg(KeyType::Char, 'p', alt: true));
        self::assertSame(['step-2', 'mind the cookie'], [$back->workflowView?->step()?->id, $back->chat?->inputBuf]);

        $main = self::press(self::press($back, KeyType::Escape), KeyType::Escape);
        self::assertNull($main->agentViewTarget);
        self::assertSame('', $main->chat?->inputBuf);
    }

    public function testArrowsInADraftAreTheBoxs(): void
    {
        $app = $this->type($this->open(), 'x');

        self::assertSame('step-2', self::press($app, KeyType::Up)->workflowView?->step()?->id);
        self::assertSame('step-2', self::press($app, KeyType::Down)->workflowView?->step()?->id);
    }

    public function testEnterWritesToTheStepOnScreenAndTheRowSaysSo(): void
    {
        $app = $this->open();
        self::assertStringContainsString('message build · login… (read at its next step)', self::plain($app));

        $sent = self::press($this->type($app, 'mind the cookie'), KeyType::Enter);

        self::assertSame('', $sent->chat?->inputBuf);
        self::assertStringContainsString('you → build · login · mind the cookie', self::plain($sent));
        self::assertStringNotContainsString('mind the cookie', self::plain(self::press($sent, KeyType::Up)), 'it is not on the other step');
        self::assertSame(['user:mind the cookie'], $this->run->read('step-2'));
        self::assertSame([], $this->run->read('step-1'));
    }

    /** The step ends without reading it, and the view follows the run on: the user must not find out only in the main chat. */
    public function testTheFateOfAMessageIsSaidInTheViewThatMovedOn(): void
    {
        $app = self::press($this->type($this->open()->update(new WindowSizeMsg(200, 30))[0], 'mind the cookie'), KeyType::Enter);
        $this->run->settle('step-2', 'build', item: 'login');
        $this->run->start('step-3', 'check', says: 'Checking it.');
        $app = $this->tick($app);
        self::assertSame('step-3', $app->workflowView?->step()?->id);

        $pending = [];
        [$app, $pending[]] = $app->update(new BackgroundTickMsg());
        for (; $pending !== []; ) {
            $said = ($cmd = array_shift($pending)) === null ? null : $cmd();
            if ($said instanceof BatchMsg) {
                array_push($pending, ...$said->cmds);
            } elseif ($said instanceof AgentMessageSentMsg) {
                [$app] = $app->update($said);
            }
        }

        $notice = Lang::t('host.runs.message_lost', ['name' => 'coder', 'text' => 'mind the cookie']);
        self::assertStringContainsString(mb_substr($notice, 0, 60), self::plain($app));
        self::assertStringContainsString(Lang::t('host.runs.message_unread'), self::plain(self::press($app, KeyType::Up)), 'and at the message itself');
    }

    public function testAFinishedStepRefusesBeforeAndKeepsTheDraft(): void
    {
        $app = self::press($this->open(), KeyType::Up);
        self::assertStringContainsString(Lang::t('host.runs.refused.finished'), self::plain($app));

        $kept = self::press($this->type($app, 'one more thing'), KeyType::Enter);

        self::assertSame('one more thing', $kept->chat?->inputBuf);
        self::assertStringContainsString('✗ ' . Lang::t('host.runs.refused.finished'), self::plain($kept->update(new WindowSizeMsg(200, 30))[0]));
        self::assertSame([], $this->run->read('step-1'));
    }

    public function testACommandTakesNoMessage(): void
    {
        $this->run->start('step-3', 'check', says: 'make test', kind: WorkflowStep::KIND_COMMAND);

        self::assertStringContainsString(Lang::t('host.runs.refused.command'), self::plain($this->open()));
    }

    public function testABroadcastGoesToEveryStepThatRuns(): void
    {
        $this->run->start('step-3', 'build', 'logout', 'Working on the logout.');
        $app = $this->open()->toggleAgentBroadcast();
        self::assertStringContainsString('message all 2 agents…', self::plain($app));

        self::press($this->type($app, 'wrap up'), KeyType::Enter);

        self::assertSame([['user:wrap up'], ['user:wrap up'], []], array_map($this->run->read(...), ['step-2', 'step-3', 'step-1']));
    }

    public function testTheViewStaysWhenTheRunIsOver(): void
    {
        $app = $this->open();
        $live = $app->chat?->agentLive() ?? self::fail();
        $this->run->settle('step-2', 'build', 'failed', 'login', 'the tests fail');
        $this->run->end($live, 'failed');
        $app = $this->tick($app);

        $frame = self::plain($app);
        self::assertStringContainsString('▸ ✗ build · login', $frame);
        self::assertStringContainsString('── step 2 of 2 ──', $frame, 'there is nothing to follow');
        self::assertStringContainsString('the tests fail', $frame);
        self::assertStringContainsString('Working on the login.', $frame);
        self::assertStringContainsString('The plan is ready.', self::plain(self::press($app, KeyType::Up)));
        self::assertNull(self::press($app, KeyType::Escape)->agentViewTarget);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['paused', 'host.runs.step_stopped'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['cancelled', 'host.runs.refused.finished'])]
    public function testAStepARunLeftUnfinishedSaysHowToGoOnWhereItCan(string $ended, string $says): void
    {
        $app = $this->open();
        if ($ended === 'paused') {
            $this->run->keepRecord();
        }
        $this->run->end($app->chat?->agentLive() ?? self::fail(), $ended);
        $app = $this->tick($app);

        self::assertStringContainsString('⏸ build · login', self::plain($app));
        self::assertSame(Lang::t($says), $app->workflowOutlook?->reason);
    }

    /** The journal says that the run is over before the process that ran it has let go of it. */
    public function testTheHeaderOffersAResumeOnceNobodyHoldsTheRun(): void
    {
        $app = $this->open();
        $this->run->keepRecord();
        $this->run->end($app->chat?->agentLive() ?? self::fail(), 'failed');
        WorkflowRunLease::acquire($this->run->engine()->runRecordDirectory(), $this->run->runId);
        $app = $this->tick($app);
        self::assertStringNotContainsString(Lang::t('tui.agent.resumable'), self::plain($app));

        WorkflowRunLease::release($this->run->engine()->runRecordDirectory(), $this->run->runId);
        self::assertStringContainsString(Lang::t('tui.agent.resumable'), self::plain($this->tick($app)));
    }

    public function testARunWithNoStepYetWritesToNobody(): void
    {
        $empty = new WorkflowRunOnDisk();
        try {
            $app = $this->app();
            $row = $empty->openRow($app->chat?->agentLive() ?? self::fail());
            $app = $this->type($app->openAgentView($row), 'hello');
            $sent = self::press($app, KeyType::Enter);

            self::assertSame('hello', $sent->chat?->inputBuf);
            self::assertSame($app->chat?->history, $sent->chat->history, 'nor to the main agent');

            $empty->start('first', 'plan', says: 'Planning.');
            $app = $this->tick($app);
            self::assertSame(['first', 'hello'], [$app->workflowView?->step()?->id, $app->chat?->inputBuf]);
        } finally {
            $empty->remove();
        }
    }

    public function testAltDownOpensTheRunListOverItAndEscapeLeavesBoth(): void
    {
        $list = self::press($this->open(), KeyType::Down, alt: true);
        self::assertNotNull($list->runList);
        self::assertStringContainsString('step 2 of 2 · build · login', self::plain($list), 'the steps make room for it');

        $main = self::press($list, KeyType::Escape);
        self::assertNull($main->agentViewTarget);
        self::assertNull($main->workflowView);
    }

    public function testTheMousePicksAStepAndTheWheelMovesOverThem(): void
    {
        $app = $this->open();
        self::plain($app);
        [$x, $y] = self::cellOf(WorkflowStepPane::ZONE_PREFIX . 'step-1');

        $wheeled = self::told($app, new MouseWheelMsg($x, $y, MouseButton::WheelUp, MouseAction::Press));
        self::assertSame('step-1', $wheeled->workflowView?->step()?->id);
        self::assertSame('step-1', self::told($wheeled, new MouseWheelMsg($x, $y, MouseButton::WheelUp, MouseAction::Press))->workflowView?->step()?->id, 'not past the end');
        self::assertSame('step-1', $this->click($app, WorkflowStepPane::ZONE_PREFIX . 'step-1')->workflowView?->step()?->id);
    }

    public function testAClickOnTheStatusChipOpensTheRunOrTheListOfThem(): void
    {
        [$app] = $this->app()->update(new WindowSizeMsg(200, 30));
        $this->run->openRow($app->chat?->agentLive() ?? self::fail());
        self::assertSame($this->run->runId, $this->click($app, WorkflowChip::ZONE)->agentViewTarget);

        $second = new WorkflowRunOnDisk();
        try {
            $second->openRow($app->chat->agentLive());
            $list = $this->click($app, WorkflowChip::ZONE);
            self::assertNull($list->agentViewTarget);
            self::assertSame($this->run->runId, $list->runList?->runId);
        } finally {
            $second->remove();
        }
    }

    /** Stopping is the run's own pause: nothing is sent to a step, and nothing else stops. */
    public function testTheCancelChordStopsTheRunAndOtherControlsAreRefused(): void
    {
        $leader = $this->open()->update(new KeyMsg(KeyType::Char, 'x', ctrl: true))[0];

        self::assertSame(Lang::t('host.workflow.pause_requested', ['id' => $this->run->runId]), $leader->update(new KeyMsg(KeyType::Char, 'c'))[0]->status);
        [$paused] = $leader->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertStringContainsString(Lang::t('host.runs.no_controls'), $paused->status);
        self::assertSame([], $this->run->read('step-2'));
    }

    public function testPaintingReadsNoFileAndDrawsOnlyTheStepsOnScreen(): void
    {
        for ($i = 3; $i <= 300; $i++) {
            $this->run->start("step-{$i}", 'build', "item {$i}");
        }
        $app = $this->open();
        $reads = $app->workflowView?->feed()->reads();
        $frame = self::plain($app);
        self::plain($app->withStatus('another frame'));

        self::assertSame($reads, $app->workflowView?->feed()->reads());
        self::assertSame(WorkflowStepPane::MAX_LINES - 1, preg_match_all('/[⠋⠙⠹⠸⠼⠴⠦⠧⠇⠏] build · item /u', $frame));
        self::assertStringContainsString('↑ 293 more', $frame);
    }

    public function testGoingBackToAStepReadsOnlyWhatItGained(): void
    {
        $view = $this->open()->workflowView ?? self::fail();
        $transcript = $view->transcript();

        self::assertSame($transcript, $view->moved(-1)->moved(1)->transcript());
        for ($i = 3; $i <= 3 + WorkflowViewState::KEPT; $i++) {
            $this->run->start("step-{$i}", 'check', says: "Step {$i}.");
        }
        $far = $view->refreshed(true);
        for ($i = 0; $i < WorkflowViewState::KEPT; $i++) {
            $far = $far->moved(-1);
        }
        self::assertNotSame($transcript, $far->withStep('step-2')->transcript(), 'only the last few are kept');
    }

    private function open(): App
    {
        $app = $this->app();

        return $app->openAgentView($this->run->openRow($app->chat?->agentLive() ?? self::fail()));
    }

    /** Of a run that is over, or whose process a restart took, everything is read and nothing sent. */
    #[\PHPUnit\Framework\Attributes\TestWith(['list'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['row'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['typed'])]
    public function testARunOfAnEarlierLaunchOpensFromWhereItIsNamed(string $door): void
    {
        $this->run->cutOff();
        $history = $door === 'row' ? [Message::assistant('')->withToolResults([new ToolResult('Workflow', '{"status":"paused","runId":"' . $this->run->runId . '"}', id: 'call_1')])] : [];
        $app = $this->app($history, $this->run->engine());
        $line = '/workflow view ' . $this->run->runId;
        if ($door === 'list') {
            $app = self::press($this->type($app, '/workflow list'), KeyType::Enter);
        }
        if ($door === 'typed') {
            $app = self::press($this->type($app, $line), KeyType::Enter);
        } else {
            self::assertStringContainsString($line, self::plain($app));
            $app = $this->click($app, Renderer::AGENT_LINE_ZONE_PREFIX . $this->run->runId);
        }

        $frame = self::plain($app);
        self::assertStringContainsString('main ▸ release · not finished', $frame);
        self::assertStringContainsString('Working on the login.', $frame);
        self::assertStringContainsString('⏸ build · login', $frame, 'it does not go on');
        self::assertStringNotContainsString('following the run', $frame);
        self::assertStringContainsString(substr(Lang::t('host.runs.step_stopped'), 0, 40), $frame);

        $sent = self::press($this->type($app, 'mind the cookie'), KeyType::Enter);
        self::assertSame('mind the cookie', $sent->chat?->inputBuf, 'nobody reads it, so it is kept');
        self::assertSame([], $this->run->read('step-2'));

        self::assertStringContainsString('The plan is ready.', self::plain(self::press($app, KeyType::Up)));
        [$stopped] = $app->update(new KeyMsg(KeyType::Char, 'x', ctrl: true));
        self::assertStringContainsString(Lang::t('tui.app.bg_agent.finished', ['names' => 'release']), self::plain(self::told($stopped, new KeyMsg(KeyType::Char, 'c'))));
        self::assertNull(self::press($app, KeyType::Escape)->agentViewTarget);
    }

    /** Its process died between two stages, with no step running: nothing more comes either. */
    public function testARunCutOffBetweenTwoStagesIsOver(): void
    {
        $this->run->settle('step-2', 'build', item: 'login');
        $app = $this->app([], $this->run->engine())->openAgentView($this->run->runId);
        self::assertFalse($app->workflowView?->over);

        $this->run->cutOff();

        $over = $this->tick($app);
        self::assertTrue($over->workflowView?->over);
        self::assertStringContainsString('release · ' . Lang::t('host.workflow.outcome.none') . ' · ' . Lang::t('tui.agent.resumable'), self::plain($over));
    }

    /** The view has not read the end yet when the user presses Enter; the run has it. */
    public function testAMessageToARunThatEndedElsewhereMeanwhileIsKept(): void
    {
        $app = $this->type($this->app([], $this->run->engine())->openAgentView($this->run->runId), 'mind the cookie');
        self::assertStringContainsString('message build · login… (read at its next step)', self::plain($this->app([], $this->run->engine())->openAgentView($this->run->runId)));
        $this->run->settle('step-2', 'build', item: 'login');
        $this->run->journal->runEnded('completed', 0, 0.0);

        $sent = self::press($app, KeyType::Enter);

        self::assertSame('mind the cookie', $sent->chat?->inputBuf);
        self::assertStringNotContainsString('queued', self::plain($sent));
        self::assertSame([], $this->run->read('step-2'));
    }

    /** "Finished" is what the run's record says, not that nothing here runs it. */
    public function testTheCancelChordOnARunDrivenElsewhereNamesItsDriver(): void
    {
        $app = $this->app([], $this->run->engine())->openAgentView($this->run->runId);
        $stop = static fn (App $app): string => (string) self::told($app->update(new KeyMsg(KeyType::Char, 'x', ctrl: true))[0], new KeyMsg(KeyType::Char, 'c'))->status;

        self::assertSame(Lang::t('tui.workflow.driven_by', ['name' => 'release', 'pid' => (string) getmypid()]), $stop($app));

        $this->run->journal->runEnded('completed', 0, 0.0);
        self::assertSame(Lang::t('tui.app.bg_agent.finished', ['names' => 'release']), $stop($app), 'as the record has it now');
    }

    /** What `/workflow pause <id>` does for it, from the view. */
    public function testTheCancelChordStopsTheDaemonThatDrivesTheRun(): void
    {
        $app = $this->app([], $this->run->engine());
        $supervisor = new BackgroundSupervisor(tempRoot: \dirname($this->run->journal->path()));
        $supervisor->addSession(new BackgroundSession(
            id: 'sess_20261218120000_aaaaaaa1',
            name: 'workflow: release',
            agent: new Agent(name: 'workflow', description: 'd', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'release',
            workingDirectory: '/tmp',
            tags: ['workflow', 'workflow-run:' . $this->run->runId],
            status: BackgroundSessionStatus::Running,
        ));
        $app = $app->withChat(($app->chat ?? self::fail())->withBackgroundSupervisor($supervisor))->openAgentView($this->run->runId);

        [$stopping, $cmd] = $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::CANCEL, [$this->run->runId]));

        self::assertSame(Lang::t('host.workflow.pause_background', ['id' => $this->run->runId, 'session' => 'sess_20261218120000_aaaaaaa1']), $stopping->status);
        self::assertInstanceOf(\Closure::class, $cmd);
        self::assertStringContainsString(Lang::t('host.runs.no_controls'), (string) $app->deliverAgentControl(new AgentControlMsg(AgentControlMsg::PAUSE, [$this->run->runId]))[0]->status);
    }

    /** A run is named by its report, by each list and by its tool row; every one of them opens it. */
    public function testEachRowThatNamesARunOpensIt(): void
    {
        $this->run->cutOff();
        $app = $this->app([], $this->run->engine());
        foreach ([1, 2, 3] as $_) {
            $app = self::press($this->type($app, '/workflow list'), KeyType::Enter);
            self::plain($app);
        }
        $lines = preg_grep('~/workflow view ' . $this->run->runId . '~', explode("\n", self::plain($app))) ?: [];
        self::assertGreaterThan(1, \count($lines));

        foreach (array_keys($lines) as $row) {
            $press = self::told($app, new MouseClickMsg(50, $row + 1, MouseButton::Left, MouseAction::Press));
            $open = self::told($press, new MouseReleaseMsg(50, $row + 1, MouseButton::Left, MouseAction::Release));
            self::assertSame($this->run->runId, $open->agentViewTarget, "row {$row}");
            self::plain($app);
        }
    }

    public function testTheListNamesTheRunsOfThisSessionAlone(): void
    {
        $other = new WorkflowRunOnDisk(session: 'another');
        try {
            foreach ([[$this->run, $this->run->runId], [$other, null]] as [$run, $named]) {
                $app = self::press($this->type($this->app([], $run->engine()), '/workflow list'), KeyType::Enter);
                $named === null
                    ? self::assertStringNotContainsString('/workflow view', self::plain($app))
                    : self::assertStringContainsString("/workflow view {$named} · release · not finished", self::plain($app));
            }
        } finally {
            $other->remove();
        }
    }

    public function testARunNobodyHasARecordOfIsSaidToBeUnknown(): void
    {
        $app = self::press($this->type($this->app([], $this->run->engine()), '/workflow view plan-00000000-9'), KeyType::Enter);

        self::assertNull($app->agentViewTarget);
        self::assertStringContainsString("no run 'plan-00000000-9' is on record", self::plain($app));
    }

    /** By its id, a run this launch follows is the row it has, not a second view of its files. */
    public function testARunThatIsFollowedOpensAsItsRow(): void
    {
        $app = $this->app();
        $live = $app->chat?->agentLive() ?? self::fail();
        $this->run->openRow($live);
        $this->run->end($live, 'paused');
        $this->run->openRow($live);

        self::assertSame($this->run->runId . '#2', $app->openAgentView($this->run->runId)->agentViewTarget);
    }

    /** @param list<Message> $history */
    private function app(array $history = [], ?WorkflowEngine $engine = null): App
    {
        $chat = new Chat(history: [Message::user('go'), ...$history], backend: new EchoBackend(), currentSessionId: $engine === null ? null : 'conversation', workflowEngine: $engine);

        return App::new($this->createMock(ProviderInterface::class), 'm')->withChat($chat)->update(new WindowSizeMsg(110, 30))[0];
    }

    /** What the view's clock does. */
    private function tick(App $app): App
    {
        return $app->update(new OpenAgentViewMsg((string) $app->agentViewTarget))[0];
    }

    private function type(App $app, string $text): App
    {
        foreach (str_split($text) as $char) {
            [$app] = $app->update($char === ' ' ? new KeyMsg(KeyType::Space, ' ') : new KeyMsg(KeyType::Char, $char));
        }

        return $app;
    }

    private function click(App $app, string $zone): App
    {
        self::plain($app);
        [$x, $y] = self::cellOf($zone);

        return self::told(self::told($app, new MouseClickMsg($x, $y, MouseButton::Left, MouseAction::Press)), new MouseReleaseMsg($x, $y, MouseButton::Left, MouseAction::Release));
    }

    /** @return array{0: int, 1: int} */
    private static function cellOf(string $id): array
    {
        $zone = Renderer::scanner()->get($id);
        self::assertNotNull($zone, "{$id} is on screen");
        [$col, $row] = Renderer::zoneOrigin();

        return [$zone->startCol + $col + 2, $zone->startRow + $row];
    }

    private static function press(App $app, KeyType $key, bool $alt = false): App
    {
        return self::told($app, new KeyMsg($key, alt: $alt));
    }

    private static function told(App $app, Msg $msg): App
    {
        [$next, $cmd] = $app->update($msg);
        $answer = $cmd instanceof \Closure ? $cmd() : null;

        return $answer instanceof Msg ? $next->update($answer)[0] : $next;
    }

    private static function plain(App $app): string
    {
        $view = $app->view();

        return Ansi::strip(\is_string($view) ? $view : $view->body);
    }

    private static function forgetTheFrame(): void
    {
        Renderer::setAgentView(null);
        Renderer::clearZones();
        (new \ReflectionProperty(Chat::class, 'clickTracker'))->setValue(null, null);
    }
}
