<?php

declare(strict_types=1);

namespace SugarCraft\Table\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\KeyRepeatMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Table\ClearSortMsg;
use SugarCraft\Table\ClickRowMsg;
use SugarCraft\Table\PageNextMsg;
use SugarCraft\Table\PagePrevMsg;
use SugarCraft\Table\RowFirstMsg;
use SugarCraft\Table\RowLastMsg;
use SugarCraft\Table\RowNextMsg;
use SugarCraft\Table\RowPrevMsg;
use SugarCraft\Table\ScrollByMsg;
use SugarCraft\Table\ScrollColumnMsg;
use SugarCraft\Table\SortColumnMsg;
use SugarCraft\Table\TableKeyMap;
use SugarCraft\Table\ToggleCheckMsg;

/**
 * The vocabulary layer alone: which events resolve to which intents, and the
 * pass-through law (null = the Table was never addressed). State transitions
 * live in TableTeaUpdateTest; this file never touches a Table.
 */
final class TableKeyMapTest extends TestCase
{
    public function testTheCursorStringRosterResolvesOntoCursorIntents(): void
    {
        $this->assertInstanceOf(RowPrevMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_UP));
        $this->assertInstanceOf(RowNextMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_DOWN));
        $this->assertInstanceOf(PagePrevMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_PAGE_UP));
        $this->assertInstanceOf(PageNextMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_PAGE_DOWN));
        $this->assertInstanceOf(RowFirstMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_HOME));
        $this->assertInstanceOf(RowLastMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_END));
    }

    public function testForNameIsCaseInsensitiveAndRefusesUnknownNames(): void
    {
        $this->assertInstanceOf(RowLastMsg::class, TableKeyMap::forName('CURSOREND'));
        $this->assertInstanceOf(RowNextMsg::class, TableKeyMap::forName('CursorDown'));
        $this->assertNull(TableKeyMap::forName('Enter'));
        $this->assertNull(TableKeyMap::forName(''));
        $this->assertNull(TableKeyMap::forName('ctrl+c'));
    }

    public function testScrollSpellingsAreRefusedByTheCursorRoster(): void
    {
        // ST-18 split: the Table::KEY_* roster is scroll-only; forName() no
        // longer folds it onto cursor intents.
        foreach (['arrowUp', 'ArrowDown', 'pageUp', 'PageDown', 'home', 'HOME', 'end', 'End'] as $spelling) {
            $this->assertNull(TableKeyMap::forName($spelling), $spelling);
        }
    }

    public function testNamedKeysResolveToTheCursorVocabulary(): void
    {
        $this->assertInstanceOf(RowPrevMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Up)));
        $this->assertInstanceOf(RowNextMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Down)));
        $this->assertInstanceOf(ScrollColumnMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Left)));
        $this->assertInstanceOf(ScrollColumnMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Right)));
        $this->assertInstanceOf(PagePrevMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::PageUp)));
        $this->assertInstanceOf(PageNextMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::PageDown)));
        $this->assertInstanceOf(RowFirstMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Home)));
        $this->assertInstanceOf(RowLastMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::End)));
        $this->assertInstanceOf(ToggleCheckMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Space)));
    }

    public function testLeftRightDeltaCarriesDirection(): void
    {
        $this->assertSame(-1, (TableKeyMap::resolve(new KeyMsg(KeyType::Left)) ?? throw new \RuntimeException('mapped'))->delta);
        $this->assertSame(1, (TableKeyMap::resolve(new KeyMsg(KeyType::Right)) ?? throw new \RuntimeException('mapped'))->delta);
    }

    public function testVimRunesResolveAndShiftCarriesTheCapitalRune(): void
    {
        $this->assertInstanceOf(RowNextMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'j')));
        $this->assertInstanceOf(RowPrevMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'k')));
        $this->assertInstanceOf(ScrollColumnMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'h')));
        $this->assertInstanceOf(ScrollColumnMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'l')));
        $this->assertInstanceOf(RowLastMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'G', false, false, true)));
        $this->assertInstanceOf(ToggleCheckMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, ' ')));
        $this->assertInstanceOf(PageNextMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'n')));
        $this->assertInstanceOf(PagePrevMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'p')));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'x')));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'g')));
    }

    public function testReleasesAndChordsAreNotAddressedToTheTable(): void
    {
        $this->assertNull(TableKeyMap::resolve(new KeyReleaseMsg(KeyType::Down)));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Down, '', false, true)));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'j', true)));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'j', false, true)));
        // Shift on a named key stays outside the vocabulary; on Char the
        // rune itself carries it (tested above with 'G').
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Down, '', false, false, true)));
    }

    public function testKeyRepeatStillResolvesLikeAPress(): void
    {
        // Repeat is a key event the table may answer; only releases opt out.
        $this->assertInstanceOf(RowNextMsg::class, TableKeyMap::resolve(new KeyRepeatMsg(KeyType::Down)));
    }

    public function testWheelNotchesBecomeScrollByAndNothingElse(): void
    {
        $this->assertInstanceOf(ScrollByMsg::class, TableKeyMap::resolve(new MouseWheelMsg(0, 0, MouseButton::WheelUp, MouseAction::Press)));
        $this->assertSame(-1, (TableKeyMap::resolve(new MouseWheelMsg(0, 0, MouseButton::WheelUp, MouseAction::Press)) ?? throw new \RuntimeException('mapped'))->delta);
        $this->assertSame(1, (TableKeyMap::resolve(new MouseWheelMsg(0, 0, MouseButton::WheelDown, MouseAction::Press)) ?? throw new \RuntimeException('mapped'))->delta);
        $this->assertNull(TableKeyMap::resolve(new MouseWheelMsg(0, 0, MouseButton::WheelDown, MouseAction::Motion)));
        $this->assertNull(TableKeyMap::resolve(new MouseWheelMsg(0, 0, MouseButton::Left, MouseAction::Press)));
    }

    public function testRawClicksAreNeverResolvedByTheMap(): void
    {
        // Coordinates are terminal-absolute; only the host can name a row.
        $this->assertNull(TableKeyMap::resolve(new MouseClickMsg(4, 10, MouseButton::Left, MouseAction::Press)));
        $this->assertNull(TableKeyMap::resolve(new MouseClickMsg(4, 10, MouseButton::Left, MouseAction::Release)));
        $this->assertNull(TableKeyMap::resolve(new MouseMotionMsg(4, 10, MouseButton::Left, MouseAction::Motion)));
    }

    public function testIntentsResolveToThemselves(): void
    {
        foreach ($this->allIntents() as $intent) {
            $this->assertSame($intent, TableKeyMap::resolve($intent), $intent::class . ' must pass through by identity');
        }
    }

    public function testForeignMessagesResolveToNull(): void
    {
        $this->assertNull(TableKeyMap::resolve(new QuitMsg()));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Enter)));
    }

    /**
     * @return list<\SugarCraft\Core\Msg>
     */
    private function allIntents(): array
    {
        return [
            new RowNextMsg(),
            new RowPrevMsg(),
            new RowFirstMsg(),
            new RowLastMsg(),
            new PageNextMsg(),
            new PagePrevMsg(),
            new ScrollColumnMsg(),
            new ScrollByMsg(),
            new ToggleCheckMsg(),
            new SortColumnMsg('id'),
            new ClearSortMsg(),
            new ClickRowMsg(0),
        ];
    }


    public function testIsIntentAnswersThePublicRoster(): void
    {
        $intents = [
            new \SugarCraft\Table\RowNextMsg(),
            new \SugarCraft\Table\RowPrevMsg(),
            new \SugarCraft\Table\RowFirstMsg(),
            new \SugarCraft\Table\RowLastMsg(),
            new \SugarCraft\Table\PageNextMsg(),
            new \SugarCraft\Table\PagePrevMsg(),
            new \SugarCraft\Table\ScrollColumnMsg(),
            new \SugarCraft\Table\ScrollByMsg(),
            new \SugarCraft\Table\ToggleCheckMsg(),
            new \SugarCraft\Table\SortColumnMsg('x'),
            new \SugarCraft\Table\ClearSortMsg(),
            new \SugarCraft\Table\ClickRowMsg(1),
        ];
        foreach ($intents as $intent) {
            $this->assertTrue(TableKeyMap::isIntent($intent), $intent::class . ' is table grammar');
            $this->assertSame($intent, TableKeyMap::resolve($intent), 'intents pass through unchanged');
        }

        $foreign = [
            new KeyMsg(KeyType::Down),
            new MouseWheelMsg(1, 1, MouseButton::WheelDown, MouseAction::Press),
            new \SugarCraft\Core\Msg\QuitMsg(),
            new \SugarCraft\Table\RowSelectedMsg(0),
        ];
        foreach ($foreign as $msg) {
            $this->assertFalse(TableKeyMap::isIntent($msg), $msg::class . ' is not an intent');
        }
    }
}
