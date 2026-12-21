<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Key;

/**
 * @deprecated Renamed to {@see HelpRow} (sugar-widgets-026): the old name
 *             collided with the `Help\Help` footer component, which forced an
 *             import alias on every file that renders a help row. The alias
 *             keeps old `use` lines resolving; new code names `HelpRow`.
 *             Removal at 2.0.
 */
class_alias(\SugarCraft\Widgets\Key\HelpRow::class, 'SugarCraft\Widgets\Key\Help');
