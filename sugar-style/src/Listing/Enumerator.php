<?php

declare(strict_types=1);

namespace SugarCraft\Style\Listing;

/**
 * Factory of enumerator closures for {@see ItemList}.
 *
 * Each enumerator is `Closure(int $index, int $total): string` returning the
 * marker shown to the left of an item (e.g. "-", "•", "1.", "A.").
 *
 * Original — no upstream counterpart: the dossier records no
 * charmbracelet/lipgloss enumerator roster to mirror (finding
 * sugar-style-049).
 */
final class Enumerator
{
    public static function dash(): \Closure
    {
        return static fn(int $_index, int $_total): string => '-';
    }

    public static function bullet(): \Closure
    {
        return static fn(int $_index, int $_total): string => '•';
    }

    public static function asterisk(): \Closure
    {
        return static fn(int $_index, int $_total): string => '*';
    }

    public static function arabic(): \Closure
    {
        return static fn(int $index, int $_total): string => ($index + 1) . '.';
    }

    public static function alphabet(): \Closure
    {
        return static function (int $index, int $_total): string {
            // Spreadsheet-style: A..Z, AA..AZ, BA..ZZ, ...
            $n = $index;
            $s = '';
            do {
                $s = chr(0x41 + ($n % 26)) . $s;
                $n = intdiv($n, 26) - 1;
            } while ($n >= 0);
            return $s . '.';
        };
    }

    public static function none(): \Closure
    {
        return static fn(int $_index, int $_total): string => '';
    }

    /**
     * Lowercase Roman numerals: i. ii. iii. iv. v. …
     */
    public static function roman(): \Closure
    {
        return static function (int $index, int $_total): string {
            return self::toRoman($index + 1) . '.';
        };
    }

    /**
     * Uppercase Roman numerals: I. II. III. IV. V. …
     */
    public static function romanUpper(): \Closure
    {
        return static function (int $index, int $_total): string {
            return strtoupper(self::toRoman($index + 1)) . '.';
        };
    }

    /**
     * Decimal-dotted: 1. 2. … 9. 10. Alias for {@see arabic()}, kept as
     * a fleet name (see the class note).
     */
    public static function decimal(): \Closure
    {
        return self::arabic();
    }

    /**
     * List-as-tree enumerator — emits the box-drawing branch glyphs
     * `├─` (intermediate) and `└─` (last item) so an `ItemList`
     * renders as a flat tree without nesting. Fleet original — no
     * upstream tree enumerator to cite (see the class note).
     *
     * Use this when you want the tree-style layout but only have a
     * flat list of items (no parent / child structure). For real
     * nested trees, reach for {@see \SugarCraft\Style\Tree\Tree}
     * directly.
     */
    public static function tree(): \Closure
    {
        return static fn(int $index, int $total): string =>
            $index === $total - 1 ? '└─' : '├─';
    }

    private static function toRoman(int $n): string
    {
        if ($n <= 0) {
            return '';
        }
        static $map = [
            ['m', 1000], ['cm', 900], ['d', 500], ['cd', 400],
            ['c',  100], ['xc',  90], ['l',  50], ['xl',  40],
            ['x',   10], ['ix',   9], ['v',   5], ['iv',   4],
            ['i',    1],
        ];
        $out = '';
        foreach ($map as [$sym, $val]) {
            while ($n >= $val) {
                $out .= $sym;
                $n -= $val;
            }
        }
        return $out;
    }

    private function __construct() {}
}
