<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\StatusBar;

use SugarCraft\Charts\Plot\Foundation\Item;

/**
 * A menu item for use in status bar menus.
 *
 * The constructor once accepted a trailing `StatusIndicator $indicator` slot
 * that `render()` never painted. The dead slot was dropped 2026-12-21: no
 * caller in the tree passed one, and painting it would have invented a
 * spacing/position contract no consumer pinned. Label and shortcut are the
 * whole of what renders.
 */
final class MenuItem implements Item
{
    public function __construct(
        private readonly string $label,
        private readonly ?string $shortcut = null,
    ) {}

    public static function new(string $label): self
    {
        return new self(label: $label);
    }

    public function render(): string
    {
        $result = $this->label;
        if ($this->shortcut !== null) {
            $result .= ' [' . $this->shortcut . ']';
        }
        return $result;
    }
}
