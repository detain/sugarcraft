<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Config\Settings\SessionSettings;
use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\Tests\Support\CarriesStandardFrameTrait;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\Hover\HoverFrame;
use SugarCraft\Code\Tui\Hover\HoverOverlay;
use SugarCraft\Code\Tui\Hover\HoverState;
use SugarCraft\Code\Tui\Hover\HoverTargets;
use SugarCraft\Code\Tui\LoopHealth;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseMode;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\View;
use SugarCraft\Mouse\Zone;

/**
 * Hover feedback on everything clickable, driven by pointer motion through
 * `App::update()` and painted by `App::view()`.
 *
 * The cost law is the point: under all-motion reporting every cell the
 * pointer crosses is a message. Motion that stays on one target keeps the
 * view revision (the runtime repaints nothing), and a target change only
 * repaints the highlight over the frame already rendered — proved with
 * {@see HoverFrame}'s full-render counter, never a clock.
 */
final class HoverMotionTest extends TestCase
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
        putenv('CANDY_CODE_DISABLE_MOUSE');
        $this->reset();
        TuiRenderer::setSize(200, 60);
    }

    private function reset(): void
    {
        SessionSettings::reset();
        UiSettings::forget();
        MenuBar::closeMenu();
        TuiRenderer::chromeScanner()->clear();
        LiveRenderer::scanner()->clear();
        LiveRenderer::setZoneOrigin(0, 0);
        App::resetPaneDragController();
        HoverState::reset();
        HoverFrame::reset();
        LoopHealth::attach(null);
        (new \ReflectionProperty(Chat::class, 'pressGesture'))->setValue(null, null);
    }

    public function testHoveringAToolRowLightsExactlyThatRowWithoutRendering(): void
    {
        $app = $this->app();
        $base = $this->view($app);
        $row = $this->chatZone('toolcall:');
        [$x, $y] = $this->absolute($row);

        [$hovered] = $app->update($this->hoverAt($x, $y));
        self::assertSame($app, $hovered, 'hover moves no App state');
        self::assertNotSame($base['revision'], $hovered->revision(), 'a new target repaints');

        $lit = $this->view($hovered);
        self::assertSame(1, HoverFrame::fullRenders(), 'the highlight was painted over the cached frame, not rendered');
        self::assertSame(1, HoverFrame::overlayRenders());

        $before = explode("\n", $base['body']);
        $after = explode("\n", $lit['body']);
        self::assertSame(array_keys($before), array_keys($after));
        $changed = array_keys(array_diff_assoc($after, $before));
        self::assertSame([$y - 1], $changed, 'only the hovered row changes');
        self::assertStringContainsString(HoverOverlay::openSequence($hovered->theme()), $after[$y - 1]);
    }

    public function testMotionInsideOneTargetIsInert(): void
    {
        $app = $this->app();
        $this->view($app);
        $meter = $this->chatZone(LiveRenderer::CTXMETER_ZONE);
        [$x, $y] = $this->absolute($meter);

        [$app] = $app->update($this->hoverAt($x, $y));
        $this->view($app);
        $revision = $app->revision();

        foreach (range(0, $meter->endCol - $meter->startCol) as $dx) {
            [$app] = $app->update($this->hoverAt($x + $dx, $y));
            self::assertSame($revision, $app->revision(), "motion to the meter's cell +{$dx} repaints nothing");
        }
    }

    public function testATargetChangeRepaintsOnlyTheOldAndNewRowsAndNeverRendersAgain(): void
    {
        $app = $this->app();
        $base = $this->view($app);
        $title = TuiRenderer::chromeScanner()->get(MenuBar::MENU_TITLE_ZONE_PREFIX . '1');
        self::assertNotNull($title);
        [$mx, $my] = $this->absolute($this->chatZone(LiveRenderer::CTXMETER_ZONE));

        [$app] = $app->update($this->hoverAt($title->startCol, $title->startRow));
        $onTitle = $this->view($app);
        [$app] = $app->update($this->hoverAt($mx, $my));
        $onMeter = $this->view($app);

        $changed = array_keys(array_diff_assoc(explode("\n", $onMeter['body']), explode("\n", $onTitle['body'])));
        sort($changed);
        self::assertSame([$title->startRow - 1, $my - 1], $changed, 'the old row unlights, the new row lights, nothing else moves');

        // Sweep the pointer back and forth across both targets and the
        // gaps beside them: not one full render.
        foreach (range(1, 20) as $i) {
            [$app] = $app->update($this->hoverAt($i % 2 === 0 ? $title->startCol : $mx, $i % 2 === 0 ? $title->startRow : $my));
            $this->view($app);
            [$app] = $app->update($this->hoverAt(60, 20));
            $this->view($app);
        }

        self::assertSame(1, HoverFrame::fullRenders(), 'hover never paid a full frame');
        self::assertSame($base['body'], $this->view($app)['body'], 'off every target the frame is the plain one');
    }

    public function testAStateChangeRendersInFullAndReResolvesTheHighlight(): void
    {
        $app = $this->app();
        $this->view($app);
        [$x, $y] = $this->absolute($this->chatZone(LiveRenderer::CTXMETER_ZONE));
        [$app] = $app->update($this->hoverAt($x, $y));
        $this->view($app);

        [$app] = $app->update(new WindowSizeMsg(self::FRAME_COLS, self::FRAME_ROWS));
        $after = $this->view($app);

        self::assertSame(2, HoverFrame::fullRenders(), 'a real change renders');
        self::assertSame(LiveRenderer::CTXMETER_ZONE, HoverState::target()?->id, 'the pointer is re-tested against the new frame');
        self::assertStringContainsString(HoverOverlay::openSequence($app->theme()), explode("\n", $after['body'])[$y - 1]);
    }

    public function testAHoverChangeWhileTheWarningIsStaleRendersInFullInsteadOfChaining(): void
    {
        // The overlay path never reaches renderFrame, so it never calls
        // markPainted: chaining a hover change onto a frame that still shows
        // a stale slow-UI warning would pin the wrong warning state until the
        // next non-inert message. The bump must instead render in full.
        $slow = false;
        LoopHealth::attach(function () use (&$slow): array {
            return ['frame' => $slow ? 1.1 : 0.01, 'lag' => 0.0];
        });

        $app = $this->app();
        $this->view($app);
        self::assertFalse(LoopHealth::paintedIsStale(), 'fixture: the frame was painted against a healthy loop');

        $slow = true;
        [$x, $y] = $this->absolute($this->chatZone(LiveRenderer::CTXMETER_ZONE));
        [$app] = $app->update($this->hoverAt($x, $y));
        self::assertTrue(HoverState::wasHoverChange(), 'fixture: the motion moved the highlight');
        self::assertTrue(LoopHealth::paintedIsStale(), 'fixture: the screen still shows the healthy-loop frame');

        $this->view($app);

        self::assertSame(2, HoverFrame::fullRenders(), 'the hover change did not chain over the stale warning: this frame rendered');
        self::assertFalse(LoopHealth::paintedIsStale(), 'and the full paint settled the warning state');
        self::assertSame(0, HoverFrame::overlayRenders(), 'nothing chained in between: both frames were full renders');
    }

    public function testAHeldButtonIsADragForTheChatNotAHover(): void
    {
        $gesture = new \ReflectionProperty(Chat::class, 'pressGesture');
        $app = $this->app();
        $this->view($app);
        $gesture->setValue(null, [60, 20, 0]);

        $app->update(new MouseMotionMsg(66, 20, MouseButton::Left, MouseAction::Motion));

        self::assertSame([60, 20, 6], $gesture->getValue(null), 'the drag drift still reaches the chat');
        self::assertNull(HoverState::target(), 'and nothing is hovered');
    }

    public function testAnOpenMenuOwnsItsRowsHighlight(): void
    {
        $app = $this->app();
        [$app] = $app->update(new KeyMsg(KeyType::F10));
        $this->view($app);
        $row = TuiRenderer::chromeScanner()->get(MenuBar::MENU_ITEM_ZONE_PREFIX . '1');
        self::assertNotNull($row);

        [$app] = $app->update($this->hoverAt($row->startCol, $row->startRow));
        $body = $this->view($app)['body'];

        self::assertNull(HoverState::target(), 'menu rows are the cascade\'s to light');
        self::assertStringNotContainsString(HoverOverlay::openSequence($app->theme()), $body);
    }

    public function testBothRegistriesLightUp(): void
    {
        $app = $this->app();
        $this->view($app);
        $title = TuiRenderer::chromeScanner()->get(MenuBar::MENU_TITLE_ZONE_PREFIX . '2');
        self::assertNotNull($title);

        [$app] = $app->update($this->hoverAt($title->startCol, $title->startRow));
        self::assertSame(MenuBar::MENU_TITLE_ZONE_PREFIX . '2', HoverState::target()?->id, 'a chrome zone');

        [$x, $y] = $this->absolute($this->chatZone(LiveRenderer::CTXMETER_ZONE));
        [$app] = $app->update($this->hoverAt($x, $y));
        $target = HoverState::target();
        self::assertSame(LiveRenderer::CTXMETER_ZONE, $target?->id, 'a chat zone');
        self::assertSame($y, $target->y0, 'boxed in frame cells, moved out of the chat sub-frame');
    }

    public function testDragSeamsAndTheMenusOwnRowsAreNotHoverTargets(): void
    {
        foreach (['divider:files', 'splitdiv:1', 'stackdiv:2', 'menuitem:1.2', 'panetab:tools', 'menupanel:0.1', 'permmode:plan'] as $id) {
            self::assertFalse(HoverTargets::hoverable($id), "{$id} is not a hover target");
        }
        foreach (['menu:1', 'toolcall:x', LiveRenderer::CTXMETER_ZONE, LiveRenderer::PERMMODE_ZONE] as $id) {
            self::assertTrue(HoverTargets::hoverable($id), "{$id} lights");
        }

        $this->view($this->app());
        self::assertNull(HoverTargets::at(1, self::FRAME_ROWS + 5), 'off the frame there is nothing');
    }

    public function testTheSettingTurnsHoverAndAllMotionOff(): void
    {
        $app = $this->app();
        self::assertSame(MouseMode::AllMotion, $this->view($app)['mode'], 'hover arms all-motion reporting');

        SessionSettings::apply(['mouseHover' => false]);
        UiSettings::forget();
        HoverFrame::reset();
        [$app] = $app->update(new WindowSizeMsg(self::FRAME_COLS, self::FRAME_ROWS));
        self::assertSame(MouseMode::CellMotion, $this->view($app)['mode'], 'off, the steady mode is cell motion');

        [$x, $y] = $this->absolute($this->chatZone(LiveRenderer::CTXMETER_ZONE));
        $revision = $app->revision();
        [$app] = $app->update($this->hoverAt($x, $y));
        self::assertNull(HoverState::target());
        self::assertSame($revision, $app->revision(), 'and stray motion repaints nothing');

        SessionSettings::reset();
        UiSettings::forget();
        putenv('CANDY_CODE_DISABLE_MOUSE=1');
        self::assertSame(MouseMode::Off, $app->frameMouseMode(), 'a disabled mouse is off, hover or not');
    }

    public function testADashboardFrameDeclaresTheMouseModeInsteadOfKeepingTheLastOne(): void
    {
        // A frame that declares no mouse mode keeps whatever the terminal was
        // last told. A menu opens on the main frame (motion floods on), the
        // user moves to the agent dashboard and closes it there: the flood
        // must end with the menu, not run until the next main frame.
        SessionSettings::apply(['mouseHover' => false]);
        UiSettings::forget();

        $app = $this->app();
        [$app] = $app->update(new KeyMsg(KeyType::F10));
        self::assertSame(MouseMode::AllMotion, $this->view($app)['mode'], 'fixture: the open menu arms motion on the main frame');

        $dashboard = $app->withPane(Pane::Agents);
        self::assertSame(MouseMode::AllMotion, $this->view($dashboard)['mode'], 'the dashboard carries the law too: the menu is still open');

        MenuBar::closeMenu();
        self::assertSame(MouseMode::CellMotion, $this->view($dashboard)['mode'], 'closing the menu lands the steady mode on the screen in view');

        SessionSettings::reset();
        UiSettings::forget();
    }

    public function testSlidingTheLitRowInsideAnOpenMenuCostsNoFullRender(): void
    {
        $app = $this->app();
        $this->view($app);
        [$app] = $app->update(new KeyMsg(KeyType::F10));
        $this->view($app);
        self::assertSame(2, HoverFrame::fullRenders(), 'opening a menu is a real change: it renders');

        // Sweep the pointer down EVERY row of the open menu and then back
        // up a few, so the slide covers child previews appearing AND
        // vanishing — the shapes a cached base with baked panel bytes
        // would strand. After each chained slide, a forced full render of
        // the same state must agree byte for byte.
        $rowZones = [];
        for ($k = 1; $k <= 12; ++$k) {
            $zone = TuiRenderer::chromeScanner()->get('menuitem:' . $k);
            if ($zone === null) {
                break;
            }
            $rowZones[] = $zone;
        }
        self::assertGreaterThanOrEqual(3, count($rowZones), 'fixture: the opened menu offers a row sweep');

        $full = 2;
        $overlay = 0;
        foreach ([...$rowZones, ...array_slice(array_reverse($rowZones), 0, 2)] as $n => $row) {
            [$app] = $app->update($this->hoverAt($row->startCol + 2, $row->startRow));
            if (!HoverState::wasRowChange()) {
                continue; // the row was already lit: an inert crossing
            }

            $lit = $this->view($app);
            $overlay++;
            self::assertSame($full, HoverFrame::fullRenders(), "row slide {$n} cost no full render");
            self::assertSame($overlay, HoverFrame::overlayRenders(), "row slide {$n} spliced over the cached base");

            [$forced] = $app->update(new WindowSizeMsg(self::FRAME_COLS, self::FRAME_ROWS));
            self::assertSame($lit['body'], $this->view($forced)['body'], "the splice agrees with a re-render at row {$n}");
            $app = $forced;
            $full++;
        }
        self::assertGreaterThan(3, $overlay, 'the sweep really chained several slides');
    }

    public function testSlidingTheLitRowRemarksThePanelsWithoutRenderingTheBarAgain(): void
    {
        $app = $this->app();
        $this->view($app);
        [$app] = $app->update(new KeyMsg(KeyType::F10));
        $this->view($app);

        $rowZones = [];
        for ($k = 1; $k <= 12; ++$k) {
            $zone = TuiRenderer::chromeScanner()->get('menuitem:' . $k);
            if ($zone === null) {
                break;
            }
            $rowZones[] = $zone;
        }
        self::assertGreaterThanOrEqual(3, count($rowZones), 'fixture: the opened menu offers a row sweep');
        $title = TuiRenderer::chromeScanner()->get('menu:1');
        self::assertNotNull($title, 'fixture: the bar is marked');

        $marks = TuiRenderer::barMarks();
        $slides = 0;
        foreach ($rowZones as $row) {
            [$app] = $app->update($this->hoverAt($row->startCol + 2, $row->startRow));
            if (!HoverState::wasRowChange()) {
                continue;
            }
            $this->view($app);
            ++$slides;
            self::assertSame($marks, TuiRenderer::barMarks(), 'a highlight move re-marks the panels only, not the bar');
            self::assertEquals($title, TuiRenderer::chromeScanner()->get('menu:1'), 'the bar keeps its zones from the full render');
            self::assertNotNull(TuiRenderer::chromeScanner()->get($rowZones[0]->id), 'the panel rows are re-marked');
        }
        self::assertGreaterThan(1, $slides, 'fixture: the sweep chained several slides');

        [$forced] = $app->update(new WindowSizeMsg(self::FRAME_COLS, self::FRAME_ROWS));
        $this->view($forced);
        self::assertGreaterThan($marks, TuiRenderer::barMarks(), 'a full render still marks the bar');
    }

    private function app(): App
    {
        TuiRenderer::setSize(self::FRAME_COLS, self::FRAME_ROWS);
        [$app] = App::new($this->provider, 'test-model')
            ->withChat(new Chat(history: [
                Message::user('run it'),
                Message::assistant('')->withToolResults([new ToolResult(name: 'Bash', result: "line one\nline two", id: 'call_hover')]),
            ]))
            ->update(new WindowSizeMsg(self::FRAME_COLS, self::FRAME_ROWS));

        return $app;
    }

    /** @return array{body: string, revision: int, mode: ?MouseMode} */
    private function view(App $app): array
    {
        $view = $app->view();
        self::assertInstanceOf(View::class, $view);

        return ['body' => $view->body, 'revision' => $app->revision(), 'mode' => $view->mouseMode];
    }

    private function chatZone(string $prefix): Zone
    {
        $zone = LiveRenderer::scanner()->get($prefix);
        if ($zone === null) {
            $zones = LiveRenderer::scanner()->prefixed($prefix);
            $zone = $zones === [] ? null : reset($zones);
        }
        self::assertInstanceOf(Zone::class, $zone, "fixture: the chat frame marks {$prefix}");

        return $zone;
    }

    /** @return array{0: int, 1: int} the zone's first cell in frame cells */
    private function absolute(Zone $zone): array
    {
        [$col, $row] = LiveRenderer::zoneOrigin();

        return [$zone->startCol + $col, $zone->startRow + $row];
    }

    private function hoverAt(int $x, int $y): MouseMotionMsg
    {
        return new MouseMotionMsg($x, $y, MouseButton::None, MouseAction::Motion);
    }
}
