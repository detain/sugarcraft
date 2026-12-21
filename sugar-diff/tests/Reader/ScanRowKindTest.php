<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests\Reader;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\LineKind;
use SugarCraft\Diff\Reader\ScanRowKind;

/**
 * sugar-diff-017: the README promises content rows are EXACTLY
 * Context/Insert/Delete and nothing else. Full truth table, one case per
 * enum member — a future roster addition (or a widened isContentRow) is a
 * red arm here, not a silently changed pairing contract.
 */
final class ScanRowKindTest extends TestCase
{
    /** @return array<string, array{0:ScanRowKind, 1:bool}> */
    public static function contentRowTruthTable(): array
    {
        return [
            'Context' => [ScanRowKind::Context, true],
            'Insert' => [ScanRowKind::Insert, true],
            'Delete' => [ScanRowKind::Delete, true],
            'HunkHeader' => [ScanRowKind::HunkHeader, false],
            'FileHeader' => [ScanRowKind::FileHeader, false],
            'NoNewlineAnnotation' => [ScanRowKind::NoNewlineAnnotation, false],
            'OutsideHunk' => [ScanRowKind::OutsideHunk, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('contentRowTruthTable')]
    public function test_isContentRow_answers_the_pinned_truth_table(ScanRowKind $kind, bool $expected): void
    {
        $this->assertSame($expected, $kind->isContentRow(), $kind->name);
    }

    /** @return array<string, array{0:ScanRowKind, 1:?LineKind}> */
    public static function lineKindMappingTable(): array
    {
        return [
            'Context' => [ScanRowKind::Context, LineKind::Equal],
            'Insert' => [ScanRowKind::Insert, LineKind::Insert],
            'Delete' => [ScanRowKind::Delete, LineKind::Delete],
            'HunkHeader' => [ScanRowKind::HunkHeader, null],
            'FileHeader' => [ScanRowKind::FileHeader, null],
            'NoNewlineAnnotation' => [ScanRowKind::NoNewlineAnnotation, null],
            'OutsideHunk' => [ScanRowKind::OutsideHunk, null],
        ];
    }

    /**
     * sugar-diff-034: the bridge is the one mapping table, so every case of
     * both vocabularies is pinned here — content rows speak their LineKind,
     * decoration and corruption rows speak null. The paired isContentRow()
     * arm pins the coupling SideBySideFormat::fromUnified() relies on:
     * non-null exactly when the row is a content row, so the LogicException
     * fail-loud arm stays reachable only through roster drift (sugar-diff-015).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lineKindMappingTable')]
    public function test_toLineKind_answers_the_pinned_mapping_table(ScanRowKind $kind, ?LineKind $expected): void
    {
        $this->assertSame($expected, $kind->toLineKind(), $kind->name);
        $this->assertSame($kind->isContentRow(), $expected !== null, $kind->name);
    }

    public function test_the_roster_has_exactly_the_seven_documented_members(): void
    {
        $names = array_map(static fn (ScanRowKind $k): string => $k->name, ScanRowKind::cases());
        sort($names);

        $this->assertSame([
            'Context',
            'Delete',
            'FileHeader',
            'HunkHeader',
            'Insert',
            'NoNewlineAnnotation',
            'OutsideHunk',
        ], $names, 'the README API table lists these seven; additions must land in both places');
    }
}
