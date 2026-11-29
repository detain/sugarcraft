<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Menu;

/**
 * The result of feeding one message to {@see Menu::step()}: the next menu,
 * the Cmd the key returned (only a choice returns one), and whether the menu
 * consumed the key.
 *
 * `$consumed` is what {@see Menu::update()}'s `[Menu, ?Cmd]` pair cannot say:
 * a key the menu answers without changing anything (Up on a one-row level,
 * Left on the bar) is consumed, and a host must not pass it on; a key the
 * menu does not bind, a key release, a Ctrl or Alt chord, a non-key message,
 * and any key sent to a closed or empty menu is not consumed, and the host
 * may route it elsewhere. `$changed` is true when the menu is a new instance.
 *
 * Original SugarCraft work: charmbracelet/bubbles has no menu component,
 * so there is no upstream Mirrors citation.
 */
final class MenuStep
{
    private function __construct(
        public readonly Menu $menu,
        public readonly ?\Closure $cmd,
        public readonly bool $consumed,
        public readonly bool $changed,
    ) {
    }

    public static function new(Menu $menu, ?\Closure $cmd, bool $consumed, bool $changed): self
    {
        return new self($menu, $cmd, $consumed, $changed);
    }

    public function menu(): Menu
    {
        return $this->menu;
    }

    public function cmd(): ?\Closure
    {
        return $this->cmd;
    }

    /** True when the menu answered the key, even when nothing changed. */
    public function consumed(): bool
    {
        return $this->consumed;
    }

    /** True when the key produced a new menu instance. */
    public function changed(): bool
    {
        return $this->changed;
    }
}
