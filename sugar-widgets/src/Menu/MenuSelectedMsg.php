<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Menu;

use SugarCraft\Core\Msg;

/**
 * Sent through a Cmd when Enter selects a leaf of a {@see Menu}. Only that
 * key sends it: moving, opening and closing cascades all return a null Cmd.
 *
 * `$id` is the leaf's id, or null when the leaf was built without one;
 * `$label` is its sanitized label; `$path` is the index path from the root
 * level down to the leaf, the same shape as {@see MenuCursor::path()}.
 *
 * `$rootTitle` is the label of the root item the leaf sits under (on the
 * bar, the menu title) when the root-title mode of {@see MenuOptions} is on,
 * and null otherwise. `$checked` is the toggle row's new checked flag when
 * the toggle-row mode flipped it, and null for every other choice. Together
 * with `$label` and `$id` (a command or pane id) the message names the menu,
 * the row and the action, as an application menu bar dispatches them.
 *
 * Original SugarCraft work: charmbracelet/bubbles has no menu component,
 * so there is no upstream Mirrors citation.
 */
final class MenuSelectedMsg implements Msg
{
    /**
     * @param non-empty-list<int> $path
     */
    public function __construct(
        public readonly ?string $id,
        public readonly string $label,
        public readonly array $path,
        public readonly ?string $rootTitle = null,
        public readonly ?bool $checked = null,
    ) {
    }
}
