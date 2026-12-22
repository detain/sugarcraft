<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Config\Trust\TrustTarget;
use SugarCraft\Code\Tui\TrustDialog;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Commands\KeyBindingRegistry;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Skills\Skill;
use SugarCraft\Code\Tests\Commands\ResetsDerivedRuneSets;
use SugarCraft\Code\Tui\AgentViewMode;
use SugarCraft\Code\Tui\Commands\CancelAgentCmd;
use SugarCraft\Code\Tui\Commands\CancelCmd;
use SugarCraft\Code\Tui\Commands\CommandPaletteCmd;
use SugarCraft\Code\Tui\Commands\GroupInputCmd;
use SugarCraft\Code\Tui\Commands\KeyCmd;
use SugarCraft\Code\Tui\Commands\NewSessionCmd;
use SugarCraft\Code\Tui\Commands\ProviderSelectCmd;
use SugarCraft\Code\Tui\Commands\QuitAgentViewCmd;
use SugarCraft\Code\Tui\Commands\ResumeAgentCmd;
use SugarCraft\Code\Tui\Commands\SourceSkillCmd;
use SugarCraft\Code\Tui\Commands\StopAllAgentsCmd;
use SugarCraft\Code\Tui\KeyboardHandler;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\Components\MenuBar;
use ReflectionClass;

/**
 * @see KeyboardHandler
 * @see KeyCmd
 * @see NewSessionCmd
 * @see CancelCmd
 * @see GroupInputCmd
 * @see CommandPaletteCmd
 * @see SourceSkillCmd
 * @see ProviderSelectCmd
 * @see AgentViewMode
 * @see CancelAgentCmd
 * @see ResumeAgentCmd
 * @see StopAllAgentsCmd
 * @see QuitAgentViewCmd
 */
final class KeyboardHandlerTest extends TestCase
{
    use ResetsDerivedRuneSets;

    private ProviderInterface $provider;
    private KeyboardHandler $handler;

    protected function setUp(): void
    {
        $this->provider = $this->createMock(ProviderInterface::class);
        $this->handler = new KeyboardHandler();
        // Reset MenuBar static state
        $this->resetMenuBarState();
        // …and the registry's derived-set memos, for the same reason: they are
        // process-global statics with no production reset, so without this the
        // first keypress of the run warms them for every later test and no test
        // can observe a cold derivation. See ResetsDerivedRuneSets.
        $this->resetDerivedRuneSets();
    }

    /**
     * MenuBar's menu state is process-global static, so a test that opens a
     * menu would otherwise leak an "a menu is open" world into every later test
     * class (and make the shell claim keys that belong to Chat).
     */
    protected function tearDown(): void
    {
        $this->resetMenuBarState();
    }

    /**
     * MenuBar keeps its cursor — menu index AND dropdown rows — in one
     * static (plus the fold of the last painted frame); {@see
     * MenuBar::closeMenu()} resets BOTH, so no half-open submenu can leak
     * into a later test — the same guard this method was written for, one
     * property over.
     */
    private function resetMenuBarState(): void
    {
        MenuBar::closeMenu();
    }

    private function createApp(Pane $pane = Pane::Chat): App
    {
        return App::new($this->provider, 'gpt-4')->withPane($pane);
    }

    // =========================================================================
    // KeyboardHandler::handle() Tests
    // =========================================================================

    /**
     * @see KeyboardHandler::handle()
     */
    public function testTabCyclesToNextPane(): void
    {
        $app = $this->createApp(Pane::Chat);
        [$nextApp, $cmd] = $this->handler->handle('tab', $app);

        $this->assertSame(Pane::Files, $nextApp->pane);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testTabCyclesThroughAllPanes(): void
    {
        // Dock-scoped since L2: the cycle visits Chat plus every DOCKED pane
        // in frame order -- left column top-to-bottom, then right. Docking
        // all five is what turns this back into a walk of the full strip;
        // the order it must land in is Files, Tools (left, in slot order),
        // then Skills, Agents, Settings (right, in slot order), then wraps.
        $app = $this->createApp(Pane::Chat)
            ->togglePaneDocking(Pane::Tools)
            ->togglePaneDocking(Pane::Skills)
            ->togglePaneDocking(Pane::Agents)
            ->togglePaneDocking(Pane::Settings);

        foreach ([Pane::Files, Pane::Tools, Pane::Skills, Pane::Agents, Pane::Settings, Pane::Chat] as $expected) {
            [$app] = $this->handler->handle('tab', $app);
            $this->assertSame($expected, $app->pane);
        }
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testEscapeClosesMenuAndReturnsToChatPane(): void
    {
        // Set an active menu first
        $app = $this->createApp(Pane::Skills);

        [$nextApp, $cmd] = $this->handler->handle('escape', $app);

        $this->assertSame(Pane::Chat, $nextApp->pane);
        $this->assertNull($cmd);
        $this->assertSame(0, MenuBar::getActiveMenu());
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testEscapeWithNoActiveMenuReturnsToChatPane(): void
    {
        // No menu active (default state)
        $app = $this->createApp(Pane::Agents);

        [$nextApp, $cmd] = $this->handler->handle('escape', $app);

        $this->assertSame(Pane::Chat, $nextApp->pane);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testCtrlNReturnsNewSessionCmd(): void
    {
        $app = $this->createApp();

        [$nextApp, $cmd] = $this->handler->handle('ctrl+n', $app);

        $this->assertSame($app, $nextApp);
        $this->assertInstanceOf(NewSessionCmd::class, $cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testCtrlCReturnsCancelCmd(): void
    {
        $app = $this->createApp();

        [$nextApp, $cmd] = $this->handler->handle('ctrl+c', $app);

        $this->assertSame($app, $nextApp);
        $this->assertInstanceOf(CancelCmd::class, $cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testCtrlGReturnsGroupInputCmd(): void
    {
        $app = $this->createApp();

        [$nextApp, $cmd] = $this->handler->handle('ctrl+g', $app);

        $this->assertSame($app, $nextApp);
        $this->assertInstanceOf(GroupInputCmd::class, $cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testCtrlKReturnsCommandPaletteCmd(): void
    {
        $app = $this->createApp();

        [$nextApp, $cmd] = $this->handler->handle('ctrl+k', $app);

        $this->assertSame($app, $nextApp);
        $this->assertInstanceOf(CommandPaletteCmd::class, $cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testCtrlSReturnsSourceSkillCmd(): void
    {
        $app = $this->createApp();

        [$nextApp, $cmd] = $this->handler->handle('ctrl+s', $app);

        $this->assertSame($app, $nextApp);
        $this->assertInstanceOf(SourceSkillCmd::class, $cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testCtrlPReturnsProviderSelectCmd(): void
    {
        $app = $this->createApp();

        [$nextApp, $cmd] = $this->handler->handle('ctrl+p', $app);

        $this->assertSame($app, $nextApp);
        $this->assertInstanceOf(ProviderSelectCmd::class, $cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testCtrlAReturnsAppWithAgentsPane(): void
    {
        $app = $this->createApp(Pane::Chat);

        [$nextApp, $cmd] = $this->handler->handle('ctrl+a', $app);

        $this->assertNotSame($app, $nextApp);
        $this->assertSame(Pane::Agents, $nextApp->pane);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testCtrlCommaReturnsAppWithSettingsPane(): void
    {
        $app = $this->createApp(Pane::Chat);

        [$nextApp, $cmd] = $this->handler->handle('ctrl+,', $app);

        $this->assertNotSame($app, $nextApp);
        $this->assertSame(Pane::Settings, $nextApp->pane);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testUnknownCtrlKeyReturnsAppWithNullCmd(): void
    {
        $app = $this->createApp();

        [$nextApp, $cmd] = $this->handler->handle('ctrl+?', $app);

        $this->assertSame($app, $nextApp);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testUnknownKeyReturnsAppWithNullCmd(): void
    {
        $app = $this->createApp();

        [$nextApp, $cmd] = $this->handler->handle('unknown-key', $app);

        $this->assertSame($app, $nextApp);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handle()
     */
    public function testArrowKeysReturnAppWithNullCmd(): void
    {
        $app = $this->createApp();

        foreach (['up', 'k', 'down', 'j', 'left', 'h', 'right', 'l'] as $key) {
            [$nextApp, $cmd] = $this->handler->handle($key, $app);
            $this->assertSame($app, $nextApp, "Arrow key '$key' should return same app");
            $this->assertNull($cmd, "Arrow key '$key' should return null cmd");
        }
    }

    // =========================================================================
    // Command Class Interface and Modifier Tests
    // =========================================================================

    /**
     * @see KeyCmd
     */
    public function testNewSessionCmdImplementsKeyCmd(): void
    {
        $this->assertInstanceOf(KeyCmd::class, new NewSessionCmd());
    }

    /**
     * @see KeyCmd
     */
    public function testCancelCmdImplementsKeyCmd(): void
    {
        $this->assertInstanceOf(KeyCmd::class, new CancelCmd());
    }

    /**
     * @see KeyCmd
     */
    public function testGroupInputCmdImplementsKeyCmd(): void
    {
        $this->assertInstanceOf(KeyCmd::class, new GroupInputCmd());
    }

    /**
     * @see KeyCmd
     */
    public function testCommandPaletteCmdImplementsKeyCmd(): void
    {
        $this->assertInstanceOf(KeyCmd::class, new CommandPaletteCmd());
    }

    /**
     * @see KeyCmd
     */
    public function testSourceSkillCmdImplementsKeyCmd(): void
    {
        $this->assertInstanceOf(KeyCmd::class, new SourceSkillCmd());
    }

    /**
     * @see KeyCmd
     */
    public function testProviderSelectCmdImplementsKeyCmd(): void
    {
        $this->assertInstanceOf(KeyCmd::class, new ProviderSelectCmd());
    }

    /**
     * Verifies NewSessionCmd is final and readonly.
     */
    public function testNewSessionCmdIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(NewSessionCmd::class);
        $this->assertTrue($reflection->isFinal(), 'NewSessionCmd must be final');
        $this->assertTrue($reflection->isReadOnly(), 'NewSessionCmd must be readonly');
    }

    /**
     * Verifies CancelCmd is final and readonly.
     */
    public function testCancelCmdIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(CancelCmd::class);
        $this->assertTrue($reflection->isFinal(), 'CancelCmd must be final');
        $this->assertTrue($reflection->isReadOnly(), 'CancelCmd must be readonly');
    }

    /**
     * Verifies GroupInputCmd is final and readonly.
     */
    public function testGroupInputCmdIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(GroupInputCmd::class);
        $this->assertTrue($reflection->isFinal(), 'GroupInputCmd must be final');
        $this->assertTrue($reflection->isReadOnly(), 'GroupInputCmd must be readonly');
    }

    /**
     * Verifies CommandPaletteCmd is final and readonly.
     */
    public function testCommandPaletteCmdIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(CommandPaletteCmd::class);
        $this->assertTrue($reflection->isFinal(), 'CommandPaletteCmd must be final');
        $this->assertTrue($reflection->isReadOnly(), 'CommandPaletteCmd must be readonly');
    }

    /**
     * Verifies SourceSkillCmd is final and readonly.
     */
    public function testSourceSkillCmdIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(SourceSkillCmd::class);
        $this->assertTrue($reflection->isFinal(), 'SourceSkillCmd must be final');
        $this->assertTrue($reflection->isReadOnly(), 'SourceSkillCmd must be readonly');
    }

    /**
     * Verifies ProviderSelectCmd is final and readonly.
     */
    public function testProviderSelectCmdIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(ProviderSelectCmd::class);
        $this->assertTrue($reflection->isFinal(), 'ProviderSelectCmd must be final');
        $this->assertTrue($reflection->isReadOnly(), 'ProviderSelectCmd must be readonly');
    }

    // =========================================================================
    // Immutability Tests
    // =========================================================================

    /**
     * Verifies that handle() returns a new App instance when pane changes.
     */
    public function testHandleReturnsNewAppInstanceWhenPaneChanges(): void
    {
        $app = $this->createApp(Pane::Chat);

        [$nextApp] = $this->handler->handle('tab', $app);

        $this->assertNotSame($app, $nextApp);
        $this->assertSame(Pane::Chat, $app->pane); // Original unchanged
    }

    /**
     * Verifies that handle() returns same App instance when only cmd is returned.
     */
    public function testHandleReturnsSameAppInstanceWhenOnlyCmdReturned(): void
    {
        $app = $this->createApp();

        [$nextApp] = $this->handler->handle('ctrl+n', $app);

        $this->assertSame($app, $nextApp);
    }

    // =========================================================================
    // Agent View Keyboard Handling Tests
    // =========================================================================

    private function createAgentViewApp(
        AgentViewMode $mode = AgentViewMode::List,
        int $selectedIndex = -1,
    ): App {
        return App::new($this->provider, 'gpt-4')
            ->withPane(Pane::Agents)
            ->withAgentViewMode($mode)
            ->withSelectedAgentIndex($selectedIndex);
    }

    /**
     * @see KeyboardHandler::handleAgentListNavigation()
     */
    public function testDownArrowSelectsFirstAgentInListMode(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, -1);

        [$nextApp, $cmd] = $this->handler->handle('down', $app);

        $this->assertSame(0, $nextApp->selectedAgentIndex);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListNavigation()
     */
    public function testJKeySelectsFirstAgentInListMode(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, -1);

        [$nextApp, $cmd] = $this->handler->handle('j', $app);

        $this->assertSame(0, $nextApp->selectedAgentIndex);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListNavigation()
     */
    public function testDownArrowNavigatesToNextAgent(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 0);

        [$nextApp, $cmd] = $this->handler->handle('down', $app);

        $this->assertSame(1, $nextApp->selectedAgentIndex);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListNavigation()
     */
    public function testJKeyNavigatesToNextAgent(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 1);

        [$nextApp, $cmd] = $this->handler->handle('j', $app);

        $this->assertSame(2, $nextApp->selectedAgentIndex);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListNavigation()
     */
    public function testUpArrowNavigatesToPreviousAgent(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 2);

        [$nextApp, $cmd] = $this->handler->handle('up', $app);

        $this->assertSame(1, $nextApp->selectedAgentIndex);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListNavigation()
     */
    public function testKKeyNavigatesToPreviousAgent(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 1);

        [$nextApp, $cmd] = $this->handler->handle('k', $app);

        $this->assertSame(0, $nextApp->selectedAgentIndex);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListNavigation()
     */
    public function testUpArrowAtIndexZeroDoesNothing(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 0);

        [$nextApp, $cmd] = $this->handler->handle('up', $app);

        $this->assertSame(0, $nextApp->selectedAgentIndex);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListNavigation()
     */
    public function testKKeyAtIndexZeroDoesNothing(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 0);

        [$nextApp, $cmd] = $this->handler->handle('k', $app);

        $this->assertSame(0, $nextApp->selectedAgentIndex);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListKey()
     */
    public function testEnterInListModeWithSelectionTransitionsToPeek(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 0);

        [$nextApp, $cmd] = $this->handler->handle('enter', $app);

        $this->assertSame(AgentViewMode::Peek, $nextApp->agentViewMode);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListKey()
     */
    public function testEnterInListModeWithoutSelectionDoesNothing(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, -1);

        [$nextApp, $cmd] = $this->handler->handle('enter', $app);

        $this->assertSame(AgentViewMode::List, $nextApp->agentViewMode);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentPeekKey()
     */
    public function testEnterInPeekModeTransitionsToAttach(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::Peek, 0);

        [$nextApp, $cmd] = $this->handler->handle('enter', $app);

        $this->assertSame(AgentViewMode::Attach, $nextApp->agentViewMode);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentAttachKey()
     */
    public function testEscapeInAttachModeReturnsToList(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::Attach, 0);

        [$nextApp, $cmd] = $this->handler->handle('escape', $app);

        $this->assertSame(AgentViewMode::List, $nextApp->agentViewMode);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentPeekKey()
     */
    public function testEscapeInPeekModeReturnsToList(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::Peek, 0);

        [$nextApp, $cmd] = $this->handler->handle('escape', $app);

        $this->assertSame(AgentViewMode::List, $nextApp->agentViewMode);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListKey()
     */
    public function testEscapeInListModeWithSelectionDeselects(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 2);

        [$nextApp, $cmd] = $this->handler->handle('escape', $app);

        $this->assertSame(-1, $nextApp->selectedAgentIndex);
        $this->assertSame(Pane::Agents, $nextApp->pane);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentListKey()
     */
    public function testEscapeInListModeWithoutSelectionReturnsToChat(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, -1);

        [$nextApp, $cmd] = $this->handler->handle('escape', $app);

        $this->assertSame(Pane::Chat, $nextApp->pane);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentViewKey()
     */
    public function testCKeyWithSelectionEmitsCancelAgentCmd(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 3);

        [$nextApp, $cmd] = $this->handler->handle('c', $app);

        $this->assertSame($app, $nextApp);
        $this->assertInstanceOf(CancelAgentCmd::class, $cmd);
        $this->assertSame(3, $cmd->agentIndex);
    }

    /**
     * @see KeyboardHandler::handleAgentViewKey()
     */
    public function testCKeyWithoutSelectionDoesNothing(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, -1);

        [$nextApp, $cmd] = $this->handler->handle('c', $app);

        $this->assertSame($app, $nextApp);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentViewKey()
     */
    public function testRKeyWithSelectionEmitsResumeAgentCmd(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 2);

        [$nextApp, $cmd] = $this->handler->handle('r', $app);

        $this->assertSame($app, $nextApp);
        $this->assertInstanceOf(ResumeAgentCmd::class, $cmd);
        $this->assertSame(2, $cmd->agentIndex);
    }

    /**
     * @see KeyboardHandler::handleAgentViewKey()
     */
    public function testRKeyWithoutSelectionDoesNothing(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, -1);

        [$nextApp, $cmd] = $this->handler->handle('r', $app);

        $this->assertSame($app, $nextApp);
        $this->assertNull($cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentViewKey()
     */
    public function testSKeyEmitsStopAllAgentsCmd(): void
    {
        // rv-a11y M3a: bare `s` is now the app's two-press pattern (mirrors the
        // per-agent hard-cancel arm in App::deliverAgentControl) — the first
        // press arms with a countdown status note, the second fires.
        $app = $this->createAgentViewApp(AgentViewMode::List, 0);

        [$armed, $firstCmd] = $this->handler->handle('s', $app);

        $this->assertNotSame($app, $armed, 'the arming press mutates the shell');
        $this->assertNull($firstCmd, 'the first bare "s" only arms');
        $this->assertNotNull($armed->agentsStopArmedAt);
        $this->assertStringContainsString('press "s" again', (string) $armed->status);

        [$fired, $cmd] = $this->handler->handle('s', $armed);

        $this->assertInstanceOf(StopAllAgentsCmd::class, $cmd);
        $this->assertNull($fired->agentsStopArmedAt, 'firing clears the arming');
    }

    public function testAnyOtherKeyDisarmsThePendingStopAll(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 0);
        [$armed] = $this->handler->handle('s', $app);
        $this->assertNotNull($armed->agentsStopArmedAt);

        [$disarmed, $cmd] = $this->handler->handle('j', $armed);
        $this->assertNull($disarmed->agentsStopArmedAt, 'another key takes the stop-all off the table');
        $this->assertNull($cmd);

        [$rearmed] = $this->handler->handle('s', $disarmed);
        $this->assertNotNull($rearmed->agentsStopArmedAt, 'after the disarm, "s" arms afresh instead of firing');
    }

    /**
     * @see KeyboardHandler::handleAgentViewKey()
     */
    public function testQKeyReturnsToChatPane(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::List, 0);

        [$nextApp, $cmd] = $this->handler->handle('q', $app);

        $this->assertSame(Pane::Chat, $nextApp->pane);
        $this->assertInstanceOf(QuitAgentViewCmd::class, $cmd);
    }

    /**
     * @see KeyboardHandler::handleAgentViewKey()
     */
    public function testQKeyResetsAgentViewStateInListMode(): void
    {
        // "q" is a global quick action only outside Attach mode.
        $app = $this->createAgentViewApp(AgentViewMode::List, 5);

        [$nextApp, $cmd] = $this->handler->handle('q', $app);

        $this->assertSame(Pane::Chat, $nextApp->pane);
        $this->assertSame(-1, $nextApp->selectedAgentIndex);
        $this->assertSame(AgentViewMode::List, $nextApp->agentViewMode);
        $this->assertInstanceOf(QuitAgentViewCmd::class, $cmd);
    }

    // =========================================================================
    // P5.S4 regression: Attach-mode key-leak fix. AgentViewMode::Attach's own
    // docblock says "all keyboard input goes to the selected agent" — these
    // prove c/r/s/q are no longer hijacked by the global quick actions when
    // the view is in Attach mode, unlike before this fix (see
    // KeyboardHandler::handleAgentViewKey()).
    // =========================================================================

    /**
     * @see KeyboardHandler::handleAgentAttachKey()
     */
    public function testCKeyInAttachModeIsNotHijackedByCancelAgentCmd(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::Attach, 3);

        [$nextApp, $cmd] = $this->handler->handle('c', $app);

        $this->assertSame($app, $nextApp);
        $this->assertNull($cmd);
        $this->assertSame(AgentViewMode::Attach, $nextApp->agentViewMode);
        $this->assertSame(3, $nextApp->selectedAgentIndex);
    }

    /**
     * @see KeyboardHandler::handleAgentAttachKey()
     */
    public function testRKeyInAttachModeIsNotHijackedByResumeAgentCmd(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::Attach, 2);

        [$nextApp, $cmd] = $this->handler->handle('r', $app);

        $this->assertSame($app, $nextApp);
        $this->assertNull($cmd);
        $this->assertSame(AgentViewMode::Attach, $nextApp->agentViewMode);
    }

    /**
     * @see KeyboardHandler::handleAgentAttachKey()
     */
    public function testSKeyInAttachModeIsNotHijackedByStopAllAgentsCmd(): void
    {
        $app = $this->createAgentViewApp(AgentViewMode::Attach, 0);

        [$nextApp, $cmd] = $this->handler->handle('s', $app);

        $this->assertSame($app, $nextApp);
        $this->assertNull($cmd);
        $this->assertSame(AgentViewMode::Attach, $nextApp->agentViewMode);
    }

    /**
     * @see KeyboardHandler::handleAgentAttachKey()
     */
    public function testQKeyInAttachModeIsNotHijackedByQuitAgentViewCmd(): void
    {
        // Before the P5.S4 fix, "q" pressed while attached would quit the
        // agent view entirely (Pane::Chat, selection cleared) instead of
        // being treated as input meant for the attached agent.
        $app = $this->createAgentViewApp(AgentViewMode::Attach, 5);

        [$nextApp, $cmd] = $this->handler->handle('q', $app);

        $this->assertSame($app, $nextApp);
        $this->assertNull($cmd);
        $this->assertSame(Pane::Agents, $nextApp->pane);
        $this->assertSame(AgentViewMode::Attach, $nextApp->agentViewMode);
        $this->assertSame(5, $nextApp->selectedAgentIndex);
    }

    /**
     * @see KeyboardHandler::handleAgentAttachKey()
     */
    public function testEscapeStillDetachesInAttachModeAfterFix(): void
    {
        // Escape remains the one key Attach mode intercepts for itself.
        $app = $this->createAgentViewApp(AgentViewMode::Attach, 1);

        [$nextApp, $cmd] = $this->handler->handle('escape', $app);

        $this->assertSame(AgentViewMode::List, $nextApp->agentViewMode);
        $this->assertNull($cmd);
    }

    // =========================================================================
    // Agent View Command Class Interface and Modifier Tests
    // =========================================================================

    /**
     * @see KeyCmd
     */
    public function testCancelAgentCmdImplementsKeyCmd(): void
    {
        $this->assertInstanceOf(KeyCmd::class, new CancelAgentCmd(0));
    }

    /**
     * @see KeyCmd
     */
    public function testResumeAgentCmdImplementsKeyCmd(): void
    {
        $this->assertInstanceOf(KeyCmd::class, new ResumeAgentCmd(0));
    }

    /**
     * @see KeyCmd
     */
    public function testStopAllAgentsCmdImplementsKeyCmd(): void
    {
        $this->assertInstanceOf(KeyCmd::class, new StopAllAgentsCmd());
    }

    /**
     * @see KeyCmd
     */
    public function testQuitAgentViewCmdImplementsKeyCmd(): void
    {
        $this->assertInstanceOf(KeyCmd::class, new QuitAgentViewCmd());
    }

    /**
     * Verifies CancelAgentCmd is final and readonly.
     */
    public function testCancelAgentCmdIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(CancelAgentCmd::class);
        $this->assertTrue($reflection->isFinal(), 'CancelAgentCmd must be final');
        $this->assertTrue($reflection->isReadOnly(), 'CancelAgentCmd must be readonly');
    }

    /**
     * Verifies ResumeAgentCmd is final and readonly.
     */
    public function testResumeAgentCmdIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(ResumeAgentCmd::class);
        $this->assertTrue($reflection->isFinal(), 'ResumeAgentCmd must be final');
        $this->assertTrue($reflection->isReadOnly(), 'ResumeAgentCmd must be readonly');
    }

    /**
     * Verifies StopAllAgentsCmd is final and readonly.
     */
    public function testStopAllAgentsCmdIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(StopAllAgentsCmd::class);
        $this->assertTrue($reflection->isFinal(), 'StopAllAgentsCmd must be final');
        $this->assertTrue($reflection->isReadOnly(), 'StopAllAgentsCmd must be readonly');
    }

    /**
     * Verifies QuitAgentViewCmd is final and readonly.
     */
    public function testQuitAgentViewCmdIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(QuitAgentViewCmd::class);
        $this->assertTrue($reflection->isFinal(), 'QuitAgentViewCmd must be final');
        $this->assertTrue($reflection->isReadOnly(), 'QuitAgentViewCmd must be readonly');
    }

    // =========================================================================
    // KeyboardHandler::handleKeyMsg() -- the KeyMsg bridge (
    // section 5 E7, merge branch). Claimed keys are the shell's; unclaimed
    // keys return null so App::update() can fall through to Chat.
    // =========================================================================

    /**
     * @see KeyboardHandler::handleKeyMsg()
     */
    public function testPlainTabIsClaimedAndCyclesPanes(): void
    {
        $handled = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Tab), $this->createApp(Pane::Chat));

        $this->assertNotNull($handled);
        $this->assertSame(Pane::Files, $handled[0]->pane);
        $this->assertNull($handled[1]);
    }

    /**
     * Ctrl+Tab / Ctrl+Shift+Tab are Chat's session cycling (section 5 E2).
     * Claiming them for the pane cycler would make the binding unreachable
     * the moment the shell hosts the chat.
     *
     * @see KeyboardHandler::handleKeyMsg()
     */
    public function testCtrlTabIsLeftToChat(): void
    {
        $app = $this->createApp(Pane::Chat);

        $this->assertNull($this->handler->handleKeyMsg(new KeyMsg(KeyType::Tab, ctrl: true), $app));
        $this->assertNull(
            $this->handler->handleKeyMsg(new KeyMsg(KeyType::Tab, ctrl: true, shift: true), $app),
        );
    }

    /**
     * The regression this whole bridge exists to prevent: before it, the
     * only entry point answered EVERY key with [App, null], so a typed
     * letter looked handled and never reached the chat input.
     *
     * @see KeyboardHandler::handleKeyMsg()
     */
    public function testTypedTextIsNeverClaimedInTheChatPane(): void
    {
        $app = $this->createApp(Pane::Chat);

        foreach (['c', 'r', 's', 'q', 'h', 'j', 'k', 'l', 'o'] as $rune) {
            $this->assertNull(
                $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, $rune), $app),
                "typing '{$rune}' in the chat pane must fall through to Chat",
            );
        }

        $this->assertNull($this->handler->handleKeyMsg(new KeyMsg(KeyType::Enter), $app));
        $this->assertNull($this->handler->handleKeyMsg(new KeyMsg(KeyType::Up), $app));
        $this->assertNull($this->handler->handleKeyMsg(new KeyMsg(KeyType::Backspace), $app));
    }

    /**
     * C-SEC-5.d: with the launch trust dialog open the modal state swallows
     * the keys the chat would otherwise own — the claim layer must agree with
     * `App::handleKey()`, which already routes every non-yielding key to the
     * dialog first, so a key `claims()` handed to Chat would deliver it twice.
     * Run against the same runes the negative control above pins unclaimed.
     */
    public function testLaunchTrustDialogSwallowsKeysThatWouldReachChat(): void
    {
        $app = $this->createApp(Pane::Chat)
            ->withTrustDialog(TrustDialog::new('/ld-claim-probe-root', [TrustTarget::Hooks]));

        foreach (['c', 'r', 'y', 'z'] as $rune) {
            $this->assertNotNull(
                $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, $rune), $app),
                "with the trust dialog open, '{$rune}' must not fall through to Chat",
            );
        }

        // The negative leg of the same law: without the dialog, `z` is the
        // chat's again (the exact shape testTypedTextIsNeverClaimed pins).
        $this->assertNull(
            $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, 'z'), $this->createApp(Pane::Chat)),
            'the claim flip must be the dialog, not a widening for plain chat',
        );
    }

    /**
     * @see KeyboardHandler::handleKeyMsg()
     */
    public function testChatOwnedCtrlChordsAreNeverClaimed(): void
    {
        $app = $this->createApp(Pane::Chat);

        // p = palette, o = expand tool output, a = /agents, r = session picker,
        // w = word delete, c = quit. The set is derived —
        // see KeyBindingRegistry::chatCtrlRunes().
        foreach (['p', 'o', 'a', 'r', 'w', 'c'] as $rune) {
            $this->assertNull(
                $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, $rune, ctrl: true), $app),
                "ctrl+{$rune} belongs to Chat",
            );
        }

        // Most terminals deliver Ctrl+C as a bare \x03 rune with no flag.
        $this->assertNull($this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, "\x03"), $app));
    }

    /**
     * Even inside the agent view, where the shell otherwise owns the
     * keyboard, the content model keeps its own chords.
     *
     * @see KeyboardHandler::handleKeyMsg()
     */
    public function testChatOwnedChordsSurviveTheAgentsPane(): void
    {
        $app = $this->createApp(Pane::Agents);

        $this->assertNull($this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, 'p', ctrl: true), $app));
        $this->assertNull($this->handler->handleKeyMsg(new KeyMsg(KeyType::Tab, ctrl: true), $app));
    }

    /**
     * The one declared exception to "content wins outright"
     * ({@see KeyBindingRegistry::chatCtrlRunesYieldedToShell()}): Ctrl+R opens
     * a picker Chat paints and drives with up/down/enter, all of which the
     * shell's own keyboard-owning views take — so from those three states the
     * shell keeps the chord and answers it with a no-op instead of letting a
     * modal open where it can be neither seen nor moved.
     *
     * @see KeyboardHandler::shellOwnsKeyboard()
     */
    public function testTheSessionPickerChordIsKeptByTheShellsOwnKeyboardOwningViews(): void
    {
        $skill = $this->skill('alpha');
        $states = [
            'the agent view' => $this->createApp(Pane::Agents),
            'an open skill picker' => $this->createApp(Pane::Skills)->withSkillPickerOptions([$skill, $skill]),
        ];

        foreach ($states as $where => $app) {
            $handled = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, 'r', ctrl: true), $app);
            $this->assertNotNull($handled, "Ctrl+R must not reach Chat from {$where}");
            $this->assertNull($handled[1], "and must stay a no-op in {$where}");
            $this->assertSame($app->pane, $handled[0]->pane, "and must not move the pane in {$where}");
        }

        // Same again with the F10 menu open, from the chat pane: the menu bar
        // claims every key while it is up and has no ctrl+r arm of its own.
        MenuBar::openMenu(1);
        $withMenu = $this->handler->handleKeyMsg(
            new KeyMsg(KeyType::Char, 'r', ctrl: true),
            $this->createApp(Pane::Chat),
        );
        $this->assertNotNull($withMenu, 'Ctrl+R must not reach Chat with the menu open');
        $this->assertNull($withMenu[1]);
    }

    /**
     * And nowhere else. An ordinary pane — including Skills with no picker
     * open — still hands Ctrl+R to Chat, which is where the session picker
     * lives.
     */
    public function testTheSessionPickerChordReachesChatFromEveryOrdinaryPane(): void
    {
        foreach ([Pane::Chat, Pane::Files, Pane::Tools, Pane::Skills, Pane::Settings] as $pane) {
            $this->assertNull(
                $this->handler->handleKeyMsg(
                    new KeyMsg(KeyType::Char, 'r', ctrl: true),
                    $this->createApp($pane),
                ),
                "Ctrl+R must fall through to Chat in {$pane->name}",
            );
        }
    }

    /**
     * TWO of the three states {@see KeyboardHandler::shellOwnsKeyboard()} names,
     * built fresh so a caller cannot leak one state's static menu into another.
     *
     * The third — an open F10 menu — is not here because it is not a property of
     * an `App` at all: it lives in `MenuBar`'s process-global menu, so it cannot
     * be handed over as a value and every caller sets it up (and tears it down)
     * itself. {@see keyboardOwningSubStates()} is the list that covers all three,
     * as closures, for exactly that reason.
     *
     * @return array<string, App>
     */
    private function keyboardOwningStates(): array
    {
        $skill = $this->skill('alpha');

        return [
            'the agent view' => $this->createApp(Pane::Agents),
            'an open skill picker' => $this->createApp(Pane::Skills)
                ->withSkillPickerOptions([$skill, $skill]),
        ];
    }

    /**
     * All three {@see KeyboardHandler::shellOwnsKeyboard()} states — including
     * the F10 menu, which {@see keyboardOwningStates()} cannot carry — swept
     * across the sub-states a user actually reaches inside them rather than at
     * one fixture value each.
     *
     * One fixture per state is not "all three states". `createApp(Pane::Agents)`
     * leaves `selectedAgentIndex = -1` and `agentViewMode = List`, and a
     * selected dashboard row is the NORMAL state after one `Down` — measured, a
     * `ctrl+r` arm guarded on `selectedAgentIndex >= 0` is invisible to a sweep
     * that only ever visits the unselected List state. Same for the skill
     * picker's highlight and the menu's row cursor: each is process-global or
     * per-App sub-state a real session moves before pressing anything else.
     *
     * Every sub-state is reached by DRIVING the real handler (one `Down`)
     * rather than by assembling an App, so it is a state the shell can actually
     * be in. Each entry is a closure because two of them also have to set up
     * `MenuBar`'s process-global menu state, which must not leak between
     * entries — and because a closure can be re-run: a caller that presses more
     * than one key must rebuild between presses, since the two menu entries are
     * DESTROYED by any press the menu answers with a close (`q`, `escape`).
     *
     * Domain, stated so the next reader knows what the sweep does and does not
     * cover: 8 states — the agent view in List (with and without a selection),
     * Peek and Attach mode; the skill picker on its first row and with the
     * highlight moved; the F10 menu on its first row and with the row cursor
     * moved. `AgentViewMode` is covered exhaustively (3 of 3 cases); the
     * selection index is covered at -1 and 0, not at every index.
     *
     * @return array<string, \Closure(): App>
     */
    private function keyboardOwningSubStates(): array
    {
        $skill = $this->skill('alpha');
        $agents = fn(): App => $this->createApp(Pane::Agents);
        $picker = fn(): App => $this->createApp(Pane::Skills)->withSkillPickerOptions([$skill, $skill]);

        return [
            'the agent view with nothing selected' => $agents,
            'the agent view with a selected row' => function () use ($agents): App {
                [$moved] = $this->handler->handle('down', $agents());
                $this->assertSame(0, $moved->selectedAgentIndex, 'fixture: one Down selects the first row');

                return $moved;
            },
            'the agent view peeking at a selection' => function () use ($agents): App {
                [$moved] = $this->handler->handle('down', $agents());
                [$peeking] = $this->handler->handle('enter', $moved);
                $this->assertSame(AgentViewMode::Peek, $peeking->agentViewMode, 'fixture: Enter peeks');

                return $peeking;
            },
            'the agent view attached to an agent' => function () use ($agents): App {
                [$moved] = $this->handler->handle('down', $agents());
                [$peeking] = $this->handler->handle('enter', $moved);
                [$attached] = $this->handler->handle('enter', $peeking);
                $this->assertSame(AgentViewMode::Attach, $attached->agentViewMode, 'fixture: Enter attaches');

                return $attached;
            },
            'an open skill picker on its first row' => $picker,
            'an open skill picker with the highlight moved' => function () use ($picker): App {
                [$moved] = $this->handler->handle('down', $picker());
                $this->assertSame(1, $moved->skillPickerIndex, 'fixture: one Down moves the highlight');

                return $moved;
            },
            'an open F10 menu on its first row' => function (): App {
                MenuBar::openMenu(1);

                return $this->createApp(Pane::Chat);
            },
            'an open F10 menu with the row cursor moved' => function (): App {
                MenuBar::openMenu(1);
                $app = $this->createApp(Pane::Chat);
                [$app] = $this->handler->handle('down', $app);
                $this->assertGreaterThan(0, MenuBar::getActiveItem(), 'fixture: one Down moves the row cursor');

                return $app;
            },
        ];
    }

    /**
     * Every process-global static in the pane-shell subsystem (`src/Tui/` and
     * `src/Commands/`), as a value comparable with `assertSame`.
     *
     * DISCOVERED rather than listed, so a static added to any class in the
     * subsystem is swept the day it is added instead of the day someone
     * remembers to extend a list. Objects compare by identity, which is what a
     * "was anything reassigned?" check wants.
     *
     * What it finds today, and the sweep behind that number: 7 statics —
     * `MenuBar::$cursor`/`$effective`, `Tui\Renderer::$chromeScanner`/
     * `$terminalSize`, `TerminalBackground::$observed`, and
     * `KeyBindingRegistry::$ctrlRuneMemo`/`$yieldedRuneMemo`. Cross-checked
     * against what the handler can actually write: its only mutating static
     * collaborators are `MenuBar::openMenu()`/`activateMenu()`/`closeMenu()`/
     * `handleKey()`, all four of which write only MenuBar's two — and
     * `KeyboardHandler` holds no instance state, touches no superglobal, and
     * writes no file or env var (`grep` for `$GLOBALS`, `static $`,
     * `file_put_contents`, `putenv`, `session_`: none). So for this subsystem
     * the three channels really are all of them.
     *
     * This is the third channel through which a keypress can have an effect. A
     * returned `[$app identical, null cmd]` covers the other two and misses this
     * one entirely: `handleKeyMsg()` itself returns `[$app, null]` immediately
     * AFTER calling `MenuBar::openMenu()` on the F10 path, so "unchanged App
     * plus null command" is demonstrably compatible with a visible effect inside
     * this very class.
     *
     * @return array<string, mixed>
     */
    private static function shellSubsystemStatics(): array
    {
        $src = \dirname(__DIR__, 2) . '/src/';
        $snapshot = [];

        foreach (['Tui', 'Commands'] as $dir) {
            /** @var iterable<\SplFileInfo> $files */
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($src . $dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            );
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $class = 'SugarCraft\\Code\\' . str_replace(
                    '/',
                    '\\',
                    substr($file->getPathname(), \strlen($src), -4),
                );
                if (!class_exists($class)) {
                    continue;
                }
                foreach ((new ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                    // Inherited statics would otherwise be snapshotted once per
                    // subclass under a different key.
                    if ($property->getDeclaringClass()->getName() !== $class) {
                        continue;
                    }
                    $snapshot[$class . '::$' . $property->getName()] = $property->getValue();
                }
            }
        }

        ksort($snapshot);

        return $snapshot;
    }

    /**
     * The rebind polity's runes (TUI-2's Ctrl+G): yielded to the shell while a
     * keyboard-owning view is up, answered there NOT with a no-op but with the
     * live shell feature the registry paragraph names. The claim the two
     * polities share is only this: the chord stays with the shell in those
     * states — it must never reach `Chat` from underneath a view that could
     * neither paint nor drive its overlay. What the shell then DOES with it is
     * `GroupInputCmd`, pinned by `KeyBindingDriftTest`'s shell.group-input
     * observation and by {@see testEveryYieldedRebindChordStaysWithTheShell()}.
     */
    private const YIELDED_REBIND_RUNES = ['g'];

    /**
     * The other half of the dual-claim yield criterion (TUI-2, see
     * {@see KeyBindingRegistry::chatCtrlRunesYieldedToShell()}): every rune of
     * the rebind polity is still CLAIMED by the shell in all eight
     * keyboard-owning sub-states — the chord does not fall through to the
     * buried overlay — and in the agent view the claim answers the
     * `shell.group-input` row's command, the declared rebind. The F10-menu
     * sub-states and the ATTACHED agent view assert the claim alone: the menu
     * routes its own keys first, and attached input belongs to the run's
     * terminal — which answer is theirs to give, not this chord's.
     */
    public function testEveryYieldedRebindChordStaysWithTheShell(): void
    {
        $yielded = KeyBindingRegistry::chatCtrlRunesYieldedToShell();
        foreach (self::YIELDED_REBIND_RUNES as $rune) {
            $this->assertContains($rune, $yielded, "a rebind-polity rune must be in the derived yielded set");
        }

        foreach (self::YIELDED_REBIND_RUNES as $rune) {
            foreach ($this->keyboardOwningSubStates() as $where => $build) {
                $this->resetMenuBarState();
                $app = $build();
                $handled = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, $rune, ctrl: true), $app);

                $this->assertNotNull($handled, "ctrl+{$rune} must not reach Chat from {$where}");
                // The Broadcast answer is asserted where the shell answers
                // ctrl+G from its own state: the two agent-view browsing modes
                // and the skill picker. The two F10-menu states route every
                // key through the menu first (which row answers is the menu's
                // contract), and ATTACHED input belongs to the run's terminal
                // — forwarding it verbatim is the attach view's whole point.
                $answersFromItsOwnState = !str_starts_with($where, 'an open F10 menu')
                    && $where !== 'the agent view attached to an agent';
                if ($answersFromItsOwnState) {
                    $this->assertInstanceOf(
                        \SugarCraft\Code\Tui\Commands\GroupInputCmd::class,
                        $handled[1],
                        "ctrl+{$rune} must answer {$where} with the Broadcast command the rebind declares",
                    );
                }
            }
        }

        $this->resetMenuBarState();
    }

    /**
     * Condition 2 of the yield criterion
     * ({@see KeyBindingRegistry::chatCtrlRunesYieldedToShell()}), as a property
     * of the derived set rather than a sentence about `Ctrl+R`: a chord the
     * shell takes back must be one the shell answers with NOTHING.
     *
     * This is the test that makes the criterion enforceable. Add `p` to the
     * yielded set and it fails, because the shell answers `ctrl+p` with
     * `ProviderSelectCmd` — measured, {@see App::consumeShellCmd()} runs that
     * as `/model` — so yielding it would REBIND the chord in exactly the states
     * where an overlay cannot be seen, rather than swallow it.
     *
     * "Nothing happens" is checked across all THREE channels this subsystem has,
     * not the two a returned tuple shows:
     *
     * 1. the returned `App` is the SAME instance (identity, so a new-but-equal
     *    App fails too);
     * 2. the returned command is null;
     * 3. no process-global static in `src/Tui/`/`src/Commands/` moved —
     *    {@see shellSubsystemStatics()}.
     *
     * Channel 3 is not hypothetical and not a second copy of channel 1.
     * `handleKeyMsg()` returns `[$app, null]` immediately after calling
     * `MenuBar::openMenu()` on its F10 path, so this class already contains a
     * key with an unchanged App, a null command, and a menu bar that visibly
     * pops open. `MenuBar::$cursor` and `$effective` are the two statics
     * the shell routes real effects through today; the sweep is by discovery
     * rather than by name so the next one is covered before it is written.
     *
     * The derived-set memos are warmed BEFORE the snapshot on purpose: filling
     * a pure-function cache is a legitimate effect of a process's first press
     * and is not what "nothing happens" is about — see
     * {@see KeyBindingRegistry::$ctrlRuneMemo}.
     *
     * Domain: every rune in the derived yielded set × the 8 sub-states of
     * {@see keyboardOwningSubStates()}.
     */
    public function testEveryYieldedChordIsAnsweredByANoOp(): void
    {
        $yielded = array_values(array_diff(
            KeyBindingRegistry::chatCtrlRunesYieldedToShell(),
            self::YIELDED_REBIND_RUNES,
        ));
        $this->assertNotSame([], $yielded, 'fixture: the criterion has at least one row to check');

        foreach ($yielded as $rune) {
            foreach ($this->keyboardOwningSubStates() as $where => $build) {
                $this->resetMenuBarState();
                $app = $build();

                KeyBindingRegistry::chatCtrlRunes();
                KeyBindingRegistry::shellCtrlRunes();
                KeyBindingRegistry::chatCtrlRunesYieldedToShell();
                $before = self::shellSubsystemStatics();
                $this->assertArrayHasKey(
                    MenuBar::class . '::$cursor',
                    $before,
                    'fixture: the static sweep must find the statics the shell routes effects through',
                );
                $this->assertArrayHasKey(MenuBar::class . '::$effective', $before, 'fixture');

                $handled = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, $rune, ctrl: true), $app);

                $this->assertNotNull($handled, "ctrl+{$rune} must not reach Chat from {$where}");
                $this->assertNull(
                    $handled[1],
                    "the shell answers ctrl+{$rune} with a command in {$where}, so yielding the chord "
                    . 'rebinds it instead of swallowing it — that fails condition 2 of the yield criterion',
                );
                $this->assertSame($app, $handled[0], "and must leave the shell untouched in {$where}");
                $this->assertSame(
                    $before,
                    self::shellSubsystemStatics(),
                    "ctrl+{$rune} moved process-global shell state in {$where}, so taking the chord back "
                    . 'there means "something else happens" rather than "nothing happens" — that fails '
                    . 'condition 2 of the yield criterion just as surely as returning a command would',
                );
            }
        }

        $this->resetMenuBarState();
    }

    /**
     * The derivation accounting in {@see KeyBindingRegistry::$ctrlRuneMemo}'s
     * docblock, re-measured — because the version this replaced was counted off
     * the call sites and was wrong in both directions.
     *
     * Instrument: both memos cleared, ONE `handleKeyMsg()` call, the filled memo
     * slots counted ({@see ResetsDerivedRuneSets::derivedRuneSetCount()}). A
     * slot is filled exactly once per derivation and nothing else fills one.
     *
     * Domain, in three parts:
     *
     * 1. the 8 table rows below, one cold press each;
     * 2. an exhaustive sweep of 2 menu states × 13 panes × 95 printable runes ×
     *    Ctrl on/off = 4560 cold presses, with the panes at their DEFAULT
     *    (P-TABS.g: 11 panes x 95 x 2 x 2 = the 4180 this file asserted, and
     *    this line claimed 3800 before that — the product was stale against
     *    its own panes figure; restated true for the twelfth case.)
     *    sub-state (no skill-picker options, no agent selection);
     * 3. the same rune × Ctrl sweep across the 8 keyboard-owning sub-states of
     *    {@see keyboardOwningSubStates()} = 1520 more cold presses.
     *
     * Part 3 exists because the sentence that used to stand in its place was
     * false. It said the sub-states do not affect which rune SETS are read, only
     * which branch reads them — but opening the skill picker in `Pane::Skills`
     * flips {@see KeyboardHandler::shellOwnsKeyboard()}, and that predicate IS
     * the switch selecting which sets derive: measured, `ctrl+r` in
     * `Pane::Skills` goes from `{Chat}` to `{Chat, YIELDED}` when the picker
     * opens, and `ctrl+x` goes from `{Chat, Panes & windows}` to `{Chat}`. The
     * ceiling of two and its structural argument survive that (the shell set and
     * the yielded set are read on complementary keypresses, so no state can
     * reach three), which is why the conclusion did not move — but the domain
     * did, and it is swept now rather than argued away.
     *
     * Non-`Char` key types are covered only by the `Enter` row.
     *
     * Both histograms are corpus-specific in a way worth being explicit about:
     * they count how many presses land on a rune THIS registry declares, so
     * adding a `Ctrl+<rune>` row anywhere moves them. It is the ceiling, not the
     * distribution, that is a property of the routing rule.
     */
    public function testTheHotPathNeverDerivesMoreThanTwoRuneSets(): void
    {
        $ordinary = $this->createApp(Pane::Chat);
        $agents = $this->createApp(Pane::Agents);

        $rows = [
            ['an ordinary letter', new KeyMsg(KeyType::Char, 'a'), $ordinary, 0],
            ['Enter', new KeyMsg(KeyType::Enter), $ordinary, 0],
            ['ctrl+r in an ordinary pane', new KeyMsg(KeyType::Char, 'r', ctrl: true), $ordinary, 1],
            ['ctrl+n in the agent view', new KeyMsg(KeyType::Char, 'n', ctrl: true), $agents, 1],
            ['ctrl+n in an ordinary pane', new KeyMsg(KeyType::Char, 'n', ctrl: true), $ordinary, 2],
            ['ctrl+z in an ordinary pane', new KeyMsg(KeyType::Char, 'z', ctrl: true), $ordinary, 2],
            ['ctrl+r in the agent view', new KeyMsg(KeyType::Char, 'r', ctrl: true), $agents, 2],
            ['ctrl+w in the agent view', new KeyMsg(KeyType::Char, 'w', ctrl: true), $agents, 2],
        ];

        foreach ($rows as [$what, $msg, $app, $expected]) {
            $this->resetDerivedRuneSets();
            $this->handler->handleKeyMsg($msg, $app);
            $this->assertSame(
                $expected,
                $this->derivedRuneSetCount(),
                "{$what} must derive exactly {$expected} rune set(s) — update the table in "
                . 'KeyBindingRegistry::$ctrlRuneMemo if this changes',
            );
        }

        // Ordinary typing costs nothing, which the call-site count overstated.
        $this->resetDerivedRuneSets();
        foreach (['h', 'e', 'l', 'l', 'o'] as $rune) {
            $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, $rune), $ordinary);
        }
        $this->assertSame(0, $this->derivedRuneSetCount(), 'typing a word must derive nothing at all');

        // And two is a ceiling, not a high-water mark: the shell set is read
        // only when shellOwnsKeyboard() is false and the yielded set only when
        // it is true, so the third derivation is unreachable by construction.
        $printable = [];
        for ($c = 32; $c < 127; $c++) {
            $printable[] = chr($c);
        }
        $this->assertCount(95, $printable, 'fixture: the sweep width the docblock states');
        $this->assertCount(13, Pane::cases(), 'fixture: the pane count the docblock states');

        $presses = 0;
        $histogram = [0 => 0, 1 => 0, 2 => 0];
        foreach ([0, 1] as $menu) {
            foreach (Pane::cases() as $pane) {
                $app = $this->createApp($pane);
                foreach ($printable as $rune) {
                    foreach ([false, true] as $ctrl) {
                        $this->resetMenuBarState();
                        if ($menu > 0) {
                            MenuBar::openMenu($menu);
                        }
                        $this->resetDerivedRuneSets();
                        $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, $rune, ctrl: $ctrl), $app);
                        $derived = $this->derivedRuneSetCount();
                        $this->assertLessThanOrEqual(
                            2,
                            $derived,
                            "ctrl={$ctrl} rune '{$rune}' in {$pane->name} (menu {$menu}) derived {$derived} "
                            . 'rune sets — the ceiling of two is what the memo docblock rests on',
                        );
                        $histogram[$derived]++;
                        $presses++;
                    }
                }
            }
        }

        $this->resetMenuBarState();
        $this->assertSame(4940, $presses, '2 menu states x 13 panes x 95 runes x ctrl on/off');
        $this->assertSame(
            [0 => 2470, 1 => 1306, 2 => 1164],
            $histogram,
            'the distribution the memo docblock states, over the sweep it names',
        );

        // Part 3: the same rune sweep inside the sub-states, because
        // shellOwnsKeyboard() is exactly the predicate that decides WHICH set
        // derives, and a pane at its default sub-state only has it true for
        // Pane::Agents.
        //
        // The sub-state is rebuilt for EVERY press, not once per state: two of
        // the eight live in MenuBar's process-global menu, and a swept rune of
        // 'q' or 'escape' closes that menu — measured, building once let the
        // first such rune turn the remaining presses into ordinary-pane presses
        // and pulled shellCtrlRunes() into the histogram, which is exactly the
        // leak the 3800-press sweep above resets per press to avoid.
        $subStates = $this->keyboardOwningSubStates();
        $this->assertCount(8, $subStates, 'fixture: the sub-state count the docblock states');

        $subPresses = 0;
        $subHistogram = [0 => 0, 1 => 0, 2 => 0];
        foreach ($subStates as $where => $build) {
            foreach ($printable as $rune) {
                foreach ([false, true] as $ctrl) {
                    $this->resetMenuBarState();
                    $app = $build();
                    $this->resetDerivedRuneSets();
                    $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, $rune, ctrl: $ctrl), $app);
                    $derived = $this->derivedRuneSetCount();
                    $this->assertLessThanOrEqual(
                        2,
                        $derived,
                        "ctrl={$ctrl} rune '{$rune}' in {$where} derived {$derived} rune sets — the "
                        . 'ceiling of two is what the memo docblock rests on, in the sub-states too',
                    );
                    $subHistogram[$derived]++;
                    $subPresses++;
                }
            }
        }

        $this->resetMenuBarState();
        $this->assertSame(1520, $subPresses, '8 keyboard-owning sub-states x 95 runes x ctrl on/off');
        $this->assertSame(
            [0 => 760, 1 => 664, 2 => 96],
            $subHistogram,
            'the sub-state distribution: nothing for ordinary typing, one set for a Ctrl chord this '
            . 'registry does not give Chat, two when it does and the yielded set has to be consulted',
        );
    }

    /**
     * Exactly which keys escape the shell in `Pane::Agents`, swept rather than
     * reasoned about — the figure `Renderer::$keyHelpMaxOffset`'s docblock rests
     * on when it argues that its process-global ceiling cannot go stale there.
     * That pane paints a bespoke frame (`Tui\Renderer::renderAgentDashboard()`)
     * which never enters `Crush\Renderer::renderView()`'s overlay chain, so the
     * ceiling is not cleared; what makes it harmless is that nothing reachable
     * in the pane calls `Chat::withKeyHelp()`.
     *
     * `shellOwnsKeyboard()` being true is NOT "the shell claims every key":
     * `claims()` consults `chatOwns()` FIRST, so Chat's own chords still escape.
     * A first draft of the renderer comment said three did; swept, it was six,
     * and seven once `Ctrl+V` (audit 15b-15) joined Chat's own chords — eight since the
     * rv-a11y `Ctrl+L` repaint row (crush-review-1014) claimed its rune, and
     * nine since the v2:a11y-F1 `Ctrl+F` row-cursor row (fix1021), ten since
     * the `Ctrl+B` foreground detach (`chat.detach-agents`), which the App
     * answers before Chat sees it. And
     * `KeyboardHandler::shellOwnsKeyboard()`'s own docblock said "every key" for a
     * round after this test contradicted it — the same claim in two places, only
     * one of them corrected — which is why the last loop below asserts the LINK
     * that docblock's argument needs rather than leaving it to prose.
     *
     * Domain: 95 printable runes x Ctrl on/off, plus the nine named keys this
     * app binds x Ctrl on/off. What the ten do — dispatch `/agents`, ask the
     * turn's foreground sub-agents to move to the background, quit,
     * toggle a tool's output, move the row cursor, open the palette, attach
     * the clipboard image,
     * delete a word, cycle sessions, clear-and-repaint the frame —
     * is why none of them can consume a stale ceiling; the two routes that COULD
     * (`?`, and `Enter` reaching `submit()`'s `/keys` arm) are both claimed here.
     */
    public function testOnlyChatsOwnChordsEscapeTheShellInTheAgentPane(): void
    {
        $claims = new \ReflectionMethod(KeyboardHandler::class, 'claims');
        $agents = $this->createApp(Pane::Agents);

        $printable = [];
        for ($c = 32; $c < 127; $c++) {
            $printable[] = chr($c);
        }
        $this->assertCount(95, $printable, 'fixture: the sweep width the docblock states');

        $named = [
            KeyType::Tab, KeyType::Up, KeyType::Down, KeyType::Enter, KeyType::Escape,
            KeyType::Backspace, KeyType::PageUp, KeyType::PageDown, KeyType::F10,
        ];

        $escaped = [];
        foreach ($printable as $rune) {
            foreach ([false, true] as $ctrl) {
                if (!$claims->invoke($this->handler, new KeyMsg(KeyType::Char, $rune, ctrl: $ctrl), $agents)) {
                    $escaped[] = ($ctrl ? 'Ctrl+' : '') . $rune;
                }
            }
        }
        foreach ($named as $type) {
            foreach ([false, true] as $ctrl) {
                if (!$claims->invoke($this->handler, new KeyMsg($type, '', ctrl: $ctrl), $agents)) {
                    $escaped[] = ($ctrl ? 'Ctrl+' : '') . $type->name;
                }
            }
        }

        $this->assertSame(
            ['Ctrl+a', 'Ctrl+b', 'Ctrl+c', 'Ctrl+f', 'Ctrl+j', 'Ctrl+l', 'Ctrl+o', 'Ctrl+p', 'Ctrl+v', 'Ctrl+w', 'Ctrl+Tab'],
            $escaped,
            'these eleven reach Chat in Pane::Agents and no others — none of them calls withKeyHelp(), '
            . 'which is what keeps that pane from consuming a stale overflow ceiling',
        );

        // And the two routes that WOULD reach withKeyHelp() are both claimed, so
        // the reference cannot be opened from this pane at all.
        foreach ([new KeyMsg(KeyType::Char, '?'), new KeyMsg(KeyType::Enter)] as $blocked) {
            $this->assertTrue(
                $claims->invoke($this->handler, $blocked, $agents),
                'the shell must claim both routes to the keybinding reference in Pane::Agents',
            );
        }

        // The link `KeyboardHandler::shellOwnsKeyboard()`'s argument rests on: every
        // rune the registry YIELDS to the shell is claimed here, so rule 2 — not the
        // `chatOwns()` conjunct — is what decides those, and the conjunct really
        // cannot change the outcome inside this state. If rule 2 ever narrowed to
        // only its own keys, a yielded rune would escape to a Chat that no longer
        // wants it and `Ctrl+R` would go dead in every ordinary pane.
        //
        // Named as a restatement, not as extra coverage: the exact-list assertion
        // above already reds under that mutation (measured — narrowing rule 2 puts
        // `Ctrl+r` in `$escaped`). What this adds is the REASON attached to the
        // failure, in the file the source docblock points at.
        foreach (KeyBindingRegistry::chatCtrlRunesYieldedToShell() as $rune) {
            $this->assertTrue(
                $claims->invoke($this->handler, new KeyMsg(KeyType::Char, $rune, ctrl: true), $agents),
                "ctrl+{$rune} is yielded to the shell, so rule 2 must be the rule that claims it here",
            );
        }
    }

    /**
     * The `shellOwnsKeyboard($app)` conjunct inside `chatOwns()`, pinned at the
     * predicate because routing cannot see it: inside those three states rule 2
     * claims every key `chatOwns()` has not already taken — see
     * {@see testOnlyChatsOwnChordsEscapeTheShellInTheAgentPane()} for the nine
     * that it has — and
     * `KeyBindingRegistryTest::testTheTwoClaimSetsAreDisjoint()` keeps a
     * yielded rune out of the shell's own set — `Ctrl+G` is the one declared
     * live overlap the roster pins, `Ctrl+R` is not in it — so a mutation that
     * yields `Ctrl+R` unconditionally produces byte-identical routing.
     *
     * It is defence in depth against rule 2 narrowing — see
     * {@see KeyboardHandler::shellOwnsKeyboard()} — and a guard nothing can
     * detect is a guard that gets "simplified" away, so this reads it directly.
     */
    public function testChatOwnsYieldsTheChordOnlyWhileTheShellOwnsTheKeyboard(): void
    {
        $chatOwns = new \ReflectionMethod(KeyboardHandler::class, 'chatOwns');

        foreach (KeyBindingRegistry::chatCtrlRunesYieldedToShell() as $rune) {
            $msg = new KeyMsg(KeyType::Char, $rune, ctrl: true);

            foreach ([Pane::Chat, Pane::Files, Pane::Tools, Pane::Skills, Pane::Settings] as $pane) {
                $this->assertTrue(
                    $chatOwns->invoke(null, $msg, $this->createApp($pane)),
                    "chatOwns() must keep ctrl+{$rune} for Chat in {$pane->name}: the yield is "
                    . 'conditional on the shell owning the keyboard, not unconditional',
                );
            }

            foreach ($this->keyboardOwningStates() as $where => $app) {
                $this->assertFalse(
                    $chatOwns->invoke(null, $msg, $app),
                    "chatOwns() must give ctrl+{$rune} back to the shell in {$where}",
                );
            }

            MenuBar::openMenu(1);
            $this->assertFalse($chatOwns->invoke(null, $msg, $this->createApp(Pane::Chat)));
            $this->resetMenuBarState();
        }
    }

    /**
     * Trackers #83/#85 (E12): the agent view STANDS THE PALETTE DOWN.
     *
     * `Ctrl+P` fails condition 2 of the yield criterion — yielding it answers
     * `ProviderSelectCmd`, i.e. `/model`, instead of a no-op — so the chord
     * stays claimed by Chat. What used to follow from that was the ghost:
     * from `Pane::Agents` the dashboard replaces the whole content band, the
     * palette opened anyway, nothing painted it, `↑`/`↓`/`Enter` drove the
     * dashboard, and leaving the pane revealed what had been open all along.
     *
     * The fixed contract, enforced at {@see \SugarCraft\Code\App\App::delegateToChat()}
     * through {@see KeyboardHandler::paletteStandsDown()}: while a
     * keyboard-owning shell view is up, the chord is a true no-op — BOTH doors
     * (`Ctrl+P` itself, and `Ctrl+K` feeding the same keystroke through
     * `CommandPaletteCmd`) — and the other keyboard-owning states (F10 menu)
     * stand down too. Leaving the pane reveals nothing, because nothing is
     * waiting; and from the chat pane the chord still opens what it always
     * painted there.
     *
     * This is the stand-down route, not the composite one: the chord is live
     * in the agent view only once the shell learns to paint a hosted overlay
     * over its full-pane views — the E12 follow-up in
     * docs/plans/crush_code_hardening_backlog.md.
     */
    public function testTheAgentViewTakesAPaletteItNeitherPaintsNorDrives(): void
    {
        $chat = new Chat(
            history: [Message::user('hello'), Message::assistant('hi')],
            backend: new EchoBackend(),
        );
        [$app] = App::new($this->provider, 'gpt-4')
            ->withChat($chat)
            ->withPane(Pane::Agents)
            ->update(new WindowSizeMsg(100, 30));

        [$held] = $app->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        $this->assertSame($held, $app, 'Ctrl+P is consumed as a no-op while the dashboard owns the pane');
        $this->assertNull($held->chat?->palette(), 'the palette stands down — nothing opens to be unseen');
        // renderPalette()'s query line is the palette's own signature; the
        // dashboard frame carries no part of the hosted chat's frame at all.
        $this->assertStringNotContainsString('🔍', self::body($held), 'and nothing is painted');

        // The other door: Ctrl+K is the shell's and reaches Chat only as a
        // synthesized Ctrl+P through CommandPaletteCmd — same choke point,
        // same stand-down.
        [$viaK] = $app->update(new KeyMsg(KeyType::Char, 'k', ctrl: true));
        $this->assertNull($viaK->chat?->palette(), 'the Ctrl+K door stands down alike');

        [$down] = $held->update(new KeyMsg(KeyType::Down));
        $this->assertSame(0, $down->selectedAgentIndex, 'Down keeps driving the dashboard');

        // Nothing waits on the other side of the exit. Escape first drops the
        // dashboard selection, then leaves.
        [$escaped] = $down->update(new KeyMsg(KeyType::Escape));
        [$escaped] = $escaped->update(new KeyMsg(KeyType::Escape));
        $this->assertSame(Pane::Chat, $escaped->pane);
        $this->assertNull($escaped->chat?->palette(), 'leaving reveals nothing, because nothing opened');
        $this->assertStringNotContainsString('🔍', self::body($escaped));

        // The chord is intact wherever it was drivable: from the chat pane it
        // opens what the chat pane paints.
        [$opened] = $escaped->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        $this->assertNotNull($opened->chat?->palette(), 'Ctrl+P still opens from Pane::Chat');
        $this->assertStringContainsString('🔍', self::body($opened));

        // And the third keyboard-owning state stands down too: with the F10
        // menu open from the chat pane, the chord is inert — the menu neither
        // paints nor drives a hosted overlay.
        MenuBar::openMenu(1);
        [$underMenu] = $escaped->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        $this->assertNull($underMenu->chat?->palette(), 'the chord is inert under the F10 menu as well');
        $this->resetMenuBarState();
    }

    /**
     * E666 (the lane-W seam): the stand-down covers the OPENING chord, but a
     * palette opened in `Pane::Chat` and LEFT OPEN across a hand-over of the
     * keyboard kept eating the fall-through chords invisibly. Measured red
     * before the fix: in `Pane::Agents`, `Ctrl+O` did not toggle a tool
     * output — it appended an invisible `o` to the buried modal's query and
     * left it open (`PaletteState::$query === 'o'`), the same shape every
     * non-`p` fall-through chord takes — while `Ctrl+P`, the toggle-close
     * inside the pane, was itself withheld by the stand-down, so the modal
     * could not be closed from the dashboard at all.
     *
     * The fixed contract, enforced at {@see \SugarCraft\Code\App\App::delegateToChat()}
     * through {@see KeyboardHandler::paletteIsAbandoned()}: while a
     * keyboard-owning shell view is up AND the hosted palette is open, the
     * first keystroke that would have fed the invisible modal CLOSES it —
     * through Chat's own Escape arm — and is itself consumed. Leaving the
     * pane then reveals nothing, because nothing is left waiting.
     *
     * Scope, pinned on the negative side: a palette the user can SEE and
     * drive is nobody's to close — in a sidebar pane the same chord still
     * falls through to the painted palette as typeahead, untouched by the
     * gate. And the third keyboard-owning state (the F10 menu) closes alike.
     */
    public function testAPaletteLeftBehindByAPaneSwitchIsClosedByTheNextFallThroughKey(): void
    {
        $chat = new Chat(
            history: [Message::user('hello'), Message::assistant('hi')],
            backend: new EchoBackend(),
        );
        [$app] = App::new($this->provider, 'gpt-4')
            ->withChat($chat)
            ->update(new WindowSizeMsg(100, 30));

        // Fixture: the chord opens a palette the chat pane paints.
        [$open] = $app->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        $this->assertNotNull($open->chat?->palette(), 'fixture: Ctrl+P opens in Pane::Chat');
        $this->assertStringContainsString('🔍', self::body($open), 'fixture: and the chat pane paints it');

        // Fixture for the leak's precondition: a hand-over leaves it open and unpainted.
        $abandoned = $open->withPane(Pane::Agents);
        $this->assertNotNull($abandoned->chat?->palette(), 'fixture: the pane switch leaves the palette open');
        $this->assertStringNotContainsString('🔍', self::body($abandoned), 'and the dashboard paints none of it');

        // The first fall-through chord closes the modal instead of feeding it.
        [$closed] = $abandoned->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));
        $this->assertNotSame($closed, $abandoned, 'the closure is observable — the App changes');
        $this->assertNull($closed->chat?->palette(), 'the abandoned palette stands down');

        // And nothing waits on the other side of the exit.
        [$escaped] = $closed->update(new KeyMsg(KeyType::Escape));
        [$escaped] = $escaped->update(new KeyMsg(KeyType::Escape));
        $this->assertSame(Pane::Chat, $escaped->pane, 'Escape leaves the dashboard');
        $this->assertNull($escaped->chat?->palette(), 'leaving reveals nothing, because nothing was left open');

        // Negative scope: in a sidebar pane the chat — palette included — is
        // painted and drivable, so the gate must not fire and the chord must
        // keep reaching the modal exactly as Chat designed it.
        $sidebar = $open->withPane(Pane::Files);
        [$typeahead] = $sidebar->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));
        $this->assertNotNull($typeahead->chat?->palette(), 'a visible palette is nobody\'s to close');
        $this->assertSame('o', $typeahead->chat->palette()->query, 'and the chord still feeds it as typeahead');

        // The menu state closes alike: with the F10 menu up over the chat
        // pane, the buried palette is as unreachable as behind the dashboard.
        MenuBar::openMenu(1);
        [$underMenu] = $open->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));
        $this->assertNull($underMenu->chat?->palette(), 'the abandoned palette stands down under the F10 menu too');
        $this->resetMenuBarState();
    }

    private static function body(App $app): string
    {
        $view = $app->view();

        return is_string($view) ? $view : $view->body;
    }

    private function skill(string $name): Skill
    {
        return new Skill(
            name: $name,
            description: 'A skill',
            userInvocable: true,
            disableModelInvocation: false,
            allowedTools: null,
            disallowedTools: null,
            model: null,
            effort: 'medium',
            context: 'inline',
            paths: [],
            content: 'Do the thing.',
            sourcePath: sys_get_temp_dir() . '/' . $name . '.md',
        );
    }

    /**
     * @see KeyboardHandler::handleKeyMsg()
     */
    public function testShellCtrlChordsAreClaimed(): void
    {
        $app = $this->createApp(Pane::Chat);

        $expected = [
            'n' => NewSessionCmd::class,
            // 'g' is absent since TUI-2: chat.history-search gives `ctrl+g` to
            // the chat in an ordinary pane (chatOwns claims first); the shell
            // keeps it only in its keyboard-owning states, pinned by
            // testEveryYieldedRebindChordStaysWithTheShell() below.
            'k' => CommandPaletteCmd::class,
            's' => SourceSkillCmd::class,
        ];

        foreach ($expected as $rune => $cmdClass) {
            $handled = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, $rune, ctrl: true), $app);
            $this->assertNotNull($handled, "ctrl+{$rune} must be claimed by the shell");
            $this->assertInstanceOf($cmdClass, $handled[1]);
        }

        $settings = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, ',', ctrl: true), $app);
        $this->assertNotNull($settings);
        $this->assertSame(Pane::Settings, $settings[0]->pane);
    }

    /**
     * @see KeyboardHandler::handleKeyMsg()
     */
    public function testAgentsPaneClaimsItsQuickActionKeys(): void
    {
        $app = $this->createApp(Pane::Agents)->withSelectedAgentIndex(2);

        $cancel = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, 'c'), $app);
        $this->assertNotNull($cancel);
        $this->assertInstanceOf(CancelAgentCmd::class, $cancel[1]);

        $resume = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, 'r'), $app);
        $this->assertNotNull($resume);
        $this->assertInstanceOf(ResumeAgentCmd::class, $resume[1]);

        // rv-a11y M3a: `s` is two-press — the first arms, the second within
        // the window fires; the claim (not the outcome) is what this test
        // is about, so it drives both presses.
        $arm = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, 's'), $app);
        $this->assertNotNull($arm);
        $this->assertNull($arm[1]);
        $this->assertNotNull($arm[0]->agentsStopArmedAt);

        $stop = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, 's'), $arm[0]);
        $this->assertNotNull($stop);
        $this->assertInstanceOf(StopAllAgentsCmd::class, $stop[1]);

        $quit = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Char, 'q'), $app);
        $this->assertNotNull($quit);
        $this->assertInstanceOf(QuitAgentViewCmd::class, $quit[1]);
        $this->assertSame(Pane::Chat, $quit[0]->pane);
    }

    /**
     * @see KeyboardHandler::handleKeyMsg()
     */
    public function testAgentsPaneClaimsListNavigation(): void
    {
        $app = $this->createApp(Pane::Agents);

        $down = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Down), $app);
        $this->assertNotNull($down);
        $this->assertSame(0, $down[0]->selectedAgentIndex);

        $again = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Down), $down[0]);
        $this->assertNotNull($again);
        $this->assertSame(1, $again[0]->selectedAgentIndex);
    }

    /**
     * Escape means "cancel the running turn" / "close the palette" to Chat,
     * so the shell only claims it when it has a pane to return FROM — and
     * (CL-2) not at all while the hosted palette is open: an open palette IS
     * somewhere to return the keystroke TO, Chat's own Escape arm being the
     * canonical close.
     *
     * @see KeyboardHandler::handleKeyMsg()
     */
    public function testEscapeIsClaimedOnlyOutsideTheChatPane(): void
    {
        $this->assertNull(
            $this->handler->handleKeyMsg(new KeyMsg(KeyType::Escape), $this->createApp(Pane::Chat)),
        );

        $handled = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Escape), $this->createApp(Pane::Settings));
        $this->assertNotNull($handled);
        $this->assertSame(Pane::Chat, $handled[0]->pane);

        // CL-2: the same focus with a palette open on the hosted chat is NOT
        // claimed — the keystroke must fall through to close it.
        [$chatting] = App::new($this->provider, 'gpt-4')
            ->withChat(new Chat(history: [Message::user('hi')], backend: new EchoBackend()))
            ->update(new WindowSizeMsg(100, 30));
        [$paletteInChat] = $chatting->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        $paletteApp = $paletteInChat->withPane(Pane::Settings);
        $this->assertNotNull($paletteApp->chat?->palette(), 'fixture: the palette is open');
        $this->assertNull(
            $this->handler->handleKeyMsg(new KeyMsg(KeyType::Escape), $paletteApp),
            'a docked focus yields Escape to the open palette',
        );
    }

    /**
     * The CL-2 two-beat at the model level: from a focused docked pane, the
     * first Escape closes the palette and leaves focus where it was; the next
     * returns focus to Chat. (The palette door from a docked pane is Enter on
     * an empty draft, so this state is reachable without ever visiting Chat.)
     *
     * @see KeyboardHandler::claims()
     */
    public function testEscapeFromADockedPaneClosesAnOpenPaletteBeforeHandingBackFocus(): void
    {
        $chat = new Chat(
            history: [Message::user('hello'), Message::assistant('hi')],
            backend: new EchoBackend(),
        );
        [$sized] = App::new($this->provider, 'gpt-4')
            ->withChat($chat)
            ->update(new WindowSizeMsg(100, 30));
        [$inChat] = $sized->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        $opened = $inChat->withPane(Pane::Files);
        $this->assertNotNull($opened->chat?->palette(), 'fixture: palette open while focus sits on Files');

        [$first] = $opened->update(new KeyMsg(KeyType::Escape));
        $this->assertNull($first->chat?->palette(), 'the first Escape closes the palette');
        $this->assertSame(Pane::Files, $first->pane, 'and leaves focus where it was');

        [$second] = $first->update(new KeyMsg(KeyType::Escape));
        $this->assertSame(Pane::Chat, $second->pane, 'the second returns focus to Chat');
    }

    /**
     * @see KeyboardHandler::handleKeyMsg()
     */
    public function testAnOpenMenuOwnsTheKeyboard(): void
    {
        MenuBar::openMenu(1);

        // A movement the menu answers. Bug 4 (P-MENU.d) was that this key
        // fell through to the pane underneath whenever the menu index did
        // not change — the row moved AND the dashboard scrolled. The fixed
        // block returns from it, so the spend is visible in the menu alone.
        $handled = $this->handler->handleKeyMsg(new KeyMsg(KeyType::Down), $this->createApp(Pane::Chat));
        $this->assertNotNull($handled, 'an open menu claims the keys it answers');
        $this->assertSame(1, MenuBar::activeItem(), 'the key was spent on the menu rows');
        MenuBar::closeMenu();
    }
}
