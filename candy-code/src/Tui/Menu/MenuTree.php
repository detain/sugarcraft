<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Menu;

use SugarCraft\Widgets\Menu\MenuItem;

/**
 * The whole menu bar as a tree: every top-level entry is itself a submenu
 * (its dropdown rows), so the kit has no "menu vs row" type split — a path is
 * a plain list of 0-based indexes and {@see rows()} answers it.
 *
 * Path vocabulary shared by the cursor and the cascade:
 *  - `[]`              the menu bar itself; rows = the top-level menus
 *  - `[m]`             menu m (0-based); rows = that menu's dropdown
 *  - `[m, r]`          dropdown row r of menu m; rows = its children
 *  - `[m, r, s]`       ... and so on, arbitrarily deep.
 *
 * The tree is inert data: no focus, no geometry, no rendering. The focus is
 * a sugar-widgets {@see \SugarCraft\Widgets\Menu\Menu} built over
 * {@see items()} (held by {@see \SugarCraft\Code\Tui\Components\MenuBar}),
 * whose cursor path `[m, r0, r1, ...]` is this tree's path vocabulary
 * verbatim; the geometry lives in {@see MenuCascade}.
 */
final class MenuTree
{
    /**
     * @param list<MenuNode> $menus every entry a {@see MenuNodeKind::Submenu}
     */
    private function __construct(public readonly array $menus)
    {
    }

    /**
     * @param list<MenuNode> $menus
     */
    public static function new(array $menus): self
    {
        return new self($menus);
    }

    /**
     * The rows addressed by $path: `[]` yields the top-level menus, a path to
     * a submenu yields its children, anything else yields no rows.
     *
     * @param list<int> $path
     * @return list<MenuNode>
     */
    public function rows(array $path): array
    {
        if ($path === []) {
            return $this->menus;
        }

        $node = $this->node($path);

        return $node === null ? [] : $node->children;
    }

    /**
     * @param list<int> $path non-empty
     */
    public function node(array $path): ?MenuNode
    {
        $level = $this->menus;
        $node = null;

        foreach ($path as $index) {
            if (!isset($level[$index])) {
                return null;
            }

            $node = $level[$index];
            $level = $node->children;
        }

        return $node;
    }

    /**
     * The path to the node with $id, or null when the id is absent. Depths
     * walk document order (menus left to right, rows top to bottom), so a
     * duplicated id resolves to its first occurrence.
     *
     * @return list<int>|null
     */
    public function pathOf(string $id): ?array
    {
        return self::search($this->menus, [], $id);
    }

    /**
     * Every command and toggle leaf in document order, disabled rows
     * included: this is the tree's inventory of actions, not a cursor rule.
     * Separators and submenu headers carry no action and stay out.
     *
     * @return list<MenuNode>
     */
    public function leaves(): array
    {
        $leaves = [];

        foreach ($this->menus as $menu) {
            self::collectLeaves($menu, $leaves);
        }

        return $leaves;
    }

    /**
     * @param list<MenuNode> $level
     * @param list<int>      $prefix
     * @return list<int>|null
     */
    private static function search(array $level, array $prefix, string $id): ?array
    {
        foreach ($level as $index => $node) {
            if ($node->id === $id) {
                return [...$prefix, $index];
            }

            $found = self::search($node->children, [...$prefix, $index], $id);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The tree as sugar-widgets menu rows, in the same order at every level,
     * so a {@see \SugarCraft\Widgets\Menu\Menu} cursor path indexes this
     * tree directly. Only what the menu's key handling reads is carried over:
     * the row kind, the id, the enabled flag, the check and the children. The
     * icon and the click zone stay on the {@see MenuNode}, which is what
     * {@see MenuCascade} paints from.
     *
     * @return list<MenuItem>
     */
    public function items(): array
    {
        return array_map(self::item(...), $this->menus);
    }

    /**
     * A stable fingerprint of what {@see items()} navigates: kinds, ids,
     * enabled flags and child structure, never labels or checks. Two trees
     * with the same shape route every key and hover the same way.
     */
    public function shape(): string
    {
        return self::shapeOf($this->menus);
    }

    private static function item(MenuNode $node): MenuItem
    {
        $item = match ($node->kind) {
            MenuNodeKind::Separator => MenuItem::separator(),
            MenuNodeKind::Toggle => MenuItem::toggle($node->label, $node->id, $node->checked),
            MenuNodeKind::Submenu => MenuItem::new($node->label, $node->id, array_map(self::item(...), $node->children)),
            MenuNodeKind::Command => MenuItem::new($node->label, $node->id),
        };

        return $node->enabled ? $item : $item->withEnabled(false);
    }

    /**
     * @param list<MenuNode> $level
     */
    private static function shapeOf(array $level): string
    {
        $parts = [];
        foreach ($level as $node) {
            $parts[] = $node->kind->name . ':' . $node->id . ':' . ($node->enabled ? '1' : '0')
                . '[' . self::shapeOf($node->children) . ']';
        }

        return implode(',', $parts);
    }

    /**
     * @param list<MenuNode> $leaves
     */
    private static function collectLeaves(MenuNode $node, array &$leaves): void
    {
        if ($node->kind === MenuNodeKind::Command || $node->kind === MenuNodeKind::Toggle) {
            $leaves[] = $node;
        }

        foreach ($node->children as $child) {
            self::collectLeaves($child, $leaves);
        }
    }
}
