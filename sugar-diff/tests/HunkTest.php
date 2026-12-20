<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Hunk;
use SugarCraft\Diff\Line;
use SugarCraft\Diff\LineKind;

/**
 * Hunk-local pins. The row-total contract (sugar-diff-023): added/removed
 * counts are computed once from the carried rows at construction and stay
 * equal to a fresh per-row walk — the accessors are O(1) values, not queries.
 * The ctor-honesty contract (sugar-diff-035): declared anchor counts that
 * contradict the rows are refused at construction, so header() can never
 * ship a lying patch; both row surfaces carry the same list.
 */
final class HunkTest extends TestCase
{
    public function test_stored_totals_equal_a_fresh_row_walk(): void
    {
        $hunk = new Hunk(1, 3, 1, 4, [
            new Line(LineKind::Equal, 'ctx', 1, 1),
            new Line(LineKind::Delete, 'old', 2, null),
            new Line(LineKind::Insert, 'new', null, 2),
            new Line(LineKind::Insert, 'new2', null, 3),
            new Line(LineKind::Equal, 'ctx2', 3, 4),
        ]);

        $walked = ['removed' => 0, 'added' => 0];
        foreach ($hunk->lines as $line) {
            if ($line->kind === LineKind::Delete) {
                $walked['removed']++;
            } elseif ($line->kind === LineKind::Insert) {
                $walked['added']++;
            }
        }

        self::assertSame($walked['removed'], $hunk->removedCount());
        self::assertSame($walked['added'], $hunk->addedCount());
        self::assertSame($walked['removed'], $hunk->removedTotal);
        self::assertSame($walked['added'], $hunk->addedTotal);
    }

    public function test_a_context_only_hunk_counts_no_changes(): void
    {
        $hunk = new Hunk(1, 2, 1, 2, [
            new Line(LineKind::Equal, 'a', 1, 1),
            new Line(LineKind::Equal, 'b', 2, 2),
        ]);

        self::assertSame(0, $hunk->removedCount());
        self::assertSame(0, $hunk->addedCount());
    }

    public function test_an_empty_hunk_still_reports_zero_totals(): void
    {
        $hunk = new Hunk(0, 0, 1, 0, []);

        self::assertSame(0, $hunk->removedTotal);
        self::assertSame(0, $hunk->addedTotal);
    }

    public function test_a_hunk_whose_rows_contradict_both_anchors_is_refused(): void
    {
        // The sugar-diff-035 hazard: `@@ -1,4 +1,5 @@` printed over rows that
        // carry only 3 old-side and 4 new-side lines — a lying header. The
        // ctor refuses it loudly instead of letting header() ship the lie;
        // neuter the anchor validation and this pin reddens.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Hunk anchors contradict its rows');

        new Hunk(1, 4, 1, 5, [
            new Line(LineKind::Equal, 'ctx', 1, 1),
            new Line(LineKind::Delete, 'old', 2, null),
            new Line(LineKind::Insert, 'new', null, 2),
            new Line(LineKind::Insert, 'new2', null, 3),
            new Line(LineKind::Equal, 'ctx2', 3, 4),
        ]);
    }

    public function test_a_single_sided_contradiction_is_refused_too(): void
    {
        // oldLines=2 is honest (Equal+Delete), newLines=2 lies: only the
        // Equal row lands on the new side, so the new count must be 1.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('new-side');

        new Hunk(1, 2, 1, 2, [
            new Line(LineKind::Equal, 'a', 1, 1),
            new Line(LineKind::Delete, 'b', 2, null),
        ]);
    }

    public function test_totals_derive_from_rows_not_from_the_declared_anchors(): void
    {
        // sugar-diff-035 (b): the anchors honestly say 2/2 side rows, the
        // change rows say 1/1 — the totals follow the rows, never the header.
        $hunk = new Hunk(1, 2, 1, 2, [
            new Line(LineKind::Equal, 'ctx', 1, 1),
            new Line(LineKind::Delete, 'old', 2, null),
            new Line(LineKind::Insert, 'new', null, 2),
        ]);

        self::assertSame(2, $hunk->oldLines);
        self::assertSame(2, $hunk->newLines);
        self::assertSame(1, $hunk->removedTotal);
        self::assertSame(1, $hunk->addedTotal);
    }

    public function test_both_row_surfaces_carry_the_same_rows(): void
    {
        // lines() is the canonical surface; the public readonly array is the
        // @internal BC alias and must stay equal to it on every fixture.
        $hunk = new Hunk(1, 2, 1, 2, [
            new Line(LineKind::Equal, 'ctx', 1, 1),
            new Line(LineKind::Delete, 'old', 2, null),
            new Line(LineKind::Insert, 'new', null, 2),
        ]);

        self::assertSame($hunk->lines, $hunk->lines());
        self::assertCount(3, $hunk->lines());
    }
}
