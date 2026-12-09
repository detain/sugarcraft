<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\DiffAlgorithm;
use SugarCraft\Diff\DiffOptions;

/**
 * Behaviour family for {@see \SugarCraft\Diff\Myers}, selected through
 * {@see DiffOptions::withAlgorithm()}: the two engines must agree byte for
 * byte wherever the bounded default does not degrade, a moved block must
 * stay a move, and the Myers path must produce a minimal script exactly
 * where the default path falls back to delete-all/insert-all.
 */
final class MyersTest extends TestCase
{
    private static function myers(): DiffOptions
    {
        return DiffOptions::new()->withAlgorithm(DiffAlgorithm::Myers);
    }

    public function test_a_single_replacement_matches_the_default_engine_byte_for_byte(): void
    {
        $before = "alpha\nbravo\ncharlie\ndelta\n";
        $after = "alpha\nX-ray\ncharlie\ndelta\n";

        self::assertSame(
            Diff::compute($before, $after)->unified('file.txt'),
            Diff::compute($before, $after, self::myers())->unified('file.txt'),
        );
    }

    public function test_a_pure_append_and_a_pure_delete_match_the_default_engine(): void
    {
        $lines = ['one', 'two', 'three', 'four'];
        $before = implode("\n", $lines) . "\n";
        $appended = implode("\n", [...$lines, 'five']) . "\n";
        $deleted = implode("\n", ['one', 'three', 'four']) . "\n";

        self::assertSame(
            Diff::compute($before, $appended)->unified('f'),
            Diff::compute($before, $appended, self::myers())->unified('f'),
        );
        self::assertSame(
            Diff::compute($before, $deleted)->unified('f'),
            Diff::compute($before, $deleted, self::myers())->unified('f'),
        );
    }

    public function test_a_moved_block_stays_a_move_instead_of_a_rewritten_middle(): void
    {
        // The case the sugar-dashboard block-move heuristic mis-called a
        // rewrite: three lines move from the top of the file to the bottom.
        // A correct minimal diff removes and adds exactly those three rows;
        // the untouched middle stays context on both hunks.
        $middle = '';
        for ($number = 1; $number <= 8; $number++) {
            $middle .= "line-$number\n";
        }
        $before = "moved-1\nmoved-2\nmoved-3\n{$middle}";
        $after = "{$middle}moved-1\nmoved-2\nmoved-3\n";

        $diff = Diff::compute($before, $after, self::myers());

        self::assertFalse($diff->degraded);
        self::assertSame(3, $diff->removedLines());
        self::assertSame(3, $diff->addedLines());
        self::assertCount(2, $diff->hunks);
        foreach ($diff->hunks as $hunk) {
            self::assertGreaterThanOrEqual(3, $hunk->oldLines);
            self::assertGreaterThanOrEqual(3, $hunk->newLines);
        }
    }

    public function test_scattered_edits_stay_minimal_where_the_default_engine_degrades(): void
    {
        $old = '';
        $new = '';
        for ($number = 1; $number <= 200; $number++) {
            $oldRow = match (true) {
                $number === 1 => 'head-1',
                $number === 200 => 'tail-200',
                default => "line-$number",
            };
            $newRow = match (true) {
                $number === 1 => 'head-1-new',
                $number === 200 => 'tail-200-new',
                $number % 2 === 0 => "spaced-$number",
                default => "line-$number",
            };
            $old .= $oldRow . "\n";
            $new .= $newRow . "\n";
        }

        $degrading = Diff::compute($old, $new, DiffOptions::new()->withMaxLcsCells(100));
        self::assertTrue($degrading->degraded, 'the bounded default must fall back on this middle');
        self::assertSame(200, $degrading->removedLines());
        self::assertSame(200, $degrading->addedLines());

        $exact = Diff::compute($old, $new, DiffOptions::new()->withMaxLcsCells(100)->withAlgorithm(DiffAlgorithm::Myers));
        self::assertFalse($exact->degraded, 'Myers has no budget to fall out of');
        self::assertSame(101, $exact->removedLines());
        self::assertSame(101, $exact->addedLines());
    }

    public function test_scattered_edits_agree_between_the_engines_under_the_default_budget(): void
    {
        // The same scattered input, now inside the default cell budget: the
        // bounded table is exact here, so both engines must print the same
        // patch — the Myers rewrite is an engine, not a policy.
        $old = '';
        $new = '';
        for ($number = 1; $number <= 40; $number++) {
            $old .= "line-$number\n";
            $new .= $number % 2 === 0 ? "spaced-$number\n" : "line-$number\n";
        }

        self::assertSame(
            Diff::compute($old, $new)->unified('f'),
            Diff::compute($old, $new, self::myers())->unified('f'),
        );
    }

    public function test_whitespace_and_case_folding_flow_through_the_fingerprint_keys(): void
    {
        // Myers must never compare raw text itself — the fold rules are the
        // DiffOptions' job on both engines.
        $before = "hello world\nsecond\n";
        $after = "HELLO   WORLD\nsecond\n";

        self::assertSame(
            Diff::compute($before, $after, DiffOptions::new()->withIgnoreWhitespace()->withIgnoreCase())->unified('f'),
            Diff::compute(
                $before,
                $after,
                DiffOptions::new()->withIgnoreWhitespace()->withIgnoreCase()->withAlgorithm(DiffAlgorithm::Myers),
            )->unified('f'),
        );
    }

    public function test_the_terminator_mismatch_pair_renders_under_myers_exactly_as_under_the_table(): void
    {
        // sugar-diff-022 machinery runs before engine dispatch, so the
        // GNU `-c`/`+c` pair shape is engine-independent.
        $before = "shared\nlast\n";
        $after = "shared\nlast";

        self::assertSame(
            Diff::compute($before, $after, DiffOptions::new()->withNoNewlineAnnotation())->unified('f'),
            Diff::compute($before, $after, self::myers()->withNoNewlineAnnotation())->unified('f'),
        );
    }
}
