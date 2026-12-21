<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;

/**
 * Maps key events onto the Table's shared intent surface.
 *
 * TableKeyMap is the vocabulary layer of the TEA path: every transition the
 * Table accepts is an intent message in SugarCraft\Table, and this map
 * turns input events into those intents so keys and mouse arrive at the same
 * dispatch in {@see \SugarCraft\Table\Table::step()}. Unhandled events resolve
 * to null and pass through — the Table consumes exactly what the map names.
 *
 * Keyboard: arrows, PgUp/PgDn, Home/End and the vim family (j/k/h/l, G, the
 * space bar, n/p) drive cursor and page motion; h/l pan the columns. Cursor
 * motion (not viewport scroll) is the mapped answer for arrows and j/k: the
 * table follows its cursor, so followCursor() keeps the window in step — the
 * same movement upstream bubble-table's key handler gives. Viewport-only
 * scrolling stays available as ScrollByMsg (the wheel's landing point) and
 * through the imperative handleScrollKey() (OG-4/ST-22, unchanged).
 * Releases, ctrl/alt chords (host command territory) and shift on named keys
 * resolve to null, mirroring the sugar-widgets Menu doctrine; shift-carrying
 * characters ('G') ride the rune instead.
 *
 * Mouse: wheel notches resolve to {@see ScrollByMsg} (position-free, so the
 * map can answer them directly). Raw clicks CANNOT be resolved here: mouse
 * coordinates are terminal-absolute and a table embedded in a pane does not
 * know its screen origin. A host without sugar-mouse zones hit-tests the
 * click itself and sends the row's {@see ClickRowMsg}; a host WITH zones
 * routes the Manager-wrapped MsgZoneInBounds to update(), where the table's
 * own stamped row/header ids resolve into the same ClickRowMsg and
 * SortColumnMsg intents (the geometry hit-test lives in Table::step(); the
 * map stays pure input grammar). Either path lands on the intent a key
 * reaches, which is what "click and scroll wired through the same intents"
 * means.
 *
 * Two string vocabularies, deliberately disjoint (ST-18 / sugar-table-008):
 * the Table's imperative roster (Table::KEY_ARROW_UP … KEY_END) is scroll-only,
 * and the cursor path spells its own constants ({@see self::CURSOR_UP} …
 * {@see self::CURSOR_END}) that resolve through {@see self::forName()}. No
 * spelling serves both paths: a Table::KEY_* name given to forName() returns
 * null, a CURSOR_* name given to handleScrollKey() is a no-op. The KeyMsg
 * event path is untouched — arrows and Home/End as events stay cursor motion,
 * exactly what followCursor() reveals.
 *
 * Original SugarCraft work.
 */
final class TableKeyMap
{
    private function __construct()
    {
    }

    /**
     * Resolve one input message to the Table intent it means, or null when
     * the map has no answer (and the Table should let the message pass).
     *
     * Intent messages resolve to themselves, so update() can take either the
     * raw event or the intent as one uniform ingress.
     */
    public static function resolve(Msg $msg): ?Msg
    {
        if (self::isIntent($msg)) {
            return $msg;
        }

        return match (true) {
            $msg instanceof KeyMsg => self::forKey($msg),
            $msg instanceof MouseWheelMsg => self::forWheel($msg),
            default => null,
        };
    }

    /**
     * Cursor vocabulary for string ingress — the TEA path's own constants.
     *
     * ST-18 split (sugar-table-008): these spellings move the row cursor
     * through {@see self::forName()}; the imperative viewport scroll keeps the
     * Table::KEY_* roster for
     * {@see \SugarCraft\Table\Table::handleScrollKey()}. Hard-switch pre-1.0
     * (dated 2026-12-21): forName() used to fold the Table::KEY_* names onto
     * these intents, so one spelling scrolled on the imperative path and
     * moved the cursor on this one.
     */
    public const CURSOR_UP        = 'cursorUp';
    public const CURSOR_DOWN      = 'cursorDown';
    public const CURSOR_PAGE_UP   = 'cursorPageUp';
    public const CURSOR_PAGE_DOWN = 'cursorPageDown';
    public const CURSOR_HOME      = 'cursorHome';
    public const CURSOR_END       = 'cursorEnd';

    /**
     * Map the cursor string roster (the TableKeyMap::CURSOR_* spellings) onto
     * intents. Unknown names — plain host-defined keys, and the Table::KEY_*
     * scroll spellings, which are scroll-only since the ST-18 split — return
     * null.
     */
    public static function forName(string $name): ?Msg
    {
        return match (\strtolower($name)) {
            'cursorup' => new RowPrevMsg(),
            'cursordown' => new RowNextMsg(),
            'cursorpageup' => new PagePrevMsg(),
            'cursorpagedown' => new PageNextMsg(),
            'cursorhome' => new RowFirstMsg(),
            'cursorend' => new RowLastMsg(),
            default => null,
        };
    }

    /**
     * True for the Table's own intent messages (the resolve() gate). Public:
     * hosts building mixed ingress (intent queues, zone hit-tests) ask the
     * same question the map asks; ruled in BareAccessorEraTest's keeper
     * roster — "isIntent" is the question, and a bare form would read as the
     * answer.
     */
    public static function isIntent(Msg $msg): bool
    {
        return $msg instanceof RowNextMsg
            || $msg instanceof RowPrevMsg
            || $msg instanceof RowFirstMsg
            || $msg instanceof RowLastMsg
            || $msg instanceof PageNextMsg
            || $msg instanceof PagePrevMsg
            || $msg instanceof ScrollColumnMsg
            || $msg instanceof ScrollByMsg
            || $msg instanceof ToggleCheckMsg
            || $msg instanceof SortColumnMsg
            || $msg instanceof ClearSortMsg
            || $msg instanceof ClickRowMsg;
    }

    private static function forKey(KeyMsg $msg): ?Msg
    {
        // A release is not a request to move; chords belong to the host.
        if ($msg instanceof KeyReleaseMsg || $msg->ctrl || $msg->alt) {
            return null;
        }

        if ($msg->type === KeyType::Char) {
            // Shift-carrying characters ride the rune ('G'); a bare rune is
            // exactly what the match sees.
            return match ($msg->rune) {
                'j' => new RowNextMsg(),
                'k' => new RowPrevMsg(),
                'h' => new ScrollColumnMsg(-1),
                'l' => new ScrollColumnMsg(1),
                'G' => new RowLastMsg(),
                ' ' => new ToggleCheckMsg(),
                'n' => new PageNextMsg(),
                'p' => new PagePrevMsg(),
                default => null,
            };
        }

        // Shift on a named key is not part of the Table vocabulary.
        if ($msg->shift) {
            return null;
        }

        return match ($msg->type) {
            KeyType::Up => new RowPrevMsg(),
            KeyType::Down => new RowNextMsg(),
            KeyType::Left => new ScrollColumnMsg(-1),
            KeyType::Right => new ScrollColumnMsg(1),
            KeyType::PageUp => new PagePrevMsg(),
            KeyType::PageDown => new PageNextMsg(),
            KeyType::Home => new RowFirstMsg(),
            KeyType::Space => new ToggleCheckMsg(),
            KeyType::End => new RowLastMsg(),
            default => null,
        };
    }

    private static function forWheel(MouseWheelMsg $msg): ?Msg
    {
        // The wheel direction rides the button; motion is never a notch.
        if ($msg->action === MouseAction::Motion) {
            return null;
        }

        return match ($msg->button) {
            MouseButton::WheelUp => new ScrollByMsg(-1),
            MouseButton::WheelDown => new ScrollByMsg(1),
            default => null,
        };
    }
}
