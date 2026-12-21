<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Menu;

use SugarCraft\Core\Concerns\Mutable;
use SugarCraft\Core\Util\Sanitize;

/**
 * One entry of a {@see Menu} tree: a label, an optional id that a selection
 * reports back, and an optional list of child items. An item with children
 * is a branch and opens a cascade; an item with no children is a leaf and
 * is selectable.
 *
 * Every row also carries a {@see MenuItemKind} and an enabled flag. Rows
 * built by {@see new()} are {@see MenuItemKind::Item} and enabled, so a tree
 * that never uses them behaves as it always did. {@see separator()} builds a
 * divider row, which is never opened or chosen; {@see toggle()} builds a
 * leaf with a checked flag. A disabled row ({@see withEnabled()}) is never
 * opened or chosen either. Keeping the cursor off separators and disabled
 * rows is an opt-in mode of {@see MenuOptions}, as is flipping a toggle in
 * place.
 *
 * The label is sanitized to one line and stripped of zone sentinels, as
 * Confirm does for its prompt, so a hostile label never reaches the
 * terminal as an escape or a forged sugar-mouse marker. The id is reported
 * as given and never printed.
 *
 * Immutable: every `with*()` returns a new instance through `mutate()` from
 * sugar-core `Concerns\Mutable`.
 *
 * Mirrors charmbracelet/bubbles `list.Item` in role only: upstream's item
 * contract is the single `FilterValue()` string that feeds a flat filterable
 * list, while a row here carries a label, an optional id, children and a
 * kind. The package ships no menu component at any tag checked, so this
 * stays a SugarCraft original.
 */
final class MenuItem
{
    use Mutable;

    /**
     * @param list<MenuItem> $children
     */
    private function __construct(
        public readonly string $label,
        public readonly ?string $id,
        public readonly array $children,
        public readonly MenuItemKind $kind = MenuItemKind::Item,
        public readonly bool $enabled = true,
        public readonly bool $checked = false,
    ) {
    }

    /**
     * @param array<MenuItem> $children non-MenuItem entries throw a \TypeError
     */
    public static function new(string $label, ?string $id = null, array $children = []): self
    {
        return new self(self::cleanLine($label), $id, self::listOf($children));
    }

    /** A divider row: no label, no id, never opened or chosen. */
    public static function separator(): self
    {
        return new self('', null, [], MenuItemKind::Separator);
    }

    /** A leaf with a checked flag, drawn with a check column. */
    public static function toggle(string $label, ?string $id = null, bool $checked = false): self
    {
        return new self(self::cleanLine($label), $id, [], MenuItemKind::Toggle, true, $checked);
    }

    public function label(): string
    {
        return $this->label;
    }

    public function id(): ?string
    {
        return $this->id;
    }

    /** @return list<MenuItem> */
    public function children(): array
    {
        return $this->children;
    }

    /** True when the item opens a cascade rather than being selectable. */
    public function hasChildren(): bool
    {
        return $this->children !== [];
    }

    public function kind(): MenuItemKind
    {
        return $this->kind;
    }

    public function isSeparator(): bool
    {
        return $this->kind === MenuItemKind::Separator;
    }

    public function isToggle(): bool
    {
        return $this->kind === MenuItemKind::Toggle;
    }

    /** False for a disabled row, which is never opened or chosen. True by default. */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** The checked flag; only a {@see MenuItemKind::Toggle} row draws it. */
    public function isChecked(): bool
    {
        return $this->checked;
    }

    /**
     * True when the row may be opened or chosen: not a separator and not
     * disabled. A leaf or a branch, it says nothing about which.
     */
    public function isSelectable(): bool
    {
        return $this->kind !== MenuItemKind::Separator && $this->enabled;
    }

    public function withEnabled(bool $enabled = true): self
    {
        return $this->mutate(['enabled' => $enabled]);
    }

    public function withChecked(bool $checked = true): self
    {
        return $this->mutate(['checked' => $checked]);
    }

    public function withLabel(string $label): self
    {
        return $this->mutate(['label' => self::cleanLine($label)]);
    }

    public function withId(?string $id): self
    {
        return $this->mutate(['id' => $id]);
    }

    /**
     * @param array<MenuItem> $children an empty list makes the item a leaf
     */
    public function withChildren(array $children): self
    {
        return $this->mutate(['children' => self::listOf($children)]);
    }

    /**
     * Reindexes to a list and lets the variadic type check reject anything
     * that is not a MenuItem with a \TypeError naming the bad argument.
     *
     * @param array<mixed> $items
     * @return list<MenuItem>
     */
    public static function listOf(array $items): array
    {
        return (static fn (MenuItem ...$list): array => $list)(...array_values($items));
    }

    private static function cleanLine(string $text): string
    {
        return str_replace(["\r\n", "\n", "\r", "\t"], ' ', Sanitize::untrustedForMarkedFrames($text));
    }
}
