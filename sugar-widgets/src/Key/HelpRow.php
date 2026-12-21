<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Key;

/**
 * Human-readable label + description for a {@see Binding}, used by the
 * Help component.
 *
 * Named `HelpRow`, not `Help` (sugar-widgets-026): the old name collided with
 * the {@see \SugarCraft\Widgets\Help\Help} footer component, so every file
 * that renders a footer had to alias one of the two imports at its `use`
 * line. The biggest consumer, candy-code, had already picked this name and
 * aliased to it. The deprecated alias shipped by `src/Key/Help.php` keeps old
 * `use` lines resolving; new code names `HelpRow`. Removal at 2.0.
 */
final class HelpRow
{
    public function __construct(
        public readonly string $key  = '',
        public readonly string $desc = '',
    ) {}
}
