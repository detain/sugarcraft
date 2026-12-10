<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\Tui\DiffReview\DiffReview;
use SugarCraft\Code\Tui\Menu\ShellMenu;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Zone;

/**
 * D23 (plan :203): the diff review's file list under the mouse, end to end.
 *
 * The seat registers `diff-file:` spans over the painted label column only
 * (C-TUI-2.e's paging wheel stays exactly as landed — "translated to the
 * model's own paging keys"); App's shell leg lets a completed left-click
 * on one of those zones through to the shared chrome tracker, and every
 * other gesture over the band keeps C-TUI-2.e's swallow. Selecting is all
 * a click answers: the base dial, the body page and closing stay keys.
 *
 * @see App::handleShellMouse()
 * @see TuiRenderer::renderDiffReview()
 * @see DiffReview::selectIndex()
 */
final class DiffReviewMouseTest extends TestCase
{
    private const VARS = ['CANDY_CODE_DISABLE_MOUSE', 'CANDY_CODE_DISABLE_MOUSE_CLICKS'];

    /** @var list<string> painted top-to-bottom in this order */
    private const PATHS = ['first', 'second', 'third'];

    private ProviderInterface $provider;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::VARS as $var) {
            putenv($var);
        }

        $this->provider = $this->createMock(ProviderInterface::class);
        $this->provider->method('name')->willReturn('TestProvider');

        TuiRenderer::resetSizeCache();
        LiveRenderer::scanner()->clear();
        LiveRenderer::setZoneOrigin(0, 0);
        $this->resetClickTracker();
        $this->resetChromeTracker();
    }

    protected function tearDown(): void
    {
        foreach (self::VARS as $var) {
            putenv($var);
        }

        TuiRenderer::resetSizeCache();
        LiveRenderer::scanner()->clear();
        LiveRenderer::setZoneOrigin(0, 0);
        $this->resetClickTracker();
        $this->resetChromeTracker();

        parent::tearDown();
    }

    public function testThePaintedFileRowsAreHitTestableZones(): void
    {
        $app = $this->reviewApp();
        $view = TuiRenderer::renderView($app, 100, 30);

        foreach (self::PATHS as $ordinal => $path) {
            [$col, $row] = $this->locate($view->body, $path);
            $zone = TuiRenderer::chromeZoneAt($col, $row);

            self::assertInstanceOf(Zone::class, $zone, "row '{$path}' must answer the mouse");
            self::assertSame(
                DiffReview::ZONE_PREFIX . $ordinal,
                $zone->id,
                'ids ride the absolute file index, top row first',
            );
        }
    }

    public function testACompletedClickSelectsTheRowItLandsOn(): void
    {
        $app = $this->reviewApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->locate($view->body, 'third');

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd, 'a click hands back no command — paging and closing stay keys');
        self::assertNotNull($after->diffReview, 'the review stays open under the click');
        self::assertSame(2, $after->diffReview->selectedIndex());
        self::assertSame(1, $after->diffReview->stepsBack(), 'the base dial never moved');
    }

    public function testClickAndKeyboardLandOnTheSameState(): void
    {
        $view = TuiRenderer::renderView($this->reviewApp(), 100, 30);
        [$col, $row] = $this->locate($view->body, 'second');

        [$clicked] = $this->reviewApp()->update(
            new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press),
        );
        [$clicked] = $clicked->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        [$typed] = $this->reviewApp()->update(new KeyMsg(KeyType::Down));

        self::assertSame(
            $typed->diffReview->selectedIndex(),
            $clicked->diffReview->selectedIndex(),
            'one row down is exactly what the second label paints',
        );
    }

    public function testTheWheelPagesTheBodyAsTheKeysDo(): void
    {
        $app = $this->reviewApp(long: 0);

        [$after, $cmd] = $app->update(new MouseWheelMsg(10, 10, MouseButton::WheelDown, MouseAction::Press));

        self::assertNull($cmd);
        self::assertSame(20, $after->diffReview->scroll(), 'PageDown through the model, 20 lines');
        self::assertSame(0, $after->diffReview->selectedIndex(), 'the wheel never moves the cursor');
    }

    public function testTheClickReturnsTheBodyToItsTop(): void
    {
        [$paged] = $this->reviewApp(long: 0)->update(
            new MouseWheelMsg(10, 10, MouseButton::WheelDown, MouseAction::Press),
        );
        $view = TuiRenderer::renderView($paged, 100, 30);
        [$col, $row] = $this->locate($view->body, 'third');

        [$pressed] = $paged->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(2, $after->diffReview->selectedIndex());
        self::assertSame(0, $after->diffReview->scroll(), 'a fresh file starts at its top');
    }

    public function testARowInThePatchColumnCarriesNoZone(): void
    {
        $app = $this->reviewApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->locate($view->body, 'index');

        self::assertNull(
            TuiRenderer::chromeZoneAt($col, $row),
            'the id spans the label column only — the patch stays unclickable ground',
        );

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(0, $after->diffReview->selectedIndex(), 'a click beside the list selects nothing');
    }

    public function testAStaleIndexZoneSelectsNothing(): void
    {
        $app = $this->reviewApp();
        TuiRenderer::renderView($app, 100, 30);
        TuiRenderer::chromeScanner()->scan(Mark::zone(DiffReview::ZONE_PREFIX . '99', 'stale row'), 100);
        $zone = TuiRenderer::chromeZoneAt(1, 1);

        self::assertInstanceOf(Zone::class, $zone, 'fixture: the hand-marked zone answers');

        [$pressed] = $app->update(new MouseClickMsg(1, 1, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg(1, 1, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(0, $after->diffReview->selectedIndex(), 'a row the model never painted selects nothing');
    }

    public function testAMalformedZoneIdSelectsNothing(): void
    {
        $app = $this->reviewApp();
        TuiRenderer::renderView($app, 100, 30);
        TuiRenderer::chromeScanner()->scan(Mark::zone(DiffReview::ZONE_PREFIX . '2abc', 'junk row'), 100);

        self::assertInstanceOf(Zone::class, TuiRenderer::chromeZoneAt(1, 1), 'fixture: the zone answers');

        [$pressed] = $app->update(new MouseClickMsg(1, 1, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg(1, 1, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(0, $after->diffReview->selectedIndex(), 'a half-digit tail is not a row either');
    }

    public function testAReleaseOnAnotherRowSelectsNothing(): void
    {
        $app = $this->reviewApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$lowCol, $lowRow] = $this->locate($view->body, 'third');
        [$topCol, $topRow] = $this->locate($view->body, 'first');

        [$pressed] = $app->update(new MouseClickMsg($lowCol, $lowRow, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(
            new MouseReleaseMsg($topCol, $topRow, MouseButton::Left, MouseAction::Release),
        );

        self::assertNull($cmd);
        self::assertSame(0, $after->diffReview->selectedIndex(), 'the press never paired');
    }

    public function testTheRightButtonStandsDown(): void
    {
        $app = $this->reviewApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->locate($view->body, 'third');

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Right, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Right, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(0, $after->diffReview->selectedIndex());
    }

    public function testAClickOnForeignChromeStaysSwallowedWhileTheReviewIsUp(): void
    {
        $app = $this->reviewApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->locate($view->body, $this->menuName(1));

        $zone = TuiRenderer::chromeZoneAt($col, $row);
        self::assertInstanceOf(Zone::class, $zone, 'the menu title is a real zone to hit');

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(0, $after->diffReview->selectedIndex(), 'the review ignored it');
    }

    public function testDisablingClicksStripsTheRowsFromTheHitMap(): void
    {
        $app = $this->reviewApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->locate($view->body, 'third');

        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');

        self::assertNull(TuiRenderer::chromeZoneAt($col, $row), 'the scan gate empties the chrome registry');
    }

    public function testMarkingTheRowsNeverTouchesThePaintedBytes(): void
    {
        $live = TuiRenderer::renderView($this->reviewApp(), 100, 30)->body;

        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');
        $unmarked = TuiRenderer::renderView($this->reviewApp(), 100, 30)->body;
        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');

        self::assertSame(
            str_contains($live, \chr(0xEE) . \chr(0x80) . \chr(0x80)),
            str_contains($unmarked, \chr(0xEE) . \chr(0x80) . \chr(0x80)),
            'zone sentinels belong to the scratch feed, never to the frame',
        );
        self::assertSame($live, $unmarked, 'clicks on or off, the review paints the same bytes');
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function reviewApp(int $long = -1): App
    {
        return App::new($this->provider, 'test-model')
            ->withChat(new Chat())
            ->openDiffReview($this->review(self::PATHS, $long));
    }

    /** @param list<string> $paths */
    private function review(array $paths, int $long = -1): DiffReview
    {
        $files = [];
        foreach ($paths as $index => $path) {
            $patch = $index === $long
                ? "diff --git a/{$path} b/{$path}\n" . implode("\n", array_map(
                    static fn (int $n): string => "+padded line {$n}",
                    range(1, 60),
                ))
                : "diff --git a/{$path} b/{$path}\nindex 1111111..2222222 100644\n--- a/{$path}\n+++ b/{$path}\n@@ -1 +1 @@\n-old\n+new\n";
            $files[] = ['status' => 'M', 'path' => $path, 'added' => 1, 'removed' => 0, 'patch' => $patch];
        }

        return DiffReview::open($files, 1, 2, false, 0);
    }

    /**
     * The display column and row of `$needle` in a rendered frame, 1-based.
     *
     * @return array{0: int, 1: int}
     */
    private function locate(string $frame, string $needle): array
    {
        foreach (explode("\n", $frame) as $index => $line) {
            $plain = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $line);
            $at = mb_strpos($plain, $needle);
            if ($at === false) {
                continue;
            }

            return [Width::string(mb_substr($plain, 0, $at)) + 1, $index + 1];
        }

        self::fail("frame does not contain '{$needle}'");
    }

    private function menuName(int $index): string
    {
        return ShellMenu::tree(null)->menus[$index - 1]->label;
    }

    private function resetClickTracker(): void
    {
        (new \ReflectionProperty(Chat::class, 'clickTracker'))->setValue(null, null);
    }

    private function resetChromeTracker(): void
    {
        (new \ReflectionProperty(App::class, 'chromeClickTracker'))->setValue(null, null);
    }
}
