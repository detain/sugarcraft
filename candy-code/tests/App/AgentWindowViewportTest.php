<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\DetachForegroundAgents;
use SugarCraft\Code\App\DetachForegroundAgentsMsg;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Commands\KeyBindingRegistry;
use SugarCraft\Code\Lang;
use SugarCraft\Code\App\PermissionRequestMsg;
use SugarCraft\Code\App\Tabs\OpenTabMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\AskOrigin;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Code\Tui\AgentStrip;
use SugarCraft\Code\Tui\Window\WindowAttention;
use SugarCraft\Code\Tui\Window\WindowStrip;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Mouse\Zone;

/**
 * Roadmap P-AGENT.b gaps 1 + 2: every window — the main composer of each
 * tab and every agent view — owns its draft, caret and scroll, stashed in
 * {@see \SugarCraft\Code\Tui\Window\WindowViewports}; the open agent view
 * is remembered per tab so switching windows takes it with the tab that
 * owned it and brings it back; and the window list carries EACH tab's live
 * runs as children (⏳ when one waits on the user), not just the active
 * tab's.
 */
final class AgentWindowViewportTest extends TestCase
{
    private const COLS = 160;
    private const ROWS = 40;
    private const TAB2_SESSION = 'viewport-tab2-session';
    // With a real deck the Sessions pane auto-docks (P-TABS.g), and the
    // docked pane's rows — not the window strip's chips — carry the click
    // zones for the same windows: that is the production shape here.
    private const AGENT_ROW = LiveRenderer::SIDE_ROW_ZONE_PREFIX . 'sessions:a:';
    private const SESSION_ROW = LiveRenderer::SIDE_ROW_ZONE_PREFIX . 'sessions:s:';

    private ProviderInterface $provider;

    private string $session;

    private string|false $originalDisableMouse;

    private string|false $originalDisableClicks;

    /** @var list<string> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->originalDisableMouse = getenv('CANDY_CODE_DISABLE_MOUSE');
        $this->originalDisableClicks = getenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');
        putenv('CANDY_CODE_DISABLE_MOUSE');
        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');

        TuiRenderer::setSize(self::COLS, self::ROWS);
        TuiRenderer::chromeScanner()->clear();
        LiveRenderer::scanner()->clear();
        LiveRenderer::setZoneOrigin(0, 0);
        App::resetPaneDragController();
        (new \ReflectionProperty(App::class, 'chromeClickTracker'))->setValue(null, null);

        $this->provider = $this->createMock(ProviderInterface::class);
        $this->session = 'viewport-' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        TuiRenderer::setSize(200, 60);
        TuiRenderer::chromeScanner()->clear();
        LiveRenderer::scanner()->clear();
        $this->restoreEnv($this->originalDisableMouse, 'CANDY_CODE_DISABLE_MOUSE');
        $this->restoreEnv($this->originalDisableClicks, 'CANDY_CODE_DISABLE_MOUSE_CLICKS');
        DetachForegroundAgents::useDetacherForTesting(null);
        foreach ($this->logs as $log) {
            @unlink($log);
            @rmdir(\dirname($log));
        }
    }

    public function testTheMainDraftCaretAndScrollSurviveAnOpenCloseOperation(): void
    {
        $app = $this->singleApp();
        $main = $this->typedInto($app->chat, 'summarise the diff but keep it brief');
        [$main] = $main->update(new KeyMsg(KeyType::Left));
        [$main] = $main->update(new KeyMsg(KeyType::Left));
        $app = $app->withChat($main->withScrollOffset(4));

        $open = $app->openAgentView('run-1');
        $this->assertSame('run-1', $open->agentViewTarget);
        $this->assertSame(['', 0], $open->chat?->draft(), 'the view opens at its own bottom, not the main draft\'s');
        $this->assertSame(0, $open->chat?->scrollOffset(), 'and the main scroll does not leak into it');

        $inView = $this->typedInto($open->chat, 'use two lines only');
        $closed = $open->withChat($inView)->closeAgentView();

        $this->assertNull($closed->agentViewTarget);
        $this->assertSame(
            ['summarise the diff but keep it brief', 34],
            $closed->chat?->draft(),
            'the main composer comes back exactly where it was left',
        );
        $this->assertSame(4, $closed->chat?->scrollOffset());

        $again = $closed->openAgentView('run-1');
        $this->assertSame(['use two lines only', 18], $again->chat?->draft(), 'the agent keeps its own draft between visits');
    }

    public function testSiblingNavigationKeepsEachAgentItsOwnViewport(): void
    {
        $app = $this->singleApp();

        $one = $this->typedInto($app->openAgentView('run-1')->chat, 'note for the first run');
        $two = $this->typedInto($app->openAgentView('run-1')->withChat($one)->openAgentView('run-2')->chat, 'note for the second');

        $back = $app->openAgentView('run-1')->withChat($one)->openAgentView('run-2')->withChat($two)->openAgentView('run-1');
        $this->assertSame('run-1', $back->agentViewTarget);
        $this->assertSame(['note for the first run', 22], $back->chat?->draft());

        $forward = $back->openAgentView('run-2');
        $this->assertSame(['note for the second', 19], $forward->chat?->draft(), 'and the other window still holds its own');
    }

    public function testTheOpenViewIsRememberedPerTabAcrossWindowSwitches(): void
    {
        $app = $this->deckApp();
        $this->assertSame('tab-2', $app->deck?->activeKey());
        $app = $app->withChat($this->typedInto($app->chat, 'tab two main draft'));

        $open = $this->click($app, self::AGENT_ROW . 'run-9');
        $this->assertSame('run-9', $open->agentViewTarget, 'the strip chip opens the view through the live route');
        $open = $open->withChat($this->typedInto($open->chat, 'interrupt me if lost'));

        $away = $this->click($open, self::SESSION_ROW . 'tab-1');
        $this->assertNull($away->agentViewTarget, 'switching tabs takes the view with the tab that owned it');
        $this->assertSame('', $away->chat?->draft()[0], 'and the other tab arrives on its own clean composer');

        $back = $this->click($away, self::SESSION_ROW . 'tab-2');
        $this->assertSame('tab-2', $back->deck?->activeKey());
        $this->assertSame('run-9', $back->agentViewTarget, 'the remembered run is open again');
        $this->assertSame(['interrupt me if lost', 20], $back->chat?->draft(), 'with its own draft back');

        // tab-2 is active again, so its live Chat rides the app, not the
        // parked map; its main draft survives the round trip in the tab's
        // stashed viewport — that is where production keeps it while the
        // remembered agent window owns the composer.
        $stashed = $back->windowViewports?->restore('s:tab-2');
        $this->assertNotNull($stashed);
        $this->assertSame('tab two main draft', $stashed->draft, 'the main draft was restored before parking, never eaten');
    }

    public function testTheWindowListCarriesEveryTabsRunsAndWaiters(): void
    {
        $app = $this->deckApp(waitingOnTab2: true);
        $list = $app->windowList();
        $this->assertNotNull($list);

        $byKey = [];
        foreach ($list->entries() as $entry) {
            $byKey[$entry->ref->key] = $entry;
        }

        $this->assertArrayHasKey('tab-1', $byKey, 'a background tab is in the list');
        $background = $byKey['tab-1']->child('run-1');
        $this->assertNotNull($background, 'with its own run as a child row — P-AGENT.b gap 2');
        $this->assertSame(WindowAttention::Working, $background->attention);
        $this->assertSame('tab-1', $background->ref->parentKey);

        $focused = $byKey['tab-2']->child('run-9');
        $this->assertNotNull($focused);
        $this->assertSame(
            WindowAttention::Waiting,
            $focused->attention,
            'a run parked on a permission ask wears the waiting attention of its tab\'s pending question',
        );
    }

    public function testClickingABackgroundRunsTabSwitchesToItFirst(): void
    {
        $app = $this->deckApp();
        $this->assertSame('tab-2', $app->deck?->activeKey());

        $open = $this->click($app, self::AGENT_ROW . 'run-9');
        $this->assertSame('run-9', $open->agentViewTarget);
        $closed = $open->closeAgentView();

        $onTab1 = $this->click($closed, self::SESSION_ROW . 'tab-1');
        $this->assertSame('tab-1', $onTab1->deck?->activeKey());
        $run1 = $this->click($onTab1, self::AGENT_ROW . 'run-1');
        $this->assertSame('run-1', $run1->agentViewTarget, 'now the background run is the foreground view');
        $this->assertSame($onTab1->chat?->history, $run1->chat?->history, 'and it belongs to this tab\'s chat');
    }

    /**
     * The strip is documented to list LIVE runs, but it painted a chip for
     * every run the registry ever saw, so sixty finished runs buried the two
     * still working and the badge counted all sixty-two. A finished run now
     * lingers for AgentLinger::DEFAULT_SECONDS (so it can still be opened),
     * then leaves; the badge counts the live ones only.
     */
    public function testTheStripShowsLiveRunsAndTheBadgeCountsOnlyThem(): void
    {
        $now = 1000.0;
        $live = AgentLiveRegistry::new(static function () use (&$now): float {
            return $now;
        });
        for ($i = 1; $i <= 60; $i++) {
            $this->liveRun($live, 'old-' . $i, finished: true);
        }
        $now += AgentLinger::DEFAULT_SECONDS + 1;
        $live->advance();
        $this->liveRun($live, 'run-a');
        $this->liveRun($live, 'run-b');
        $this->liveRun($live, 'just-done', finished: true);

        $entry = $this->onlyTab($this->registryApp($live));

        $this->assertSame(['run-a', 'run-b', 'just-done'], array_map(static fn ($chip): string => $chip->ref->key, $entry->children), 'long-finished runs are off the strip; a just-finished one lingers');
        $this->assertSame(2, $entry->badge, 'the badge counts the live runs');
    }

    /** A finished chip's `×` takes it off the strip at once instead of a no-op. */
    public function testAFinishedChipsCloseMarkDismissesIt(): void
    {
        $live = AgentLiveRegistry::new();
        $this->liveRun($live, 'run-a');
        $this->liveRun($live, 'done-1', finished: true);
        $app = $this->registryApp($live);

        $after = $this->chromeClick($app, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'done-1');

        $this->assertSame(['run-a'], array_map(static fn ($chip): string => $chip->ref->key, $this->onlyTab($after)->children));
        $this->assertNull($after->agentCancelArmed, 'dismissing a finished run cancels nothing');
    }

    /**
     * A running chip's `×` must not stop an agent on one stray click: the
     * first press only arms and says so, the second within the arm window
     * sends the same cancel `Ctrl+X` `c` does.
     */
    public function testARunningChipsCloseMarkCancelsOnlyOnTheSecondPress(): void
    {
        $live = AgentLiveRegistry::new();
        $this->liveRun($live, 'run-a');
        $app = $this->registryApp($live);

        $armed = $this->chromeClick($app, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');
        $this->assertSame('run-a', $armed->pendingChipCancel);
        $this->assertNull($armed->agentCancelArmed, 'one press cancels nothing');
        $this->assertStringContainsString('×', (string) $armed->status);
        $this->assertCount(1, $this->onlyTab($armed)->children, 'and the chip stays');

        $cancelled = $this->chromeClick($armed, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');
        $this->assertNull($cancelled->pendingChipCancel);
        $this->assertSame(['run-a'], $cancelled->agentCancelArmed['ids'] ?? null, 'the second press sent the run its cancel');

        $other = $this->chromeClick($armed, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-b');
        $this->assertNull($other->agentCancelArmed, 'a press on another chip does not ride the first one\'s arm');
    }

    /**
     * The arm holds no clock: a 3 s window measured when update() ran
     * expired on one slow frame, so the confirming press only re-armed. The
     * second press now cancels however many messages (and however long the
     * frames carrying them) landed between the two.
     */
    public function testTheConfirmingPressCancelsHoweverSlowTheFramesBetween(): void
    {
        $live = AgentLiveRegistry::new();
        $this->liveRun($live, 'run-a');
        $armed = $this->chromeClick($this->registryApp($live), WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');

        $this->assertFalse(
            (new \ReflectionClass(App::class))->hasConstant('CHIP_CANCEL_ARM_SECONDS'),
            'no confirm window exists for a slow frame to overrun',
        );
        for ($i = 0; $i < 3; $i++) {
            [$armed] = $armed->update(new WindowSizeMsg(self::COLS, self::ROWS));
        }
        $this->assertSame('run-a', $armed->pendingChipCancel, 'messages that touch no chip leave the arm alone');

        $cancelled = $this->chromeClick($armed, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');
        $this->assertNull($cancelled->pendingChipCancel);
        $this->assertSame(['run-a'], $cancelled->agentCancelArmed['ids'] ?? null);
        $this->assertNull($cancelled->statusOwner, 'R4-TABARM: the confirming press hands the status row back to plain notices');
    }

    /** A press on a different running chip moves the arm there; it never confirms the first. */
    public function testAPressOnAnotherRunningChipReplacesTheArm(): void
    {
        $live = AgentLiveRegistry::new();
        $this->liveRun($live, 'run-a');
        $this->liveRun($live, 'run-b');
        $app = $this->registryApp($live);

        $armedA = $this->chromeClick($app, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');
        $armedB = $this->chromeClick($armedA, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-b');
        $this->assertSame('run-b', $armedB->pendingChipCancel);
        $this->assertNull($armedB->agentCancelArmed, 'the press on run-b only armed run-b');

        $backToA = $this->chromeClick($armedB, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');
        $this->assertSame('run-a', $backToA->pendingChipCancel);
        $this->assertNull($backToA->agentCancelArmed, 'run-a\'s first arm was replaced, so this press re-arms');
    }

    /**
     * With no clock, the arm must not outlive the run it warned about: once
     * the armed run finishes or leaves the registry, the next message drops
     * it, and the chip's `×` is back to a one-press dismissal.
     */
    public function testTheArmLapsesWhenTheArmedRunSettles(): void
    {
        $live = AgentLiveRegistry::new();
        $this->liveRun($live, 'run-a');
        $armed = $this->chromeClick($this->registryApp($live), WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');
        $this->assertSame('run-a', $armed->pendingChipCancel);

        $live->apply(new SubAgentActivity(SubAgentActivity::OP_FINISHED, 'run-a', 'explore', '', 2, 'done', parentCallId: 'call_x', parentSessionId: self::TAB2_SESSION));
        [$settled] = $armed->update(new WindowSizeMsg(self::COLS, self::ROWS));
        $this->assertNull($settled->pendingChipCancel, 'a finished run carries no cancel arm');
        $this->assertNull($settled->status, 'R4-TABARM: the settle drops the chip notice with the arm');

        $dismissed = $this->chromeClick($settled, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');
        $this->assertNull($dismissed->agentCancelArmed, 'the settled chip\'s press dismisses, it does not cancel');
        $this->assertSame([], $this->onlyTab($dismissed)->children);
    }

    /** A tab switch is an intervening action: the arm does not follow the user to another tab. */
    public function testATabSwitchDropsTheChipArm(): void
    {
        $live = AgentLiveRegistry::new();
        $this->liveRun($live, 'run-a');
        $armed = $this->chromeClick($this->registryApp($live), WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');
        $this->assertSame('run-a', $armed->pendingChipCancel);

        [$switched] = $armed->update(new \SugarCraft\Code\App\Tabs\CycleTabMsg(1));

        $this->assertNotSame($armed->deck?->activeKey(), $switched->deck?->activeKey());
        $this->assertNull($switched->pendingChipCancel);
        $this->assertNull($switched->status, 'R4-TABARM: the tab switch drops the chip notice too');
    }

    /**
     * R4-B: a chip close is the same user-gesture family as the switch and
     * the confirming close — it retires the quit warning's spent flag and
     * its tagged row, so a later press with a busy background asks again
     * instead of quitting under a warning the user has walked past. Without
     * the reset at the chip seats, the second QuitMsg would forward
     * silently and the re-ask asserts here would redden.
     */
    public function testAChipCloseRetiresTheQuitWarning(): void
    {
        $live = AgentLiveRegistry::new();
        $this->liveRun($live, 'run-a');
        $app = $this->quitRegistryApp($live);

        [$warned] = $app->update(new QuitMsg());
        $this->assertTrue($warned->tabQuitWarned, 'fixture: the busy parked tab warns the quit press');
        $this->assertSame(Lang::t('tabs.quit_arm'), $warned->status);

        $armed = $this->chromeClick($warned, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');
        $this->assertSame('run-a', $armed->pendingChipCancel, 'fixture: the first chip press armed the cancel');

        $cancelled = $this->chromeClick($armed, WindowStrip::ZONE_AGENT_CLOSE_PREFIX . 'run-a');
        $this->assertNull($cancelled->pendingChipCancel, 'fixture: the confirming press sent the cancel');
        $this->assertFalse($cancelled->tabQuitWarned, 'R4-B: the chip close retires the spent flag');
        $this->assertNotSame(Lang::t('tabs.quit_arm'), $cancelled->status, 'R4-B: the quit row is off the strip — the cancel\'s own plain reply replaced it on the same press');

        [$again] = $cancelled->update(new QuitMsg());
        $this->assertTrue($again->tabQuitWarned, 'R4-B: quit asks afresh once a chip press intervened');
        $this->assertSame(Lang::t('tabs.quit_arm'), $again->status);
    }

    /** The `‹+N›` fold marker opens the agent dashboard. */
    public function testTheChipFoldMarkerOpensTheAgentsPane(): void
    {
        $after = $this->chromeClick($this->registryApp(AgentLiveRegistry::new()), WindowStrip::ZONE_AGENT_OVERFLOW);

        $this->assertSame(\SugarCraft\Code\Tui\Pane::Agents, $after->pane);
    }

    /**
     * The palette's "Dismiss finished agents" clears every finished chip on
     * every tab at once and leaves the live ones; the status says how many.
     */
    public function testDismissFinishedAgentsClearsEveryFinishedChip(): void
    {
        $live = AgentLiveRegistry::new();
        $this->liveRun($live, 'run-a');
        $this->liveRun($live, 'done-1', finished: true);
        $this->liveRun($live, 'done-2', finished: true);
        $app = $this->registryApp($live);

        [$after] = $app->update(new \SugarCraft\Code\App\DismissFinishedAgentsMsg());

        $this->assertSame(['run-a'], array_map(static fn ($chip): string => $chip->ref->key, $this->onlyTab($after)->children));
        $this->assertStringContainsString('2', (string) $after->status);
        [$again] = $after->update(new \SugarCraft\Code\App\DismissFinishedAgentsMsg());
        $this->assertNotSame($after->status, $again->status, 'a second pass finds nothing and says so');
    }

    /**
     * The palette rows ride Chat's palette arms to their App messages:
     * "Dismiss finished agents" even outside a tab deck, "Close other tabs"
     * only inside one (outside, the honest no-deck line answers).
     */
    public function testThePaletteRowsSendTheirShellMessages(): void
    {
        $chat = new Chat();
        $close = new \ReflectionMethod(Chat::class, 'shellPaletteAction');

        [, $cmd] = $close->invoke($chat, \SugarCraft\Code\Palette\PaletteAction::DismissFinishedAgents);
        $this->assertInstanceOf(\SugarCraft\Code\App\DismissFinishedAgentsMsg::class, $cmd === null ? null : $cmd());

        [$refused, $none] = $close->invoke($chat, \SugarCraft\Code\Palette\PaletteAction::CloseOtherTabs);
        $this->assertNull($none, 'no deck, no tabs to close');
        $this->assertGreaterThan(count($chat->history), count($refused->history));

        $hosted = (new \ReflectionMethod($chat, 'mutate'))->invoke($chat, ['tabHosted' => true]);
        [, $cmd] = $close->invoke($hosted, \SugarCraft\Code\Palette\PaletteAction::CloseOtherTabs);
        $this->assertInstanceOf(\SugarCraft\Code\App\Tabs\CloseOtherTabsMsg::class, $cmd === null ? null : $cmd());
        [, $cmd] = $close->invoke($hosted, \SugarCraft\Code\Palette\PaletteAction::CloseTab);
        $this->assertInstanceOf(\SugarCraft\Code\App\Tabs\CloseTabMsg::class, $cmd === null ? null : $cmd());
    }

    /**
     * `Ctrl+B` mid-turn asks the foreground runs of the session on screen,
     * from the chat and from a pane whose view owns the keyboard alike, and
     * the status counts the runs ASKED — not moved.
     */
    public function testCtrlBMidTurnAsksTheForegroundRunsOfTheSessionOnScreen(): void
    {
        $asked = [];
        DetachForegroundAgents::useDetacherForTesting(static function (string $sessionId, ?AgentInbox $inbox) use (&$asked): array {
            $asked[] = $sessionId;

            return ['run-1', 'run-2'];
        });

        [$after, $cmd] = $this->singleApp()->update(self::ctrlB());
        $this->assertSame([$this->session], $asked);
        $this->assertNull($cmd);
        $this->assertSame(Lang::t('tui.app.detach_asked', ['count' => 2]), $after->status);
        $this->assertTrue($after->chat?->inFlight, 'the turn goes on');
        $this->assertSame('', $after->chat?->inputBuf, 'the chord types nothing');

        [$fromAgents] = $this->singleApp()->withPane(\SugarCraft\Code\Tui\Pane::Agents)->update(self::ctrlB());
        $this->assertSame([$this->session, $this->session], $asked, 'the Agents dashboard does not swallow the chord');
        $this->assertSame(Lang::t('tui.app.detach_asked', ['count' => 2]), $fromAgents->status);
    }

    /**
     * Nothing to ask: no turn running (no run is read at all), or a running
     * turn with no foreground run — each says so on the status line.
     */
    public function testCtrlBWithNothingToDetachSaysSo(): void
    {
        $calls = 0;
        DetachForegroundAgents::useDetacherForTesting(static function () use (&$calls): array {
            $calls++;

            return [];
        });

        [$idle] = App::new($this->provider, 'm')
            ->withChat((new Chat(backend: new EchoBackend()))->withCurrentSessionId($this->session)->withSize(self::COLS, self::ROWS))
            ->update(self::ctrlB());
        $this->assertSame(0, $calls, 'idle, no run is read');
        $this->assertSame(Lang::t('tui.app.detach_idle'), $idle->status);

        [$none] = $this->singleApp()->update(self::ctrlB());
        $this->assertSame(1, $calls);
        $this->assertSame(Lang::t('tui.app.detach_none'), $none->status);
    }

    /**
     * Unbinding `chat.detach-agents` through `keybindings` leaves `Ctrl+B`
     * pressed live (the session picker ships it too), so the App must read
     * the suppression itself.
     */
    public function testAnUnboundDetachChordAsksNothing(): void
    {
        DetachForegroundAgents::useDetacherForTesting(function (): array {
            $this->fail('an unbound chord may not detach');
        });
        KeyBindingRegistry::useOverrides(['chat.detach-agents' => null]);
        try {
            [$after] = $this->singleApp()->update(self::ctrlB());
        } finally {
            KeyBindingRegistry::useOverrides([]);
        }
        $this->assertNotSame(Lang::t('tui.app.detach_idle'), $after->status);
    }

    /**
     * The palette row is the chord's twin: it rides Chat's shell arm to the
     * App message, which answers exactly as the key does — and mid-turn, the
     * only time it means something, the palette does not refuse it.
     */
    public function testThePaletteRowDetachesMidTurn(): void
    {
        $asked = 0;
        DetachForegroundAgents::useDetacherForTesting(static function () use (&$asked): array {
            $asked++;

            return ['run-1'];
        });

        $chat = $this->makeChat($this->session, 'pal', ['run-1']);
        [$opened] = $chat->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        $this->assertNotNull($opened->palette(), 'fixture: the palette opens mid-turn');
        foreach (mb_str_split(Lang::t('cmd.detach-agents.label')) as $char) {
            [$opened] = $opened->update(new KeyMsg(KeyType::Char, $char));
        }
        [$closed, $cmd] = $opened->update(new KeyMsg(KeyType::Enter));
        $this->assertNull($closed->palette());
        $this->assertNotNull($cmd, 'the row runs mid-turn rather than being refused');
        $msg = $cmd();
        $this->assertInstanceOf(DetachForegroundAgentsMsg::class, $msg);

        [$after] = $this->singleApp()->update($msg);
        $this->assertSame(1, $asked);
        $this->assertSame(Lang::t('tui.app.detach_asked', ['count' => 1]), $after->status);
    }

    private static function ctrlB(): KeyMsg
    {
        return new KeyMsg(KeyType::Char, 'b', ctrl: true);
    }

    /**
     * A plain notice leaves the row after a few of the user's own inputs. The
     * messages a streaming turn dispatches do not count: they would take it
     * away before a user who looked elsewhere has read it.
     */
    public function testAPlainNoticeExpiresOnTheUsersInputAndNotOnBackgroundMessages(): void
    {
        [$app] = App::new($this->provider, 'm')->withChat(new Chat())->update(new WindowSizeMsg(self::COLS, self::ROWS));
        [$app] = $app->update(new \SugarCraft\Code\App\StatusMsg('Pane moved'));
        for ($i = 0; $i < 30; $i++) {
            [$app] = $app->update(new WindowSizeMsg(self::COLS, self::ROWS));
        }
        $this->assertSame('Pane moved', $app->status, 'nobody pressed anything yet');

        for ($i = 0; $i < 8; $i++) {
            $this->assertSame('Pane moved', $app->status, "still up at input {$i}");
            [$app] = $app->update(new KeyMsg(KeyType::Char, 'x'));
        }
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertNull($app->status);

        [$app] = $app->update(new \SugarCraft\Code\App\StatusMsg('Second notice'));
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertSame('Second notice', $app->status, 'a new notice starts its own count');
    }

    /**
     * "Close other tabs" closes every idle tab but the foreground one and
     * keeps a tab whose turn is running — closing it would cancel the turn.
     */
    public function testCloseOtherTabsKeepsTheForegroundAndTheBusyTabs(): void
    {
        $app = $this->deckApp();
        [$app] = $app->update(new OpenTabMsg(sessionId: 'viewport-tab3-session'));
        $this->assertSame(3, $app->deck?->count());
        $active = $app->deck?->activeKey();

        [$after] = $app->update(new \SugarCraft\Code\App\Tabs\CloseOtherTabsMsg());

        // Every makeChat tab is mid-turn, so both other tabs stay and the
        // status says how many were kept.
        $this->assertSame(3, $after->deck?->count(), 'busy tabs are kept');
        $this->assertSame($active, $after->deck?->activeKey());
        $this->assertSame('No tab closed: 2 still working', $after->status);

        $idle = $this->registryApp(AgentLiveRegistry::new());
        $active = $idle->deck?->activeKey();
        [$closed] = $idle->update(new \SugarCraft\Code\App\Tabs\CloseOtherTabsMsg());
        $this->assertSame([$active], $closed->deck?->keys(), 'an idle background tab is closed');
    }

    private function liveRun(AgentLiveRegistry $live, string $id, bool $finished = false): void
    {
        $live->apply(new SubAgentActivity(SubAgentActivity::OP_STARTED, $id, 'explore', 'a task', 1, '', parentCallId: 'call_x', parentSessionId: self::TAB2_SESSION));
        if ($finished) {
            $live->apply(new SubAgentActivity(SubAgentActivity::OP_FINISHED, $id, 'explore', '', 2, 'done', parentCallId: 'call_x', parentSessionId: self::TAB2_SESSION));
        }
    }

    /** A two-tab deck whose FOREGROUND tab's runs live in $live. */
    private function registryApp(AgentLiveRegistry $live): App
    {
        [$app] = App::new($this->provider, 'm')
            ->withChat((new Chat())->withCurrentSessionId($this->session)->withSize(self::COLS, self::ROWS))
            ->withTabFactory(fn (?string $sessionId): Chat => (new Chat(workspace: WorkspaceContext::new()->withService(AgentLiveRegistry::class, $live)))
                ->withCurrentSessionId($sessionId ?? self::TAB2_SESSION)->withSize(self::COLS, self::ROWS))
            ->update(new WindowSizeMsg(self::COLS, self::ROWS));
        [$app] = $app->update(new OpenTabMsg(sessionId: self::TAB2_SESSION));

        return $app;
    }

    private function onlyTab(App $app): \SugarCraft\Code\Tui\Window\WindowEntry
    {
        foreach ($app->windowList()?->entries() ?? [] as $entry) {
            if ($entry->ref->key === $app->deck?->activeKey()) {
                return $entry;
            }
        }
        $this->fail('no foreground tab in the window list');
    }

    /**
     * R4-B: registryApp's shape with a BUSY parked first tab, so a QuitMsg
     * meets the busy-background warning the same way a real working deck does.
     */
    private function quitRegistryApp(AgentLiveRegistry $live): App
    {
        [$app] = App::new($this->provider, 'm')
            ->withChat((new Chat(backend: new EchoBackend(), inFlight: true, generation: 1))
                ->withCurrentSessionId($this->session)->withSize(self::COLS, self::ROWS))
            ->withTabFactory(fn (?string $sessionId): Chat => (new Chat(workspace: WorkspaceContext::new()->withService(AgentLiveRegistry::class, $live)))
                ->withCurrentSessionId($sessionId ?? self::TAB2_SESSION)->withSize(self::COLS, self::ROWS))
            ->update(new WindowSizeMsg(self::COLS, self::ROWS));
        [$app] = $app->update(new OpenTabMsg(sessionId: self::TAB2_SESSION));

        return $app;
    }

    private function chromeClick(App $app, string $zoneId): App
    {
        return (new \ReflectionMethod(App::class, 'dispatchChromeClick'))->invoke($app, $zoneId)[0];
    }

    private function restoreEnv(string|false $value, string $name): void
    {
        if ($value === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }

    /** @param list<string> $ids */
    private function makeChat(string $session, string $marker, array $ids): Chat
    {
        $chat = (new Chat(
            history: [Message::user($marker), Message::toolRunning(new ToolCall('Task', [], 'call_' . $marker))],
            backend: new EchoBackend(),
            inFlight: true,
            generation: 1,
        ))->withCurrentSessionId($session)->withSize(self::COLS, self::ROWS);

        foreach ($ids as $id) {
            $log = SubAgentTranscriptLog::forRun($session, $id);
            $log->user('the task, in ' . $marker);
            $this->logs[] = $log->path();
            $chat->agentLive()->apply(new SubAgentActivity(
                SubAgentActivity::OP_STARTED,
                $id,
                'explore',
                'a task',
                1,
                '',
                parentCallId: 'call_' . $marker,
                transcriptLog: $log->path(),
                parentSessionId: $session,
            ));
        }

        return $chat;
    }

    private function singleApp(): App
    {
        [$app] = App::new($this->provider, 'm')
            ->withChat($this->makeChat($this->session, 'solo', ['run-1', 'run-2']))
            ->update(new WindowSizeMsg(self::COLS, self::ROWS));

        return $app;
    }

    private function deckApp(bool $waitingOnTab2 = false): App
    {
        [$app] = App::new($this->provider, 'm')
            ->withChat($this->makeChat($this->session, 'solo', ['run-1']))
            ->withTabFactory(function (?string $sessionId) use ($waitingOnTab2): Chat {
                $session = $sessionId ?? self::TAB2_SESSION;
                $chat = $this->makeChat($session, 'two', ['run-9']);
                if (!$waitingOnTab2) {
                    return $chat;
                }
                [$armed] = $chat->update(new PermissionRequestMsg(
                    Message::assistant(''),
                    new ToolCall('Edit', [], 'call_p'),
                    'apply the patch?',
                    1,
                    new PendingAsk(
                        'ask-1',
                        'call_p',
                        'Edit',
                        [],
                        'r',
                        'gate',
                        'default',
                        [],
                        [],
                        static fn (): bool => true,
                        new AskOrigin('run-9', 'explore', 'call_two'),
                    ),
                ));

                return $armed;
            })
            ->update(new WindowSizeMsg(self::COLS, self::ROWS));
        [$app] = $app->update(new OpenTabMsg(sessionId: self::TAB2_SESSION));

        return $app;
    }

    private function typedInto(?Chat $chat, string $draft): Chat
    {
        $this->assertInstanceOf(Chat::class, $chat);
        foreach (mb_str_split($draft) as $rune) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, $rune));
            $this->assertInstanceOf(Chat::class, $chat);
        }

        return $chat;
    }

    private function frame(App $app): string
    {
        return Ansi::strip(TuiRenderer::renderView($app, self::COLS, self::ROWS)->body);
    }

    private function click(App $app, string $zoneId): App
    {
        $this->frame($app);
        $zone = TuiRenderer::chromeScanner()->get($zoneId);
        self::assertInstanceOf(Zone::class, $zone, 'fixture: the painted frame zoned ' . $zoneId);

        [$app] = $app->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$app] = $app->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        return $app;
    }
}
