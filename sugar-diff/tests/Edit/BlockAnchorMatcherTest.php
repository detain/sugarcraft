<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests\Edit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SugarCraft\Diff\Edit\BlockAnchorMatcher;

/**
 * sugar-diff-001 + sugar-diff-017: the two ledgers that bound a
 * BlockAnchorMatcher search — line pairs AND the byte cells
 * (strlen(a) x strlen(b)) those pairs' edit distances actually pay — and the
 * exhaustion semantics that stop mid-loop and keep the candidates already
 * completed.
 *
 * Every cost claim here is pinned on the LEDGERS, never the wall clock: the
 * refusal is what bounds the work, and an assertion that times the work would
 * be tomorrow's flake. The constants are read through reflection so a silent
 * re-base of either ceiling trips these pins instead of quietly moving them.
 *
 * sugar-diff-STEP-01 landed in commit 619ec860e26b, whose bare subject carried
 * no base-red paste; the seat's probe re-measured against the pre-fix bytes
 * (619ec860e26b^) on 2026-12-23 and kept durable here. Same input as the
 * longPair() filler below — ten pairs of 12,000-character lines through the
 * then-three-argument similarity(), which counted pairs only: 10 of
 * 200,000 pair units spent, 1,440,000,000 byte cells paid, 2,535.3 ms wall.
 * Red at base: nothing bounded that work. The same input through the shipped
 * similarity() with the cell ledger armed at MAX_LINE_CELLS = 16,000,000
 * refuses inside the first pair (its 144,000,000-cell cost no longer fits):
 * cells 16,000,000 -> 0, 0 pair units spent, 0.0 ms, and the pessimistic
 * score 0.0 an exhausted caller discards.
 */
final class BlockAnchorMatcherTest extends TestCase
{
    /**
     * Deterministic filler: an LCG over a 37-char alphabet, so a "long line"
     * here is byte-reproducible and carries no common prefix/suffix shortcut
     * that could make levenshtein cheaper than its |a| x |b| charge.
     *
     * @return array{0: string, 1: string} the line and its ~1%-mutated twin
     */
    private static function longPair(int $length, int $seed): array
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $line = '';
        for ($i = 0; $i < $length; $i++) {
            $seed = ($seed * 1103515245 + 12345) & 0x7FFFFFFF;
            $line .= $alphabet[$seed % 36];
        }
        $mutated = str_split($line);
        for ($i = 5; $i < $length; $i += 97) {
            $mutated[$i] = 'Z';
        }

        return [$line, implode('', $mutated)];
    }

    public function testSimilarityChargesByteCellsAtTheExactBoundary(): void
    {
        // One pair of 4-char lines costs exactly 4 x 4 = 16 cells.
        $a = ['abcd'];
        $b = ['abce'];

        // n-1: the pair does not fit, so it is REFUSED — never paid. The
        // pessimistic average (the one line scores 0 of 1) is returned, the
        // whole remaining ledger is spent, and the pair ledger is untouched.
        $pairs = 10;
        $cells = 15;
        self::assertSame(0.0, BlockAnchorMatcher::similarity($a, $b, $pairs, $cells));
        self::assertSame(0, $cells, 'a refused pair spends the rest of the cell ledger');
        self::assertSame(10, $pairs, 'a pair that was never compared was never charged');

        // n: it fits exactly, is paid, and the ledger lands on 0.
        $pairs = 10;
        $cells = 16;
        self::assertSame(0.75, BlockAnchorMatcher::similarity($a, $b, $pairs, $cells));
        self::assertSame(0, $cells);
        self::assertSame(9, $pairs);

        // n+1: paid with one cell to spare.
        $pairs = 10;
        $cells = 17;
        self::assertSame(0.75, BlockAnchorMatcher::similarity($a, $b, $pairs, $cells));
        self::assertSame(1, $cells);
        self::assertSame(9, $pairs);
    }

    public function testSimilarityDecrementsCallerLedgersByRef(): void
    {
        $pairs = 10;
        $cells = 100;
        // Two identical pairs of 2-char lines: 2 comparisons, 2 x (2 x 2) cells.
        self::assertSame(1.0, BlockAnchorMatcher::similarity(['ab', 'cd'], ['ab', 'cd'], $pairs, $cells));
        self::assertSame(8, $pairs, 'the caller\'s pair variable is the one decremented');
        self::assertSame(92, $cells, 'the caller\'s cell variable is the one decremented');

        // The ledgers are optional: a call without them scores normally.
        self::assertSame(1.0, BlockAnchorMatcher::similarity(['ab'], ['ab']));
    }

    public function testSimilarityBreaksInsideTheLoopWhenCellsRunOutMidRun(): void
    {
        // 20 cells pay the first pair (16) and refuse the second: the return
        // lands mid-loop, one line into a two-line run, with the completed
        // line's score kept (1 of 2) rather than the whole call discarded.
        $pairs = 10;
        $cells = 20;
        self::assertSame(0.5, BlockAnchorMatcher::similarity(['abcd', 'abcd'], ['abcd', 'abce'], $pairs, $cells));
        self::assertSame(0, $cells);
        self::assertSame(9, $pairs, 'exactly the pairs compared were charged, no more');
    }

    public function testSimilarityStopsAtASpentPairLedgerWithoutChargingCells(): void
    {
        $pairs = 0;
        $cells = 1000;
        self::assertSame(0.0, BlockAnchorMatcher::similarity(['ab'], ['ab'], $pairs, $cells));
        self::assertSame(0, $pairs);
        self::assertSame(1000, $cells, 'a comparison the pair ledger refused never reached the cell ledger');
    }

    public function testPastTheCellBudgetFindRefusesButKeepsCompletedCandidates(): void
    {
        $cells = (int) (new ReflectionClass(BlockAnchorMatcher::class))->getConstant('MAX_LINE_CELLS');
        self::assertGreaterThan(0, $cells, 'reflection read the private ceiling');

        $n1 = str_repeat('a', 40);
        $n2 = str_repeat('b', 40);
        $old = "START\n{$n1}\n{$n2}\nEND";
        // A middle whose pairs cost 40 x (cells/40 + 1) > cells: the FIRST
        // comparison of the first such pair is already over budget.
        $long = str_repeat('c', intdiv($cells, 40) + 1);
        $complete = "START\n{$n1}\n{$n2}\nEND";
        $refuse = "START\n{$long}\n{$long}\nEND";

        // Block one completes (its candidate is a real match), then block two
        // exhausts the ledger mid-loop. The answer is TRUNCATED, not EMPTY:
        // the completed candidate survives.
        $content = $complete . "\n" . $refuse . "\n";
        $found = (new BlockAnchorMatcher())->find($content, $old, 'NEW');
        self::assertCount(1, $found, 'exhaustion keeps the candidates completed before it');
        self::assertStringContainsString($n1, $found[0]->matchedIn($content));

        // The refusal arm itself: when the exhausting block is the FIRST one,
        // nothing has completed yet and the stage reports no match — the
        // conservative answer the pre-budget chain was tuned against.
        $content = $refuse . "\n" . $complete . "\n";
        self::assertSame([], (new BlockAnchorMatcher())->find($content, $old, 'NEW'));
    }

    public function testOneHugePairIsRefusedByTheCellLedgerAlone(): void
    {
        // The sugar-diff-001 shape: 12,000-char lines. Ten such pairs consume
        // ten of the 200,000 pair units — a rounding error in that ledger —
        // while ONE pair costs 144,000,000 byte cells, nearly nine times the
        // whole cell ledger. The cell ledger refuses the first pair outright;
        // the pair ledger never moves.
        $pairBudget = (int) (new ReflectionClass(BlockAnchorMatcher::class))->getConstant('MAX_LINE_COMPARISONS');
        $cellBudget = (int) (new ReflectionClass(BlockAnchorMatcher::class))->getConstant('MAX_LINE_CELLS');
        self::assertGreaterThan(0, $pairBudget);
        self::assertGreaterThan(0, $cellBudget);

        [$a1, $b1] = self::longPair(12_000, 7);
        self::assertGreaterThan(
            $cellBudget,
            strlen($a1) * strlen($b1),
            'one 12k-char pair must outweigh the whole cell ledger for this pin to hold its shape',
        );

        $pairs = $pairBudget;
        $cells = $cellBudget;
        $score = BlockAnchorMatcher::similarity([$a1, $a1], [$b1, $b1], $pairs, $cells);
        self::assertSame(0.0, $score, 'the ledger refused the pair, so nothing was scored');
        self::assertSame($pairBudget, $pairs, 'the pair ledger paid for a comparison never made');
        self::assertSame(0, $cells, 'the cell ledger reports the refusal');

        // The same shape at a size the ledger admits: two 2,000-char pairs
        // (8,000,000 cells) complete inside a 10,000,000-cell budget, with
        // exact accounting on both sides.
        [$a2, $b2] = self::longPair(2_000, 11);
        $pairs = $pairBudget;
        $cells = 10_000_000;
        $score = BlockAnchorMatcher::similarity([$a2, $a2], [$b2, $b2], $pairs, $cells);
        self::assertGreaterThan(0.9, $score, 'adequate budget completes the work');
        self::assertSame($pairBudget - 2, $pairs);
        self::assertSame(10_000_000 - 2 * 2_000 * 2_000, $cells);
    }

    public function testThePairLedgerStillBitesFirstOnBraceHeavyFiles(): void
    {
        // The pathological file the pair ceiling was tuned against (its
        // docblock cites 8.1 s on a 284 KB brace file): 1-char middle lines
        // cost 1 cell per pair, so 200,000 comparisons exhaust the PAIR
        // ledger before the cell ledger moves — existing callers keep the
        // exact limit they were measured against.
        $middle = implode("\n", array_fill(0, 20, '}'));
        $block = "START\n{$middle}\nEND";
        // Each similarity() early-aborts after 8 charged pairs (0.35 x 20 + 1);
        // 25,001 blocks spend 200,008 > MAX_LINE_COMPARISONS comparisons.
        $content = implode("\n", array_fill(0, 25_001, $block)) . "\n";
        $old = 'START' . "\n" . implode("\n", array_fill(0, 20, '{')) . "\nEND";

        $found = (new BlockAnchorMatcher())->find($content, $old, 'NEW');

        self::assertSame([], $found, 'the pair budget still refuses a brace-heavy miss');
    }
}
