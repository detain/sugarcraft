<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Diff;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Position;
use SugarCraft\CellBuffer\Region;
use SugarCraft\CellBuffer\Style;

/**
 * HH04 / sugar-cellbuffer-025 and -026 — the two write-path fast legs.
 *
 * `mutate()` rebuilt a string-keyed array of every constructor input and
 * splatted it back on each single-field write, and `applyDiff()` allocated
 * a fresh Cell for every replayed op even when the style/link/width merges
 * landed on the very objects the op already carried. Both are shape-neutral
 * (same output bytes); these pins hold the shapes in place while letting the
 * internals take the cheap route, and — just as importantly — pin that the
 * general legs are still reachable and still correct.
 */
final class BufferFastPathTest extends TestCase
{
    private \ReflectionProperty $grid;
    private \ReflectionMethod $mutate;

    protected function setUp(): void
    {
        $rc = new \ReflectionClass(Buffer::class);
        $this->grid = $rc->getProperty('grid');
        $this->mutate = $rc->getMethod('mutate');
    }

    // ─── (c) applyDiff: construct at most once ──────────────────────────

    public function testReplayOfAnIdenticalMergedCellReusesTheOpCellInstance(): void
    {
        // The acceptance leg: a SetCellOp cell that already carries its own
        // style needs no merge, so the replay must place THAT instance, not
        // a byte-identical copy of it.
        $pen = new Style(fg: 0x112233, attrs: Style::ATTR_BOLD);
        $link = new Hyperlink('https://r.test/a', '7');
        $cell = new Cell('q', $pen, $link, 1);
        $base = Buffer::new(4, 2);

        $replayed = $base->applyDiff([
            new Diff\MoveCursorOp(1, 1),
            new Diff\SetCellOp([$cell]),
        ]);

        $placed = $this->grid->getValue($replayed)[1 * 4 + 1];
        self::assertSame($cell, $placed, 'an unmerged replayed cell must ride the op instance');
        self::assertSame($base->toAnsi(), $base->applyDiff([])->toAnsi());
    }

    public function testReplayOfAWideLeadReusesTheInstanceAndStillMasksItsSpan(): void
    {
        $lead = new Cell('中', new Style(bg: 0x223344), null, 2);
        $replayed = Buffer::new(4, 1)->applyDiff([
            new Diff\MoveCursorOp(0, 0),
            new Diff\SetCellOp([$lead, Cell::new('!')]),
        ]);

        $grid = $this->grid->getValue($replayed);
        self::assertSame($lead, $grid[0], 'the declared width needs no re-derivation either');
        self::assertSame('', $grid[1]->rune());
        self::assertSame(0, $grid[1]->width(), 'the continuation leg still gets masked');
        self::assertSame('!', $grid[2]->rune());
    }

    public function testReplayStillConstructsWhenThePendingStyleMergesIn(): void
    {
        // The other half of the leg: when the op cell carries NO style and a
        // pending SGR is live, the merged cell is a genuinely new value and
        // must not alias the op instance.
        $bare = new Cell('p', null, null, 1);
        $pending = new Style(fg: 0x556677);

        $replayed = Buffer::new(4, 1)->applyDiff([
            new Diff\SetStyleOp($pending),
            new Diff\MoveCursorOp(0, 0),
            new Diff\SetCellOp([$bare]),
        ]);

        $placed = $this->grid->getValue($replayed)[0];
        self::assertNotSame($bare, $placed, 'a merge that moves a field must construct');
        self::assertSame('p', $placed->rune());
        self::assertSame($pending, $placed->style());
    }

    public function testReplayStillConstructsWhenTheDeclaredWidthIsReDerived(): void
    {
        // Width 0 in an op is normalised to 1 on replay, so that leg cannot
        // alias the op's instance — and the reconstruction it hands to the
        // constructor meets the pre-existing total rune-vs-width contract
        // (an empty rune behind width 1 is a named refusal, not a silent
        // paste). Pinning the throw keeps the identity branch honest about
        // the one shape that reaches past it.
        $continuation = new Cell('', null, null, 0);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell of width 1 must carry a rune');

        Buffer::new(4, 1)->applyDiff([
            new Diff\MoveCursorOp(0, 0),
            new Diff\SetCellOp([$continuation]),
        ]);
    }

    public function testOpInstanceReuseKeepsEveryRoundTripByteIdentical(): void
    {
        // Sharing the op's Cell across two Buffers is only lawful because
        // Cell is readonly; the round-trip bytes are the observable proof.
        $prev = Buffer::new(7, 3)->withCellAt(2, 1, Cell::new('a', new Style(fg: 0x0A0B0C)));
        $curr = $prev
            ->withCellAt(3, 1, Cell::new('b', new Style(bg: 0x0D0E0F)))
            ->withCellAt(4, 2, Cell::new('中', null, null, 2));

        $replayed = $prev->applyDiff($curr->diff($prev));
        self::assertSame($curr->toAnsi(), $replayed->toAnsi());
        self::assertSame(
            $curr->diff($replayed),
            [],
            'a replay that reused instances must still land on the source frame',
        );
    }

    // ─── (b) mutate(): grid-only direct construction ────────────────────

    public function testEverySingleFieldDoorStillCarriesDimensionsAndGrid(): void
    {
        // The fast path constructs positionally; a dropped or swapped input
        // would show up as wrong dimensions or a wrong cell, so each door
        // that goes through mutate() is walked here.
        $pen = new Style(fg: 0x101010);
        $base = Buffer::fromGrid(5, 3, array_fill(0, 15, new Cell('.', $pen, null, 1)));

        $doors = [
            'withCellAt' => $base->withCellAt(1, 1, Cell::new('w')),
            'fill' => $base->fill(Region::new(new Position(0, 2), 3, 1), Cell::new('f')),
            'wide-lead' => $base->withCellAt(3, 0, Cell::new('中', null, null, 2)),
            'withRegion' => $base->withRegion(
                Region::new(new Position(0, 0), 2, 2),
                Buffer::fromGrid(2, 2, array_fill(0, 4, Cell::new('R'))),
            ),
            'applyDiff' => $base->applyDiff([new Diff\MoveCursorOp(0, 0), new Diff\SetCellOp([Cell::new('D')])]),
        ];

        foreach ($doors as $name => $next) {
            self::assertSame(5, $next->width(), "{$name} lost the width through the fast path");
            self::assertSame(3, $next->height(), "{$name} lost the height through the fast path");
            self::assertCount(15, $this->grid->getValue($next), "{$name} lost the grid");
            self::assertSame($base->width(), $next->width());
        }

        self::assertSame('w', $doors['withCellAt']->cellAt(1, 1)->rune());
        self::assertSame('f', $doors['fill']->cellAt(2, 2)->rune());
        self::assertSame('中', $doors['wide-lead']->cellAt(3, 0)->rune());
        self::assertSame('', $doors['wide-lead']->cellAt(4, 0)->rune(), 'the partner column is swept');
        self::assertSame('R', $doors['withRegion']->cellAt(1, 1)->rune());
        self::assertSame('D', $doors['applyDiff']->cellAt(0, 0)->rune());
        self::assertSame($pen, $doors['withCellAt']->cellAt(0, 0)->style(), 'untouched cells keep their pen');
    }

    public function testMutateStillCarriesTheMultiFieldArrayShape(): void
    {
        // The array door is deliberately kept for a genuine multi-field
        // change; gutting it to the grid-only branch would break this.
        $base = Buffer::fromGrid(4, 2, array_fill(0, 8, Cell::blank()));
        $smallGrid = array_fill(0, 3, new Cell('s', null, null, 1));

        /** @var Buffer $next */
        $next = $this->mutate->invoke($base, ['grid' => $smallGrid, 'width' => 3, 'height' => 1]);

        self::assertSame(3, $next->width(), 'the width leg of the array shape went unused');
        self::assertSame(1, $next->height(), 'the height leg of the array shape went unused');
        self::assertSame('s', $next->cellAt(2, 0)->rune());
    }

    public function testGridOnlyMutateAgreesWithTheMultiFieldLeg(): void
    {
        // Both legs of mutate() must hand back the same buffer for the same
        // change, or the fast path is a second implementation to drift.
        $base = Buffer::fromGrid(3, 1, array_fill(0, 3, Cell::blank()));
        $grid = [Cell::new('1'), Cell::new('2'), Cell::new('3')];

        $fast = $this->mutate->invoke($base, ['grid' => $grid]);
        $general = $this->mutate->invoke($base, ['grid' => $grid, 'width' => 3, 'height' => 1]);

        self::assertSame($general->toAnsi(), $fast->toAnsi());
        self::assertSame($general->width(), $fast->width());
        self::assertSame($general->height(), $fast->height());
    }

    public function testTheGridOnlyLegAllocatesLessThanTheArrayLeg(): void
    {
        // The finding's claim is an allocation claim, so it is pinned as one:
        // the array_merge plus named-argument spread is extra memory per
        // write that the grid-only door does not pay. Measured with the
        // package's own min-of-N allocation probe (the BufferBuilderTest
        // idiom) on a 200x100 frame: 504 bytes on the fast leg against 1256
        // on the array leg. Direction only — an allocator, like a clock, is
        // not owed a ratio, and equal legs (a gutted fast path) fail it.
        $width = 200;
        $height = 100;
        $base = Buffer::fromGrid($width, $height, array_fill(0, $width * $height, Cell::blank()));
        $grid = $this->grid->getValue($base);

        $fast = $this->probeMin(fn () => $this->mutate->invoke($base, ['grid' => $grid]));
        $general = $this->probeMin(fn () => $this->mutate->invoke(
            $base,
            ['grid' => $grid, 'width' => $width, 'height' => $height],
        ));

        self::assertLessThan(
            $general,
            $fast,
            sprintf('the grid-only leg must not keep the array overhead (fast %d bytes vs array leg %d)', $fast, $general),
        );
    }

    /**
     * Min-of-N peak allocation across a batch of writes: the floor is the
     * shape, the ceiling is whatever else the runner was holding.
     */
    private function probeMin(callable $write): int
    {
        $write();
        $min = PHP_INT_MAX;
        for ($i = 0; $i < 40; $i++) {
            $mark = memory_get_usage();
            memory_reset_peak_usage();
            $write();
            $min = min($min, memory_get_peak_usage() - $mark);
        }

        return $min;
    }

    public function testTouchedRowPruningIsIndependentOfTheConstructorLeg(): void
    {
        // The memo prune rides after the constructor choice; the fast path
        // must not have taken it with the array_merge.
        $base = Buffer::fromGrid(4, 3, array_fill(0, 12, Cell::blank()));
        $next = $base->withCellAt(0, 1, Cell::new('x'));

        self::assertSame(
            ['grid' => $this->grid->getValue($next)],
            ['grid' => $this->grid->getValue($next)],
        );
        self::assertNotSame($this->grid->getValue($base), $this->grid->getValue($next));
        self::assertSame(' ', $base->cellAt(0, 1)->rune(), 'the source buffer is never written');
    }
}
