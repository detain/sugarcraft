<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\Tui\Menu\ShellMenu;
use SugarCraft\Code\Tui\MessagePicker\MessagePicker;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Mouse\Zone;

/**
 * D23 (plan :203) MessagePicker rows under the mouse, end to end.
 *
 * The seat registers `msg-row:` spans on the picker's painted window and
 * App's shell leg lets a completed left-click on one of those zones through
 * to the shared chrome tracker; every other gesture over the box keeps the
 * C-TUI-3.d swallow. The pins below are the four discriminating halves:
 * a click selects (and only selects), the wheel answers the list, foreign
 * zones stay swallowed, and the marks never reach the painted bytes.
 *
 * @see App::handleShellMouse()
 * @see TuiRenderer::renderMessagePicker()
 */
final class MessagePickerMouseTest extends TestCase
{
    private const VARS = ['CANDY_CODE_DISABLE_MOUSE', 'CANDY_CODE_DISABLE_MOUSE_CLICKS'];

    /** Newest-first; painted top-to-bottom in this order. */
    private const PROMPTS = ['third', 'second', 'first'];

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

    public function testThePaintedRowsAreHitTestableZones(): void
    {
        $app = $this->pickerApp();
        $view = TuiRenderer::renderView($app, 100, 30);

        foreach (self::PROMPTS as $ordinal => $prompt) {
            [$col, $row] = $this->locate($view->body, $prompt);
            $zone = TuiRenderer::chromeZoneAt($col, $row);

            self::assertInstanceOf(Zone::class, $zone, "row '{$prompt}' must answer the mouse");
            self::assertSame(
                MessagePicker::ZONE_PREFIX . $ordinal,
                $zone->id,
                'ids ride the filtered ordinal, top row first',
            );
        }
    }

    public function testACompletedClickSelectsTheRowItLandsOn(): void
    {
        $app = $this->pickerApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->locate($view->body, 'first');

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd, 'a click hands back no command — activation stays Enter\'s');
        self::assertNotNull($after->messagePicker, 'the box stays open under the click');
        self::assertSame('first', $after->messagePicker->selectedRow()['prompt'] ?? null);
    }

    public function testClickAndKeyboardLandOnTheSameState(): void
    {
        $view = TuiRenderer::renderView($this->pickerApp(), 100, 30);
        [$col, $row] = $this->locate($view->body, 'second');

        [$clicked] = $this->pickerApp()->update(
            new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press),
        );
        [$clicked] = $clicked->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        $down = new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Down);
        [$typed] = $this->pickerApp()->update($down);

        self::assertSame(
            $typed->messagePicker->selectedRow(),
            $clicked->messagePicker->selectedRow(),
            'one row down from the top is exactly what ordinal 1 paints',
        );
    }

    public function testTheWheelMovesTheHighlightTheWayTheFolderPickerDoes(): void
    {
        $app = $this->pickerApp();

        [$down] = $app->update(new MouseWheelMsg(10, 10, MouseButton::WheelDown, MouseAction::Press));
        self::assertSame('second', $down->messagePicker->selectedRow()['prompt'] ?? null);

        [$up] = $down->update(new MouseWheelMsg(10, 10, MouseButton::WheelUp, MouseAction::Press));
        self::assertSame('third', $up->messagePicker->selectedRow()['prompt'] ?? null);

        // The keys' wrap law rides the wheel too — the picker's Up arm wraps.
        [$wrap] = $up->update(new MouseWheelMsg(10, 10, MouseButton::WheelUp, MouseAction::Press));
        self::assertSame('first', $wrap->messagePicker->selectedRow()['prompt'] ?? null);
    }

    public function testAReleaseOnAnotherRowSelectsNothing(): void
    {
        $app = $this->pickerApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$firstCol, $firstRow] = $this->locate($view->body, 'first');
        [$topCol, $topRow] = $this->locate($view->body, 'third');

        [$pressed] = $app->update(new MouseClickMsg($firstCol, $firstRow, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(
            new MouseReleaseMsg($topCol, $topRow, MouseButton::Left, MouseAction::Release),
        );

        self::assertNull($cmd);
        self::assertSame('third', $after->messagePicker->selectedRow()['prompt'] ?? null, 'the press never paired');
    }

    public function testTheRightButtonStandsDown(): void
    {
        $app = $this->pickerApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->locate($view->body, 'first');

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Right, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Right, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame('third', $after->messagePicker->selectedRow()['prompt'] ?? null);
    }

    public function testAClickOnForeignChromeStaysSwallowedWhileThePickerIsUp(): void
    {
        $app = $this->pickerApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->locate($view->body, $this->menuName(1));

        $zone = TuiRenderer::chromeZoneAt($col, $row);
        self::assertInstanceOf(Zone::class, $zone, 'the menu title is a real zone to hit');

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame('third', $after->messagePicker->selectedRow()['prompt'] ?? null, 'the picker ignored it');
    }

    public function testDisablingClicksStripsTheRowsFromTheHitMap(): void
    {
        $app = $this->pickerApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->locate($view->body, 'first');

        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');

        self::assertNull(TuiRenderer::chromeZoneAt($col, $row), 'the scan gate empties the chrome registry');
    }

    public function testMarkingTheRowsNeverTouchesThePaintedBytes(): void
    {
        $live = TuiRenderer::renderView($this->pickerApp(), 100, 30)->body;

        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');
        $unmarked = TuiRenderer::renderView($this->pickerApp(), 100, 30)->body;
        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');

        self::assertSame(
            str_contains($live, \chr(0xEE) . \chr(0x80) . \chr(0x80)),
            str_contains($unmarked, \chr(0xEE) . \chr(0x80) . \chr(0x80)),
            'zone sentinels belong to the scratch feed, never to the frame',
        );
        self::assertSame($live, $unmarked, 'clicks on or off, the picker paints the same bytes');
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function pickerApp(): App
    {
        return App::new($this->provider, 'test-model')
            ->withChat(new Chat())
            ->openMessagePicker(self::PROMPTS);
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
