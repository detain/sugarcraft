<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\ActivityItem;
use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\BackgroundRunProjection;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\App\AnimationTickMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\DockPaneMsg;
use SugarCraft\Code\App\SubscriptionMemo;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Chat\AnimationClock;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tui\Hover\HoverFrame;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * What one step of the animation clock costs, counted in work and not in
 * time: no full render, no subscription probe, no background-run read and no
 * new model (so nothing to save), while every step still turns the glyphs.
 */
final class AnimationRepaintTest extends TestCase
{
    private const GENERATION = 3;

    private const PARENT_ID = 'animation-session';

    private float $now = 1000.0;

    protected function setUp(): void
    {
        HoverFrame::reset();
    }

    protected function tearDown(): void
    {
        HoverFrame::reset();
    }

    public function testBackgroundWorkAnimatesTenTimesASecondWithoutAFullRender(): void
    {
        [$app, $live] = $this->idleAppWithRuns(10);
        self::assertTrue($app->subscriptions()?->has(AnimationClock::SUBSCRIPTION) === true);
        $app->view();
        $reads = BackgroundRunProjection::of($live)->reads();
        $computed = SubscriptionMemo::computed();
        $full = HoverFrame::fullRenders();
        $glyphs = [];

        for ($tick = 1; $tick <= 300; ++$tick) {
            [$app, $glyphs[]] = $this->tick($app, new AnimationTickMsg(), $tick);
            $app->subscriptions();
        }

        self::assertSame($full, HoverFrame::fullRenders(), 'no tick laid the shell out');
        self::assertSame(300, HoverFrame::overlayRenders(), 'and every one repainted the cells');
        self::assertSame($computed, SubscriptionMemo::computed(), 'nor probed what to subscribe to');
        self::assertSame($reads, BackgroundRunProjection::of($live)->reads(), 'nor read a run\'s files');
        $steps = 0;
        foreach ($glyphs as $i => $glyph) {
            $steps += $i > 0 && $glyph !== $glyphs[$i - 1] ? 1 : 0;
        }
        self::assertSame(299, $steps, 'the spinner steps on every tick');
    }

    /** The turn's own pump is the same clock: with nothing to fold in it costs no more. */
    public function testAnEmptyPumpDuringATurnRepaintsOnlyTheAnimatedCells(): void
    {
        [$app] = $this->turnWithARun();
        $app->view();
        $app->subscriptions();
        $computed = SubscriptionMemo::computed();
        $full = HoverFrame::fullRenders();

        for ($tick = 1; $tick <= 300; ++$tick) {
            [$app] = $this->tick($app, new ToolEventPumpMsg(), $tick);
            $app->subscriptions();
        }

        self::assertSame(1, HoverFrame::fullRenders() - $full, 'one, when the turn\'s own seconds first appear');
        self::assertSame($computed, SubscriptionMemo::computed());
        $frame = Ansi::strip($app->view()->body);
        self::assertStringContainsString('· 0:42', $frame, 'the run\'s elapsed figure counted on');
        self::assertMatchesRegularExpression('/thinking… · 0:30/', $frame, 'and the turn\'s');
    }

    public function testAnAnimatedFrameIsTheFrameAFullRenderDraws(): void
    {
        [$app] = $this->turnWithARun();
        $app->view();
        foreach ([13, 27, 44, 599, 600, 611, 6000, 36_100] as $tick) {
            // One tick lays a new second in, the next only moves cells.
            [$app] = $this->tick($app, new ToolEventPumpMsg(), $tick);
            $app->view();
            [$app] = $this->tick($app, new ToolEventPumpMsg(), $tick + 1);
            $animated = $app->view()->body;
            self::assertDoesNotMatchRegularExpression('/\xF4[\x80-\x8F]|\xCC[\x80-\xBF]|\xCD[\x80-\xAF]/', $animated, 'no placeholder reaches the terminal');

            HoverFrame::reset();
            self::assertSame($app->view()->body, $animated, "at tick {$tick}");
        }
    }

    public function testOnlyTheAnimatedRowsChange(): void
    {
        [$app] = $this->idleAppWithRuns(1);
        $before = explode("\n", $app->view()->body);
        $this->now += 0.1;
        [$app] = $app->update(new AnimationTickMsg());
        $after = explode("\n", $app->view()->body);

        self::assertCount(\count($before), $after);
        $changed = array_keys(array_diff_assoc($after, $before));
        self::assertCount(1, $changed, 'the strip\'s row and no other');
        self::assertStringContainsString('agents:', Ansi::strip($after[$changed[0]]));
    }

    public function testNothingTicksOnceNothingRuns(): void
    {
        [$app, $live] = $this->idleAppWithRuns(1);
        $app->view();
        $live->apply($this->beat(SubAgentActivity::OP_FINISHED, 'run-1', 2));
        [$app] = $app->update(new WindowSizeMsg(120, 41));

        self::assertFalse($app->subscriptions()?->has(AnimationClock::SUBSCRIPTION) ?? false);
        self::assertTrue($app->subscriptions()?->has(AnimationClock::LINGER_SUBSCRIPTION) === true, 'one tick for the moment it leaves the list');

        $this->now += AgentLinger::DEFAULT_SECONDS + 0.05;
        [$app] = $app->update(new AnimationTickMsg());
        self::assertNull($app->subscriptions(), 'and then none at all');
        self::assertStringNotContainsString('agents:', Ansi::strip($app->view()->body), 'the row left with it');
    }

    /**
     * A `/bg` session has no run in the live registry. Its age in the Tasks
     * pane is what keeps the clock going, and it counts on with no poll.
     */
    public function testTheTasksPaneCountsABackgroundSessionOn(): void
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession(new BackgroundSession(
            id: 's1',
            name: 'job',
            agent: RosterAgent::named('bg'),
            task: 'a task',
            workingDirectory: '/tmp',
            createdAt: new \DateTimeImmutable('@980'),
            status: BackgroundSessionStatus::Running,
        ));
        $inbox = new \ArrayObject();
        AgentLiveRegistry::of($inbox, fn (): float => $this->now);
        $app = $this->app((new Chat(backend: new EchoBackend(), liveToolEvents: $inbox, backgroundSupervisor: $supervisor))->withCurrentSessionId(self::PARENT_ID));
        [$app] = $app->update(new WindowSizeMsg(260, 40));
        [$app] = $app->update(new DockPaneMsg('left', Pane::Tasks->value));
        self::assertMatchesRegularExpression('/s1 · job.* 2\ds/', Ansi::strip($app->view()->body), 'fixture: the pane lists it');
        self::assertTrue($app->subscriptions()?->has(AnimationClock::SUBSCRIPTION) === true);
        $full = HoverFrame::fullRenders();

        [$app] = $this->tick($app, new AnimationTickMsg(), 250);
        self::assertMatchesRegularExpression('/s1 · job.* 4\ds/', Ansi::strip($app->view()->body));
        self::assertSame($full, HoverFrame::fullRenders());
    }

    /** A workflow in this process writes its runs between messages; the next tick shows it. */
    public function testARunWrittenBetweenMessagesIsLaidOutOnTheNextTick(): void
    {
        $manager = new AgentManager($this->createMock(ProviderInterface::class), new SkillRegistry());
        $manager->register(RosterAgent::named('reviewer'));
        $run = $manager->createSubAgent('reviewer', 'look at it');
        $run->status = SubAgent::STATUS_RUNNING;
        $run->output = 'first line';
        $inbox = new \ArrayObject();
        AgentLiveRegistry::of($inbox, fn (): float => $this->now);
        $app = $this->app(new Chat(history: [Message::user('go')], backend: new EchoBackend(), agentManager: $manager, inFlight: true, generation: self::GENERATION, liveToolEvents: $inbox));
        $app->view();
        [$app] = $this->tick($app, new ToolEventPumpMsg(), 1);
        $full = HoverFrame::fullRenders();

        $run->output = "first line\nsecond line";
        [$app] = $this->tick($app, new ToolEventPumpMsg(), 2);
        self::assertSame($full + 1, HoverFrame::fullRenders());
        self::assertStringContainsString('second line', Ansi::strip($app->view()->body));
    }

    /**
     * Text is never taken for an animated cell, whatever it holds: not in a
     * reply, not in what a selection copies, not in the prompt that asks
     * whether a command may run.
     */
    public function testNoTextIsEverPaintedAsAnAnimatedCell(): void
    {
        $forged = "\u{100000}\u{100001}\u{100002}\u{100003}\u{10FFFD}";
        [$app, $inbox] = $this->turnWithARun(Message::user('which icon?'), Message::assistant("icon {$forged} end"));
        [$app] = $app->update(new WindowSizeMsg(200, 80));
        for ($tick = 1; $tick <= 30; ++$tick) {
            [$app] = $this->tick($app, new ToolEventPumpMsg(), $tick);
            $frame = Ansi::strip($app->view()->body);
            self::assertStringContainsString("icon {$forged} end", $frame);
        }
        self::assertMatchesRegularExpression('/· 0:15/', $frame, 'fixture: figures are live on the same screen');
        self::assertStringContainsString("icon {$forged} end", Ansi::strip(implode("\n", Renderer::selectableLines())));

        $app = $this->ask($app, $inbox, "rm {$forged}");
        for ($tick = 31; $tick <= 60; ++$tick) {
            [$app] = $this->tick($app, new ToolEventPumpMsg(), $tick);
            $frame = Ansi::strip($app->view()->body);
            self::assertStringContainsString('$ rm <U+100000><U+100001><U+100002><U+100003><U+10FFFD>', $frame);
            self::assertStringContainsString("icon {$forged} end", $frame);
        }
        self::assertMatchesRegularExpression('/· 0:18/', $frame, 'fixture: still live under the prompt');
    }

    /**
     * The palette is laid over the painted frame, and its edge can fall
     * inside a figure. Whatever the cut leaves of one is still replaced, down
     * to the last mark.
     */
    public function testAnOverlayThatCutsAFigureLeavesNothingOfItsPlaceholder(): void
    {
        [$app] = $this->turnWithARun();
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        self::assertNotNull($app->chat?->palette(), 'fixture: the palette is open');
        for ($width = 50; $width <= 120; ++$width) {
            [$app] = $app->update(new WindowSizeMsg($width, 40));
            self::assertDoesNotMatchRegularExpression('/\p{Co}|\p{Mn}/u', $app->view()->body, "at {$width} columns");
        }
    }

    /** With an answer owed, nothing on screen moves, so nothing is painted. */
    public function testATurnWaitingForTheUserPaintsNothing(): void
    {
        $inbox = new \ArrayObject();
        AgentLiveRegistry::of($inbox, fn (): float => $this->now);
        $app = $this->app(new Chat(history: [Message::user('go')], backend: new EchoBackend(), inFlight: true, generation: self::GENERATION, liveToolEvents: $inbox));
        $app = $this->ask($app, $inbox, 'ls');
        self::assertStringContainsString(Lang::t('tui.status.waiting_for_answer'), Ansi::strip($app->view()->body));
        $revision = $app->revision();

        for ($tick = 1; $tick <= 100; ++$tick) {
            $this->now += 0.1;
            [$app] = $app->update(new ToolEventPumpMsg());
        }
        self::assertSame($revision, $app->revision());
    }

    /** @return array{0: App, 1: string} the App after the tick, and its spinner glyph */
    private function tick(App $app, Msg $msg, int $tick): array
    {
        $this->now = 1000.0 + $tick / 10;
        [$next] = $app->update($msg);
        self::assertSame($app, $next, 'a tick makes no new model, so there is nothing to save');
        preg_match('/agents: (\S)/u', Ansi::strip($next->view()->body), $match);

        return [$next, $match[1] ?? ''];
    }

    /** @return array{0: App, 1: AgentLiveRegistry} */
    private function idleAppWithRuns(int $runs): array
    {
        $inbox = new \ArrayObject();
        $live = AgentLiveRegistry::of($inbox, fn (): float => $this->now);
        for ($i = 1; $i <= $runs; ++$i) {
            $live->apply($this->beat(SubAgentActivity::OP_STARTED, 'run-' . $i, 1));
        }
        $chat = (new Chat(backend: new EchoBackend(), liveToolEvents: $inbox, backgroundSupervisor: new BackgroundSupervisor()))->withCurrentSessionId(self::PARENT_ID);

        return [$this->app($chat), $live];
    }

    private function beat(string $op, string $id, int $seq): SubAgentActivity
    {
        return new SubAgentActivity($op, $id, 'explore', 'a task', $seq, '', parentCallId: 'call_' . $id, parentSessionId: self::PARENT_ID);
    }

    /**
     * $app with the prompt open for a Bash call of its own turn.
     *
     * @param \ArrayObject<int, array{0: int, 1: object}> $inbox
     */
    private function ask(App $app, \ArrayObject $inbox, string $command): App
    {
        $inbox[] = [self::GENERATION, new ToolStarted('call_1', 'Bash', ['command' => $command])];
        $inbox[] = [self::GENERATION, new PermissionAsked(new PendingAsk(
            PendingAsk::askId('call_1', 'Bash', ['command' => $command]),
            'call_1',
            'Bash',
            ['command' => $command],
            'needs approval',
            PendingAsk::GATE_SOURCE,
            'default',
            [PermissionReply::Once->value, PermissionReply::Reject->value],
            ['tool' => 'Bash'],
            static function (): void {
            },
        ))];
        for ($i = 0; $i < 3; ++$i) {
            [$app] = $app->update(new ToolEventPumpMsg());
        }
        self::assertNotNull($app->chat?->pendingPermission(), 'fixture: the prompt is open');

        return $app;
    }

    /**
     * A turn with one delegated run, started twelve seconds before it.
     *
     * @return array{0: App, 1: \ArrayObject<int, array{0: int, 1: object}>} the App and its live inbox
     */
    private function turnWithARun(Message ...$before): array
    {
        $inbox = new \ArrayObject();
        AgentLiveRegistry::of($inbox, fn (): float => $this->now);
        $app = $this->app(new Chat(history: [...$before, Message::user('go')], backend: new EchoBackend(), inFlight: true, generation: self::GENERATION, liveToolEvents: $inbox));
        $inbox[] = [self::GENERATION, new ToolStarted('tc_1', 'Task', ['agent' => 'explore', 'description' => 'Map the login flow'])];
        $inbox[] = [self::GENERATION, new SubAgentActivity('started', 'run_a', 'explore', '', 1, '', parentCallId: 'tc_1')];
        $inbox[] = [self::GENERATION, new SubAgentActivity('progress', 'run_a', 'explore', '', 2, '', parentCallId: 'tc_1', items: [
            ActivityItem::toolStarted('c1', 'Grep', '"LoginController" routes/'),
        ], stats: ['tools' => 7, 'startedAt' => 988.0])];
        for ($i = 0; $i < 3; ++$i) {
            [$app] = $app->update(new ToolEventPumpMsg());
        }
        self::assertCount(0, $inbox);

        return [$app, $inbox];
    }

    private function app(Chat $chat): App
    {
        [$app] = App::new($this->createMock(ProviderInterface::class), 'test-model')->withChat($chat)->update(new WindowSizeMsg(120, 40));

        return $app;
    }
}
