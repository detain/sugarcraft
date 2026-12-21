<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Style;
use SugarCraft\CellBuffer\Diff;
use SugarCraft\CellBuffer\Support\RowPrefilter;

/**
 * HH04 / sugar-cellbuffer-008 — the row-digest memo's LIFECYCLE, and the
 * shape of the digest that rides it.
 *
 * CB-17 shipped the unchanged-row prefilter with the memo cold exactly where
 * frames actually come from: neither {@see Buffer::fromGrid()} (the door
 * BufferBuilder::toBuffer() and copy() freeze through) nor
 * {@see Buffer::applyDiff()} ever filled it, and the digest itself cost
 * more per cell than the equals() walk it existed to skip. Every leg here
 * pins one of those two defects shut.
 */
final class RowDigestLifecycleTest extends TestCase
{
    /** The PERF survey's bench-seed fixture: 120x40, seed 42, 4 shared pens. */
    private const BENCH_W = 120;
    private const BENCH_H = 40;
    private const BENCH_PAIRS = 12;

    private \ReflectionProperty $rowKeys;
    private \ReflectionMethod $rowKey;
    private \ReflectionMethod $digestRow;
    private \ReflectionProperty $grid;

    protected function setUp(): void
    {
        $rc = new \ReflectionClass(Buffer::class);
        $this->rowKeys = $rc->getProperty('rowKeys');
        $this->rowKey = $rc->getMethod('rowKey');
        $this->digestRow = $rc->getMethod('digestRow');
        $this->grid = $rc->getProperty('grid');
    }

    protected function tearDown(): void
    {
        RowPrefilter::setEnabled(true);
    }

    public function testFromGridSeedsTheMemoSoTheFirstDiffHasNothingLeftToCompute(): void
    {
        // The call-probe half of the acceptance: after this door the memo is
        // COMPLETE, so diff() cannot recompute a row — there is no row key
        // missing. Width 5 x height 3, deliberately mixed content.
        $grid = $this->gridOf(5, 3);
        $buffer = Buffer::fromGrid(5, 3, $grid);

        $memo = $this->rowKeys->getValue($buffer);
        self::assertCount(3, $memo, 'fromGrid must seed one digest per row');
        foreach ([0, 1, 2] as $row) {
            self::assertArrayHasKey($row, $memo);
            // The seeded value IS the digest the lazy door would have built.
            self::assertSame(
                $this->digestRow->invoke(null, $grid, $row * 5, 5),
                $memo[$row],
                'the seeded row key must agree with the freshly computed one',
            );
        }

        // A builder freeze rides the same door (toBuffer -> fromGrid).
        $builder = Buffer::builder(5, 3)->setCellAt(1, 1, Cell::new('x'));
        self::assertCount(3, $this->rowKeys->getValue($builder->toBuffer()));
    }

    public function testTheSeedIsWhatMakesTheFirstDiffSkipTheDigest(): void
    {
        // The timing-shape half, in the BufferBuilderTest best-of idiom: the
        // same frames, the same op pairs, once with the seeded memo the door
        // now hands back and once with it emptied through the same private
        // surface — the cold lifecycle the finding measured.
        // This leg pins the seed itself, not the bench fixture, so it runs
        // the same shape at a sixth of the area: the timing tests are the
        // expensive ones in this file. The frames are rebuilt through the
        // door for every round, because "seeded" must mean "fromGrid put it
        // there" — a helper that filled the memo by hand would let this pass
        // with the seed deleted.
        $warm = INF;
        $cold = INF;
        for ($round = 0; $round < 2; $round++) {
            [$prev, $curr] = $this->pairs(60, 20, 12);
            $warm = min($warm, $this->timeDiff($prev, $curr));

            [$prev, $curr] = $this->pairs(60, 20, 12);
            $this->unseed(array_merge($prev, $curr));
            $cold = min($cold, $this->timeDiff($prev, $curr));
        }

        self::assertLessThan(
            $cold,
            $warm,
            sprintf('a seeded first diff (%0.3f ms/pass) must beat the unseeded one (%0.3f ms/pass)', $warm, $cold),
        );
    }

    public function testBuilderPairStaysOnOrUnderTheColdWalkBaseline(): void
    {
        // The acceptance's builder-pair leg: on the bench-seed fixture the
        // prefilter must stop being a tax. At this tip before the change the
        // same measurement read ON 11.258 vs OFF 6.627 ms/frame.
        [$prev, $curr] = $this->benchSeedPairs();

        $on = INF;
        $off = INF;
        for ($round = 0; $round < 3; $round++) {
            // Alternate the arm order so a co-tenant burst landing in one
            // window cannot inflate only the other side of the pair.
            if ($round % 2 === 0) {
                $on = min($on, $this->timeDiff($prev, $curr, true));
                $off = min($off, $this->timeDiff($prev, $curr, false));
            } else {
                $off = min($off, $this->timeDiff($prev, $curr, false));
                $on = min($on, $this->timeDiff($prev, $curr, true));
            }
        }

        self::assertLessThanOrEqual(
            $off,
            $on,
            sprintf('builder-pair diff must be ON %0.3f <= OFF %0.3f ms/frame', $on, $off),
        );
    }

    public function testTheBlankCellLegOfTheDigestCollapsesToOneByte(): void
    {
        // The eager seed is only affordable because the majority cell of a
        // real frame costs one byte, not a length-prefixed field walk: 40
        // blanks join to 40 part bytes plus 39 row separators. A styled cell
        // in the same row must land on the longer, 0x01-marked leg — the two
        // can never alias, which is what keeps the shortcut lossless.
        $blankRow = Buffer::fromGrid(40, 1, array_fill(0, 40, Cell::blank()));
        self::assertSame(
            40 + 39,
            strlen($this->rowKey->invoke($blankRow, 0)),
            'a blank cell must digest to exactly one byte plus its row separator',
        );

        $grid = array_fill(0, 40, Cell::blank());
        $grid[7] = Cell::new('x', new Style(fg: 0x010101));
        $mixedRow = Buffer::fromGrid(40, 1, $grid);
        self::assertGreaterThan(
            strlen($this->rowKey->invoke($blankRow, 0)),
            strlen($this->rowKey->invoke($mixedRow, 0)),
            'the non-blank leg must be strictly longer than the blank shortcut',
        );
        self::assertNotSame(
            $this->rowKey->invoke($blankRow, 0),
            $this->rowKey->invoke($mixedRow, 0),
        );
    }

    public function testTwoEqualGridsDigestEqualAcrossIndependentConstructions(): void
    {
        // The determinism pin: the digest is a function of cell VALUES, not
        // of which instances the caller happened to allocate, so a row that
        // did not change re-digests the same across two independent builds.
        $pens = [null, new Style(fg: 0x112233), new Style(bg: 0x010203, ulSlot: 7)];
        $links = [null, new Hyperlink('https://d.test/a', '1')];

        $make = static fn (int $salt): array => self::independentGrid(6, 3, $pens, $links, $salt);
        $gridA = $make(0);
        $gridB = $make(0);
        self::assertNotSame($gridA[4], $gridB[4], 'the two grids must carry distinct Cell instances');

        $a = Buffer::fromGrid(6, 3, $gridA);
        $b = Buffer::fromGrid(6, 3, $gridB);
        for ($row = 0; $row < 3; $row++) {
            self::assertSame(
                $this->rowKey->invoke($a, $row),
                $this->rowKey->invoke($b, $row),
                "row {$row} of two equal grids must digest equal",
            );
        }

        // ...and one field moved on one row must move that row's digest only.
        $changed = $gridB;
        $changed[2 * 6 + 1] = new Cell('q', new Style(fg: 0x112233, bgSlot: 4), null, 1);
        $c = Buffer::fromGrid(6, 3, $changed);
        self::assertNotSame($this->rowKey->invoke($b, 2), $this->rowKey->invoke($c, 2));
        self::assertSame($this->rowKey->invoke($b, 0), $this->rowKey->invoke($c, 0));
    }

    public function testApplyDiffKeepsEveryUntouchedRowDigestWarm(): void
    {
        // The replay half of the lifecycle: applyDiff used to end in
        // mutate() with touchedRows null, which drops the WHOLE memo, so a
        // replay loop re-digested the entire frame per frame.
        $base = Buffer::fromGrid(6, 4, $this->gridOf(6, 4));
        $touched = $base->withCellAt(1, 2, Cell::new('@', new Style(attrs: Style::ATTR_BOLD)));
        $replayed = $base->applyDiff($touched->diff($base));

        $memo = $this->rowKeys->getValue($replayed);
        self::assertArrayNotHasKey(2, $memo, 'the row the replay wrote must be pruned');
        foreach ([0, 1, 3] as $row) {
            self::assertArrayHasKey($row, $memo, "row {$row} was never written and must stay warm");
            self::assertSame(
                $this->digestRow->invoke(null, $this->grid->getValue($replayed), $row * 6, 6),
                $memo[$row],
            );
        }
    }

    public function testAnEmptyReplayKeepsTheWholeMemo(): void
    {
        // Zero ops write zero rows: no digest may be dropped.
        $base = Buffer::fromGrid(4, 2, $this->gridOf(4, 2));
        $replayed = $base->applyDiff([]);

        self::assertCount(2, $this->rowKeys->getValue($replayed));
        self::assertSame($base->toAnsi(), $replayed->toAnsi());
    }

    public function testReplayRowsTouchedByEraseAndRepeatAreTheOnlyOnesPruned(): void
    {
        // EraseRunOp and RepeatRunOp write in place without the SetCellOp
        // branch, so their rows must be marked too — and only theirs.
        $base = Buffer::fromGrid(6, 3, $this->gridOf(6, 3));
        $ops = [
            new Diff\MoveCursorOp(0, 1),
            new Diff\EraseRunOp(3, 1),
            new Diff\MoveCursorOp(0, 2),
            new Diff\RepeatRunOp('z', 2, 1),
        ];

        $memo = $this->rowKeys->getValue($base->applyDiff($ops));
        self::assertArrayHasKey(0, $memo, 'row 0 was not written');
        self::assertArrayNotHasKey(1, $memo, 'ECH wrote row 1');
        self::assertArrayNotHasKey(2, $memo, 'REP wrote row 2');
    }

    // ─── fixtures ───────────────────────────────────────────────────────

    /**
     * @param list<Style|null> $pens
     * @param list<Hyperlink|null> $links
     *
     * @return list<Cell>
     */
    private static function independentGrid(int $w, int $h, array $pens, array $links, int $salt): array
    {
        $runes = ['a', '▓', '中', ' ', 'q', '9'];
        $grid = [];
        for ($i = 0; $i < $w * $h; $i++) {
            $rune = $runes[($i + $salt) % count($runes)];
            $grid[] = new Cell(
                $rune,
                $pens[($i + $salt) % count($pens)],
                $links[($i + $salt) % count($links)],
                $rune === '中' ? 2 : 1,
            );
        }

        return $grid;
    }

    /**
     * @return list<Cell>
     */
    private function gridOf(int $w, int $h): array
    {
        $pen = new Style(fg: 0x445566);
        $grid = [];
        for ($i = 0; $i < $w * $h; $i++) {
            $grid[] = match (true) {
                $i % 5 === 0 => new Cell('x', $pen, null, 1),
                $i % 7 === 0 => new Cell('y', null, new Hyperlink('https://l.test/z'), 1),
                default => Cell::blank(),
            };
        }

        return $grid;
    }

    /**
     * The same builder-mutated pair shape at any size, so the legs that do
     * not need the survey's fixture can ask for a cheaper one.
     *
     * @return array{list<Buffer>, list<Buffer>}
     */
    private function pairs(int $width, int $height, int $count): array
    {
        $pens = [null, new Style(fg: 0x112233), new Style(bg: 0x445566, attrs: Style::ATTR_BOLD)];
        $glyphs = ['a', 'b', '#', '*', '+', '=', 'o', 'x', 'Z', '9'];

        mt_srand(42);
        $seeder = Buffer::builder($width, $height);
        for ($row = 0; $row < $height; $row++) {
            for ($col = 0; $col < $width; $col++) {
                $seeder->setCellAt($col, $row, Cell::new($glyphs[($col + $row) % 10], $pens[($col + $row) % 3], null, 1));
            }
        }
        $prevFrame = $seeder->toBuffer();

        $prev = [];
        $curr = [];
        for ($f = 0; $f < $count; $f++) {
            $builder = $prevFrame->toBuilder();
            for ($e = 0; $e < 6; $e++) {
                $builder->setCellAt(
                    mt_rand(0, $width - 1),
                    mt_rand(0, $height - 1),
                    Cell::new($glyphs[mt_rand(0, 9)], $pens[1], null, 1),
                );
            }
            $prev[] = $prevFrame;
            $curr[] = $builder->toBuffer();
            $prevFrame = $curr[$f];
        }

        return [$prev, $curr];
    }

    /**
     * The finding's S1b shape: builder-mutated frame pairs, 12 edits each,
     * built through the production doors so the memo is seeded.
     *
     * @return array{list<Buffer>, list<Buffer>}
     */
    private function benchSeedPairs(): array
    {
        $pens = [
            null,
            new Style(fg: 0x112233),
            new Style(bg: 0x445566, attrs: Style::ATTR_BOLD),
            new Style(attrs: Style::ATTR_UNDERLINE),
        ];
        $glyphs = ['a', 'b', '#', '*', '+', '=', 'o', 'x', 'Z', '9'];

        mt_srand(42);
        $seeder = Buffer::builder(self::BENCH_W, self::BENCH_H);
        for ($row = 0; $row < self::BENCH_H; $row++) {
            for ($col = 0; $col < self::BENCH_W; $col++) {
                $seeder->setCellAt(
                    $col,
                    $row,
                    Cell::new($glyphs[($col + $row) % 10], $pens[($col + $row) % 4], null, 1),
                );
            }
        }
        $prevFrame = $seeder->toBuffer();

        $prev = [];
        $curr = [];
        for ($f = 0; $f < self::BENCH_PAIRS; $f++) {
            $builder = $prevFrame->toBuilder();
            for ($e = 0; $e < 12; $e++) {
                $builder->setCellAt(
                    mt_rand(0, self::BENCH_W - 1),
                    mt_rand(0, self::BENCH_H - 1),
                    Cell::new($glyphs[mt_rand(0, 9)], $pens[1], null, 1),
                );
            }
            $prev[] = $prevFrame;
            $curr[] = $builder->toBuffer();
            $prevFrame = $curr[$f];
        }

        return [$prev, $curr];
    }

    /**
     * Empty every memo the doors just seeded, so the timed pass starts where
     * the pre-fix lifecycle did.
     *
     * @param list<Buffer> $frames
     */
    private function unseed(array $frames): void
    {
        foreach ($frames as $frame) {
            $this->rowKeys->setValue($frame, []);
        }
    }

    /**
     * @param list<Buffer> $prev
     * @param list<Buffer> $curr
     */
    private function timeDiff(array $prev, array $curr, bool $on = true): float
    {
        RowPrefilter::setEnabled($on);
        $t0 = hrtime(true);
        foreach ($curr as $i => $frame) {
            $frame->diff($prev[$i]);
        }
        $ms = (hrtime(true) - $t0) / 1e6;
        RowPrefilter::setEnabled(true);

        return $ms;
    }
}
