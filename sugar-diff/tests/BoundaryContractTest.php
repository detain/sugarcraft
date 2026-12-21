<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\Patch;
use SugarCraft\Diff\Reader\ScannedLine;
use SugarCraft\Diff\Reader\UnifiedScan;
use SugarCraft\Diff\Writer\SideBySideFormat;
use SugarCraft\Diff\Writer\SideBySideRow;

/**
 * One `list<string>` boundary guard, four doors (sugar-diff-009): every
 * public `string|list<string>` entry point refuses a keyed array and a
 * non-string element with the parseSide message family — naming the
 * boundary and the row index — instead of silently index-ignoring keys or
 * crashing deep inside `preg_match`/`str_starts_with`. Each door's pins
 * assert the EXACT message, so neutering the guard at one door reddens
 * exactly that door's pins (the 4-way mutation table the seat demands).
 *
 * The `string|array` union itself is preserved everywhere: string input
 * and valid list input keep their byte-identical behavior (sibling pins
 * live in the per-entry-point suites; these are the contract cross-check).
 */
final class BoundaryContractTest extends TestCase
{
    private const PATCH = "--- a/f\n+++ b/f\n@@ -1 +1 @@\n-a\n+A\n";

    public function test_string_input_is_still_accepted_at_every_door(): void
    {
        self::assertSame('@@ -1 +1 @@', trim(explode("\n", Diff::compute("a\n", "A\n")->hunkText())[0]));
        self::assertSame(1, Patch::fromRaw(self::PATCH)->hunks());
        self::assertCount(5, UnifiedScan::lines(self::PATCH));
        self::assertNotEmpty(SideBySideFormat::fromUnified(self::PATCH));
    }

    public function test_diff_compute_refuses_a_keyed_array_with_the_parse_side_message(): void
    {
        try {
            Diff::compute(['k' => 'a'], ['b']);
            self::fail('expected the list-shape refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'diff sides must be a string or a list of strings (before side)',
                $e->getMessage(),
            );
        }
    }

    public function test_diff_compute_refuses_a_non_string_element_naming_side_and_index(): void
    {
        try {
            Diff::compute(['a'], ['ok', 7]);
            self::fail('expected the element-type refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'diff sides must contain only strings; element 1 of the after side is not a string',
                $e->getMessage(),
            );
        }
    }

    public function test_diff_compute_still_refuses_an_embedded_newline_after_the_extraction(): void
    {
        // The newline refusal is side-specific and stays in parseSide — the
        // shared guard is type-only. Message unchanged by the delegation.
        try {
            Diff::compute(["a\nb"], ['c']);
            self::fail('expected the embedded-newline refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'diff sides must contain only strings without an embedded newline;'
                . ' element 0 of the before side carries one'
                . ' — one element must be one line: read with'
                . ' file($path, FILE_IGNORE_NEW_LINES), or split with'
                . ' explode($s, -1) / preg_split(..., PREG_SPLIT_NO_EMPTY)',
                $e->getMessage(),
            );
        }
    }

    public function test_patch_from_raw_refuses_a_keyed_array_naming_the_boundary(): void
    {
        // Silently index-ignored before the guard; the keys also made the
        // trailing-row test read an undefined offset.
        try {
            Patch::fromRaw(['k' => '@@ -1 +1 @@', '-a', '+A']);
            self::fail('expected the list-shape refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'patch rows must be a string or a list of strings (patch input)',
                $e->getMessage(),
            );
        }
    }

    public function test_patch_from_raw_refuses_a_non_string_element_naming_boundary_and_index(): void
    {
        // Crashed as a TypeError inside UnifiedScan::isHunkHeader() before.
        try {
            Patch::fromRaw(['@@ -1 +1 @@', 7]);
            self::fail('expected the element-type refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'patch rows must contain only strings; element 1 of the patch input is not a string',
                $e->getMessage(),
            );
        }
    }

    public function test_unified_scan_lines_refuses_a_keyed_array_naming_the_boundary(): void
    {
        try {
            UnifiedScan::lines(['k' => 'diff a']);
            self::fail('expected the list-shape refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'diff rows must be a string or a list of strings (unified scan input)',
                $e->getMessage(),
            );
        }
    }

    public function test_unified_scan_lines_refuses_a_non_string_element_naming_boundary_and_index(): void
    {
        // Crashed as a TypeError inside str_starts_with() before.
        try {
            UnifiedScan::lines([7]);
            self::fail('expected the element-type refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'diff rows must contain only strings; element 0 of the unified scan input is not a string',
                $e->getMessage(),
            );
        }
    }

    public function test_unified_scan_file_headers_share_the_lines_door_guard(): void
    {
        // fileHeaders() walks the same classify() intake, so the guard is
        // one call site behind both public shapes.
        try {
            UnifiedScan::fileHeaders(['k' => 'x']);
            self::fail('expected the list-shape refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'diff rows must be a string or a list of strings (unified scan input)',
                $e->getMessage(),
            );
        }

        try {
            UnifiedScan::fileHeaders(['x', null]);
            self::fail('expected the element-type refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'diff rows must contain only strings; element 1 of the unified scan input is not a string',
                $e->getMessage(),
            );
        }
    }

    public function test_side_by_side_refuses_a_keyed_array_naming_the_boundary(): void
    {
        try {
            SideBySideFormat::fromUnified(['k' => ' ctx']);
            self::fail('expected the list-shape refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'patch rows must be a string or a list of strings (side-by-side input)',
                $e->getMessage(),
            );
        }
    }

    public function test_side_by_side_refuses_a_non_string_element_naming_boundary_and_index(): void
    {
        try {
            SideBySideFormat::fromUnified([9]);
            self::fail('expected the element-type refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'patch rows must contain only strings; element 0 of the side-by-side input is not a string',
                $e->getMessage(),
            );
        }
    }

    public function test_a_valid_list_is_behaviour_unchanged_at_every_door(): void
    {
        $rows = UnifiedScan::rowsOf(self::PATCH);

        // Diff::compute: the string and list readings of the same bytes.
        self::assertSame(
            Diff::compute("a\n", "A\n")->unified('f'),
            Diff::compute(['a'], ['A'])->unified('f'),
        );

        // Patch::fromRaw: same hunk count and same rebuilt bytes.
        self::assertSame($rows, self::read($rows));
        $fromList = Patch::fromRaw($rows);
        $fromString = Patch::fromRaw(self::PATCH);
        self::assertSame($fromString->hunks(), $fromList->hunks());
        self::assertSame($fromString->toPatch(), $fromList->toPatch());

        // UnifiedScan::lines: same numbering per row.
        self::assertSame(
            self::numbers(UnifiedScan::lines(self::PATCH)),
            self::numbers(UnifiedScan::lines($rows)),
        );

        // SideBySideFormat::fromUnified: same pairing per row.
        self::assertSame(
            self::pairings(SideBySideFormat::fromUnified(self::PATCH)),
            self::pairings(SideBySideFormat::fromUnified($rows)),
        );
    }

    public function test_the_guard_is_type_only_and_newline_rows_stay_accepted_at_the_scan_doors(): void
    {
        // The UnifiedScan class docblock declares NO newline refusal; the
        // shared guard must not smuggle one in at these three doors.
        self::assertCount(1, UnifiedScan::lines(["--- a\n+++ forged"]));
        self::assertNotNull(Patch::fromRaw(["x\ny"]));
        self::assertIsArray(SideBySideFormat::fromUnified(["x\ny"]));
    }

    /**
     * @param list<string> $rows
     * @return list<string>
     */
    private static function read(array $rows): array
    {
        return UnifiedScan::rowsOf(implode("\n", $rows) . "\n");
    }

    /**
     * @param list<ScannedLine> $scanned
     * @return list<array{0:?int,1:?int,2:string}>
     */
    private static function numbers(array $scanned): array
    {
        return array_map(
            static fn (ScannedLine $l): array => [$l->old, $l->new, $l->kind->name],
            $scanned,
        );
    }

    /**
     * @param list<SideBySideRow> $rows
     * @return list<array{0:?string,1:?string}>
     */
    private static function pairings(array $rows): array
    {
        return array_map(
            static fn (SideBySideRow $r): array => [
                $r->left?->toUnifiedRow(),
                $r->right?->toUnifiedRow(),
            ],
            $rows,
        );
    }
}
