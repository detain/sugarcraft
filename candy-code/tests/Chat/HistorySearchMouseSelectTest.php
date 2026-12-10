<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tui\HistorySearch;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Scan;
use SugarCraft\Mouse\Zone;

/**
 * D23 (plan :203): the Ctrl+G history box answers clicks on its painted rows
 * and takes the whole frame while it is up — the picker law, row-for-row —
 * plus the wheel parity its folder-picker sibling already had: the list under
 * the pointer is the scroll context. Accept still belongs to Enter alone.
 */
final class HistorySearchMouseSelectTest extends TestCase
{
    private const VARS = ['CANDY_CODE_DISABLE_MOUSE', 'CANDY_CODE_DISABLE_MOUSE_CLICKS'];

    /** @var list<string> oldest-first: open() reverses, so the hit list is three, two, one */
    private const ROWS = ['one', 'two', 'three'];

    protected function setUp(): void
    {
        foreach (self::VARS as $var) {
            \putenv($var);
        }
        Renderer::scanner()->clear();
        $this->resetCm2HistTracker();
    }

    protected function tearDown(): void
    {
        foreach (self::VARS as $var) {
            \putenv($var);
        }
        Renderer::scanner()->clear();
        $this->resetCm2HistTracker();
    }

    public function testEveryPaintedRowIsRegistered(): void
    {
        $chat = $this->searchUp(120, 40);
        Renderer::render($chat);

        foreach ([0, 1, 2] as $row) {
            $zone = Renderer::scanner()->get(Renderer::HIST_ROW_ZONE_PREFIX . $row);
            self::assertInstanceOf(Zone::class, $zone, "row {$row} is clickable");
            self::assertSame($zone->startRow, $zone->endRow, 'one zone per row, no bleed');
        }
    }

    public function testClickSelectsTheRowItLandsOn(): void
    {
        $chat = $this->searchUp(120, 40);
        Renderer::render($chat);
        $zone = Renderer::scanner()->get(Renderer::HIST_ROW_ZONE_PREFIX . 2);
        self::assertInstanceOf(Zone::class, $zone);

        [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd, 'accept is Enter alone; a click hands back nothing but the move');
        self::assertNotNull($after->historySearch(), 'the box stays up and the draft stays seeded');
        self::assertSame(2, $after->historySearch()->selectedIndex());
    }

    public function testClickMatchesTheKeyboardPath(): void
    {
        $clicked = $this->searchUp(120, 40);
        Renderer::render($clicked);
        $zone = Renderer::scanner()->get(Renderer::HIST_ROW_ZONE_PREFIX . 1);
        self::assertInstanceOf(Zone::class, $zone);
        [$pressed] = $clicked->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$byMouse] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        $typed = $this->searchUp(120, 40);
        [$byKeys] = $typed->update(new KeyMsg(KeyType::Down));

        self::assertSame($byKeys->historySearch()->selectedIndex(), $byMouse->historySearch()->selectedIndex());
    }

    public function testTheContextMeterIsSwallowedWhileTheBoxIsUp(): void
    {
        $chat = $this->searchUp(120, 40);
        Renderer::scanner()->scan(Mark::zone(Renderer::CTXMETER_ZONE, ' [ctx] '), 40);
        $zone = Renderer::scanner()->get(Renderer::CTXMETER_ZONE);
        self::assertInstanceOf(Zone::class, $zone);

        [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd, 'the box owns the frame; the meter answers nothing from under it');
        self::assertSame($chat, $after);
    }

    public function testARowOutsideThePaintedWindowSelectsNothing(): void
    {
        $chat = $this->searchUp(120, 8);
        // body = max(1, 8 - 5) = 3, three rows fit the first screen; after
        // Down x3 the window is [1, 4) and row 0 is scrolled away.
        for ($i = 0; $i < 2; $i++) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Down));
        }

        Renderer::scanner()->scan(Mark::zone(Renderer::HIST_ROW_ZONE_PREFIX . '9', ' stale row '), 40);
        $zone = Renderer::scanner()->get(Renderer::HIST_ROW_ZONE_PREFIX . '9');
        self::assertInstanceOf(Zone::class, $zone);

        [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(2, $after->historySearch()->selectedIndex(), 'a stale id selects nothing');
    }

    public function testANonNumericRowIdSelectsNothing(): void
    {
        $chat = $this->searchUp(120, 40);
        Renderer::scanner()->scan(Mark::zone(Renderer::HIST_ROW_ZONE_PREFIX . '2abc', ' forged row '), 40);
        $zone = Renderer::scanner()->get(Renderer::HIST_ROW_ZONE_PREFIX . '2abc');
        self::assertInstanceOf(Zone::class, $zone);

        [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(0, $after->historySearch()->selectedIndex());
    }

    public function testTheWheelScrollsTheRowsAndSurvivesClose(): void
    {
        $chat = $this->searchUp(120, 40);
        [$after, $cmd] = $chat->update(new MouseWheelMsg(10, 10, MouseButton::WheelDown, MouseAction::Press));
        self::assertNull($cmd);
        self::assertSame(1, $after->historySearch()->selectedIndex());

        [$back] = $after->update(new MouseWheelMsg(10, 10, MouseButton::WheelUp, MouseAction::Press));
        self::assertSame(0, $back->historySearch()->selectedIndex());

        // With the box gone the wheel belongs to the transcript again.
        $closed = $this->searchUp(120, 40);
        [$gone] = $closed->update(new KeyMsg(KeyType::Escape));
        self::assertNull($gone->historySearch());
        [$paged, $wheelCmd] = $gone->update(new MouseWheelMsg(10, 10, MouseButton::WheelDown, MouseAction::Press));
        self::assertNull($wheelCmd === null ? null : 'transcript scroll answers no command');
    }

    public function testClicksDisabledHideTheZonesAndTheClick(): void
    {
        $chat = $this->searchUp(120, 40);
        \putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');
        try {
            Renderer::render($chat);
            self::assertNull(Renderer::scanner()->get(Renderer::HIST_ROW_ZONE_PREFIX . '1'));

            Renderer::scanner()->scan(Mark::zone(Renderer::HIST_ROW_ZONE_PREFIX . '1', ' marked anyway '), 40);
            $zone = Renderer::scanner()->get(Renderer::HIST_ROW_ZONE_PREFIX . '1');
            self::assertInstanceOf(Zone::class, $zone);
            [$pressed] = $chat->update(new MouseClickMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Press));
            [$after, $cmd] = $pressed->update(new MouseReleaseMsg($zone->startCol, $zone->startRow, MouseButton::Left, MouseAction::Release));
            self::assertNull($cmd);
            self::assertSame(0, $after->historySearch()->selectedIndex());
        } finally {
            \putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');
        }
    }

    public function testMarkingTheRowsNeverReachesTheRenderedFrame(): void
    {
        $chat = $this->searchUp(120, 40);
        $marked = Renderer::render($chat);
        \putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');
        try {
            $plain = Renderer::render($chat);
        } finally {
            \putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');
        }

        self::assertSame(
            self::stripSgrCm2Hist(Scan::strip($plain)),
            self::stripSgrCm2Hist(Scan::strip($marked)),
            'sentinels are invisible: the marked and unmarked frames are the same cells',
        );
    }

    private function searchUp(int $cols, int $rows): Chat
    {
        return (new Chat(inputBuf: 'seed', historySearch: HistorySearch::open(self::ROWS, 'seed', 4)))->withSize($cols, $rows);
    }

    private function resetCm2HistTracker(): void
    {
        (new ReflectionProperty(Chat::class, 'clickTracker'))->setValue(null, null);
    }

    private static function stripSgrCm2Hist(string $text): string
    {
        return (string) \preg_replace('/\x1b\[[0-9;]*m/', '', $text);
    }
}
