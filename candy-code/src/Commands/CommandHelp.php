<?php

declare(strict_types=1);

namespace SugarCraft\Code\Commands;

use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Core\Util\Width;

/**
 * The text of `/help`: the list of commands, or what one command does.
 *
 * Mirrors no upstream file: charmbracelet's help is a key list.
 */
final class CommandHelp
{
    /**
     * Columns the listing gives up so it does not sit flush against the pane
     * edge.
     */
    public const CHROME_COLS = 4;

    /**
     * Where the description column starts. A constant rather than the widest
     * name plus hint in the registry: `/websearch`'s is 71 columns, which on
     * an 80-column terminal would leave the descriptions nowhere to go. Rows
     * wider than this put their description on the next line instead.
     */
    public const NAME_COLS = 24;

    private function __construct()
    {
    }

    /**
     * Every command of $commands under one heading per category.
     *
     * Laid out for $cols and then frozen into history, like every message: the
     * transcript does not wrap an assistant turn again, and a line wider than
     * the frame would collide with the row below it.
     *
     * @param list<CommandSpec> $commands
     */
    public static function listing(array $commands, int $cols): string
    {
        // max(1, …): any larger floor paints wider than a terminal below it.
        $budget = max(1, $cols - self::CHROME_COLS);
        $lines = [self::clip(Lang::t('chat.help.heading', ['count' => \count($commands)]), $budget)];

        // Grouped, not walked in declared order: the registry interleaves its
        // categories, so a "heading whenever the category changes" walk would
        // print some headings more than once. Category order is
        // first-appearance order, as in the menu bar.
        /** @var array<string, list<CommandSpec>> $byCategory */
        $byCategory = [];
        foreach ($commands as $spec) {
            $byCategory[$spec->category][] = $spec;
        }

        foreach ($byCategory as $category => $rows) {
            $lines[] = '';
            $lines[] = self::clip($category, $budget);
            foreach ($rows as $spec) {
                $left = '  ' . self::usage($spec);
                $width = Width::string($left);
                $description = PaneLabel::of($spec->description);
                $chord = KeyBindingRegistry::commandShortcut($spec->name);
                if ($width <= self::NAME_COLS - 2) {
                    $lines[] = self::withShortcut($left . str_repeat(' ', self::NAME_COLS - $width) . $description, $chord, $budget);
                    continue;
                }

                $lines[] = self::clip($left, $budget);
                $lines[] = self::withShortcut(str_repeat(' ', self::NAME_COLS) . $description, $chord, $budget);
            }
        }

        $lines[] = '';
        $lines[] = self::clip(Lang::t('chat.help.topic_hint'), $budget);
        $lines[] = self::clip(Lang::t('chat.help.keys_hint'), $budget);

        return implode("\n", $lines);
    }

    /**
     * What the command spelled $name does: how it is typed, its description,
     * its other spellings and its key. A name nothing has is answered with
     * the nearest one.
     *
     * @param list<CommandSpec> $commands
     */
    public static function topic(string $name, array $commands): string
    {
        $name = ltrim($name, '/');
        $spec = self::find($name, $commands);
        if ($spec === null) {
            $nearest = CommandSuggestion::for($name, $commands);

            return implode(' ', array_filter([
                Lang::t('chat.help.unknown', ['name' => PaneLabel::of($name)]),
                $nearest === null ? '' : Lang::t('cmd.unknown.did_you_mean', ['name' => $nearest]),
                Lang::t('chat.help.list_hint'),
            ]));
        }

        $lines = [self::usage($spec), '', PaneLabel::of($spec->description)];
        $others = $spec->isFileBased() ? [] : array_values(array_diff(
            BuiltInCommands::forSpelling($spec->name)?->spellings() ?? [],
            [$spec->name],
        ));
        $chord = $spec->isFileBased() ? null : CommandChords::of($spec->name);
        if ($others !== [] || $chord !== null) {
            $lines[] = '';
        }
        if ($others !== []) {
            $lines[] = Lang::t('chat.help.aliases', ['names' => '/' . implode(', /', $others)]);
        }
        if ($chord !== null) {
            $lines[] = Lang::t('chat.help.key', ['key' => $chord]);
        }

        return implode("\n", $lines);
    }

    /** @param list<CommandSpec> $commands */
    private static function find(string $name, array $commands): ?CommandSpec
    {
        $wanted = strtolower($name);
        foreach ($commands as $spec) {
            if (strtolower($spec->name) === $wanted) {
                return $spec;
            }
        }

        $command = BuiltInCommands::forSpelling($wanted);

        return $command === null ? null : $command->spec;
    }

    /**
     * `/name <arguments>` on one line. A command's text may come from a cloned
     * repository's command file, and a line break or an escape in it would
     * break the layout or reach the terminal.
     */
    private static function usage(CommandSpec $spec): string
    {
        $hint = $spec->argumentHint === null ? '' : PaneLabel::of($spec->argumentHint);

        return '/' . PaneLabel::of($spec->name) . ($hint === '' ? '' : ' ' . $hint);
    }

    /**
     * $line with $chord right-aligned to $budget. The description gives up its
     * tail first; without room for the chord and a gap of at least two, the
     * row is just clipped.
     */
    private static function withShortcut(string $line, ?string $chord, int $budget): string
    {
        $room = $budget - Width::string((string) $chord) - 2;
        if ($chord === null || $chord === '' || $room < 1) {
            return self::clip($line, $budget);
        }
        $body = self::clip($line, $room);

        return $body . str_repeat(' ', $room + 2 - Width::string($body)) . $chord;
    }

    /** $line in at most $cols columns, ellipsis included. */
    private static function clip(string $line, int $cols): string
    {
        return Width::string($line) <= $cols ? $line : Width::truncate($line, max(0, $cols - 1)) . '…';
    }
}
