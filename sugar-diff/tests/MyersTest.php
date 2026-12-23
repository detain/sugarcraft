<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\DiffAlgorithm;
use SugarCraft\Diff\DiffOptions;
use SugarCraft\Diff\Myers;

/**
 * Behavior family for {@see \SugarCraft\Diff\Myers}, selected through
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
        // sugar-diff-028: the exact per-hunk shape replaces the >=3 floor, so
        // a placement rule change that splits this move across unequal hunks
        // goes red instead of staying green. (6,3)/(3,6) is OUR engine's
        // placement — 3 moved rows plus 3 context rows on the opposite side —
        // not a GNU contract, so it is pinned the way the family's separate
        // disclosure pin records tie placement: to be noticed, not to bind
        // another tool (audit 2026-12-21).
        $shapes = [];
        foreach ($diff->hunks as $hunk) {
            $shapes[] = [$hunk->oldLines, $hunk->newLines];
        }
        self::assertSame([[6, 3], [3, 6]], $shapes);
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
        self::assertFalse($exact->degraded, 'the default frontier budget covers this middle');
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

    /** @return array{0:string,1:string} the 200-row scattered replace the minimal-exactness pin walks */
    private function scatteredPair(): array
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

        return [$old, $new];
    }

    public function test_frontier_budget_exhaustion_falls_back_to_the_bounded_lcs_path(): void
    {
        // sugar-diff-005: the 200-row middle has D = 202, so a completed
        // walk retains (203*204)/2 = 20,706 frontier cells — far past the
        // 500 pinned here. The walk stops, the run degrades, and the answer
        // comes from the bounded LCS path: within the default table budget
        // that path is exact, so the patch itself stays minimal.
        [$old, $new] = $this->scatteredPair();

        $stopped = Diff::compute($old, $new, self::myers()->withMaxMyersCells(500));

        self::assertTrue($stopped->degraded, 'the stopped walk reports the fallback');
        self::assertSame(101, $stopped->removedLines(), 'the bounded LCS fallback still answers minimally');
        self::assertSame(101, $stopped->addedLines());
        self::assertSame(
            Diff::compute($old, $new)->unified('f'),
            $stopped->unified('f'),
            'the fallback is byte-identical to the default engine on the same middle',
        );
    }

    public function test_max_lcs_cells_chooses_the_fallback_shape_under_a_stopped_myers_walk(): void
    {
        // sugar-diff-031, made observable: once the frontier budget stops
        // the walk, maxLcsCells decides the shape of the fallback — the
        // table (minimal 101/101, above) or the delete-all/insert-all block
        // (here). The knob is live under Myers, no longer inert.
        [$old, $new] = $this->scatteredPair();

        $blocked = Diff::compute(
            $old,
            $new,
            self::myers()->withMaxMyersCells(500)->withMaxLcsCells(100),
        );

        self::assertTrue($blocked->degraded);
        self::assertSame(200, $blocked->removedLines(), 'the over-budget fallback deletes the whole middle');
        self::assertSame(200, $blocked->addedLines());
    }

    /** @return array{0:string,1:string} a disjoint n-vs-n middle: a1..an against b1..bn */
    private function disjointMiddle(int $n): array
    {
        $old = [];
        $new = [];
        for ($i = 1; $i <= $n; $i++) {
            $old[] = "a{$i}";
            $new[] = "b{$i}";
        }

        return [implode("\n", $old) . "\n", implode("\n", $new) . "\n"];
    }

    public function test_the_2000_sweep_point_stays_on_the_myers_path_under_the_default_budget(): void
    {
        // sugar-diff-005 acceptance pin, behavioural arm: the measured
        // 2000-vs-2000 sweep point — a completed walk retains
        // (4001*4002)/2 = 8,006,001 frontier cells, inside the 10,000,000
        // default — must still ANSWER ON THE MYERS PATH. degraded=false is
        // the observation that the bound did not fire; the arithmetic pin
        // in DiffOptionsTest cannot see a silent degrade, this fixture can.
        [$old, $new] = $this->disjointMiddle(2000);

        $diff = Diff::compute($old, $new, self::myers());

        self::assertFalse($diff->degraded, 'the 2000-vs-2000 point stays correct-path');
        self::assertSame(2000, $diff->removedLines(), 'the minimal script deletes the disjoint middle');
        self::assertSame(2000, $diff->addedLines());
    }

    public function test_the_3000_sweep_point_degrades_instead_of_exhausting_the_trace(): void
    {
        // sugar-diff-005 acceptance pin, behavioural arm — the seat's
        // 3000-fatal fixture. Before the bound landed this middle (a
        // completed walk retains (6001*6002)/2 = 18,007,001 frontier cells)
        // exhausted 1 GiB and died; now the default budget stops the walk
        // and the run answers degraded through the fallback block, with
        // the trace's peak measured under the fatal threshold. Mutation
        // law: neuter the budget (e.g. the default to PHP_INT_MAX) and the
        // walk completes again — degraded=false — reddening this pin.
        [$old, $new] = $this->disjointMiddle(3000);

        $diff = Diff::compute($old, $new, self::myers());

        self::assertTrue($diff->degraded, 'the 3000-vs-3000 point stops inside the budget and degrades');
        self::assertSame(3000, $diff->removedLines(), 'the degraded run still answers: delete-all/insert-all');
        self::assertSame(3000, $diff->addedLines());
    }

    public function test_kinds_stops_and_returns_null_once_the_frontier_budget_is_exhausted(): void
    {
        // Class-level pin for the bound itself (mutation target: neuter the
        // budget check and the null never comes back). A disjoint 60-vs-60
        // key middle completes at D = 120 and retains (121*122)/2 = 7,381
        // frontier cells: a budget below that stops the walk, a budget
        // above it must serve the very bytes the unbounded walk produced —
        // the bound gates retention, never the path.
        $aKeys = array_values(array_map(static fn (int $i): string => "a{$i}", range(1, 60)));
        $bKeys = array_values(array_map(static fn (int $i): string => "b{$i}", range(1, 60)));

        self::assertNull(Myers::kinds($aKeys, $bKeys, 1_000), 'the walk stops inside its budget');

        $bounded = Myers::kinds($aKeys, $bKeys, 20_000);
        $unbounded = Myers::kinds($aKeys, $bKeys);

        self::assertNotNull($bounded, 'a budget above the retained footprint completes the walk');
        self::assertNotNull($unbounded);
        self::assertSame($unbounded, $bounded, 'the budget must not bend the path');
    }

    public function test_kinds_ships_the_packed_byte_values_the_diff_walk_consumes(): void
    {
        // sugar-diff-038: Diff::diffLines() splices this return into its own
        // private walk, so the byte VALUES are the interop contract — pinned
        // directly at the now-@internal boundary. The house tie bias emits
        // DELETE first at equal frontier scores (class docblock; README
        // "Fidelity"), so a same-position replace packs \x01\x02, not \x02\x01.
        self::assertSame("\x00\x01\x02\x00", Myers::kinds(['a', 'x', 'b'], ['a', 'y', 'b']));
        self::assertSame("\x01\x02", Myers::kinds(['x'], ['y']));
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
