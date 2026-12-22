<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Keys;

use SugarCraft\Code\Commands\KeyBinding;
use SugarCraft\Code\Commands\KeyBindingRegistry;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;
use SugarCraft\Widgets\Help\Help;
use SugarCraft\Widgets\Help\Styles;
use SugarCraft\Widgets\Key\Binding;
use SugarCraft\Widgets\Key\HelpRow;

/**
 * The rows of the key reference: every live binding under its heading, then
 * the user's own command bindings, narrowed by the filter.
 *
 * A description that does not fit beside its key continues on the next line,
 * under itself. Below {@see WRAP_FROM_COLS} that would be a column of single
 * words, so there it is cut with "…".
 */
final class KeyReferenceRows
{
    /** The narrowest description column that is wrapped instead of cut. */
    private const WRAP_FROM_COLS = 16;

    /**
     * The styled lines, each at most $width cells.
     *
     * @return list<string>
     */
    public static function lines(Theme $theme, int $width, ?string $filter = null): array
    {
        $keyCol = 0;
        foreach (KeyBindingRegistry::live() as $binding) {
            $keyCol = max($keyCol, Width::string(self::chord($binding)));
        }
        // A pathologically narrow box cuts the KEY, so a column is always left
        // for the description and the space before it: Style::width() cuts the
        // assembled line rather than wrapping it, and would drop the
        // description whole. (Under width 3 there is nothing to split.)
        $keyCol = min($keyCol, max(1, $width - 2));
        $room = $width - $keyCol - 1;

        $heading = Style::new()->foreground($theme->assistantLabel)->bold();
        $description = Style::new()->foreground($theme->systemLabel);
        $help = Help::new(keyDescGap: ' ')
            ->withStyles(new Styles(fullKey: Style::new()->foreground($theme->userLabel)->bold(), fullDesc: $description))
            ->withKeyColumn($keyCol);

        $lines = [];
        foreach (self::sections((string) $filter) as $title => $rows) {
            if ($lines !== []) {
                $lines[] = '';
            }
            $lines[] = $heading->render(self::clip((string) $title, $width));
            foreach ($rows as [$chord, $text]) {
                $wrapped = $room >= self::WRAP_FROM_COLS ? Width::wrapWords($text, $room) : [self::clip($text, $room)];
                $lines[] = $help->fullHelpView([[Binding::new(
                    keys: [],
                    help: new HelpRow(self::clip($chord, $keyCol), array_shift($wrapped) ?? ''),
                )]]);
                foreach ($wrapped as $rest) {
                    $lines[] = str_repeat(' ', $keyCol + 1) . $description->render($rest);
                }
            }
        }

        return $lines;
    }

    /** The widest row unclipped: the key column, a space and the longest description, or a heading. */
    public static function naturalWidth(): int
    {
        // The key column as lines() measures it: every live chord.
        $keyCol = $heading = $description = 0;
        foreach (KeyBindingRegistry::live() as $binding) {
            $keyCol = max($keyCol, Width::string(self::chord($binding)));
        }
        foreach (self::sections('') as $title => $rows) {
            $heading = max($heading, Width::string((string) $title));
            foreach ($rows as [, $text]) {
                $description = max($description, Width::string($text));
            }
        }

        return max($heading, $keyCol + 1 + $description);
    }

    /**
     * The chord that reaches the action today, with the shipped one beside it
     * when the `keybindings` setting moved it: the reference may not promise a
     * chord the setting has reassigned, nor hide what muscle memory presses.
     */
    private static function chord(KeyBinding $binding): string
    {
        // Only an override or a suppression makes the chord differ from the
        // row's own. Asking chordFor() for an untouched row lands in byId(),
        // which rebuilds every row, and the reference asks twice per row per
        // frame: about 75 ms of a 193 ms frame at 175 rows, measured.
        if (!isset(KeyBindingRegistry::overrides()[$binding->id])
            && !\in_array($binding->id, KeyBindingRegistry::suppressed(), true)) {
            return $binding->keys;
        }

        $effective = KeyBindingRegistry::chordFor($binding->id);
        if ($effective === null || $effective === $binding->keys) {
            return $binding->keys;
        }

        return $effective . ' (shipped ' . $binding->keys . ')';
    }

    /**
     * Heading => its `[chord, description]` rows that match $filter, headings
     * without one left out.
     *
     * The user's OWN command bindings come last under a heading of their own:
     * they are not part of the shipped reference, and the scroll budget should
     * spend a shipped row before it spends theirs. Their chord is shown as the
     * setting spells it.
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private static function sections(string $filter): array
    {
        $sections = [];
        foreach (KeyBindingRegistry::grouped() as $context => $bindings) {
            foreach ($bindings as $binding) {
                $sections[$context][] = [self::chord($binding), $binding->description];
            }
        }
        foreach (KeyBindingRegistry::commandBindings() as $id => $chord) {
            $sections[Lang::t('keys.command.heading')][] = [
                $chord,
                Lang::t('keys.command.runs', ['name' => '/' . substr($id, \strlen(KeyBindingRegistry::COMMAND_BINDING_PREFIX))]),
            ];
        }

        $words = preg_split('/\s+/u', $filter, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return $sections;
        }
        foreach ($sections as $title => $rows) {
            // The heading counts too, so "mouse" lists the mouse's own rows.
            $rows = array_values(array_filter($rows, static function (array $row) use ($words, $title): bool {
                foreach ($words as $word) {
                    if (mb_stripos("{$title} {$row[0]} {$row[1]}", $word, 0, 'UTF-8') === false) {
                        return false;
                    }
                }

                return true;
            }));
            if ($rows === []) {
                unset($sections[$title]);
            } else {
                $sections[$title] = $rows;
            }
        }

        return $sections;
    }

    private static function clip(string $text, int $cols): string
    {
        return match (true) {
            Width::string($text) <= $cols => $text,
            $cols <= 1 => $cols === 1 ? '…' : '',
            default => rtrim(Width::truncate($text, $cols - 1)) . '…',
        };
    }
}
