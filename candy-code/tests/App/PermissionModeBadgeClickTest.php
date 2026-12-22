<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\OpenPermissionModeMenuMsg;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\Tests\Support\CarriesStandardFrameTrait;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\Hover\HoverState;
use SugarCraft\Code\Tui\Menu\MenuNode;
use SugarCraft\Code\Tui\Menu\MenuNodeKind;
use SugarCraft\Code\Tui\Menu\PermissionModeMenu;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseMode;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Mouse\Zone;
use SugarCraft\Style\Style;

/**
 * Clicking the status bar's permission-mode badge opens a list of the modes
 * the session may switch to, just above the badge; a row runs
 * `/permissions mode <mode>`, so the typed command's checks and its bypass
 * warning are the click's too. The same rows are App ▸ Permission mode ▸.
 *
 * Every leg is a real press / motion / release sequence through
 * `App::update()` against frames painted by `TuiRenderer::renderView()`.
 */
final class PermissionModeBadgeClickTest extends TestCase
{
    use CarriesStandardFrameTrait;
    use HomeSandboxTrait;

    private ProviderInterface $provider;

    private string $sandbox = '';

    protected function setUp(): void
    {
        putenv('CANDY_CODE_DISABLE_MOUSE');
        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');
        $this->sandbox = sys_get_temp_dir() . '/cc-permmode-' . bin2hex(random_bytes(6));
        $this->useHomeSandbox($this->sandbox . '/home');
        $this->provider = $this->createMock(ProviderInterface::class);
        $this->provider->method('name')->willReturn('TestProvider');
        $this->reset();
    }

    protected function tearDown(): void
    {
        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');
        $this->reset();
        TuiRenderer::setSize(200, 60);
        $this->restoreHomeSandbox();
        if (is_dir($this->sandbox)) {
            self::removeTree($this->sandbox);
        }
    }

    private static function removeTree(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private function reset(): void
    {
        MenuBar::closeMenu();
        TuiRenderer::chromeScanner()->clear();
        LiveRenderer::scanner()->clear();
        LiveRenderer::setZoneOrigin(0, 0);
        App::resetPaneDragController();
        HoverState::reset();
        (new \ReflectionProperty(App::class, 'chromeClickTracker'))->setValue(null, null);
        (new \ReflectionProperty(Chat::class, 'pressGesture'))->setValue(null, null);
        (new \ReflectionProperty(Chat::class, 'clickTracker'))->setValue(null, null);
    }

    public function testClickingTheBadgeOpensTheListWithTheCurrentModeChecked(): void
    {
        $app = $this->clickBadge($this->app(PermissionMode::BypassPermissions));

        $list = $app->modeMenu;
        self::assertNotNull($list, 'the badge click opened the list');
        self::assertSame(MouseMode::AllMotion, $this->paintFrame($app)->mouseMode, 'the open list wants hover');

        $rows = $list->tree->rows([0]);
        $ids = array_map(static fn ($n): string => $n->id, array_values(array_filter($rows, static fn ($n): bool => $n->kind !== MenuNodeKind::Separator)));
        self::assertSame(
            ['mode:default', 'mode:accept-edits', 'mode:plan', 'mode:auto', 'mode:bypass-permissions'],
            $ids,
            'every switchable mode, bypass last',
        );
        self::assertSame(MenuNodeKind::Separator, $rows[count($rows) - 2]->kind, 'bypass is set apart by a rule');
        foreach ($rows as $row) {
            self::assertSame($row->id === 'mode:bypass-permissions', $row->checked, "{$row->id} check");
        }

        foreach (['default', 'plan', 'bypass-permissions'] as $mode) {
            self::assertNotNull(TuiRenderer::chromeScanner()->get(PermissionModeMenu::ROW_ZONE_PREFIX . $mode), "the {$mode} row is clickable");
        }

        $box = TuiRenderer::chromeScanner()->get(PermissionModeMenu::ROW_ZONE_PREFIX . 'bypass-permissions');
        self::assertNotNull($box);
        self::assertSame($this->badgeY() - 2, $box->endRow, 'the list stands just above the badge, its bottom border between');
        self::assertSame($this->badgeX(), $box->startCol, 'left-aligned with the badge');
    }

    public function testMovingOntoARowLightsItAndClickingItSwitchesTheMode(): void
    {
        $app = $this->clickBadge($this->app(PermissionMode::BypassPermissions));
        $row = $this->zone(PermissionModeMenu::ROW_ZONE_PREFIX . 'default');

        [$app] = $app->update(new MouseMotionMsg($row->startCol, $row->startRow, MouseButton::None, MouseAction::Motion));
        $list = $app->modeMenu;
        self::assertNotNull($list);
        self::assertSame('mode:default', $list->tree->node($list->menu->cursor->path)?->id, 'motion lights the row');

        $revision = $app->revision();
        [$same] = $app->update(new MouseMotionMsg($row->startCol + 1, $row->startRow, MouseButton::None, MouseAction::Motion));
        self::assertSame($revision, $same->revision(), 'motion along the lit row repaints nothing');

        $this->paintFrame($app);
        $before = count($app->chat->history);
        $app = $this->click($app, $row->startCol, $row->startRow);

        self::assertNull($app->modeMenu, 'choosing closes the list');
        self::assertSame(PermissionMode::Default, $app->chat->currentPermissionMode());
        self::assertStringContainsString(
            Lang::t('host.permissions.mode_switched', ['from' => 'bypass-permissions', 'mode' => 'default']),
            implode("\n", array_map(static fn (Message $m): string => $m->content, array_slice($app->chat->history, $before))),
        );
    }

    public function testChoosingBypassPrintsTheWarningTheTypedCommandPrints(): void
    {
        $app = $this->clickBadge($this->app(PermissionMode::Plan));
        $row = $this->zone(PermissionModeMenu::ROW_ZONE_PREFIX . 'bypass-permissions');
        $before = count($app->chat->history);

        $app = $this->click($app, $row->startCol, $row->startRow);
        self::assertSame(PermissionMode::Plan, $app->chat->currentPermissionMode(), 'the click only asks');
        self::assertTrue($app->modeMenu?->confirming);
        self::assertNull($this->zoneAt($row->startCol, $row->startRow, 'bypass-permissions'), 'and a double click does not answer');

        $row = $this->zone(PermissionModeMenu::ROW_ZONE_PREFIX . 'bypass-permissions');
        $app = $this->click($app, $row->startCol, $row->startRow);

        self::assertSame(PermissionMode::BypassPermissions, $app->chat->currentPermissionMode());
        self::assertStringContainsString(
            Lang::t('host.permissions.bypass_warning'),
            implode("\n", array_map(static fn (Message $m): string => $m->content, array_slice($app->chat->history, $before))),
        );
    }

    /** @return iterable<string, array{0: PermissionMode, 1: KeyType}> */
    public static function strayKeysThatLightBypass(): iterable
    {
        yield 'Up from the first row wraps' => [PermissionMode::Default, KeyType::Up];
        yield 'Down from auto' => [PermissionMode::Auto, KeyType::Down];
    }

    /** @dataProvider strayKeysThatLightBypass */
    public function testOneStrayArrowAndEnterNeverTurnTheQuestionsOff(PermissionMode $mode, KeyType $arrow): void
    {
        [$app] = $this->app($mode)->update(new OpenPermissionModeMenuMsg());
        foreach ([$arrow, KeyType::Enter] as $key) {
            [$app] = $app->update(new KeyMsg($key));
        }
        self::assertTrue($app->modeMenu?->confirming, 'bypass asks');
        self::assertSame($mode, $app->chat->currentPermissionMode());

        $rows = count($app->chat->history);
        [$kept] = $app->update(new KeyMsg(KeyType::Enter));
        self::assertNull($kept->modeMenu);
        self::assertCount($rows, $kept->chat->history);
        self::assertSame($mode, $kept->chat->currentPermissionMode(), 'a second Enter answers no');

        [$app] = $app->update(new KeyMsg(KeyType::Up));
        [$app] = $app->update(new KeyMsg(KeyType::Enter));
        self::assertNull($app->modeMenu);
        self::assertSame(PermissionMode::BypassPermissions, $app->chat->currentPermissionMode(), 'moving to the row and Enter says yes');
    }

    public function testTheAppMenusBypassRowAsksToo(): void
    {
        $app = $this->app(PermissionMode::Default);
        $path = MenuBar::tree()->pathOf('mode:bypass-permissions');
        self::assertNotNull($path);
        MenuBar::activateMenu($path[0] + 1);
        self::assertTrue(MenuBar::hover('menuitem:' . ($path[1] + 1)));
        $this->paintFrame($app);
        $row = $this->zone('menuitem:' . ($path[1] + 1) . '.' . ($path[2] + 1));

        $app = $this->click($app, $row->startCol, $row->startRow);

        self::assertSame(0, MenuBar::activeMenu());
        self::assertTrue($app->modeMenu?->confirming);
        self::assertSame(PermissionMode::Default, $app->chat->currentPermissionMode());
    }

    public function testBypassAsksAtEveryHeightForKeysAndForSingleAndDoubleClicks(): void
    {
        $bypass = PermissionModeMenu::ROW_ID_PREFIX . 'bypass-permissions';
        $cols = 80;
        for ($rows = 10; $rows <= 40; $rows++) {
            foreach (['menu', 'list'] as $door) {
                foreach (['enter' => 0, 'click' => 1, 'double click' => 2] as $how => $clicks) {
                    $at = "{$door}, {$how}, {$cols}x{$rows}";
                    MenuBar::closeMenu();
                    TuiRenderer::setSize($cols, $rows);
                    [$app] = App::new($this->provider, 'test-model')
                        ->withChat($this->chat(PermissionMode::Plan))
                        ->update(new WindowSizeMsg($cols, $rows));
                    TuiRenderer::renderView($app, $cols, $rows);

                    if ($door === 'menu') {
                        $path = MenuBar::tree()->pathOf($bypass) ?? [];
                        $zoneId = 'menuitem:' . ($path[1] + 1) . '.' . ($path[2] + 1);
                        MenuBar::activateMenu($path[0] + 1);
                        self::assertTrue(MenuBar::hover('menuitem:' . ($path[1] + 1)));
                        self::assertTrue(MenuBar::hover($zoneId), $at);
                    } else {
                        $zoneId = PermissionModeMenu::ROW_ZONE_PREFIX . 'bypass-permissions';
                        [$app] = $app->update(new OpenPermissionModeMenuMsg());
                        foreach ([KeyType::Down, KeyType::Down] as $key) {
                            [$app] = $app->update(new KeyMsg($key));
                        }
                    }
                    TuiRenderer::renderView($app, $cols, $rows);

                    if ($clicks === 0) {
                        [$app] = $app->update(new KeyMsg(KeyType::Enter));
                    } else {
                        if ($door === 'menu' && $rows < 12) {
                            // The submenu is cut off above the row, so there is nothing to click.
                            self::assertNull(TuiRenderer::chromeScanner()->get($zoneId), $at);
                            continue;
                        }
                        $row = $this->zone($zoneId);
                        [$x, $y] = [$row->startCol + 2, $row->startRow];
                        [$app] = $app->update(new MouseClickMsg($x, $y, MouseButton::Left, MouseAction::Press));
                        [$app] = $app->update(new MouseReleaseMsg($x, $y, MouseButton::Left, MouseAction::Release));
                    }
                    self::assertTrue($app->modeMenu?->confirming, "{$at}: it asks");
                    TuiRenderer::renderView($app, $cols, $rows);
                    $this->zone(PermissionModeMenu::ROW_ZONE_PREFIX . 'bypass-permissions');
                    $this->zone(PermissionModeMenu::ROW_ZONE_PREFIX . 'plan');

                    if ($clicks === 2) {
                        [$app] = $app->update(new MouseClickMsg($x, $y, MouseButton::Left, MouseAction::Press));
                        [$app] = $app->update(new MouseReleaseMsg($x, $y, MouseButton::Left, MouseAction::Release));
                        self::assertNull($app->modeMenu, "{$at}: the second press answers no");
                    }
                    self::assertSame(PermissionMode::Plan, $app->chat->currentPermissionMode(), $at);
                }
            }
        }
    }

    public function testMidTurnTheChoiceWaitsAsTheTypedCommandDoes(): void
    {
        $app = $this->clickBadge($this->app(PermissionMode::Plan));
        $row = $this->zone(PermissionModeMenu::ROW_ZONE_PREFIX . 'default');
        $app = $app->withChat($this->chat(PermissionMode::Plan, inFlight: true)->withDraft('half a thought', 4));
        $this->paintFrame($app);

        $app = $this->click($app, $row->startCol, $row->startRow);

        self::assertSame(PermissionMode::Plan, $app->chat->currentPermissionMode(), 'a running turn keeps its mode');
        self::assertNull($app->modeMenu, 'the choice closes the list');
        self::assertSame(
            ['/permissions mode default'],
            array_map(static fn ($entry): string => $entry instanceof \SugarCraft\Code\Chat\QueuedPrompt ? $entry->text : $entry, $app->chat->queuedPrompts()),
        );
        self::assertStringContainsString('/permissions mode default', $app->chat->history[count($app->chat->history) - 1]->content, 'and says that it waits');
        self::assertSame('half a thought', $app->chat->inputBuf, 'the draft stays');
    }

    public function testDontAskIsListedOnlyForASessionLaunchedInIt(): void
    {
        $plan = PermissionModeMenu::open($this->chat(PermissionMode::Plan), 1, 20);
        $dontAsk = PermissionModeMenu::open($this->chat(PermissionMode::DontAsk), 1, 20);
        self::assertNotNull($plan);
        self::assertNotNull($dontAsk);

        self::assertNull($plan->tree->pathOf('mode:dont-ask'));
        self::assertNotNull($dontAsk->tree->pathOf('mode:dont-ask'));
    }

    public function testEscapeAndAPressElsewhereCloseTheList(): void
    {
        $app = $this->clickBadge($this->app(PermissionMode::Plan));
        [$app] = $app->update(new KeyMsg(KeyType::Down));
        self::assertNotNull($app->modeMenu, 'arrows move inside the list');
        [$app] = $app->update(new KeyMsg(KeyType::Escape));
        self::assertNull($app->modeMenu, 'Esc closes it');

        $app = $this->clickBadge($app);
        self::assertNotNull($app->modeMenu);
        [$app] = $app->update(new MouseClickMsg(60, 10, MouseButton::Left, MouseAction::Press));
        self::assertNull($app->modeMenu, 'a press outside closes it');

        $app = $this->clickBadge($app);
        self::assertNotNull($app->modeMenu);
        $app = $this->click($app, $this->badgeX(), $this->badgeY());
        self::assertNull($app->modeMenu, 'pressing the badge again closes it rather than reopening it');
    }

    public function testEnterOnTheKeyboardChoosesTheLitRow(): void
    {
        $app = $this->clickBadge($this->app(PermissionMode::Plan));
        [$app] = $app->update(new KeyMsg(KeyType::Up));
        [$app] = $app->update(new KeyMsg(KeyType::Enter));

        self::assertNull($app->modeMenu);
        self::assertSame(PermissionMode::AcceptEdits, $app->chat->currentPermissionMode(), 'Up from plan lands on accept-edits');
    }

    public function testEnterOnTheCurrentModeOnlyClosesTheList(): void
    {
        $app = $this->app(PermissionMode::BypassPermissions);
        [$open] = $app->update(new OpenPermissionModeMenuMsg());
        [$next, $cmd] = $open->update(new KeyMsg(KeyType::Enter));

        self::assertNull($next->modeMenu);
        self::assertNull($cmd);
        self::assertSame($app->chat, $next->chat, 'no row, no switch');
    }

    public function testDefaultModePaintsNoBadgeAndClicksOffMarkNone(): void
    {
        $this->paintFrame($this->app(PermissionMode::Default));
        self::assertNull(LiveRenderer::scanner()->get(LiveRenderer::PERMMODE_ZONE), 'no badge in default mode');

        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');
        $this->paintFrame($this->app(PermissionMode::Plan));
        self::assertNull(LiveRenderer::scanner()->get(LiveRenderer::PERMMODE_ZONE), 'no zone with clicks off');
    }

    public function testBarePermissionsOpensTheListInEveryMode(): void
    {
        $statusBar = null;
        foreach ([PermissionMode::Plan, PermissionMode::Default] as $mode) {
            $app = $this->app($mode);
            $statusBar ??= $this->badgeY() - 1;
            $app = $app->withChat($app->chat->withDraft('/permissions', 12));
            [$app, $cmd] = $app->update(new KeyMsg(KeyType::Enter));
            self::assertInstanceOf(\Closure::class, $cmd);
            $msg = $cmd();
            [$app] = $app->update($msg);
            $this->paintFrame($app);

            self::assertNotNull($app->modeMenu, $mode->value);
            self::assertSame($statusBar, $app->modeMenu->floor, 'just above the status bar, badge or none');
            self::assertSame($mode->value, substr((string) $app->modeMenu->tree->node($app->modeMenu->menu->cursor->path)?->id, 5), 'on the current mode');

            [$app] = $app->update(new KeyMsg(KeyType::Down));
            [$app] = $app->update(new KeyMsg(KeyType::Enter));
            self::assertNotSame($mode, $app->chat->currentPermissionMode(), 'and choosing a row switches');
        }
    }

    /** @return iterable<string, array{0: list<KeyMsg|OpenPermissionModeMenuMsg>}> what opens the list */
    public static function openLists(): iterable
    {
        $type = static fn (string $text): array => array_map(static fn (string $c): KeyMsg => new KeyMsg(KeyType::Char, $c), str_split($text));
        $palette = new KeyMsg(KeyType::Char, 'p', ctrl: true);
        yield 'the palette' => [[$palette]];
        yield 'the palette, filtered' => [[$palette, ...$type('mod')]];
        yield 'the theme list' => [[...$type('/theme'), new KeyMsg(KeyType::Enter)]];
        yield 'the mode list' => [[new OpenPermissionModeMenuMsg()]];
        yield 'the question before bypass' => [[new OpenPermissionModeMenuMsg(), new KeyMsg(KeyType::Down), new KeyMsg(KeyType::Down), new KeyMsg(KeyType::Enter)]];
        yield 'the command popup' => [$type('/mod')];
        yield 'the filter of the key reference' => [[...$type('?'), ...$type('/'), ...$type('ed')]];
    }

    /**
     * @param list<KeyMsg|OpenPermissionModeMenuMsg> $open
     *
     * @dataProvider openLists
     */
    public function testAKeyMeantForAnOpenListNeverAnswersAPromptThatArrives(array $open): void
    {
        foreach (['a', 'y', 'n'] as $key) {
            MenuBar::closeMenu();
            [$chat, $ask, $inbox] = $this->waitingChat();
            TuiRenderer::setSize(self::FRAME_COLS, self::FRAME_ROWS);
            [$app] = App::new($this->provider, 'test-model')
                ->withChat($chat)
                ->update(new WindowSizeMsg(self::FRAME_COLS, self::FRAME_ROWS));
            foreach ($open as $msg) {
                [$app] = $app->update($msg);
            }
            $inbox[] = [7, new PermissionAsked($ask)];
            [$app] = $app->update(new ToolEventPumpMsg());
            self::assertSame($ask, $app->chat->pendingPermission()?->pendingAsk, 'fixture: the prompt arrived');

            [$app] = $app->update(new KeyMsg(KeyType::Char, $key));

            self::assertNull($ask->resolution(), "{$key} was typed for the list");
            self::assertNotNull($app->chat->pendingPermission());
        }
    }

    public function testTheAppMenuCarriesTheSameRowsAndRunsTheSameSwitch(): void
    {
        $app = $this->app(PermissionMode::Default);
        $path = MenuBar::tree()->pathOf('mode:plan');
        self::assertNotNull($path, 'App ▸ Permission mode ▸ plan exists');
        self::assertSame('sub:permissions_mode', MenuBar::tree()->node(array_slice($path, 0, 2))?->id);

        MenuBar::activateMenu($path[0] + 1);
        self::assertTrue(MenuBar::hover('menuitem:' . ($path[1] + 1)));
        $this->paintFrame($app);
        $row = $this->zone('menuitem:' . ($path[1] + 1) . '.' . ($path[2] + 1));

        $app = $this->click($app, $row->startCol, $row->startRow);

        self::assertSame(0, MenuBar::activeMenu(), 'a mode row closes the menu');
        self::assertSame(PermissionMode::Plan, $app->chat->currentPermissionMode());
    }

    public function testTheAppMenusOwnPermissionRowOpensTheReportAndSaysSo(): void
    {
        $app = $this->app(PermissionMode::Plan);
        $path = MenuBar::tree()->pathOf('cmd:permissions');
        self::assertNotNull($path);
        $labels = array_map(static fn (MenuNode $n): string => $n->label, MenuBar::tree()->rows([$path[0]]));
        self::assertSame(Lang::t('tui.menu.item.permission_report'), $labels[$path[1]]);
        self::assertCount(count(array_filter($labels)), array_unique(array_filter($labels)), 'no two rows of the menu read alike');

        MenuBar::activateMenu($path[0] + 1);
        $this->paintFrame($app);
        $row = $this->zone('menuitem:' . ($path[1] + 1));
        $app = $this->click($app, $row->startCol, $row->startRow);

        self::assertNull($app->modeMenu, 'not the list the submenu already is');
        self::assertStringContainsString('Permission mode: plan', $app->chat->history[count($app->chat->history) - 1]->content);
    }

    public function testTheOpenListStepsAsideForAPendingPermissionAnswer(): void
    {
        [$chat, $ask] = $this->askingChat();
        TuiRenderer::setSize(self::FRAME_COLS, self::FRAME_ROWS);
        [$app] = App::new($this->provider, 'test-model')
            ->withChat($chat)
            ->update(new WindowSizeMsg(self::FRAME_COLS, self::FRAME_ROWS));
        $this->paintFrame($app);
        [$app] = $app->update(new OpenPermissionModeMenuMsg());
        self::assertNotNull($app->modeMenu, 'fixture: the list is open while the agent waits');
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'y'));
        $this->paintFrame($app);

        self::assertNull($app->modeMenu, 'the list closes: the letter was typed for the ask, not the popup');
        self::assertNull($app->chat->pendingPermission(), 'and the answer reached the prompt');
        self::assertSame(PermissionReply::Once, $ask->resolution()?->reply, 'answered once, exactly as a bare y would');
    }

    /** The list would hide part of what is asked, and the next key was meant for it. */
    public function testAPromptThatComesUpClosesTheListAndIsNotAnsweredByTheNextKey(): void
    {
        $app = $this->clickBadge($this->app(PermissionMode::Plan));
        self::assertNotNull($app->modeMenu, 'fixture: the list is open');
        [$asking, $ask] = $this->askingChat();

        $app = $app->withChat($asking->withSize(self::FRAME_COLS, self::FRAME_ROWS));
        self::assertNull($app->modeMenu, 'the prompt is not behind the list');
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertNull($ask->resolution());
        [$app] = $app->update(new KeyMsg(KeyType::Enter));
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertSame(PermissionReply::Once, $ask->resolution()?->reply);
    }

    public function testTheOpenListStaysModalWhenNothingAwaitsAnAnswer(): void
    {
        $app = $this->clickBadge($this->app(PermissionMode::Plan));
        self::assertNotNull($app->modeMenu, 'fixture: the list is open');

        [$app] = $app->update(new KeyMsg(KeyType::Char, 'y'));

        self::assertNotNull($app->modeMenu, 'with no question standing, the stray letter is still swallowed');
    }

    /**
     * A Chat mid-turn with a gate question on the screen, as the engine's
     * pump leaves one.
     *
     * @return array{0: Chat, 1: PendingAsk}
     */
    public function testTheBypassRowWearsTheWarningColourAndCanBeChosen(): void
    {
        [$chat] = $this->askingChat(); // a plan-mode gate; bypass is switchable and not current
        $list = PermissionModeMenu::open($chat, 10, 20);
        self::assertNotNull($list, 'a gated session opens the list');

        $theme = Theme::dark();
        $lines = $list->panels($theme, 80)[0]->lines;

        $prefixOf = static fn (\SugarCraft\Style\Style $s): string => explode('x', $s->render('x'))[0];
        $warn = $prefixOf(Style::new()->foreground($theme->shellWarning));
        $selected = $prefixOf(Style::new()->foreground($theme->shellPrimary)->bold());

        $rowFor = static fn (string $needle): ?string => (function (array $lines) use ($needle): ?string {
            foreach ($lines as $line) {
                if (str_contains($line, $needle)) {
                    return $line;
                }
            }

            return null;
        })($lines);

        $bypass = $rowFor('bypass-permissions');
        $default = $rowFor('default');
        $plan = $rowFor('plan');
        self::assertNotNull($bypass, 'the list carries the bypass row');
        self::assertNotNull($default, 'and a plain row');
        self::assertNotNull($plan, 'and the current mode row');

        self::assertStringContainsString($warn, $bypass, 'the bypass row lights in the warning colour');
        self::assertStringNotContainsString($warn, $default, 'the other rows stay plain item colour');
        self::assertStringNotContainsString($warn, $plan, 'the checked current row is the selected colour, not the warning');

        // The colour is a notice, not a door: the bypass row is its own
        // selectable zone, exactly like the rest.
        $row = self::arrayFind($list->tree->rows([0]), static fn (MenuNode $n): bool => $n->id === 'mode:bypass-permissions');
        self::assertTrue($row->selectable(), 'the warning row is selectable');
        self::assertFalse($row->warning && !$row->enabled, 'warning never means disabled');

        $app = $this->app(PermissionMode::Plan);
        $app = $this->clickBadge($app);
        $this->paintFrame($app);
        $zone = $this->zone(PermissionModeMenu::ROW_ZONE_PREFIX . 'bypass-permissions');
        $app = $this->click($app, $zone->startCol + 1, $zone->startRow);
        self::assertTrue($app->modeMenu?->confirming, 'the click opens its question');
    }

    /** @param list<T> $items @return T */
    private static function arrayFind(array $items, callable $find): mixed
    {
        foreach ($items as $item) {
            if ($find($item)) {
                return $item;
            }
        }

        throw new \RuntimeException('fixture: no item matched');
    }

    private function askingChat(): array
    {
        [$chat, $ask, $inbox] = $this->waitingChat();
        $inbox[] = [7, new PermissionAsked($ask)];
        [$asking] = $chat->update(new ToolEventPumpMsg());
        self::assertSame($ask, $asking->pendingPermission()?->pendingAsk, 'fixture: the modal is up');

        return [$asking, $ask];
    }

    /** @return array{0: Chat, 1: PendingAsk, 2: \ArrayObject<int, mixed>} a Chat mid-turn, a question, and where the engine puts it */
    private function waitingChat(): array
    {
        $inbox = new \ArrayObject();
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new PermissionGateHook(new PermissionGate(PermissionMode::Plan)));

        $chat = new Chat(
            history: [Message::user('hello'), Message::assistant('hi')],
            backend: new EchoBackend(),
            hooks: $hooks,
            inFlight: true,
            generation: 7,
            liveToolEvents: $inbox,
        );
        $ask = new PendingAsk(
            PendingAsk::askId('call_askaside', 'Bash', ['command' => 'git status']),
            'call_askaside',
            'Bash',
            ['command' => 'git status'],
            'needs approval',
            'gate',
            'default',
            [PermissionReply::Once->value, PermissionReply::Always->value, PermissionReply::Reject->value],
            ['tool' => 'Bash'],
            static function (): void {
            },
        );

        return [$chat, $ask, $inbox];
    }

    private function chat(PermissionMode $mode, bool $inFlight = false): Chat
    {
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new PermissionGateHook(new PermissionGate($mode)));

        return new Chat(
            history: [Message::user('hello'), Message::assistant('hi')],
            backend: new EchoBackend(),
            hooks: $hooks,
            inFlight: $inFlight,
        );
    }

    private function app(PermissionMode $mode): App
    {
        TuiRenderer::setSize(self::FRAME_COLS, self::FRAME_ROWS);
        [$app] = App::new($this->provider, 'test-model')
            ->withChat($this->chat($mode))
            ->update(new WindowSizeMsg(self::FRAME_COLS, self::FRAME_ROWS));
        $this->paintFrame($app);

        return $app;
    }

    private function paintFrame(App $app): \SugarCraft\Core\View
    {
        return TuiRenderer::renderView($app, self::FRAME_COLS, self::FRAME_ROWS);
    }

    private function badge(): Zone
    {
        $zone = LiveRenderer::scanner()->get(LiveRenderer::PERMMODE_ZONE);
        self::assertNotNull($zone, 'fixture: the status bar paints a clickable mode badge');

        return $zone;
    }

    private function badgeX(): int
    {
        return $this->badge()->startCol + LiveRenderer::zoneOrigin()[0];
    }

    private function badgeY(): int
    {
        return $this->badge()->startRow + LiveRenderer::zoneOrigin()[1];
    }

    private function zone(string $id): Zone
    {
        $zone = TuiRenderer::chromeScanner()->get($id);
        self::assertNotNull($zone, "fixture: the painted frame marks {$id}");

        return $zone;
    }

    private function zoneAt(int $x, int $y, string $mode): ?Zone
    {
        $zone = $this->zone(PermissionModeMenu::ROW_ZONE_PREFIX . $mode);

        return $y >= $zone->startRow && $y <= $zone->endRow && $x >= $zone->startCol && $x <= $zone->endCol ? $zone : null;
    }

    /** Press and release the badge, run the message it answers, and paint. */
    private function clickBadge(App $app): App
    {
        $this->paintFrame($app);
        $x = $this->badgeX();
        $y = $this->badgeY();
        [$app] = $app->update(new MouseClickMsg($x, $y, MouseButton::Left, MouseAction::Press));
        [$app, $cmd] = $app->update(new MouseReleaseMsg($x, $y, MouseButton::Left, MouseAction::Release));
        self::assertInstanceOf(\Closure::class, $cmd, 'the badge click answers a command');
        $msg = $cmd();
        self::assertInstanceOf(OpenPermissionModeMenuMsg::class, $msg);
        [$app] = $app->update($msg);
        $this->paintFrame($app);

        return $app;
    }

    private function click(App $app, int $x, int $y): App
    {
        [$app] = $app->update(new MouseClickMsg($x, $y, MouseButton::Left, MouseAction::Press));
        [$app, $cmd] = $app->update(new MouseReleaseMsg($x, $y, MouseButton::Left, MouseAction::Release));
        $this->paintFrame($app);

        return $app;
    }
}
