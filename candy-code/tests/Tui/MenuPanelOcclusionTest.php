<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\Tests\Support\CarriesStandardFrameTrait;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\Hover\HoverState;
use SugarCraft\Code\Tui\Menu\MenuPanel;
use SugarCraft\Code\Tui\Menu\MenuPointer;
use SugarCraft\Code\Tui\Menu\PanelZoneComposer;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Zone;

/**
 * An open child panel must not kill the parent rows it shares screen lines
 * with. The child hangs on its parent's highlighted line, flush against the
 * parent's right border, so the parent rows on those lines stay painted to
 * the left of it — and must stay clickable and hoverable there. The scan
 * used to replace each shared line with the child's line, so the frame
 * showed rows the click map had no zone for: hover over them did nothing,
 * and a press read as a click-away that closed the menu.
 *
 * Every test drives real press / motion / release sequences through
 * `App::update()` against frames painted by `TuiRenderer::renderView()`.
 */
final class MenuPanelOcclusionTest extends TestCase
{
    use CarriesStandardFrameTrait;

    private ProviderInterface $provider;

    protected function setUp(): void
    {
        putenv('CANDY_CODE_DISABLE_MOUSE');
        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');
        $this->provider = $this->createMock(ProviderInterface::class);
        $this->provider->method('name')->willReturn('TestProvider');
        $this->reset();
    }

    protected function tearDown(): void
    {
        $this->reset();
        TuiRenderer::setSize(200, 60);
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
    }

    public function testParentRowsBesideAPreviewedSubmenuStayLiveAndHoverable(): void
    {
        $app = $this->app();
        $app = $this->clickZone($app, $this->zone('menu:' . self::menuIndex('menu:view')));
        self::assertSame(self::menuIndex('menu:view'), MenuBar::activeMenu(), 'fixture: the title click opened View');

        // The pointer travels down from the title onto Panes: it previews.
        $app = $this->move($app, $this->zone('menuitem:1'));
        self::assertSame([0], MenuBar::rows());
        self::assertTrue(MenuBar::previewing(), 'fixture: hovering Panes previews its submenu');
        $this->paint($app);

        $panels = MenuBar::panels($app, self::FRAME_COLS, $this->panelTop($app));
        self::assertCount(2, $panels, 'fixture: the View panel and the Panes preview');
        [$parent, $child] = $panels;

        foreach (['menuitem:1' => 1, 'menuitem:2' => 2, 'menuitem:3' => 3] as $id => $line) {
            $hit = TuiRenderer::chromeZoneAt($parent->col + 2, $parent->row + $line + 1);
            self::assertNotNull($hit, "{$id} is painted left of the child and must hit-test there");
            self::assertSame($id, $hit->id);
        }

        // The column the two boxes share is the child's: it paints last.
        $shared = TuiRenderer::chromeZoneAt($child->col, $parent->row + 2 + 1);
        self::assertNotNull($shared);
        self::assertSame($child->zones[$parent->row + 2 - $child->row], $shared->id, 'the topmost panel owns the shared border column');

        // Slide down onto Layout: it lights and previews its own submenu.
        $app = $this->move($app, $this->zone('menuitem:2'));
        self::assertSame([1], MenuBar::rows(), 'hovering a parent row beside the child lights it');
        self::assertTrue(MenuBar::previewing(), 'Layout ▸ previews its submenu');
        $this->paint($app);

        // On to Theme, a plain command row.
        $app = $this->move($app, $this->zone('menuitem:3'));
        self::assertSame([2], MenuBar::rows());
        self::assertFalse(MenuBar::previewing());
        $this->paint($app);

        [$after] = $this->clickZoneWithCmd($app, $this->zone('menuitem:3'));
        self::assertSame(0, MenuBar::activeMenu(), 'choosing Theme closes the menu');
        self::assertNotSame($app->chat, $after->chat, 'and runs its command in the chat');
    }

    public function testSessionRowsBelowAPreviewedBranchStayReachable(): void
    {
        $app = $this->app();
        $session = self::menuIndex('menu:session');
        $app = $this->clickZone($app, $this->zone('menu:' . $session));
        $branch = self::rowOf('sub:branch');
        $history = self::rowOf('sub:history');
        $share = self::rowOf('sub:share');

        $app = $this->move($app, $this->zone('menuitem:' . $branch));
        self::assertTrue(MenuBar::previewing(), 'fixture: Branch previews');
        $this->paint($app);

        foreach ([$branch, $history, $share] as $row) {
            self::assertNotNull(
                TuiRenderer::chromeScanner()->get('menuitem:' . $row),
                "Session row {$row} shares a line with the Branch preview and must stay hit-testable",
            );
        }

        $app = $this->move($app, $this->zone('menuitem:' . $history));
        self::assertSame([$history - 1], MenuBar::rows(), 'hovering History lights it');
        self::assertTrue(MenuBar::previewing(), 'and previews the History submenu');
    }

    public function testEveryPaintedPanelCellHitTestsToThePanelPaintedOnTopAtNarrowWidths(): void
    {
        foreach ([40, 60, self::FRAME_COLS] as $cols) {
            foreach (['menu:view' => 'sub:layout', 'menu:session' => 'sub:history', 'menu:agent' => 'sub:knowledge'] as $menu => $sub) {
                $this->reset();
                $app = $this->app($cols);
                $this->paint($app, $cols);
                if (self::rootIndex($menu) === null) {
                    // Folded under `»` at this width: the fold's own
                    // submenus are swept by the menus that still paint.
                    continue;
                }
                MenuBar::activateMenu(self::menuIndex($menu));
                $this->paint($app, $cols);
                $app = $this->move($app, $this->zone('menuitem:' . self::rowOf($sub)));
                $this->paint($app, $cols);

                $this->assertCellParity($app, $cols, "{$menu} ▸ {$sub} at {$cols} cols");
            }
        }
    }

    public function testPressesOnTheBoxSeparatorsAndBordersLeaveTheMenuOpen(): void
    {
        $app = $this->app();
        $session = self::menuIndex('menu:session');
        $app = $this->clickZone($app, $this->zone('menu:' . $session));
        $this->paint($app);

        $panel = MenuBar::panels($app, self::FRAME_COLS, $this->panelTop($app))[0];
        $separatorLine = null;
        foreach ($panel->nodes as $j => $node) {
            if (!$node->selectable()) {
                $separatorLine = $j + 1;
                break;
            }
        }
        self::assertNotNull($separatorLine, 'fixture: the Session menu has a separator row');

        $cells = [
            'separator' => [$panel->col + 3, $panel->row + $separatorLine + 1],
            'top border' => [$panel->col + 3, $panel->row + 1],
            'bottom border' => [$panel->col, $panel->row + count($panel->lines)],
        ];

        foreach ($cells as $what => [$x, $y]) {
            $hit = TuiRenderer::chromeZoneAt($x, $y);
            self::assertNotNull($hit, "the {$what} is part of the open box");
            self::assertStringStartsWith(PanelZoneComposer::INERT_PREFIX, $hit->id);

            [$app] = $app->update(new MouseClickMsg($x, $y, MouseButton::Left, MouseAction::Press));
            [$app] = $app->update(new MouseReleaseMsg($x, $y, MouseButton::Left, MouseAction::Release));
            self::assertSame($session, MenuBar::activeMenu(), "a press on the {$what} absorbs; it is no click-away");
        }
    }

    public function testSlidingAlongTheBarSwitchesTheOpenMenu(): void
    {
        $app = $this->app();
        $view = self::menuIndex('menu:view');
        $tools = self::menuIndex('menu:tools');
        $app = $this->clickZone($app, $this->zone('menu:' . $view));
        self::assertSame($view, MenuBar::activeMenu());

        $app = $this->move($app, $this->zone('menu:' . $tools));
        self::assertSame($tools, MenuBar::activeMenu(), 'hovering another title opens that menu');

        $app = $this->move($app, $this->zone('menu:' . $view));
        self::assertSame($view, MenuBar::activeMenu(), 'and sliding back reopens the first');

        $this->move($app, $this->zone('menu:' . $view));
        self::assertSame($view, MenuBar::activeMenu(), 'hovering the open title never closes it');
    }

    public function testMenuPointerMovesNothingForZonesNoOpenMenuOwns(): void
    {
        $view = self::menuIndex('menu:view');
        MenuBar::activateMenu($view);

        foreach ([null, 'menu:0', 'menu:01', 'menu:x', 'menu:' . (\count(MenuBar::tree()->menus) + 1), 'menupanel:0.1', 'toolcall:x'] as $id) {
            self::assertFalse(MenuPointer::motion($id), 'nothing changes for ' . var_export($id, true));
            self::assertSame($view, MenuBar::activeMenu());
        }

        self::assertTrue(MenuPointer::motion('menuitem:1'), 'a row of the open panel lights');
        self::assertFalse(MenuPointer::motion('menuitem:1'), 'and lighting it again changes nothing');
    }

    public function testMotionThatLeavesTheLitRowUnchangedKeepsTheRevision(): void
    {
        $app = $this->app();
        $app = $this->clickZone($app, $this->zone('menu:' . self::menuIndex('menu:view')));
        $theme = $this->zone('menuitem:3');
        $app = $this->move($app, $theme);
        $revision = $app->revision();

        [$same] = $app->update(new MouseMotionMsg($theme->startCol + 1, $theme->startRow, MouseButton::None, MouseAction::Motion));

        self::assertSame($app, $same);
        self::assertSame($revision, $same->revision(), 'motion along the lit row repaints nothing');

        [$moved] = $same->update(new MouseMotionMsg($this->zone('menuitem:1')->startCol, $this->zone('menuitem:1')->startRow, MouseButton::None, MouseAction::Motion));
        self::assertNotSame($revision, $moved->revision(), 'motion onto another row repaints');
    }

    public function testTheChromeScanKeepsFrameZonesOnTheCellsAnOpenBoxLeaves(): void
    {
        $app = $this->app();
        $app = $this->clickZone($app, $this->zone('menu:' . self::menuIndex('menu:view')));
        $this->paint($app);

        $cols = self::FRAME_COLS;
        $panelTop = $this->panelTop($app);
        $panels = MenuBar::panels($app, $cols, $panelTop);
        self::assertNotSame([], $panels, 'fixture: the View menu is open');
        $first = $panels[0];

        // The frame's own marked rows as a docked layout hands them: a
        // divider seam down the columns left of the box, on every row the
        // box covers. Before the `under` wiring these rows were replaced
        // wholesale and the seam beside the box answered to nothing.
        $dock = [];
        for ($i = 0; $i < count($first->lines); ++$i) {
            $dock[$first->row + $i] = Mark::zone('divider:beside', str_repeat(' ', 2)) . str_repeat(' ', $cols - 2);
        }

        $scan = new \ReflectionMethod(TuiRenderer::class, 'scanChrome');
        $scan->setAccessible(true);
        $scan->invoke(null, $app, $cols, '', 0, self::FRAME_ROWS, $panelTop, $dock);

        $seam = TuiRenderer::chromeZoneAt(1, $first->row + 1);
        self::assertNotNull($seam, 'the seam left of the open box stays grabbable');
        self::assertSame('divider:beside', $seam->id);

        $box = TuiRenderer::chromeZoneAt(max(3, $first->col), $first->row + 1);
        self::assertNotNull($box, 'the box still owns its own cells');
        self::assertStringStartsWith(PanelZoneComposer::INERT_PREFIX, $box->id);
    }

    public function testAWheelNotchOverAnOpenBoxScrollsNothingUnderneath(): void
    {
        $app = $this->app();
        $app = $this->clickZone($app, $this->zone('menu:' . self::menuIndex('menu:view')));
        $panel = MenuBar::panels($app, self::FRAME_COLS, $this->panelTop($app))[0];
        $row = $this->zone('menuitem:1');

        // A docked pane's scroll region spanning the frame, under the box.
        $regions = new \ReflectionProperty(TuiRenderer::class, 'scrollRegions');
        $regions->setValue(null, [['id' => 'under', 'x0' => 1, 'x1' => self::FRAME_COLS, 'y0' => 1, 'y1' => self::FRAME_ROWS, 'max' => 5]]);
        try {
            foreach (['a row' => [$row->startCol, $row->startRow], 'the border' => [$panel->col, $panel->row + 1]] as $what => [$x, $y]) {
                self::assertTrue(PanelZoneComposer::ownsCell(TuiRenderer::chromeZoneAt($x, $y)?->id), "fixture: {$what} is the box's");
                [$next] = $app->update(new MouseWheelMsg($x, $y, MouseButton::WheelDown, MouseAction::Press));
                self::assertSame(0, $next->paneScroll('under'), "a notch on {$what} of the open box scrolls nothing beneath it");
                self::assertSame(self::menuIndex('menu:view'), MenuBar::activeMenu(), 'and the menu stays open');
            }

            // Beside the box the pane still takes the notch.
            $x = self::FRAME_COLS;
            $y = self::FRAME_ROWS - 2;
            self::assertFalse(PanelZoneComposer::ownsCell(TuiRenderer::chromeZoneAt($x, $y)?->id), 'fixture: a cell the box leaves');
            [$next] = $app->update(new MouseWheelMsg($x, $y, MouseButton::WheelDown, MouseAction::Press));
            self::assertGreaterThan(0, $next->paneScroll('under'));
        } finally {
            $regions->setValue(null, []);
        }
    }

    private function assertCellParity(App $app, int $cols, string $where): void
    {
        $panels = MenuBar::panels($app, $cols, $this->panelTop($app, $cols));
        self::assertGreaterThan(1, count($panels), "fixture: a submenu is previewed ({$where})");

        /** @var array<string, array{0: MenuPanel, 1: int}> $owners "x,y" => [panel, line] */
        $owners = [];
        foreach ($panels as $panel) {
            foreach (array_keys($panel->lines) as $i) {
                if ($panel->row + $i >= self::FRAME_ROWS) {
                    break;
                }
                for ($x = max(1, $panel->col); $x <= min($cols, $panel->col + $panel->width() - 1); ++$x) {
                    $owners[$x . ',' . ($panel->row + $i + 1)] = [$panel, $i];
                }
            }
        }

        foreach ($owners as $cell => [$panel, $i]) {
            [$x, $y] = array_map('intval', explode(',', $cell));
            $hit = TuiRenderer::chromeZoneAt($x, $y);
            self::assertNotNull($hit, "painted panel cell {$cell} has no zone ({$where})");
            $expected = $panel->zones[$i];

            if ($expected === null) {
                self::assertStringStartsWith(PanelZoneComposer::INERT_PREFIX, $hit->id, "cell {$cell} is box, not a row ({$where})");
                continue;
            }

            if ($hit->id !== $expected) {
                // A row a child splits in two keeps its id on the wider run;
                // the narrower run absorbs as part of the box.
                self::assertStringStartsWith(PanelZoneComposer::INERT_PREFIX, $hit->id, "cell {$cell} answers to another row ({$where})");
                self::assertNotNull(TuiRenderer::chromeScanner()->get($expected), "{$expected} lost its zone entirely ({$where})");
            }
        }
    }

    private function app(int $cols = self::FRAME_COLS): App
    {
        TuiRenderer::setSize($cols, self::FRAME_ROWS);
        [$app] = App::new($this->provider, 'test-model')
            ->withChat(new Chat(history: [Message::user('a line under the menu')]))
            ->update(new WindowSizeMsg($cols, self::FRAME_ROWS));
        $this->paint($app, $cols);

        return $app;
    }

    private function paint(App $app, int $cols = self::FRAME_COLS): void
    {
        TuiRenderer::renderView($app, $cols, self::FRAME_ROWS);
    }

    private function panelTop(App $app, int $cols = self::FRAME_COLS): int
    {
        return substr_count(MenuBar::render($app, $cols), "\n") + 1;
    }

    private function zone(string $id): Zone
    {
        $zone = TuiRenderer::chromeScanner()->get($id);
        self::assertNotNull($zone, "fixture: the painted frame marks {$id}");

        return $zone;
    }

    private function move(App $app, Zone $zone): App
    {
        [$app] = $app->update(new MouseMotionMsg($zone->startCol, $zone->startRow, MouseButton::None, MouseAction::Motion));
        $this->paint($app);

        return $app;
    }

    private function clickZone(App $app, Zone $zone): App
    {
        [$app] = $this->clickZoneWithCmd($app, $zone);
        $this->paint($app);

        return $app;
    }

    /** @return array{0: App, 1: mixed} */
    private function clickZoneWithCmd(App $app, Zone $zone): array
    {
        [$app] = $app->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));

        return $app->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));
    }

    private static function menuIndex(string $id): int
    {
        return self::rootIndex($id) ?? self::fail("fixture: the bar has no {$id}");
    }

    private static function rootIndex(string $id): ?int
    {
        foreach (MenuBar::tree()->menus as $index => $root) {
            if ($root->id === $id) {
                return $index + 1;
            }
        }

        return null;
    }

    /** 1-based row of submenu $id inside its menu. */
    private static function rowOf(string $id): int
    {
        $path = MenuBar::tree()->pathOf($id);
        self::assertNotNull($path, "fixture: the tree has {$id}");

        return $path[1] + 1;
    }
}
