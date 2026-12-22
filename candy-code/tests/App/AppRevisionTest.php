<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\RuntimeNoticePumpMsg;
use SugarCraft\Code\App\Tabs\TabScopedMsg;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\App\TranscriptFlushMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tui\AgentStrip;
use SugarCraft\Code\Tui\LoopHealth;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\RevisionCapable;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\View;

/**
 * The App's view revision: sugar-core's Program skips view() while the
 * revision is unchanged. A message verified as inert, which returns the same
 * App, keeps the revision. Any other message, and every rebuild, gets a new
 * one. Time-driven glyphs still move: a tick of the clock gets a new revision
 * exactly when it moved something on screen.
 *
 * The frames go through Program's own revision memo ({@see Program::renderedFrame()}).
 * A memo hit hands back the same View object, and a call to view() builds a
 * new one, so object identity shows whether view() ran.
 */
final class AppRevisionTest extends TestCase
{
    private const GENERATION = 3;

    private const PARKED_SESSION = 'revision-parked-session';

    private const FOREGROUND_SESSION = 'revision-foreground-session';

    private float $now = 1000.0;

    /** @var list<resource> */
    private array $held = [];

    protected function tearDown(): void
    {
        LoopHealth::attach(null);
        LoopHealth::useClockForTesting(null);
        foreach ($this->held as $stream) {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
        $this->held = [];
    }

    public function testAppIsRevisionCapableAndEveryRebuildIsANewRevision(): void
    {
        $app = App::new($this->createMock(ProviderInterface::class), 'test-model');

        self::assertInstanceOf(RevisionCapable::class, $app);
        self::assertSame($app->revision(), $app->revision(), 'reading the revision does not move it');

        $rebuilt = $app->withStatus('busy');
        self::assertNotSame($app->revision(), $rebuilt->revision());
        self::assertNotSame($rebuilt->revision(), $rebuilt->withStatus('busy')->revision(), 'a rebuild is new even when no field changed');
    }

    public function testAnInertMsgKeepsTheRevisionAndTheFrameSkipsView(): void
    {
        $app = $this->idleApp();
        $program = $this->program($app);
        $first = $this->frame($program, $app);
        $revision = $app->revision();

        [$next] = $app->update(new TranscriptFlushMsg());
        self::assertSame($app, $next, 'nothing was pending, so nothing changed');
        self::assertSame($revision, $next->revision());
        self::assertSame($first, $this->frame($program, $next), 'the memoized frame is painted again; view() did not run');

        [$next] = $next->update(new RuntimeNoticePumpMsg());
        self::assertSame($app, $next);
        self::assertSame($revision, $next->revision(), 'an empty notice poll is inert too');
    }

    public function testAnUnlistedMsgThatReturnsTheSameAppStillRepaints(): void
    {
        $app = $this->idleApp();
        $program = $this->program($app);
        $first = $this->frame($program, $app);
        $revision = $app->revision();

        // Outside a turn an empty pump changes no model field, but the pump
        // is where the tool-tail slots move, so it is not on the inert list.
        [$next] = $app->update(new ToolEventPumpMsg());

        self::assertSame($app, $next);
        self::assertNotSame($revision, $next->revision());
        self::assertNotSame($first, $this->frame($program, $next), 'view() runs again');
    }

    public function testASpinnerTickRepaintsWithTheNextGlyph(): void
    {
        [$app, $program] = $this->runningAgentApp();
        self::assertStringContainsString('└ ⠋ Grep', self::plain($this->frame($program, $app)->body));

        $this->now = 1000.1;
        [$app] = $app->update(new ToolEventPumpMsg());

        self::assertStringContainsString('└ ⠙ Grep', self::plain($this->frame($program, $app)->body));
    }

    public function testAnElapsedClockStillAdvances(): void
    {
        [$app, $program] = $this->runningAgentApp();
        self::assertStringContainsString('· 0:12 ·', self::plain($this->frame($program, $app)->body));

        $this->now = 1001.0;
        [$app] = $app->update(new ToolEventPumpMsg());

        self::assertStringContainsString('· 0:13 ·', self::plain($this->frame($program, $app)->body));
    }

    public function testAParkedTabsInertTickKeepsTheForegroundRevision(): void
    {
        $app = App::new($this->createMock(ProviderInterface::class), 'test-model')
            ->withChat(new Chat(backend: new EchoBackend()))
            ->withTabFactory(static fn (?string $sessionId): Chat => new Chat(backend: new EchoBackend()));
        [$app] = $app->update(new WindowSizeMsg(100, 30));
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'n', ctrl: true));
        self::assertSame('tab-2', $app->deck?->activeKey());
        $revision = $app->revision();

        [$next, $cmd] = $app->update(new TabScopedMsg('tab-1', new TranscriptFlushMsg()));
        self::assertSame($app, $next, 'the parked tab, its attention and its session are all unchanged');
        self::assertNull($cmd);
        self::assertSame($revision, $next->revision());

        // Painted once, so the paint record is this frame's and not one an
        // earlier test left behind.
        $first = $this->frame($this->program($app), $app);
        [$next] = $app->update(new TabScopedMsg('tab-1', new ToolEventPumpMsg()));
        self::assertSame($app, $next);
        self::assertSame($app->revision(), $next->revision(), 'the foreground read no live-agent clock, so the parked pump tick keeps it');
        self::assertInstanceOf(View::class, $first);
    }

    /**
     * The shared registry's clock is what a parked tab's pump moves. A
     * foreground showing nothing live, including finished runs that left
     * the strip long ago, does not depend on it, so the tick skips view().
     */
    public function testAParkedPumpTickSkipsViewWhenTheForegroundShowsNothingLive(): void
    {
        [$app, $live] = $this->sharedRegistryDeck();
        for ($i = 1; $i <= 5; $i++) {
            $this->liveRun($live, 'old-' . $i, self::FOREGROUND_SESSION, finished: true);
        }
        $this->now += AgentLinger::DEFAULT_SECONDS + 5;
        $live->advance();
        $program = $this->program($app);
        $first = $this->frame($program, $app);
        $revision = $app->revision();

        foreach ([0.1, 0.35, 1.0, 7.0] as $step) {
            $this->now += $step;
            [$next] = $app->update(new TabScopedMsg('tab-1', new ToolEventPumpMsg()));
            self::assertSame($app, $next);
            self::assertSame($revision, $next->revision(), 'the clock moved, but nothing the frame drew reads it');
            self::assertSame($first, $this->frame($program, $next), 'view() did not run');
        }
    }

    /** A running agent on the foreground's strip animates off that clock, so each tick repaints. */
    public function testAParkedPumpTickRepaintsAForegroundShowingALiveAgent(): void
    {
        [$app, $live] = $this->sharedRegistryDeck();
        $this->liveRun($live, 'fg-run', self::FOREGROUND_SESSION);
        $program = $this->program($app);
        $first = $this->frame($program, $app);
        self::assertStringContainsString('explore', self::plain($first->body));
        $revision = $app->revision();

        $this->now += 0.1;
        [$next] = $app->update(new TabScopedMsg('tab-1', new ToolEventPumpMsg()));

        self::assertSame($app, $next);
        self::assertNotSame($revision, $next->revision(), 'the strip\'s spinner moved with the shared clock');
        self::assertNotSame($first, $this->frame($program, $next));
    }

    /**
     * The parked tab's own running agent is listed on the foreground's
     * window list, so its glyph moves with the tick it pumps.
     */
    public function testAParkedPumpTickRepaintsWhenTheForegroundListsTheParkedTabsLiveAgent(): void
    {
        [$app, $live] = $this->sharedRegistryDeck();
        $this->liveRun($live, 'parked-run', self::PARKED_SESSION);
        $program = $this->program($app);
        $first = $this->frame($program, $app);
        $revision = $app->revision();

        $this->now += 0.1;
        [$next] = $app->update(new TabScopedMsg('tab-1', new ToolEventPumpMsg()));

        self::assertNotSame($revision, $next->revision());
        self::assertNotSame($first, $this->frame($program, $next));
    }

    /**
     * A beat folded into the shared registry changes the runs the frame drew
     * from, whatever the clock did.
     */
    public function testAParkedPumpTickRepaintsWhenTheRunsTheFrameReadChanged(): void
    {
        [$app, $live] = $this->sharedRegistryDeck();
        $this->liveRun($live, 'fg-run', self::FOREGROUND_SESSION, finished: true);
        $program = $this->program($app);
        $this->frame($program, $app);
        $revision = $app->revision();

        $this->liveRun($live, 'fg-run-2', self::FOREGROUND_SESSION, finished: true);
        [$next] = $app->update(new TabScopedMsg('tab-1', new ToolEventPumpMsg()));

        self::assertNotSame($revision, $next->revision());
    }

    /**
     * A settled run still lingering on the strip draws no clock, so ticks
     * inside its linger skip view(); the tick that ages it out repaints once,
     * and the strip loses it.
     */
    public function testASettledRunOnTheStripRepaintsOnlyWhenItLeaves(): void
    {
        [$app, $live] = $this->sharedRegistryDeck();
        $this->liveRun($live, 'done-run', self::FOREGROUND_SESSION, finished: true);
        $program = $this->program($app);
        $first = $this->frame($program, $app);
        self::assertMatchesRegularExpression('/agents: \\S explore/u', self::plain($first->body), 'the finished run lingers on the strip');
        $revision = $app->revision();

        $this->now += AgentLinger::DEFAULT_SECONDS - 1;
        [$next] = $app->update(new TabScopedMsg('tab-1', new ToolEventPumpMsg()));
        self::assertSame($revision, $next->revision(), 'still lingering: the strip shows the same chip');
        self::assertSame($first, $this->frame($program, $next));

        $this->now += 2;
        [$next] = $next->update(new TabScopedMsg('tab-1', new ToolEventPumpMsg()));
        self::assertNotSame($revision, $next->revision(), 'the run aged out of the strip');
        $aged = $this->frame($program, $next);
        self::assertStringNotContainsString('agents:', self::plain($aged->body), 'and the strip went with it');
        $revision = $next->revision();

        $this->now += 5;
        [$next] = $next->update(new TabScopedMsg('tab-1', new ToolEventPumpMsg()));
        self::assertSame($revision, $next->revision(), 'gone from the strip, it no longer ties the frame to the clock');
    }

    /** A pump of the foreground's own outside a turn has events left to look for, so it always repaints. */
    public function testTheForegroundsOwnPumpTickStillRepaints(): void
    {
        [$app] = $this->sharedRegistryDeck();
        $program = $this->program($app);
        $this->frame($program, $app);
        $revision = $app->revision();

        [$next] = $app->update(new TabScopedMsg('tab-2', new ToolEventPumpMsg()));

        self::assertNotSame($revision, $next->revision());
    }

    /**
     * A paint that throws while it is still setting up its seams — the loop
     * probe failing inside markPainted() — resets every one of them, so no
     * static keeps this App past the paint, and the next paint starts clean.
     */
    public function testAPaintThatThrowsWhileSettingUpLeavesNoSeamBehind(): void
    {
        LoopHealth::attach(static function (): array {
            throw new \RuntimeException('probe failed');
        });
        $app = App::new($this->createMock(ProviderInterface::class), 'test-model');

        $caught = null;
        try {
            $app->view();
        } catch (\RuntimeException $e) {
            $caught = $e;
        }
        self::assertNotNull($caught, 'the probe failure escapes the paint');
        self::assertSame('probe failed', $caught->getMessage());

        self::assertNull((new \ReflectionProperty(App::class, 'paintFocusKeys'))->getValue(), 'the App is not kept past the failed paint');
    }

    public function testAnInertTickClearsAPaintedSlowWarningOnceThenSkipsAgain(): void
    {
        $now = 100.0;
        LoopHealth::useClockForTesting(static function () use (&$now): float {
            return $now;
        });
        $figures = ['frame' => 1.3, 'lag' => 0.0];
        LoopHealth::attach(static function () use (&$figures): array {
            return $figures;
        });
        $warning = Lang::t('tui.status.slow_ui', ['ms' => 1300, 'cause' => LoopHealth::describe(LoopHealth::CAUSE_RENDER)]);
        $app = $this->idleApp(220);
        $program = $this->program($app);
        self::assertStringContainsString($warning, self::plain($this->frame($program, $app)->body));
        $revision = $app->revision();

        // The loop recovers while the session sits idle: only inert ticks
        // arrive, and the lone spike's hold runs out.
        $figures = ['frame' => 0.01, 'lag' => 0.0];
        $now += LoopHealth::SPIKE_HOLD_SECONDS + 1.0;
        [$next] = $app->update(new TranscriptFlushMsg());
        self::assertSame($app, $next);
        self::assertNotSame($revision, $next->revision(), 'the painted warning is stale, so the inert tick repaints');
        $cleared = $this->frame($program, $next);
        self::assertStringNotContainsString('⚠', self::plain($cleared->body), 'the repainted frame no longer warns');

        $revision = $next->revision();
        [$next] = $next->update(new RuntimeNoticePumpMsg());
        self::assertSame($revision, $next->revision(), 'one frame cleared it; the next inert tick skips view() again');
        self::assertSame($cleared, $this->frame($program, $next));
    }

    public function testAnInertTickSkipsViewWhileTheWarningStateIsUnchanged(): void
    {
        $now = 100.0;
        LoopHealth::useClockForTesting(static function () use (&$now): float {
            return $now;
        });
        $figures = ['frame' => 0.01, 'lag' => 0.0];
        LoopHealth::attach(static function () use (&$figures): array {
            return $figures;
        });
        $app = $this->idleApp(220);
        $program = $this->program($app);
        $first = $this->frame($program, $app);
        self::assertStringNotContainsString('⚠', self::plain($first->body));
        $revision = $app->revision();

        [$next] = $app->update(new TranscriptFlushMsg());
        self::assertSame($revision, $next->revision(), 'no warning was painted and none is due');
        self::assertSame($first, $this->frame($program, $next));

        // A loop that stays slow keeps its painted warning, so the warning
        // alone never turns every inert tick into a frame. A frame that
        // finished slow is seen by the next inert tick, not only by a next
        // frame an idle session may never paint.
        $figures = ['frame' => 1.4, 'lag' => 0.0];
        [$next] = $next->update(new TranscriptFlushMsg());
        self::assertNotSame($revision, $next->revision(), 'the warning turning on is a change too');
        self::assertStringContainsString(Lang::t('tui.status.slow_ui', ['ms' => 1400, 'cause' => LoopHealth::describe(LoopHealth::CAUSE_RENDER)]), self::plain($this->frame($program, $next)->body));
        $revision = $next->revision();

        [$next] = $next->update(new TranscriptFlushMsg());
        self::assertSame($revision, $next->revision(), 'still slow, already shown: the inert tick skips view()');
    }

    public function testAWarningTheBarHadNoRoomForDoesNotRepaintEveryInertTick(): void
    {
        LoopHealth::attach(static fn (): array => ['frame' => 1.5, 'lag' => 0.0]);
        $app = $this->idleApp();
        $program = $this->program($app);
        $first = $this->frame($program, $app);
        self::assertStringNotContainsString('⚠', self::plain($first->body), 'at this width the bar drops the warning');
        $revision = $app->revision();

        [$next] = $app->update(new TranscriptFlushMsg());
        self::assertSame($revision, $next->revision(), 'the state noted is what LoopHealth reported, not what fit');
        self::assertSame($first, $this->frame($program, $next));
    }

    /**
     * Two tabs whose Chats share one live-agent registry, as a workspace's
     * tabs do, on this test's clock: tab-1 parked, tab-2 in the foreground.
     *
     * @return array{0: App, 1: AgentLiveRegistry}
     */
    private function sharedRegistryDeck(): array
    {
        $live = AgentLiveRegistry::new(fn (): float => $this->now);
        $workspace = WorkspaceContext::new()->withService(AgentLiveRegistry::class, $live);
        $app = App::new($this->createMock(ProviderInterface::class), 'test-model')
            ->withChat((new Chat(backend: new EchoBackend(), workspace: $workspace))->withCurrentSessionId(self::PARKED_SESSION))
            ->withTabFactory(static fn (?string $sessionId): Chat => (new Chat(backend: new EchoBackend(), workspace: $workspace))
                ->withCurrentSessionId($sessionId ?? self::FOREGROUND_SESSION));
        [$app] = $app->update(new WindowSizeMsg(120, 40));
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'n', ctrl: true));
        self::assertSame('tab-2', $app->deck?->activeKey());

        return [$app, $live];
    }

    private function liveRun(AgentLiveRegistry $live, string $id, string $session, bool $finished = false): void
    {
        $live->apply(new SubAgentActivity(SubAgentActivity::OP_STARTED, $id, 'explore', 'a task', 1, '', parentCallId: 'call_' . $id, parentSessionId: $session));
        if ($finished) {
            $live->apply(new SubAgentActivity(SubAgentActivity::OP_FINISHED, $id, 'explore', '', 2, 'done', parentCallId: 'call_' . $id, parentSessionId: $session));
        }
    }

    /** @param int $cols wide enough, for the slow-UI tests, that the bar has room for the warning */
    private function idleApp(int $cols = 100): App
    {
        $app = App::new($this->createMock(ProviderInterface::class), 'test-model')
            ->withChat(new Chat(backend: new EchoBackend()));
        [$app] = $app->update(new WindowSizeMsg($cols, 30));

        return $app;
    }

    /**
     * An App hosting a chat with one delegated run under a Task row. The
     * registry's clock is this test's $now, as in AgentLiveLinesTest.
     *
     * @return array{0: App, 1: Program}
     */
    private function runningAgentApp(): array
    {
        $inbox = new \ArrayObject();
        AgentLiveRegistry::of($inbox, fn (): float => $this->now);
        $chat = new Chat(history: [Message::user('go')], backend: new EchoBackend(), inFlight: true, generation: self::GENERATION, liveToolEvents: $inbox);
        $app = App::new($this->createMock(ProviderInterface::class), 'test-model')->withChat($chat);
        [$app] = $app->update(new WindowSizeMsg(120, 40));

        $inbox[] = [self::GENERATION, new ToolStarted('tc_1', 'Task', ['agent' => 'explore', 'description' => 'Map the login flow'])];
        $inbox[] = [self::GENERATION, new SubAgentActivity('started', 'run_a', 'explore', '', 1, '', parentCallId: 'tc_1')];
        $inbox[] = [self::GENERATION, new SubAgentActivity('progress', 'run_a', 'explore', '', 2, '', parentCallId: 'tc_1', items: [
            \SugarCraft\Code\Agents\Live\ActivityItem::toolStarted('c1', 'Grep', '"LoginController" routes/'),
        ], stats: ['tools' => 7, 'tokensIn' => 3100, 'tokensOut' => 1000, 'startedAt' => 988.0])];
        for ($tick = 0; $tick < 3 && \count($inbox) > 0; $tick++) {
            [$app] = $app->update(new ToolEventPumpMsg());
        }
        self::assertCount(0, $inbox);

        return [$app, $this->program($app)];
    }

    private function program(App $app): Program
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        $out = fopen('php://memory', 'w+');
        self::assertNotFalse($out);
        $this->held = [...$this->held, $sockets[0], $sockets[1], $out];

        return new Program($app, new ProgramOptions(
            useAltScreen: false,
            catchInterrupts: false,
            hideCursor: false,
            input: $sockets[0],
            output: $out,
            loop: new StreamSelectLoop(),
        ));
    }

    /** The frame Program's memo seat produces for $app. */
    private function frame(Program $program, App $app): View
    {
        $frame = (new \ReflectionMethod(Program::class, 'renderedFrame'))->invoke($program, $app);
        self::assertInstanceOf(View::class, $frame);

        return $frame;
    }

    private static function plain(string $text): string
    {
        return Ansi::strip(preg_replace('/\x{E000}[^\x{E001}]*\x{E001}/u', '', $text) ?? $text);
    }
}
