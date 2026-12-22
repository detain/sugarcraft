<?php

declare(strict_types=1);

namespace SugarCraft\Code\Commands;

/**
 * The key that does what a command does, for the surfaces that teach it: the
 * Ctrl+P palette and `/help <name>`.
 *
 * {@see KeyBindingRegistry::commandShortcut()} answers only for a chord that
 * RUNS the slash command. Most commands with a key are reached the other way
 * round, by a chord with its own handler that lands in the same place (Ctrl+R
 * and `/sessions`), so those pairs are named here. The chord itself is read
 * from the live key table, so an override or an unbinding shows.
 *
 * Mirrors no upstream file: this is the app's own command table.
 */
final class CommandChords
{
    /** @var array<string, string> command name => id of the binding that does the same */
    private const TWINS = [
        'new' => 'shell.new-session',
        'sessions' => 'chat.session-picker',
        'rewind' => 'chat.message-picker',
        'keys' => 'chat.keys',
        'detach-agents' => 'chat.detach-agents',
        'generate-form' => 'media.open_form',
        'exit' => 'chat.quit',
    ];

    private function __construct()
    {
    }

    /** The chord for command $name as the key table answers it now, or null. */
    public static function of(string $name): ?string
    {
        $id = self::TWINS[$name] ?? null;

        return $id === null
            ? KeyBindingRegistry::commandShortcut($name)
            : KeyBindingRegistry::boundChord($id);
    }

    /** @return array<string, string> */
    public static function twins(): array
    {
        return self::TWINS;
    }
}
