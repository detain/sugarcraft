<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\Util\Width;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;

/**
 * Pins for finding 042: `Buffer::withSize()` copies the retained region
 * whole-row — one `array_slice` per retained row plus a single `array_fill`
 * tail merge (the blankRow pattern) — instead of assigning every slot of
 * min(rows) x min(cols) in a nested walk.
 *
 * Three arms:
 *
 *  - BEHAVIOR: {@see self::perCellWalk()} IS the shape the finding removes,
 *    rewritten against the public API. The shipped method must agree with it
 *    cell-for-cell over a geometry matrix and over every wide-cell cut, so
 *    "identical content retained, identical content dropped" is proven and
 *    not assumed.
 *  - ISOLATION: the whole-row write hands the clone a row array derived from
 *    the source's row, so copy-on-write is pinned in BOTH directions — the
 *    per-slot version could not share anything by construction; this one has
 *    to keep not sharing it.
 *  - OP COUNT: a structural census of the copy loop. It counts the writes the
 *    method performs per retained row instead of timing them; the wall-clock
 *    ceilings elsewhere in this lib are themselves slated for replacement by
 *    exactly this discrimination (SV-18), so a timing floor here would
 *    re-open that fight.
 */
final class ResizeRowCopyTest extends TestCase
{
    private const SRC_COLS = 6;
    private const SRC_ROWS = 4;

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function geometryProvider(): array
    {
        return [
            'unchanged' => [self::SRC_COLS, self::SRC_ROWS],
            'grow both' => [9, 7],
            'shrink both' => [3, 2],
            'widen only' => [12, self::SRC_ROWS],
            'narrow only' => [2, self::SRC_ROWS],
            'taller only' => [self::SRC_COLS, 9],
            'shorter only' => [self::SRC_COLS, 1],
            'collapse to 1x1' => [1, 1],
            'grow width shrink height' => [10, 1],
            'shrink width grow height' => [1, 8],
        ];
    }

    #[DataProvider('geometryProvider')]
    public function testWholeRowCopyMatchesThePerCellWalk(int $cols, int $rows): void
    {
        $src = self::lettered(self::SRC_COLS, self::SRC_ROWS);

        $shipped = $src->withSize($cols, $rows);
        $reference = self::perCellWalk($src, $cols, $rows);

        self::assertTrue(
            $shipped->equals($reference),
            sprintf('%dx%d -> %dx%d: retained/dropped content differs from the per-cell walk', self::SRC_COLS, self::SRC_ROWS, $cols, $rows)
        );
        // Third, independent expression of the same law for the single-width
        // fixture: the top-left rectangle survives, everything else is blank.
        self::assertSame(
            self::expectedRows(self::letteredRows(), $cols, $rows),
            self::rowsOf($shipped),
            sprintf('%dx%d -> %dx%d: row map is not the retained rectangle', self::SRC_COLS, self::SRC_ROWS, $cols, $rows)
        );
        self::assertSame($cols, $shipped->cols);
        self::assertSame($rows, $shipped->rows);
    }

    public function testWideCellCutsMatchThePerCellWalkAtEveryWidth(): void
    {
        $src = self::wideFixture();

        for ($w = 1; $w <= self::SRC_COLS + 3; $w++) {
            $shipped = $src->withSize($w, self::SRC_ROWS);
            self::assertTrue(
                $shipped->equals(self::perCellWalk($src, $w, self::SRC_ROWS)),
                "width {$w}: the whole-row copy diverges from the per-cell walk"
            );
            self::assertGridKeepsWidePairsWhole($shipped, $w);
        }

        for ($h = 1; $h <= self::SRC_ROWS + 2; $h++) {
            $shipped = $src->withSize(self::SRC_COLS, $h);
            self::assertTrue(
                $shipped->equals(self::perCellWalk($src, self::SRC_COLS, $h)),
                "height {$h}: the whole-row copy diverges from the per-cell walk"
            );
            self::assertGridKeepsWidePairsWhole($shipped, self::SRC_COLS);
        }
    }

    public function testOrphanedWideHeadIsErasedUnderTheRowReplacement(): void
    {
        // 'ab漢' on a 6-wide row: 漢 occupies columns 2-3. Cutting to width 3
        // drops the tail, so the base at column 2 must go with it — the exact
        // slot the shrink repair writes, now written into the sliced row
        // before that row lands in the clone.
        $src = new Buffer(6, 1);
        $src->put(0, 0, new Cell(grapheme: 'a'));
        $src->put(0, 1, new Cell(grapheme: 'b'));
        $han = new Cell(grapheme: '漢');
        $src->put(0, 2, $han);
        $src->put(0, 3, Cell::continuation($han));
        $src->put(0, 4, new Cell(grapheme: 'c'));

        $narrow = $src->withSize(3, 1);

        self::assertSame('a', $narrow->cell(0, 0)->grapheme);
        self::assertSame('b', $narrow->cell(0, 1)->grapheme);
        self::assertSame(' ', $narrow->cell(0, 2)->grapheme, 'orphaned head erased at the cut');
        self::assertFalse($narrow->cell(0, 2)->continuation);
        self::assertTrue($narrow->equals(self::perCellWalk($src, 3, 1)));
    }

    public function testWholeRowCopyKeepsTheTwoGridsIndependent(): void
    {
        $src = self::lettered(self::SRC_COLS, self::SRC_ROWS);
        $copy = $src->withSize(self::SRC_COLS + 2, self::SRC_ROWS);

        // Clone-side write must not reach the source row it was sliced from.
        $copy->put(1, 1, new Cell(grapheme: '!'));
        self::assertSame('h', $src->cell(1, 1)->grapheme, 'a write through the clone must not reach the source');

        // Source-side write must not reach the clone either (Cells are
        // readonly values, so sharing them is safe; sharing slots is not).
        $src->put(1, 2, new Cell(grapheme: '?'));
        self::assertSame('i', $copy->cell(1, 2)->grapheme, 'a write through the source must not reach the clone');
    }

    public function testResizeStillMarksTheWholeNewGridDirty(): void
    {
        $region = self::lettered(self::SRC_COLS, self::SRC_ROWS)->withSize(4, 3)->dirtyRegion();

        self::assertSame(['minRow' => 0, 'maxRow' => 2, 'minCol' => 0, 'maxCol' => 3], $region);
    }

    public function testResizeCopyPerformsOneWholeRowWritePerRetainedRow(): void
    {
        $census = self::copyCensus(self::resizeBody());

        self::assertSame(0, $census['perSlot'], 'the retained region must not be written cell by cell');
        self::assertSame(1, $census['wholeRow'], 'exactly one whole-row write per retained row');
        self::assertSame(1, $census['loops'], 'one walk over the retained rows, no inner column loop');
        self::assertGreaterThanOrEqual(1, $census['slice'], 'the retained columns travel in array_slice');
        self::assertGreaterThanOrEqual(1, $census['fill'], 'the widened tail lands via array_fill');
    }

    public function testTheOpCountCensusReddensThePerCellShape(): void
    {
        // Mutation proof that the census above measures something: the body
        // as it stood before finding 042 was cured trips it.
        $census = self::copyCensus(self::legacyResizeBody());

        self::assertSame(2, $census['perSlot'], 'the per-cell walk writes slots, not rows');
        self::assertSame(0, $census['wholeRow']);
        self::assertSame(2, $census['loops']);
    }

    // ─── fixtures ──────────────────────────────────────────────────────────

    private static function lettered(int $cols, int $rows): Buffer
    {
        $b = new Buffer($cols, $rows);
        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $b->put($r, $c, new Cell(grapheme: chr(ord('a') + (($r * $cols + $c) % 26))));
            }
        }
        return $b;
    }

    /** @return list<string> */
    private static function letteredRows(): array
    {
        return self::rowsOf(self::lettered(self::SRC_COLS, self::SRC_ROWS));
    }

    /**
     * A grid whose wide pairs sit at three different distances from the
     * right edge, so every cut position is exercised: fully kept, base kept
     * with the tail cut (the erase case), and pair straddling the cut.
     */
    private static function wideFixture(): Buffer
    {
        $b = self::lettered(self::SRC_COLS, self::SRC_ROWS);
        foreach ([0 => 2, 1 => 4, 2 => 0] as $row => $col) {
            $base = new Cell(grapheme: '漢');
            $b->put($row, $col, $base);
            $b->put($row, $col + 1, Cell::continuation($base));
        }
        return $b;
    }

    /**
     * The law resize() must satisfy, independent of how it copies: no
     * continuation without its base to the left, and no wide base stranded
     * in the last column (its tail position would not exist).
     */
    private static function assertGridKeepsWidePairsWhole(Buffer $b, int $width): void
    {
        for ($r = 0; $r < $b->rows; $r++) {
            for ($c = 0; $c < $b->cols; $c++) {
                if ($b->cell($r, $c)->continuation) {
                    self::assertFalse(
                        $b->cell($r, max(0, $c - 1))->continuation,
                        "width {$width}: continuation at column {$c} has no base"
                    );
                }
                if ($c === $b->cols - 1 && !$b->cell($r, $c)->continuation) {
                    self::assertLessThanOrEqual(
                        1,
                        Width::of($b->cell($r, $c)->grapheme),
                        "width {$width}: wide base stranded at the edge"
                    );
                }
            }
        }
    }

    /**
     * resize() written the way finding 042 describes: the retained rectangle
     * copied slot by slot, then the same shrink repair. This is the reference
     * the shipped whole-row copy is compared against, not the shipped code.
     */
    private static function perCellWalk(Buffer $src, int $cols, int $rows): Buffer
    {
        $dst = new Buffer($cols, $rows);
        $maxRows = min($src->rows, $rows);
        $maxCols = min($src->cols, $cols);

        for ($r = 0; $r < $maxRows; $r++) {
            for ($c = 0; $c < $maxCols; $c++) {
                $dst->put($r, $c, $src->cell($r, $c));
            }
            if ($cols < $src->cols
                && $src->cell($r, $cols)->continuation
                && !$src->cell($r, $cols - 1)->continuation
            ) {
                $dst->put($r, $cols - 1, Cell::empty());
            }
        }
        return $dst;
    }

    /**
     * @param list<string> $srcRows
     * @return list<string>
     */
    private static function expectedRows(array $srcRows, int $cols, int $rows): array
    {
        $out = [];
        for ($r = 0; $r < $rows; $r++) {
            $kept = $srcRows[$r] ?? '';
            $out[] = str_pad(substr($kept, 0, $cols), $cols, ' ');
        }
        return $out;
    }

    /** @return list<string> */
    private static function rowsOf(Buffer $b): array
    {
        $out = [];
        for ($r = 0; $r < $b->rows; $r++) {
            $line = '';
            for ($c = 0; $c < $b->cols; $c++) {
                $line .= $b->cell($r, $c)->grapheme;
            }
            $out[] = $line;
        }
        return $out;
    }

    // ─── op-count census ───────────────────────────────────────────────────

    /** @return array{perSlot: int, wholeRow: int, loops: int, slice: int, fill: int} */
    private static function copyCensus(string $body): array
    {
        return [
            'perSlot' => preg_match_all('/\$clone->grid\[\$r\]\[\$\w+(?:\s*-\s*1)?\]\s*=(?!=)/', $body),
            'wholeRow' => preg_match_all('/\$clone->grid\[\$r\]\s*=\s*\$row\b/', $body),
            'loops' => preg_match_all('/\bfor\s*\(/', $body),
            'slice' => preg_match_all('/array_slice\s*\(/', $body),
            'fill' => preg_match_all('/array_fill\s*\(/', $body),
        ];
    }

    private static function resizeBody(): string
    {
        $method = new ReflectionMethod(Buffer::class, 'withSize');
        $lines = file((string) $method->getFileName());
        self::assertIsArray($lines, 'Buffer.php must be readable for the census');

        return implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    }

    /** The resize() copy block exactly as it stood before this cure (finding 042). */
    private static function legacyResizeBody(): string
    {
        return <<<'BODY'
        $clone = new self($cols, $rows);

        $maxRows = min($this->rows, $rows);
        $maxCols = min($this->cols, $cols);

        for ($r = 0; $r < $maxRows; $r++) {
            for ($c = 0; $c < $maxCols; $c++) {
                $clone->grid[$r][$c] = $this->grid[$r][$c];
            }
            if ($cols < $this->cols
                && isset($this->grid[$r][$cols])
                && $this->grid[$r][$cols]->continuation
                && !$this->grid[$r][$cols - 1]->continuation
            ) {
                $clone->grid[$r][$cols - 1] = Cell::empty();
            }
        }
        BODY;
    }
}
