<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Key;

/**
 * The help-collection contract: implement this so the
 * {@see \SugarCraft\Widgets\Help\Help} footer can render your bindings.
 *
 * Mirrors charmbracelet/bubbles `help.KeyMap` (`ShortHelp` / `FullHelp`),
 * and the name is this lib's own to keep (sugar-widgets-027): inside
 * sugar-widgets exactly one type answers to *KeyMap*. Spell out what a
 * reader meets elsewhere —
 *
 *  - `SugarCraft\Forms\FormKeyMap` is the sugar-forms submit/abort chords
 *    value object (renamed from `KeyMap` on 2026-12-12): a different shape
 *    that implements nothing here;
 *  - `SugarCraft\TreeList\KeyMap` is sugar-treelist's cursor-key value
 *    object (it mirrors bubbles `list.NewKeyMap`): a chord lookup table, not
 *    a help-collection contract;
 *  - {@see \SugarCraft\Widgets\Tabs\TabsKeyMap} and {@see KeyView} are not
 *    rival `KeyMap` types — they are implementations OF this interface.
 *
 * So: anything that hands the footer bindings implements this; anything that
 * merely holds chords is one of the other packages' types.
 *
 * - {@see shortHelp()} returns the bindings shown on the inline help row.
 * - {@see fullHelp()} returns columns of bindings shown when the help
 *   pane is expanded; each inner array is one column.
 */
interface KeyMap
{
    /** @return list<Binding> */
    public function shortHelp(): array;

    /** @return list<list<Binding>> */
    public function fullHelp(): array;
}
