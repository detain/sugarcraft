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
 * The string spellings the Table's own imperative keys use
 * (Table::KEY_ARROW_UP … KEY_END) resolve through {@see self::forName()}, so a
 * host running either input style reaches the identical transitions.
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
     * Map the Table's string key roster (the Table::KEY_* spellings) onto
     * intents. Unknown names — and plain host-defined keys the roster has no
     * opinion about — return null.
     */
    public static function forName(string $name): ?Msg
    {
        return match (\strtolower($name)) {
            'arrowup' => new RowPrevMsg(),
            'arrowdown' => new RowNextMsg(),
            'pageup' => new PagePrevMsg(),
            'pagedown' => new PageNextMsg(),
            'home' => new RowFirstMsg(),
            'end' => new RowLastMsg(),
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
