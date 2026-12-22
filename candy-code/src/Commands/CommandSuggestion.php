<?php

declare(strict_types=1);

namespace SugarCraft\Code\Commands;

use SugarCraft\Code\Commands\Specs\BuiltInCommands;

/**
 * Which command somebody meant by a name no command has.
 *
 * Only ever text in a notice: the suggestion is never run, because the word may
 * not have been meant as a command at all.
 *
 * Mirrors no upstream file: charmbracelet has no command registry.
 */
final class CommandSuggestion
{
    private function __construct()
    {
    }

    /**
     * A name that holds every typed letter in order wins (`compac`), then the
     * spelling fewest typing slips away (`modle`, `exti`). An alias is
     * suggested as itself: it is the spelling the typed word is near to.
     *
     * @param array<array-key, CommandSpec> $rows
     * @param list<string> $names more names that can be typed after the slash, of skills
     */
    public static function for(string $typed, array $rows, array $names = []): ?string
    {
        $typed = mb_strtolower($typed, 'UTF-8');
        // A palette-only row is not a spelling anybody can type.
        $rows = array_values(array_filter($rows, static fn(CommandSpec $spec): bool => $spec->slashVisible));

        $holding = CommandRegistry::filter($typed, $rows);
        if ($holding !== []) {
            return $holding[0]->name;
        }

        // Two slips in a two- or three-letter word leave nothing of it.
        $best = mb_strlen($typed, 'UTF-8') < 4 ? 2 : 3;
        $nearest = null;
        $spellings = [];
        foreach ($rows as $spec) {
            array_push($spellings, ...($spec->isFileBased() ? [$spec->name] : (BuiltInCommands::forSpelling($spec->name)?->spellings() ?? [$spec->name])));
        }
        foreach ([...$spellings, ...$names] as $spelling) {
            $slips = self::slips($typed, mb_strtolower($spelling, 'UTF-8'));
            if ($slips < $best) {
                [$best, $nearest] = [$slips, $spelling];
            }
        }

        return $nearest;
    }

    /**
     * Edits between two words, two swapped neighbors counting as one: that is
     * the commonest slip, and `levenshtein()` charges it as two.
     */
    private static function slips(string $a, string $b): int
    {
        // By character: a wrong accent is one slip, not one per byte.
        [$a, $b] = [mb_str_split($a, 1, 'UTF-8'), mb_str_split($b, 1, 'UTF-8')];
        $width = \count($b);
        $before = [];
        $previous = range(0, $width);
        for ($i = 1, $height = \count($a); $i <= $height; $i++) {
            $row = [$i];
            for ($j = 1; $j <= $width; $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $row[$j] = min($previous[$j] + 1, $row[$j - 1] + 1, $previous[$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $row[$j] = min($row[$j], $before[$j - 2] + 1);
                }
            }
            [$before, $previous] = [$previous, $row];
        }

        return $previous[$width];
    }
}
