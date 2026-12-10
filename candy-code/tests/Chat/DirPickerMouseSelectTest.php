<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tui\DirectoryPicker\DirectoryPicker;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Scan;
use SugarCraft\Mouse\Zone;

/**
 * D23 (plan :203): with the `/new` folder picker up, a click on one of its
 * painted rows moves the highlight — and nothing else does. The picker takes
 * the whole overlay slot, so while it is up every other zone on screen is
 * swallowed the same way the session picker swallows the background
 * (E744 WS4 law), and the click matches the keyboard path it stands beside:
 * selection only, never activation.
 */
final class DirPickerMouseSelectTest extends TestCase
{
    private const VARS = ['CANDY_CODE_DISABLE_MOUSE', 'CANDY_CODE_DISABLE_MOUSE_CLICKS'];

    private string $dir;

    private string $root;

    protected function setUp(): void
    {
        foreach (self::VARS as $var) {
            \putenv($var);
        }
        $this->dir = (string) \realpath(\sys_get_temp_dir()) . '/cm2-dirmouse-chat-' . \bin2hex(\random_bytes(6));
        $this->root = $this->dir . '/project';
        foreach (['alpha', 'beta', 'gamma'] as $sub) {
            \mkdir($this->root . '/' . $sub, 0o700, true);
        }
        Renderer::scanner()->clear();
        $this->resetCm2Tracker();
    }

    protected function tearDown(): void
    {
        foreach (self::VARS as $var) {
            \putenv($var);
        }
        foreach (['alpha', 'beta', 'gamma'] as $sub) {
            @\chmod($this->root . '/' . $sub, 0o700);
        }
        ProtocolFixture::removeTree($this->dir);
        Renderer::scanner()->clear();
        $this->resetCm2Tracker();
    }

    public function testEveryPaintedRowIsRegistered(): void
    {
        $chat = $this->pickerUp(120, 40);
        Renderer::render($chat);

        foreach ([0, 1, 2, 3] as $row) {
            $zone = Renderer::scanner()->get(Renderer::DIR_ROW_ZONE_PREFIX . $row);
            self::assertInstanceOf(Zone::class, $zone, "row {$row} is clickable");
            self::assertSame($zone->startRow, $zone->endRow, 'one zone per row, no bleed');
        }
    }

    public function testClickSelectsTheRowItLandsOn(): void
    {
        $chat = $this->pickerUp(120, 40);
        Renderer::render($chat);
        $zone = Renderer::scanner()->get(Renderer::DIR_ROW_ZONE_PREFIX . 2);
        self::assertInstanceOf(Zone::class, $zone);

        [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd, 'a row click answers with nothing but the move');
        self::assertNotNull($after->dirPicker(), 'the picker stays up: a click selects, it does not choose');
        self::assertSame(2, $after->dirPicker()->selectedIndex());
        self::assertSame($chat->dirPicker()->path(), $after->dirPicker()->path(), 'no descent behind the click');
    }

    public function testClickMatchesTheKeyboardPath(): void
    {
        $clicked = $this->pickerUp(120, 40);
        Renderer::render($clicked);
        $zone = Renderer::scanner()->get(Renderer::DIR_ROW_ZONE_PREFIX . 1);
        self::assertInstanceOf(Zone::class, $zone);
        [$pressed] = $clicked->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$byMouse] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        $typed = $this->pickerUp(120, 40);
        [$byKeys] = $typed->update(new KeyMsg(KeyType::Down));

        self::assertSame($byKeys->dirPicker()->selectedIndex(), $byMouse->dirPicker()->selectedIndex());
    }

    public function testRightButtonChangesNothing(): void
    {
        $chat = $this->pickerUp(120, 40);
        Renderer::render($chat);
        $zone = Renderer::scanner()->get(Renderer::DIR_ROW_ZONE_PREFIX . 2);
        self::assertInstanceOf(Zone::class, $zone);

        [$after] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Right, MouseAction::Press));
        self::assertSame(0, $after->dirPicker()->selectedIndex());
    }

    public function testTheContextMeterIsSwallowedWhileThePickerIsUp(): void
    {
        // Hand-marked so the pin does not depend on the status bar geometry:
        // with the capture arm in place the meter click answers nothing and
        // changes nothing; strip the arm and it dispatches a DockPaneMsg
        // behind the picker's back.
        $chat = $this->pickerUp(120, 40);
        Renderer::scanner()->scan(Mark::zone(Renderer::CTXMETER_ZONE, ' [ctx] '), 40);
        $zone = Renderer::scanner()->get(Renderer::CTXMETER_ZONE);
        self::assertInstanceOf(Zone::class, $zone);

        [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd, 'the picker owns the frame; the meter answers nothing from under it');
        self::assertSame($chat, $after);
    }

    public function testTheContextMeterStillAnswersWithThePickerClosed(): void
    {
        $chat = (new Chat(inputBuf: 'x'))->withSize(120, 40);
        Renderer::scanner()->scan(Mark::zone(Renderer::CTXMETER_ZONE, ' [ctx] '), 40);
        $zone = Renderer::scanner()->get(Renderer::CTXMETER_ZONE);
        self::assertInstanceOf(Zone::class, $zone);

        [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertNotNull($cmd, 'negative control: the meter works when nothing captures');
    }

    public function testARowOutsideThePaintedWindowSelectsNothing(): void
    {
        // body = max(1, 8 - 7) = 1, End puts the window on row 3 only — a
        // hand-marked dir-row:1 is a zone the whitelist never painted.
        $chat = $this->pickerUp(120, 8);
        [$chat] = $chat->update(new KeyMsg(KeyType::End));
        self::assertSame(3, $chat->dirPicker()->selectedIndex());

        Renderer::scanner()->scan(Mark::zone(Renderer::DIR_ROW_ZONE_PREFIX . '1', ' stale row '), 40);
        $zone = Renderer::scanner()->get(Renderer::DIR_ROW_ZONE_PREFIX . '1');
        self::assertInstanceOf(Zone::class, $zone);

        [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(3, $after->dirPicker()->selectedIndex(), 'a stale id selects nothing');
    }

    public function testANonNumericRowIdSelectsNothing(): void
    {
        $chat = $this->pickerUp(120, 40);
        Renderer::scanner()->scan(Mark::zone(Renderer::DIR_ROW_ZONE_PREFIX . '2abc', ' forged row '), 40);
        $zone = Renderer::scanner()->get(Renderer::DIR_ROW_ZONE_PREFIX . '2abc');
        self::assertInstanceOf(Zone::class, $zone);

        [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(0, $after->dirPicker()->selectedIndex());
    }

    public function testClicksDisabledHideTheZonesAndTheClick(): void
    {
        $chat = $this->pickerUp(120, 40);
        \putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');
        try {
            Renderer::render($chat);
            self::assertNull(Renderer::scanner()->get(Renderer::DIR_ROW_ZONE_PREFIX . '1'));

            Renderer::scanner()->scan(Mark::zone(Renderer::DIR_ROW_ZONE_PREFIX . '1', ' marked anyway '), 40);
            $zone = Renderer::scanner()->get(Renderer::DIR_ROW_ZONE_PREFIX . '1');
            self::assertInstanceOf(Zone::class, $zone);
            [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
            [$after, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));
            self::assertNull($cmd);
            self::assertSame(0, $after->dirPicker()->selectedIndex());
        } finally {
            \putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');
        }
    }

    public function testTheWheelStillScrollsThePicker(): void
    {
        $chat = $this->pickerUp(120, 40);
        [$after, $cmd] = $chat->update(new MouseWheelMsg(10, 10, MouseButton::WheelDown, MouseAction::Press));

        self::assertNull($cmd);
        self::assertSame(1, $after->dirPicker()->selectedIndex());
    }

    public function testMarkingTheRowsNeverReachesTheRenderedFrame(): void
    {
        $chat = $this->pickerUp(120, 40);
        $marked = Renderer::render($chat);
        \putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');
        try {
            $plain = Renderer::render($chat);
        } finally {
            \putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');
        }

        self::assertSame(
            self::stripSgrCm2(Scan::strip($plain)),
            self::stripSgrCm2(Scan::strip($marked)),
            'sentinels are invisible: the marked and unmarked frames are the same cells',
        );
    }

    private function pickerUp(int $cols, int $rows): Chat
    {
        return (new Chat(inputBuf: 'x', dirPicker: DirectoryPicker::open($this->root)))->withSize($cols, $rows);
    }

    private function resetCm2Tracker(): void
    {
        (new ReflectionProperty(Chat::class, 'clickTracker'))->setValue(null, null);
    }

    private static function stripSgrCm2(string $text): string
    {
        return (string) \preg_replace('/\x1b\[[0-9;]*m/', '', $text);
    }
}
