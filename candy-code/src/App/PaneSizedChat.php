<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Tui\Components\ChatPane;
use SugarCraft\Code\Tui\Keys\KeyReference;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseMsg;

/**
 * Runs the hosted chat's `update()` for a key or a mouse event at the size its
 * pane was last painted at.
 *
 * The chat keeps the terminal's size, because that is what the runtime tells
 * it, and the shell sizes a copy of it to the pane for each frame
 * ({@see ChatPane::renderView()}). The handlers that measure a layout (how far
 * a permission prompt or the key reference scrolls, how long a page is, which
 * picker row is under the pointer) then measured a taller and wider screen
 * than the one on display: scrolling stopped before the last rows, and a page
 * jumped over some. They get the painted size here, for the length of one
 * update; the chat handed back holds the terminal's size again.
 *
 * Mirrors no upstream file: charmbracelet's chat is not hosted in a pane.
 */
final class PaneSizedChat
{
    private function __construct()
    {
    }

    /**
     * `$chat->update($msg)` with the pane's size in force. `$chat` itself
     * comes back when the update changed nothing, so a caller can still
     * compare instances.
     *
     * @param ?array{cols: int, bandTop: int, bandCols: int, paneRows: int, centerFrom: int, centerTo: int, agentCols: int} $painted
     *        the band the last frame painted ({@see App::paintedDockFrame()}); null when no chat was on it
     *
     * @return array{0: \SugarCraft\Core\Model, 1: ?\Closure}
     */
    public static function update(Chat $chat, Msg $msg, ?array $painted, ?int $cols, ?int $rows): array
    {
        // A frame of another width is from before a resize: its pane is gone.
        if ($painted === null || $cols === null || $rows === null || $painted['cols'] !== $cols
            || !($msg instanceof KeyMsg || $msg instanceof MouseMsg)
            // The repaint chord answers with the size the chat holds, and the
            // runtime takes that for the terminal's.
            || ($msg instanceof KeyMsg && KeyReference::binds($msg, 'chat.repaint'))) {
            return $chat->update($msg);
        }

        $sized = $chat->withSize(...ChatPane::innerSize($painted['centerTo'] - $painted['centerFrom'] + 1, $painted['paneRows']));
        [$next, $cmd] = $sized->update($msg);

        return match (true) {
            $next === $sized => [$chat, $cmd],
            $next instanceof Chat => [$next->withSize($cols, $rows), $cmd],
            default => [$next, $cmd],
        };
    }
}
