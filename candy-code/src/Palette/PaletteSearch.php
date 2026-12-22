<?php

declare(strict_types=1);

namespace SugarCraft\Code\Palette;

use SugarCraft\Core\Util\Width;
use SugarCraft\Fuzzy\MatchResult;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;

/**
 * What the Ctrl+P query finds, best first.
 *
 * A row answers to four things, in this order: a command's exact name or
 * alias, the start of one, its label, any part of its name, and last the words
 * of its description. The tiers never mix, so someone who types a command's
 * name always gets that command first, however well another row's text scores.
 *
 * Labels and names go through the same fuzzy matcher in `requireFullQuery`
 * mode: it is a local alignment, and in plain mode any row sharing one
 * character with the query matched, so the list widened while the user typed.
 * Descriptions are long enough to contain almost any query as a subsequence;
 * they match by whole typed words instead.
 *
 * Mirrors no upstream file: charmbracelet's list filter matches one string per
 * row.
 */
final class PaletteSearch
{
    /**
     * Most queries remembered per row list; past it the oldest is forgotten.
     * Generous for a type-and-backspace session, bounded however long the
     * palette stays open.
     */
    private const MEMO_LIMIT = 64;

    /**
     * Cells a query needs before descriptions are searched: one or two
     * letters occur in nearly every sentence. Cells, not characters, because
     * two ideographs are a word.
     */
    private const DESCRIPTION_MIN_CELLS = 3;

    private const EXACT_NAME = 0;
    private const NAME_PREFIX = 1;
    private const LABEL = 2;
    private const NAME = 3;
    private const DESCRIPTION = 4;

    private static ?SmithWatermanMatcher $matcher = null;

    /**
     * Results per query for the row list they were computed over. The palette
     * asks several times per keystroke (key arm, zone mapping, renderer) over
     * rows that do not change between keystrokes. A list that differs in any
     * field drops the whole memo.
     *
     * @var array{rows: list<PaletteEntry>, hits: array<string, list<PaletteHit>>}|null
     */
    private static ?array $memo = null;

    private function __construct()
    {
    }

    /**
     * The unfiltered root list: recently used rows first, then bucketed by
     * category in first-seen order, so each category is one run the renderer
     * can put one heading over. The renderer must not reorder rows itself, or
     * the selected index would stop naming the highlighted row.
     *
     * @param list<PaletteEntry> $rows
     * @param list<string> $recent labels, most recent first
     * @return list<PaletteEntry>
     */
    public static function browse(array $rows, array $recent): array
    {
        $recency = array_flip($recent);
        // Stable, so rows never used keep their declared order.
        usort($rows, static fn(PaletteEntry $a, PaletteEntry $b): int
            => ($recency[$a->label] ?? \PHP_INT_MAX) <=> ($recency[$b->label] ?? \PHP_INT_MAX));

        $buckets = [];
        foreach ($rows as $row) {
            $buckets[$row->kind === PaletteEntryKind::Action ? $row->category : ''][] = $row;
        }

        return $buckets === [] ? [] : array_merge(...array_values($buckets));
    }

    /**
     * @param list<PaletteEntry> $rows
     * @return list<PaletteHit> every row in the given order for an empty query
     */
    public static function hits(string $query, array $rows): array
    {
        if ($query === '' || $rows === []) {
            return array_map(
                static fn(PaletteEntry $row): PaletteHit => new PaletteHit(
                    $row,
                    new MatchResult($query, $row->label, 0, []),
                    self::nameColumn($row, $row->slashName, $query, []),
                ),
                $rows,
            );
        }

        // Loose comparison on purpose: it compares the rows field by field.
        if (self::$memo === null || self::$memo['rows'] != $rows) {
            self::$memo = ['rows' => $rows, 'hits' => []];
        }
        // A numeric query becomes an int key; both lookups normalise it alike.
        if (isset(self::$memo['hits'][$query])) {
            return self::$memo['hits'][$query];
        }
        if (\count(self::$memo['hits']) >= self::MEMO_LIMIT) {
            unset(self::$memo['hits'][array_key_first(self::$memo['hits'])]);
        }

        return self::$memo['hits'][$query] = self::ranked($query, $rows);
    }

    /**
     * @param list<PaletteEntry> $rows
     * @return list<PaletteHit>
     */
    private static function ranked(string $query, array $rows): array
    {
        $slashed = str_starts_with($query, '/');
        // "/undo" and "undo" ask for the same command.
        $name = mb_strtolower(trim($slashed ? substr($query, 1) : $query), 'UTF-8');
        $labels = self::matches($query, array_map(static fn(PaletteEntry $row): string => $row->label, $rows));
        $names = $name === ''
            ? []
            : self::matches($name, array_values(array_unique(array_merge(...array_map(self::typeable(...), $rows)))));

        /** @var list<array{0: int, 1: int, 2: PaletteHit}> $found tier, rank inside it, hit */
        $found = [];
        foreach ($rows as $row) {
            $label = $labels[$row->label] ?? null;
            if ($label !== null && $row->kind === PaletteEntryKind::Prefill && !self::inOnePiece($label[1])) {
                // A prefill label ends in its argument syntax, long enough to
                // hold most short queries scattered over it.
                $label = null;
            }
            // A lone "/" asks for the commands, all of them.
            [$tier, $rank, $hit] = ($query === '/' && $row->slashName !== null ? [self::NAME_PREFIX, 0, [$row->slashName, []]] : null)
                ?? self::nameHit($row, $name, $names, $label === null)
                ?? ($label === null ? null : [self::LABEL, $label[0], null])
                ?? (!$slashed && self::describes($row, $name) ? [self::DESCRIPTION, 0, null] : [null, 0, null]);
            if ($tier === null) {
                continue;
            }

            [$spelling, $indices] = $hit ?? [null, []];
            $found[] = [$tier, $rank, new PaletteHit(
                $row,
                self::labelResult($row, $query, $label[1] ?? null, $tier, $spelling, $indices),
                self::nameColumn($row, $spelling ?? $row->slashName, $query, $indices),
            )];
        }

        // Stable, so rows of one tier and rank keep the palette's own order.
        usort($found, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_column($found, 2);
    }

    /**
     * The best way $query names $row, as tier, rank and [spelling, matched
     * indices], or null.
     *
     * @param array<string, array{0: int, 1: MatchResult}> $names
     * @return array{0: int, 1: int, 2: array{0: string, 1: list<int>}}|null
     */
    private static function nameHit(PaletteEntry $row, string $query, array $names, bool $fuzzy): ?array
    {
        if ($query === '') {
            return null;
        }

        $length = mb_strlen($query, 'UTF-8');
        foreach ($row->names as $spelling) {
            if (mb_strtolower($spelling, 'UTF-8') === $query) {
                return [self::EXACT_NAME, 0, [$spelling, range(0, $length - 1)]];
            }
        }

        $typeable = self::typeable($row);
        foreach ($typeable as $spelling) {
            if (str_starts_with(mb_strtolower($spelling, 'UTF-8'), $query)) {
                // The shorter the name, the nearer the query is to all of it.
                return [self::NAME_PREFIX, mb_strlen($spelling, 'UTF-8'), [$spelling, range(0, $length - 1)]];
            }
        }

        if ($fuzzy) {
            foreach ($typeable as $spelling) {
                if (isset($names[$spelling])) {
                    return [self::NAME, $names[$spelling][0], [$spelling, $names[$spelling][1]->indices()]];
                }
            }
        }

        return null;
    }

    /**
     * The spellings the row shows. A hidden row's name ("docs") is no command
     * and is painted nowhere, so only typing all of it finds the row.
     *
     * @return list<string>
     */
    private static function typeable(PaletteEntry $row): array
    {
        return $row->slashName === null ? [] : $row->names;
    }

    /** Whether every typed word occurs in the row's description. */
    private static function describes(PaletteEntry $row, string $query): bool
    {
        if ($row->description === '' || Width::of($query) < self::DESCRIPTION_MIN_CELLS) {
            return false;
        }

        $description = mb_strtolower($row->description, 'UTF-8');
        foreach (preg_split('/\s+/u', $query, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (!str_contains($description, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What to highlight in the label. A row found by its name also marks the
     * label when the query stands there in one piece ("undo" in "Undo last
     * turn"); letters scattered over it would only be noise beside the name.
     *
     * @param list<int> $indices matched indices of $spelling
     */
    private static function labelResult(PaletteEntry $row, string $query, ?MatchResult $label, int $tier, ?string $spelling, array $indices): MatchResult
    {
        if ($row->kind === PaletteEntryKind::Prefill && $spelling !== null) {
            // The label starts with the name itself; an alias is not in it.
            return new MatchResult($query, $row->label, 0, $spelling === $row->slashName ? self::shifted($indices) : []);
        }
        if ($label === null) {
            return new MatchResult($query, $row->label, 0, []);
        }

        return $tier === self::LABEL || self::inOnePiece($label) ? $label : new MatchResult($query, $row->label, 0, []);
    }

    /** Whether the matched characters stand side by side. */
    private static function inOnePiece(MatchResult $match): bool
    {
        $at = $match->indices();

        return $at !== [] && end($at) - $at[0] === \count($at) - 1;
    }

    /** @param list<int> $indices matched indices of $spelling, without its slash */
    private static function nameColumn(PaletteEntry $row, ?string $spelling, string $query, array $indices): ?MatchResult
    {
        return $spelling === null || $row->slashName === null || $row->kind === PaletteEntryKind::Prefill
            ? null
            : new MatchResult($query, '/' . $spelling, 0, self::shifted($indices));
    }

    /**
     * @param list<int> $indices
     * @return list<int> the same places behind a leading slash
     */
    private static function shifted(array $indices): array
    {
        return array_map(static fn(int $index): int => $index + 1, $indices);
    }

    /**
     * @param list<string> $candidates
     * @return array<string, array{0: int, 1: MatchResult}> candidate => its place in the matcher's order, and the match
     */
    private static function matches(string $query, array $candidates): array
    {
        self::$matcher ??= SmithWatermanMatcher::new(requireFullQuery: true);

        $matches = [];
        foreach (array_values(self::$matcher->matchAll($query, $candidates)) as $rank => $result) {
            $matches[$result->haystack] ??= [$rank, $result];
        }

        return $matches;
    }
}
