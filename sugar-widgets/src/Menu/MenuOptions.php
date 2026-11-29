<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Menu;

use SugarCraft\Core\Concerns\Mutable;

/**
 * The opt-in modes of a {@see Menu}. {@see new()} turns every mode off, and a
 * menu with every mode off behaves exactly as {@see Menu} always has; each
 * `with*()` turns one mode on (or, given false, off again). The modes:
 *
 *  - separator skip ({@see withSkipSeparators()}): Up and Down never rest on
 *    a {@see MenuItemKind::Separator} row, and a level that opens lands on
 *    its first row that is not one;
 *  - disabled skip ({@see withSkipDisabled()}): Up and Down never rest on a
 *    disabled row, and a level that opens lands on its first enabled row;
 *  - leading-separator skip ({@see withSkipLeadingSeparator()}): a level
 *    that opens lands past its leading separators, while Up and Down still
 *    step onto separators further down;
 *  - bar walk ({@see withBarWalk()}): Right on a row that opens nothing
 *    moves to the next root item along the bar, and Left on the first
 *    dropdown level (or the bar itself) moves to the previous one, both
 *    wrapping; coming from a dropdown, the new root item's cascade opens;
 *  - closed state ({@see withClosable()}): Escape on the first dropdown
 *    level, or on the bar, closes the menu instead of stopping on the bar
 *    title; a closed menu answers no key until {@see Menu::openAt()}
 *    reopens it, an empty tree answers none until {@see Menu::withItems()}
 *    gives it rows, and choosing a leaf closes it;
 *  - vim keys ({@see withVimKeys()}): the Char keys k, j, l, h, o and q act
 *    as Up, Down, Right, Left, Enter and Escape, in either case;
 *  - toggle rows ({@see withToggleRows()}): choosing a
 *    {@see MenuItemKind::Toggle} row flips its checked flag in the tree and
 *    leaves the menu open, even when the closed state would close it;
 *  - hover preview ({@see withHoverPreview()}): {@see Menu::hover()} moves
 *    the cursor to a path and, on a branch, previews its cascade without
 *    entering it; Left and Escape end the preview before any level closes,
 *    and {@see Menu::preview()} reads it;
 *  - root title ({@see withRootTitle()}): every {@see MenuSelectedMsg}
 *    carries the label of the root item the chosen row sits under.
 *
 * The consumed-key result is not a flag: {@see Menu::step()} returns a
 * {@see MenuStep} saying whether the key was consumed, beside
 * {@see Menu::update()}, which keeps its `[Menu, ?Cmd]` shape.
 *
 * {@see menuBar()} turns every mode on, the profile of an application menu
 * bar. Immutable: every `with*()` returns a new instance through `mutate()`
 * from sugar-core `Concerns\Mutable`.
 *
 * Original SugarCraft work: charmbracelet/bubbles has no menu component,
 * so there is no upstream Mirrors citation.
 */
final class MenuOptions
{
    use Mutable;

    private function __construct(
        public readonly bool $skipSeparators,
        public readonly bool $skipDisabled,
        public readonly bool $skipLeadingSeparator,
        public readonly bool $barWalk,
        public readonly bool $closable,
        public readonly bool $vimKeys,
        public readonly bool $toggleRows,
        public readonly bool $hoverPreview,
        public readonly bool $rootTitle,
    ) {
    }

    /** Every mode off: the behavior of a plain {@see Menu}. */
    public static function new(): self
    {
        return new self(false, false, false, false, false, false, false, false, false);
    }

    /** Every mode on: an application menu bar. */
    public static function menuBar(): self
    {
        return new self(true, true, true, true, true, true, true, true, true);
    }

    public function skipSeparators(): bool
    {
        return $this->skipSeparators;
    }

    public function skipDisabled(): bool
    {
        return $this->skipDisabled;
    }

    public function skipLeadingSeparator(): bool
    {
        return $this->skipLeadingSeparator;
    }

    public function barWalk(): bool
    {
        return $this->barWalk;
    }

    public function closable(): bool
    {
        return $this->closable;
    }

    public function vimKeys(): bool
    {
        return $this->vimKeys;
    }

    public function toggleRows(): bool
    {
        return $this->toggleRows;
    }

    public function hoverPreview(): bool
    {
        return $this->hoverPreview;
    }

    public function rootTitle(): bool
    {
        return $this->rootTitle;
    }

    /** Separator skip: Up, Down and an opening level never rest on a separator. */
    public function withSkipSeparators(bool $on = true): self
    {
        return $this->mutate(['skipSeparators' => $on]);
    }

    /** Disabled skip: Up, Down and an opening level never rest on a disabled row. */
    public function withSkipDisabled(bool $on = true): self
    {
        return $this->mutate(['skipDisabled' => $on]);
    }

    /** Leading-separator skip: an opening level lands past its leading separators. */
    public function withSkipLeadingSeparator(bool $on = true): self
    {
        return $this->mutate(['skipLeadingSeparator' => $on]);
    }

    /** Bar walk: Right on a row that opens nothing and Left on the first level move along the bar. */
    public function withBarWalk(bool $on = true): self
    {
        return $this->mutate(['barWalk' => $on]);
    }

    /** Closed state: Escape on the first level closes the menu, and an empty tree is closed. */
    public function withClosable(bool $on = true): self
    {
        return $this->mutate(['closable' => $on]);
    }

    /** Vim keys: k, j, l, h, o and q act as Up, Down, Right, Left, Enter and Escape. */
    public function withVimKeys(bool $on = true): self
    {
        return $this->mutate(['vimKeys' => $on]);
    }

    /** Toggle rows: choosing a toggle row flips it and keeps the menu open. */
    public function withToggleRows(bool $on = true): self
    {
        return $this->mutate(['toggleRows' => $on]);
    }

    /** Hover preview: {@see Menu::hover()} previews a branch's cascade without entering it. */
    public function withHoverPreview(bool $on = true): self
    {
        return $this->mutate(['hoverPreview' => $on]);
    }

    /** Root title: the selection message carries the root item's label. */
    public function withRootTitle(bool $on = true): self
    {
        return $this->mutate(['rootTitle' => $on]);
    }
}
