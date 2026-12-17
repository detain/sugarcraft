<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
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
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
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
 * one. Time-driven glyphs still move, because the live pump's tick is never
 * inert.
 *
 * The frames go through Program's own revision memo ({@see Program::renderedFrame()}).
 * A memo hit hands back the same View object, and a call to view() builds a
 * new one, so object identity shows whether view() ran.
 */
final class AppRevisionTest extends TestCase
{
    private const GENERATION = 3;

    private float $now = 1000.0;

    /** @var list<resource> */
    private array $held = [];

    protected function tearDown(): void
    {
        LoopHealth::attach(null);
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

        // An idle pump tick changes no model field, but the pump is where
        // the live registry's clock and the tool-tail slots move, so it is
        // not on the inert list.
        [$next] = $app->update(new ToolEventPumpMsg());

        self::assertSame($app, $next);
        self::assertNotSame($revision, $next->revision());
        self::assertNotSame($first, $this->frame($program, $next), 'view() runs again');
    }

    public function testASpinnerTickRepaintsWithTheNextGlyph(): void
    {
        [$app, $program] = $this->runningAgentApp();
        self::assertStringContainsString('└ ⠋ Grep', self::plain($this->frame($program, $app)->body));

        $this->now = 1000.08;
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

        [$next] = $app->update(new TabScopedMsg('tab-1', new ToolEventPumpMsg()));
        self::assertSame($app, $next);
        self::assertNotSame($revision, $next->revision(), 'a parked pump tick is not inert: the live registry is shared');
    }

    public function testAnInertTickClearsAPaintedSlowWarningOnceThenSkipsAgain(): void
    {
        $figures = ['frame' => 0.3, 'lag' => 0.0];
        LoopHealth::attach(static function () use (&$figures): array {
            return $figures;
        });
        $warning = Lang::t('tui.status.slow_ui', ['ms' => 300]);
        $app = $this->idleApp(220);
        $program = $this->program($app);
        self::assertStringContainsString($warning, self::plain($this->frame($program, $app)->body));
        $revision = $app->revision();

        // The loop recovers while the session sits idle: only inert ticks arrive.
        $figures = ['frame' => 0.01, 'lag' => 0.0];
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
        // alone never turns every inert tick into a frame.
        $figures = ['frame' => 0.4, 'lag' => 0.0];
        [$next] = $next->update(new TranscriptFlushMsg());
        self::assertNotSame($revision, $next->revision(), 'the warning turning on is a change too');
        self::assertStringContainsString(Lang::t('tui.status.slow_ui', ['ms' => 400]), self::plain($this->frame($program, $next)->body));
        $revision = $next->revision();

        [$next] = $next->update(new TranscriptFlushMsg());
        self::assertSame($revision, $next->revision(), 'still slow, already shown: the inert tick skips view()');
    }

    public function testAWarningTheBarHadNoRoomForDoesNotRepaintEveryInertTick(): void
    {
        LoopHealth::attach(static fn (): array => ['frame' => 0.5, 'lag' => 0.0]);
        $app = $this->idleApp();
        $program = $this->program($app);
        $first = $this->frame($program, $app);
        self::assertStringNotContainsString('⚠', self::plain($first->body), 'at this width the bar drops the warning');
        $revision = $app->revision();

        [$next] = $app->update(new TranscriptFlushMsg());
        self::assertSame($revision, $next->revision(), 'the state noted is what LoopHealth reported, not what fit');
        self::assertSame($first, $this->frame($program, $next));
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
