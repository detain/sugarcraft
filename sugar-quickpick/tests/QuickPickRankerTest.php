<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick\Tests;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Fuzzy\MatchResult;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\QuickPick\{FilteredItem, QuickPick, Item};
use PHPUnit\Framework\TestCase;

/**
 * The sugar-fuzzy pluggable ranker: setRanker() makes a non-empty filter rank
 * items by descending fuzzy score (true subsequence) and highlight the scored
 * runes, instead of the default contiguous-substring/anchor filter.
 */
final class QuickPickRankerTest extends TestCase
{
    /** @return list<Item> */
    private function fruits(): array
    {
        return [
            new FilteredItem(1, 'apple'),
            new FilteredItem(2, 'banana'),
            new FilteredItem(3, 'cherry'),
        ];
    }

    /** @param array<string,int> $scores candidate => score (<= 0 means no match) */
    private function scoreMatcher(array $scores): FuzzyMatcher
    {
        return new class($scores) implements FuzzyMatcher {
            /** @param array<string,int> $scores */
            public function __construct(private array $scores)
            {
            }

            public function match(string $query, string $candidate): ?MatchResult
            {
                $score = $this->scores[$candidate] ?? 0;

                return $score > 0 ? new MatchResult($query, $candidate, $score, [0]) : null;
            }

            public function score(string $query, string $candidate): int
            {
                // Mirrors this double's own match() verdict (interface contract:
                // score == match()?->score ?? 0) — the ranker-ordering pins
                // (descending score / zero-score exclusion) read the SAME table
                // match() consults, so a score() leg stays truthful.
                return $this->scores[$candidate] ?? 0;
            }

            public function matchAll(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): array
            {
                $results = [];
                foreach ($candidates as $candidate) {
                    $m = $this->match($query, (string) $candidate);
                    if ($m !== null) {
                        $results[] = $m;
                    }
                }
                \usort($results, static fn(MatchResult $a, MatchResult $b): int => $b->score <=> $a->score);

                return $results;
            }

            public function matchAllGenerator(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): \Generator
            {
                yield from $this->matchAll($query, $candidates, $limit, $minScore);
            }
        };
    }

    /** A matcher that always matches with a fixed set of character indices. */
    private function indicesMatcher(array $indices): FuzzyMatcher
    {
        return new class($indices) implements FuzzyMatcher {
            /** @param list<int> $indices */
            public function __construct(private array $indices)
            {
            }

            public function match(string $query, string $candidate): ?MatchResult
            {
                return new MatchResult($query, $candidate, 10, $this->indices);
            }

            public function score(string $query, string $candidate): int
            {
                // This double always matches with a fixed score of 10; score()
                // carries the same constant (contract: score == match()?->score ?? 0).
                return 10;
            }

            public function matchAll(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): array
            {
                $results = [];
                foreach ($candidates as $candidate) {
                    $results[] = $this->match($query, (string) $candidate);
                }

                return $results;
            }

            public function matchAllGenerator(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): \Generator
            {
                yield from $this->matchAll($query, $candidates, $limit, $minScore);
            }
        };
    }

    /** @return list<string> */
    private function values(QuickPick $h): array
    {
        return array_map(static fn(Item $i): string => $i->value(), $h->items());
    }

    public function testRankerOrdersByDescendingScore(): void
    {
        $h = QuickPick::new($this->fruits())
            ->withRanker($this->scoreMatcher(['apple' => 10, 'banana' => 30, 'cherry' => 20]))
            ->show()
            ->type('x');

        self::assertSame(['banana', 'cherry', 'apple'], $this->values($h));
    }

    public function testRankerExcludesZeroScores(): void
    {
        $h = QuickPick::new($this->fruits())
            ->withRanker($this->scoreMatcher(['apple' => 10, 'banana' => 0, 'cherry' => 20]))
            ->show()
            ->type('x');

        self::assertSame(['cherry', 'apple'], $this->values($h));
    }

    public function testRankerTieBreaksOnOriginalOrder(): void
    {
        $h = QuickPick::new($this->fruits())
            ->withRanker($this->scoreMatcher(['apple' => 10, 'banana' => 10, 'cherry' => 10]))
            ->show()
            ->type('x');

        self::assertSame(['apple', 'banana', 'cherry'], $this->values($h));
    }

    public function testRankerStillRespectsTheFilterFn(): void
    {
        $h = QuickPick::new($this->fruits())
            ->withFilterFn(static fn(Item $i): bool => $i->value() !== 'banana')
            ->withRanker($this->scoreMatcher(['apple' => 10, 'banana' => 30, 'cherry' => 20]))
            ->show()
            ->type('x');

        // banana scores highest but is excluded by the predicate.
        self::assertSame(['cherry', 'apple'], $this->values($h));
    }

    public function testEmptyFilterWithRankerReturnsAllItemsUnranked(): void
    {
        $h = QuickPick::new($this->fruits())
            ->withRanker($this->scoreMatcher([]))   // would match nothing if consulted
            ->show();                              // filterText is ''

        self::assertSame(['apple', 'banana', 'cherry'], $this->values($h));
    }

    public function testRealMatcherFindsASubsequenceTheSubstringFilterMisses(): void
    {
        $items = [new FilteredItem(1, 'terminal'), new FilteredItem(2, 'train')];

        // 'tml' is a subsequence of t-e-r-m-i-n-a-l but not a contiguous substring;
        // it outranks 'train', which only aligns the leading 't'.
        $fuzzy = QuickPick::new($items)->withRanker(new SmithWatermanMatcher())->show()->type('tml');
        self::assertContains('terminal', $this->values($fuzzy));
        self::assertSame('terminal', $this->values($fuzzy)[0], 'the full subsequence ranks first');

        // The default (no ranker) substring filter finds nothing for 'tml'.
        $plain = QuickPick::new($items)->show()->type('tml');
        self::assertSame([], $this->values($plain), 'substring filtering cannot match a non-contiguous query');
    }

    public function testClearingTheRankerRestoresSubstringFiltering(): void
    {
        $base = QuickPick::new($this->fruits())->withRanker(new SmithWatermanMatcher());

        $restored = $base->withRanker(null)->show()->type('an');  // substring 'an' (anchored)

        // 'banana' contains 'an' near the front; apple/cherry do not.
        self::assertSame(['banana'], $this->values($restored));
    }

    public function testFuzzyHighlightWrapsTheScoredRunes(): void
    {
        $h = QuickPick::new([new FilteredItem(1, 'terminal')])
            ->withRanker($this->indicesMatcher([0, 1]))      // highlight 'te'
            ->withMatchStyle("\e[1m")
            ->withItemFormatter(static fn(string $v, bool $sel): string => $v)
            ->withWindowWidth(40)
            ->withWindowHeight(5)
            ->withOffset(0, 0)
            ->show()
            ->type('te');

        $bg = implode("\n", array_fill(0, 5, str_repeat(' ', 40)));
        $out = $h->view($bg);

        self::assertStringContainsString("\e[1mte" . Ansi::reset() . 'rminal', $out);
    }

    public function testHighlightedItemLineIsExactlyTheVisibleWindowWidth(): void
    {
        $width = 40;
        $h = QuickPick::new([new FilteredItem(1, 'terminal')])
            ->withRanker($this->indicesMatcher([0, 1]))      // highlight 'te'
            ->withMatchStyle("\e[1m")
            ->withItemFormatter(static fn (string $v, bool $sel): string => $v)
            ->withWindowWidth($width)
            ->withWindowHeight(5)
            ->withOffset(0, 0)
            ->show()
            ->type('te');

        // Mirror the real consumer: render over a blank canvas exactly $width cells wide.
        $bg = implode("\n", array_fill(0, 5, str_repeat(' ', $width)));
        $lines = explode("\n", $h->view($bg));

        // header(0), separator(1), then the first item row.
        $itemLine = $lines[2];
        self::assertStringContainsString('rminal', $itemLine, 'sanity: this is the item row');
        // The styled run survives intact (escapes not split by the width math) …
        self::assertStringContainsString("\e[1mte" . Ansi::reset() . 'rminal', $itemLine);
        // … and the row is exactly $width VISIBLE cells (the old mb_substr/str_pad
        // counted the escape bytes as columns and left the box edge short at 32).
        self::assertSame($width, Width::of($itemLine), 'box edge is straight at the visible width');
    }

    public function testAutoWidthMeasuresHighlightedItemsInVisibleCells(): void
    {
        // computeWidth() (no explicit setWindowWidth) must measure in visible
        // cells: a CJK item is 本=2 cells, not 3 bytes.
        $h = QuickPick::new([new FilteredItem(1, '日本語')]) // 3 wide runes = 6 cells
            ->withRanker($this->indicesMatcher([0]))
            ->withMatchStyle("\e[33m")
            ->withItemFormatter(static fn (string $v, bool $sel): string => $v)
            ->withWindowHeight(4)
            ->withOffset(0, 0)
            ->show()
            ->type('本');

        // computeWidth = max(prompt+filter+caret+5, itemMax+2), all in visible cells.
        $expected = max(Width::of('> ') + Width::of('本') + Width::of('▏') + 5, Width::of('日本語') + 2); // = 10
        // Canvas exactly the auto width so no trailing background cells inflate it.
        $bg = implode("\n", array_fill(0, 4, str_repeat(' ', $expected)));
        $lines = explode("\n", $h->view($bg));

        // The separator row is exactly the auto width — in cells, not bytes (the
        // old strlen path would have sized it to 11 from the 9-byte/6-cell value).
        self::assertSame($expected, Width::of($lines[1]), 'auto width measured in cells, not bytes');
        self::assertStringContainsString("\e[33m", $lines[2], 'the CJK highlight survives');
    }

    public function testEmptyBatchAnswerIsFinalNoPerItemRescore(): void
    {
        // -037 re-pin: a supported ranker answering "nothing scored" gets an
        // empty list, not a corpus-wide per-item rescore. (The old behavior
        // ALSO listed items when the per-item half disagreed with the batch
        // half; the contract now treats matchAll as authoritative.)
        $noMatch = new class implements FuzzyMatcher {
            public int $matchCalls = 0;

            public function match(string $query, string $candidate): ?MatchResult
            {
                $this->matchCalls++;
                // Match the raw value (so it WOULD be listed per-item) but
                // not the formatted "* value".
                return str_starts_with($candidate, '*') ? null : new MatchResult($query, $candidate, 5, [0]);
            }

            public function score(string $query, string $candidate): int
            {
                // Same verdict as match() without touching matchCalls: this
                // double's whole point is counting ranker contact, and the
                // pin asserts match() specifically stays at zero on the
                // final-empty-batch path.
                return \str_starts_with($candidate, '*') ? 0 : 5;
            }

            public function matchAll(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): array
            {
                // A supported batch answer of "nothing scored" — under -037
                // this is FINAL, not a trigger to re-score the corpus.
                return [];
            }

            public function matchAllGenerator(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): \Generator
            {
                yield from $this->matchAll($query, $candidates, $limit, $minScore);
            }
        };

        $h = QuickPick::new([new FilteredItem(1, 'apple')])
            ->withRanker($noMatch)
            ->withMatchStyle("\e[1m")
            ->withItemFormatter(static fn(string $v, bool $sel): string => '* ' . $v)
            ->withWindowWidth(40)
            ->withWindowHeight(5)
            ->withOffset(0, 0)
            ->show()
            ->type('a');

        $out = $h->view($bg = implode("\n", array_fill(0, 5, str_repeat(' ', 40))));

        // -037: the empty batch answer stands. The old code treated it as
        // "unsupported" and re-scored every item through match() — that
        // rescore cost the whole corpus on each empty keystroke.
        self::assertSame(0, $noMatch->matchCalls, 'an empty batch answer must not trigger per-item match()');
        self::assertStringContainsString('no matches', $out, 'the batch answer is final: nothing to list');
        self::assertStringNotContainsString('apple', $out);
    }

    public function testViewNeverAsksTheRankerForHighlightIndices(): void
    {
        // -069: applyRankedFilter() owns the only ranker contact in the class.
        // The old highlightFuzzy() re-ran match() for every visible row on
        // every frame — indices it already had, then threw away.
        $ranker = new class implements FuzzyMatcher {
            public int $matchCalls = 0;

            public function match(string $query, string $candidate): ?MatchResult
            {
                ++$this->matchCalls;
                $pos = \mb_strpos(\mb_strtolower($candidate, 'UTF-8'), \mb_strtolower($query, 'UTF-8'), 0, 'UTF-8');

                return $pos === false ? null : new MatchResult($query, $candidate, 10, [$pos]);
            }

            public function score(string $query, string $candidate): int
            {
                // Same fold verdict as match(), same 10 on a hit — deliberately
                // NOT routed through match() because this double counts contact
                // there and the zero-frame-contact pin is about match().
                $pos = \mb_strpos(\mb_strtolower($candidate, 'UTF-8'), \mb_strtolower($query, 'UTF-8'), 0, 'UTF-8');

                return $pos === false ? 0 : 10;
            }

            public function matchAll(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): array
            {
                $out = [];
                foreach ($candidates as $candidate) {
                    $result = $this->match($query, $candidate);
                    if ($result !== null && $result->score >= $minScore) {
                        $out[] = $result;
                    }
                }
                return $out;
            }

            public function matchAllGenerator(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): \Generator
            {
                yield from $this->matchAll($query, $candidates, $limit, $minScore);
            }
        };

        $bg = \implode("\n", \array_fill(0, 8, \str_repeat(' ', 40)));
        $h = QuickPick::new([new FilteredItem(1, 'apple'), new FilteredItem(2, 'grape')])
            ->withWindowWidth(40)
            ->withRanker($ranker)
            ->withMatchStyle("\x1b[33m")
            ->show()
            ->type('ap');

        $ranker->matchCalls = 0; // discount the filter pass itself
        $out = $h->view($bg) . $h->view($bg) . $h->view($bg);

        self::assertSame(0, $ranker->matchCalls, 'three rendered frames must cost zero ranker calls');
        self::assertStringContainsString("\x1b[33m", $out, 'the carried indices must still paint (non-vacuity)');
    }

    public function testMatchIndicesReadOffTheCarriedWeakMapWithoutRescoring(): void
    {
        // -063: matchIndices() is a pure read off the same rankedHits table
        // the renderer consumes. A model-only highlight host used to re-run
        // matchAll() over the whole filtered set EVERY FRAME to recover these
        // indices; the pin is that reading them back costs zero further ranker
        // contact — one filter pass scores once, however many rows read it.
        $ranker = new class implements FuzzyMatcher {
            public int $matchAllCalls = 0;

            public function match(string $query, string $candidate): ?MatchResult
            {
                return new MatchResult($query, $candidate, 10, [0, 2]);
            }

            public function score(string $query, string $candidate): int
            {
                return 10;
            }

            public function matchAll(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): array
            {
                ++$this->matchAllCalls;
                $out = [];
                foreach ($candidates as $candidate) {
                    $out[] = new MatchResult($query, (string) $candidate, 10, [0, 2]);
                }

                return $out;
            }

            public function matchAllGenerator(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): \Generator
            {
                yield from $this->matchAll($query, $candidates, $limit, $minScore);
            }
        };

        $h = QuickPick::new([new FilteredItem(1, 'apple'), new FilteredItem(2, 'grape')])
            ->withRanker($ranker)
            ->show()
            ->type('ap');

        self::assertSame(1, $ranker->matchAllCalls, 'one filter pass scores once');

        // Read every visible row back, twice — none of that may re-touch the
        // ranker, which is exactly the per-frame re-score ssh-launcher paid.
        foreach ($h->items() as $row) {
            self::assertSame([0, 2], $h->matchIndices($row), 'the carried indices come back raw-addressed');
        }
        self::assertSame([0, 2], $h->matchIndices($h->items()[0]), 'idempotent read');

        self::assertSame(1, $ranker->matchAllCalls, 'reading indices back costs zero further ranker contact');
    }

    public function testMatchIndicesIsNullOnTheDefaultSubstringPath(): void
    {
        // -063 grammar, decided once: matchIndices() is a RANKED-path read.
        // With no ranker the engine highlights via the contiguous-substring
        // walk, which carries no per-item indices, so the accessor answers
        // null — the host derives its own (or sets a ranker). An empty filter
        // answers null for the same reason: nothing was ever scored.
        $items = [new FilteredItem(1, 'apple'), new FilteredItem(2, 'grape')];

        $plain = QuickPick::new($items)->show()->type('ap');   // substring 'ap' → apple
        self::assertNotEmpty($plain->items(), 'sanity: the substring filter found a hit');
        foreach ($plain->items() as $row) {
            self::assertNull($plain->matchIndices($row), 'no ranker set means no carried ranked answer');
        }

        $ranked = QuickPick::new($items)
            ->withRanker($this->indicesMatcher([0]))
            ->show()
            ->type('ap');
        self::assertSame([0], $ranked->matchIndices($ranked->items()[0]), 'the ranked path carries indices');

        $cleared = $ranked->clear();
        self::assertNull($cleared->matchIndices($cleared->items()[0]), 'an empty filter carries no ranked answer');
    }
}
