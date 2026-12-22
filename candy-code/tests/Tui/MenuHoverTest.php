<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Config\Settings\SessionSettings;
use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\Menu\MenuNode;
use SugarCraft\Code\Tui\Menu\MenuNodeKind;
use SugarCraft\Code\Tui\Menu\PanelZoneComposer;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Code\Tests\Support\CarriesStandardFrameTrait;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseMode;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * P-MENU.e hover law: while ANY menu is open the shell DECLARES all-motion
 * mouse reporting (cell-motion reports no button-less motion, so the
 * highlight could not exist without it) and restores cell-motion on EVERY
 * close path — the bar itself is the only thing that consumes motion while a
 * menu is up. These run with the `mouseHover` setting off, the case where a
 * closed menu leaves nothing consuming motion; with it on, hover on the
 * shell's clickables keeps all-motion armed past the close, which
 * {@see testWithHoverOnTheCloseKeepsAllMotionForTheClickables()} pins.
 *
 * The declaration lives in exactly one place — {@see App::frameMouseMode()},
 * riding every frame on the View — and the runtime's per-frame diff owns the
 * DEC writes and the mirror its teardown consults (the C2 fix: mode swaps
 * once travelled as RawMsg Cmds the mirror never heard about, so `?1003`
 * survived a normal exit). This file is therefore the close-path table the
 * plan's risk note demands: F10-open and click-open declare AllMotion; Esc,
 * a row run, and a click-away each declare CellMotion; a mouse turned Off
 * declares Off even with a menu up; the close pair of bytes must name
 * `1003l` before it re-arms; motion over a row highlights it (and previews a
 * submenu); motion with no menu open still reaches the chat (pinned by the
 * press-drift the chat itself records).
 */
final class MenuHoverTest extends TestCase
{
    use CarriesStandardFrameTrait;

    private ProviderInterface $provider;
    private string $mouseModeBefore = '';
    private string $clicksBefore = '';

    protected function setUp(): void
    {
        $this->mouseModeBefore = (string) getenv('CANDY_CODE_DISABLE_MOUSE');
        $this->clicksBefore = (string) getenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');
        putenv('CANDY_CODE_DISABLE_MOUSE');
        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');

        $this->provider = $this->createMock(ProviderInterface::class);
        $this->provider->method('name')->willReturn('TestProvider');

        SessionSettings::apply(['mouseHover' => false]);
        UiSettings::forget();
        MenuBar::closeMenu();
        TuiRenderer::setSize(self::FRAME_COLS, self::FRAME_ROWS);
        TuiRenderer::chromeScanner()->clear();
        LiveRenderer::scanner()->clear();
        LiveRenderer::setZoneOrigin(0, 0);
        App::resetPaneDragController();
        $this->resetChromeTracker();
    }

    protected function tearDown(): void
    {
        SessionSettings::reset();
        UiSettings::forget();
        MenuBar::closeMenu();
        putenv($this->mouseModeBefore === '' ? 'CANDY_CODE_DISABLE_MOUSE' : 'CANDY_CODE_DISABLE_MOUSE=' . $this->mouseModeBefore);
        putenv($this->clicksBefore === '' ? 'CANDY_CODE_DISABLE_MOUSE_CLICKS' : 'CANDY_CODE_DISABLE_MOUSE_CLICKS=' . $this->clicksBefore);
        TuiRenderer::setSize(200, 60);
        TuiRenderer::chromeScanner()->clear();
        LiveRenderer::scanner()->clear();
        LiveRenderer::setZoneOrigin(0, 0);
        App::resetPaneDragController();
        $this->resetChromeTracker();
        (new \ReflectionProperty(Chat::class, 'pressGesture'))->setValue(null, null);
    }

    private function resetChromeTracker(): void
    {
        (new \ReflectionProperty(App::class, 'chromeClickTracker'))->setValue(null, null);
    }

    public function testOpeningTheMenuByF10ArmsAllMotion(): void
    {
        [$app] = $this->app()->update(new KeyMsg(KeyType::F10));

        self::assertGreaterThan(0, MenuBar::activeMenu(), 'fixture: F10 opens a menu');
        self::assertSame(
            MouseMode::AllMotion,
            $this->declaredMouseMode($app),
            'an OPENED menu must declare all-motion reporting, or hover cannot exist',
        );
    }

    public function testOpeningTheMenuByClickArmsAllMotion(): void
    {
        $app = $this->app();
        $this->paint($app);
        $zone = TuiRenderer::chromeScanner()->get(MenuBar::MENU_TITLE_ZONE_PREFIX . '1');
        self::assertNotNull($zone, 'fixture: the painted bar marked a menu title');

        [$app] = $app->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$app] = $app->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertGreaterThan(0, MenuBar::activeMenu());
        self::assertSame(MouseMode::AllMotion, $this->declaredMouseMode($app));
    }

    public function testEscapeRestoresCellMotion(): void
    {
        [$app] = $this->app()->update(new KeyMsg(KeyType::F10));
        self::assertSame(MouseMode::AllMotion, $this->declaredMouseMode($app), 'fixture: the open frame declares AllMotion');
        [$app] = $app->update(new KeyMsg(KeyType::Escape));

        self::assertSame(0, MenuBar::activeMenu(), 'fixture: Esc closed the menu');
        self::assertSame(
            MouseMode::CellMotion,
            $this->declaredMouseMode($app),
            'the close path must hand the terminal back the cell-motion mode Chat arms',
        );
    }

    public function testRunningARowRestoresCellMotion(): void
    {
        $app = $this->app();
        [$app] = $app->update(new KeyMsg(KeyType::F10));
        $this->paint($app);

        // The View menu's `cmd:theme` row is a command row: dispatching it
        // closes the menu (only Panes toggles keep it open), and the ONE
        // transition check in update() must hand back CellMotion. Paint the
        // View panel and tap the row at its painted cell.
        $view = self::viewMenuIndex();
        MenuBar::activateMenu($view);
        $this->paint($app);
        $zone = TuiRenderer::chromeScanner()->get(MenuBar::MENU_ITEM_ZONE_PREFIX . '3');
        self::assertNotNull($zone, 'fixture: the third View row (theme) carries a menuitem: zone');

        [$app] = $app->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$app] = $app->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertSame(0, MenuBar::activeMenu(), 'fixture: a command row closes the menu');
        self::assertSame(MouseMode::CellMotion, $this->declaredMouseMode($app));
    }

    public function testClickAwayRestoresCellMotion(): void
    {
        $app = $this->app();
        [$app] = $app->update(new KeyMsg(KeyType::F10));

        // Deep in the transcript band, far from the bar and any open panel:
        // the press names no chrome zone, so it dismisses the menu (the
        // Windows-95 law P-MENU.e makes explicit) and still lands in the chat.
        [$app] = $app->update(new MouseClickMsg(60, 20, MouseButton::Left, MouseAction::Press));

        self::assertSame(0, MenuBar::activeMenu(), 'a press outside the menu dismisses it');
        self::assertSame(MouseMode::CellMotion, $this->declaredMouseMode($app));
    }

    public function testWithHoverOnTheCloseKeepsAllMotionForTheClickables(): void
    {
        SessionSettings::reset();
        UiSettings::forget();
        [$app] = $this->app()->update(new KeyMsg(KeyType::F10));
        [$app] = $app->update(new KeyMsg(KeyType::Escape));

        self::assertSame(0, MenuBar::activeMenu(), 'fixture: Esc closed the menu');
        self::assertSame(MouseMode::AllMotion, $this->declaredMouseMode($app), 'hover still consumes motion');
    }

    public function testTheFrameStillDeclaresOffWhenTheMouseIsOff(): void
    {
        putenv('CANDY_CODE_DISABLE_MOUSE=1');
        try {
            [$app] = $this->app()->update(new KeyMsg(KeyType::F10));

            self::assertGreaterThan(0, MenuBar::activeMenu(), 'fixture: the menu still opens');
            self::assertSame(
                MouseMode::Off,
                $this->declaredMouseMode($app),
                'a disabled mouse never receives a mode switch, menu or no menu',
            );
        } finally {
            putenv('CANDY_CODE_DISABLE_MOUSE');
        }
    }

    public function testTheClosePairOfBytesClearsAllMotionBeforeReArming(): void
    {
        // C2, the DEC-1003 leak: the runtime writes the OFF pair for the
        // mirror's mode, then the ON pair for the declared one. The close
        // transition must therefore name 1003l BEFORE re-arming 1002h —
        // the pre-frame RawMsg Cmds skipped the mirror, teardown emitted
        // only the CellMotion OFF (which never names 1003), and the
        // terminal kept all-motion reporting after the process exited.
        $pair = Ansi::mouseAllMotionOff() . Ansi::mouseCellMotionOn();
        $clear = strpos($pair, '1003l');
        $arm = strpos($pair, '1002h');

        self::assertNotFalse($clear, 'the close pair must clear all-motion tracking');
        self::assertNotFalse($arm, '...and re-arm cell motion');
        self::assertLessThan($arm, $clear, 'the clear precedes the re-arm');
        self::assertStringContainsString('1003l', Ansi::mouseAllMotionOff(), 'teardown from an open menu clears 1003');
    }

    public function testMotionOverARowHighlightsItAndAPreviewRowExpandsTheSubmenu(): void
    {
        $app = $this->app();
        MenuBar::activateMenu(self::viewMenuIndex());
        $this->paint($app);

        // Hover the 'Panes ▸' submenu row: it lights and PREVIEWS its panel.
        $submenuRow = TuiRenderer::chromeScanner()->get(MenuBar::MENU_ITEM_ZONE_PREFIX . '1');
        self::assertNotNull($submenuRow, 'fixture: the View panel paints the Panes row with a menuitem: zone');
        [$app] = $app->update(new MouseMotionMsg($submenuRow->startCol, $submenuRow->startRow, MouseButton::Left, MouseAction::Motion));

        self::assertSame([0], MenuBar::rows(), 'the hovered row lights');
        self::assertTrue(MenuBar::previewing(), 'and a submenu row previews its submenu');

        // Now the Panes panel is painted too: hover one of its toggle rows
        // (they carry the panetab: zone P-MENU.e moved onto them).
        $this->paint($app);
        $row = TuiRenderer::chromeScanner()->get(MenuBar::PANE_TAB_ZONE_PREFIX . Pane::Tools->value);
        self::assertNotNull($row, 'fixture: the open Panes rows carry the panetab: zones');
        $absolute = MenuBar::tree()->pathOf('pane:' . Pane::Tools->value);
        self::assertNotNull($absolute);

        [, $app] = $app->update(new MouseMotionMsg($row->startCol, $row->startRow, MouseButton::Left, MouseAction::Motion));

        self::assertSame(array_slice($absolute, 1), MenuBar::rows(), 'the hovered row is the highlighted row of every open panel');
        self::assertFalse(MenuBar::previewing(), 'a toggle row lights itself; it previews nothing');
    }

    /**
     * On a screen too low for a list, every row of it can be reached with the
     * pointer alone, and the `…` in the place of the hidden ones runs nothing.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([10, 'wheel'])]
    #[\PHPUnit\Framework\Attributes\TestWith([10, 'point'])]
    #[\PHPUnit\Framework\Attributes\TestWith([10, 'click'])]
    #[\PHPUnit\Framework\Attributes\TestWith([11, 'wheel'])]
    #[\PHPUnit\Framework\Attributes\TestWith([12, 'wheel'])]
    public function testEveryRowOfAMenuTallerThanTheScreenIsReachedByThePointer(int $rows, string $gesture): void
    {
        $app = $this->app();
        $scrolled = 0;
        foreach (MenuBar::tree()->menus as $m => $title) {
            foreach ([[], ...array_map(static fn (int $r): array => [$r], array_keys(array_filter($title->children, static fn (MenuNode $n): bool => $n->kind === MenuNodeKind::Submenu && $n->selectable())))] as $path) {
                MenuBar::closeMenu();
                MenuBar::activateMenu($m + 1);
                if ($path !== []) {
                    MenuBar::hover('menuitem:' . ($path[0] + 1));
                }
                $wanted = array_filter(MenuBar::tree()->rows([$m, ...$path]), static fn (MenuNode $node): bool => $node->selectable());
                $seen = [];
                for ($step = 0; $step < 60; ++$step) {
                    TuiRenderer::renderView($app, self::FRAME_COLS, $rows);
                    $zones = TuiRenderer::chromeScanner()->all();
                    $more = null;
                    foreach ($zones as $id => $zone) {
                        $seen[$id] = true;
                        self::assertTrue($zone->startRow > 1 || !PanelZoneComposer::ownsCell($id), 'the bar stays in sight');
                        if (str_starts_with($id, 'menumore:down:') && substr_count($id, '.') === \count($path)) {
                            $more = $zone;
                        }
                    }
                    if ($more === null) {
                        break;
                    }
                    ++$scrolled;
                    $was = MenuBar::path();
                    foreach (match ($gesture) {
                        'wheel' => [new MouseWheelMsg($more->startCol, $more->startRow - 1, MouseButton::WheelDown, MouseAction::Press)],
                        'point' => [new MouseMotionMsg($more->startCol, $more->startRow, MouseButton::None, MouseAction::Motion)],
                        'click' => [
                            new MouseClickMsg($more->startCol, $more->startRow, MouseButton::Left, MouseAction::Press),
                            new MouseReleaseMsg($more->startCol, $more->startRow, MouseButton::Left, MouseAction::Release),
                        ],
                    } as $msg) {
                        [$next, $cmd] = $app->update($msg);
                        self::assertNull($cmd, 'nothing runs');
                        $app = $next;
                    }
                    self::assertNotSame($was, MenuBar::path(), 'the list moved on');
                }
                foreach ($wanted as $r => $node) {
                    self::assertArrayHasKey($node->zone ?? 'menuitem:' . implode('.', array_map(static fn (int $i): int => $i + 1, [...$path, $r])), $seen, "{$node->id} at {$rows} rows");
                }
            }
        }
        self::assertGreaterThan(5, $scrolled, 'fixture: some menus are taller than the screen');
    }

    /** Up again, and over the parent's own rows while its submenu is in front. */
    public function testTheWheelScrollsTheListUnderThePointerAndBack(): void
    {
        $app = $this->app();
        MenuBar::activateMenu(1);
        $paint = static function () use ($app): array {
            TuiRenderer::renderView($app, self::FRAME_COLS, 10);

            return array_keys(TuiRenderer::chromeScanner()->idsStartingWith('menuitem:'));
        };
        $top = $paint();
        $wheel = static function (MouseButton $button) use ($app, $paint): array {
            $zone = TuiRenderer::chromeScanner()->get('menupanel:0.0');
            self::assertNotNull($zone, 'the box\'s own border is the list\'s too');
            $app->update(new MouseWheelMsg($zone->startCol, $zone->startRow, $button, MouseAction::Press));

            return $paint();
        };
        self::assertSame($top, $wheel(MouseButton::WheelUp), 'nothing is hidden above');
        self::assertNotSame($top, $wheel(MouseButton::WheelDown));
        for ($i = 0; $i < 4; ++$i) {
            $wheel(MouseButton::WheelDown);
        }
        for ($i = 0; $i < 20; ++$i) {
            $back = $wheel(MouseButton::WheelUp);
        }
        self::assertSame($top, $back);
    }

    private static function viewMenuIndex(): int
    {
        foreach (MenuBar::tree()->menus as $index => $root) {
            if ($root->id === 'menu:view') {
                return $index + 1;
            }
        }

        self::fail('fixture: the kit has no View menu');
    }

    public function testMotionWithNoMenuOpenStillReachesTheChat(): void
    {
        // Seed the chat's press gesture directly (its own static, normally
        // written by a transcript press): the discriminator is whether the
        // shell forwards MOTION to the chat, which folds drift into it.
        $gesture = new \ReflectionProperty(Chat::class, 'pressGesture');

        $app = $this->app();
        $gesture->setValue(null, [60, 20, 0]);
        $app->update(new MouseMotionMsg(66, 20, MouseButton::Left, MouseAction::Motion));

        self::assertSame(
            [60, 20, 6],
            $gesture->getValue(null),
            'with no menu open the motion is the chat’s — drift folds into the held press',
        );

        // Counter-polarity: with a menu open the same motion is consumed by
        // the shell (hover), and the chat's gesture stays where it was.
        $gesture->setValue(null, [60, 20, 0]);
        [$open] = $app->update(new KeyMsg(KeyType::F10));
        $gesture->setValue(null, [60, 20, 0]);

        $open->update(new MouseMotionMsg(66, 20, MouseButton::Left, MouseAction::Motion));

        self::assertSame([60, 20, 0], $gesture->getValue(null), 'the shell consumed the hover; the chat never sees it');
    }

    private function app(): App
    {
        [$app] = App::new($this->provider, 'test-model')
            ->withChat(new Chat())
            ->update(new WindowSizeMsg(self::FRAME_COLS, self::FRAME_ROWS));

        return $app;
    }

    private function paint(App $app): void
    {
        TuiRenderer::renderView($app, self::FRAME_COLS, self::FRAME_ROWS);
    }

    /** The mouse mode the shell's next frame declares to the runtime. */
    private function declaredMouseMode(App $app): MouseMode
    {
        $mode = TuiRenderer::renderView($app, self::FRAME_COLS, self::FRAME_ROWS)->mouseMode;

        self::assertNotNull($mode, 'every shell frame must declare its mouse mode');

        return $mode;
    }
}
