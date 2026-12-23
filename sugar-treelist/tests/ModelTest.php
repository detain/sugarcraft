<?php

declare(strict_types=1);

namespace SugarCraft\TreeList\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\TreeList\{DefaultPrefixer, DefaultSuffixer, FilterState, FuzzyMatch, KeyMap, Lang, Model, PageUnit, Prefixer, ScoringProfile, StringItem, Suffixer};
use SugarCraft\TreeList\Tests\Support\RowDeltaAssertions;
use PHPUnit\Framework\TestCase;

final class ModelTest extends TestCase
{
    use RowDeltaAssertions;

    private Model $model;

    protected function setUp(): void
    {
        $this->model = Model::new()
            ->withViewport(80, 24)
            ->withCursorOffset(3);
    }

    public function testNewModelIsNotEmpty(): void
    {
        $m = Model::new();
        $this->assertSame(80, $m->width());
        $this->assertSame(24, $m->height());
        $this->assertSame(5, $m->cursorOffset());
    }

    public function testAddItem(): void
    {
        $m = $this->model->withItem(new StringItem('hello'));
        $this->assertSame(1, $m->length());
        $this->assertFalse($m->isEmpty());
        // Original model unchanged (immutable withItem)
        $this->assertSame(0, $this->model->length());
    }

    public function testFluentSetters(): void
    {
        $m = $this->model
            ->withWidth(100)
            ->withHeight(30)
            ->withViewport(120, 40)
            ->withCursorOffset(7)
            ->withWrap(5);

        $this->assertSame(120, $m->width());
        $this->assertSame(40, $m->height());
        $this->assertSame(7, $m->cursorOffset());
        $this->assertSame(5, $m->wrap());
    }

    public function testCursorNavigation(): void
    {
        $m = $this->model;
        foreach (['a', 'b', 'c'] as $v) {
            $m = $m->withItem(new StringItem($v));
        }

        $this->assertSame(0, $m->cursorIndex());
        $m = $m->withCursorDown();
        $this->assertSame(1, $m->cursorIndex());
        $m = $m->withCursorDown();
        $this->assertSame(2, $m->cursorIndex());
        $m = $m->withCursorUp();
        $this->assertSame(1, $m->cursorIndex());
    }

    public function testCursorClampAtBounds(): void
    {
        $m = $this->model->withItem(new StringItem('only'));
        // sugar-treelist-041: the old legs discarded the returned clones and
        // asserted the receiver — that pinned immutability, never clamping.
        $this->assertSame(0, $m->withCursorUp()->cursorIndex(), 'cursorUp at the head clamps at 0');
        $this->assertSame(0, $m->withCursorDown(100)->cursorIndex(), 'cursorDown past the tail saturates at the last item');
        $three = $m->withItem(new StringItem('b'))->withItem(new StringItem('c'));
        $this->assertSame(2, $three->withCursorDown(100)->cursorIndex(), 'down beyond the end lands on the last item');
        $this->assertSame(0, $three->withCursor(2)->withCursorUp(100)->cursorIndex(), 'up beyond the start lands on the first item');
        $this->assertSame(0, $m->cursorIndex(), 'the receiver is never bent');
    }

    public function testRemoveItem(): void
    {
        foreach (['a', 'b', 'c'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }
        $this->assertSame(3, $this->model->length());

        $this->model = $this->model->withRemovedItem(1);
        $this->assertSame(2, $this->model->length());
    }

    public function testClear(): void
    {
        foreach (['a', 'b'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }
        $this->assertSame(2, $this->model->length());
        $this->model = $this->model->withCleared();
        $this->assertTrue($this->model->isEmpty());
    }

    public function testSortWithLessFunc(): void
    {
        foreach (['z', 'a', 'm'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }

        $this->model = $this->model
            ->withLessFunc(fn($a, $b) => \strcmp((string) $a, (string) $b))
            ->withSorted();

        // After sort, cursor stays on the same logical item ('z' was at cursor index 0).
        $this->assertSame('z', (string) $this->model->cursorItem());
        // The first visible line is 'a' (alphabetically first) but cursor is on 'z'.
        $this->assertSame('a', $this->model->lines()[0]);
    }

    public function testSortOnEmptyListStaysQuiet(): void
    {
        // Sorting an empty list must be a loud-free no-op: reading the (absent)
        // cursor item's id has to tolerate the gap, not warn about it.
        $model = $this->model->withLessFunc(fn($a, $b) => \strcmp((string) $a, (string) $b));
        $sorted = $model->withSorted();

        $this->assertTrue($sorted->isEmpty());
        $this->assertSame(0, $sorted->cursorIndex());
    }

    public function testFindItem(): void
    {
        foreach (['apple', 'banana', 'cherry'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }

        $this->assertSame(1, $this->model->find(new StringItem('banana')));
        $this->assertSame(-1, $this->model->find(new StringItem('durian')));
    }

    /**
     * sugar-treelist-032: tryFind() completes the try* absence idiom — null
     * instead of the -1 sentinel, same search walk, and the misconfiguration
     * throws still name the door actually called.
     */
    public function testTryFindCompletesTheAbsenceIdiom(): void
    {
        foreach (['apple', 'banana', 'cherry'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }

        $this->assertSame(1, $this->model->tryFind(new StringItem('banana')));
        $this->assertNull($this->model->tryFind('durian'), 'plain-string needle allowed');
        // Pairing law: find()==-1 exactly when tryFind()==null.
        foreach (['apple', 'durian'] as $needle) {
            $this->assertSame($this->model->find($needle) === -1, $this->model->tryFind($needle) === null);
        }

        $broken = Model::new()->withItem('x')->withEqualsFunc(static fn ($a, $b) => null);
        try {
            $broken->tryFind('x');
            $this->fail('null equalsFunc verdict accepted');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('Model::tryFind()', $e->getMessage());
        }
    }

    public function testFindWithEqualsFunc(): void
    {
        foreach (['aa', 'bb', 'cc'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }

        $this->model = $this->model->withEqualsFunc(fn($a, $b) => (string) $a === (string) $b);
        $this->assertSame(0, $this->model->find(new StringItem('aa')));
        $this->assertSame(-1, $this->model->find(new StringItem('xx')));
    }

    public function testSetCursor(): void
    {
        foreach (['a', 'b', 'c'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }

        $this->model = $this->model->withCursor(2);
        $this->assertSame(2, $this->model->cursorIndex());
    }

    public function testLinesThrowsOnEmpty(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->model->lines();
    }

    public function testLinesThrowsOnZeroViewport(): void
    {
        $this->model->withItem(new StringItem('x'))->withViewport(0, 10);
        $this->expectException(\RuntimeException::class);
        $this->model->lines();
    }

    public function testViewReturnsString(): void
    {
        $m = $this->model
            ->withItem(new StringItem('item one'))
            ->withItem(new StringItem('item two'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer());

        $view = $m->view();
        $this->assertIsString($view);
        $this->assertStringContainsString('item one', $view);
        $this->assertStringContainsString('item two', $view);
    }

    public function testPrefixerInterface(): void
    {
        $m = $this->model
            ->withItem(new StringItem('test item'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(80, 24);

        $lines = $m->lines();
        $this->assertNotEmpty($lines);
    }

    public function testStringItem(): void
    {
        $item = new StringItem('my string');
        $this->assertSame('my string', (string) $item);
        $this->assertSame('my string', $item->value);
    }

    public function testWrapLimitsLines(): void
    {
        $longText = \str_repeat('word ', 50);  // long enough to wrap
        $m = $this->model
            ->withItem(new StringItem($longText))
            ->withViewport(20, 24)
            ->withWrap(3)
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer());

        $lines = $m->lines();
        $this->assertLessThanOrEqual(3, \count($lines));
    }

    public function testAddItemReturnsNewInstance(): void
    {
        $m = $this->model->withItem(new StringItem('x'));
        // Returns a new instance, not the same object.
        $this->assertNotSame($this->model, $m);
        // Original is unchanged.
        $this->assertSame(0, $this->model->length());
        // New instance has the item.
        $this->assertSame(1, $m->length());
    }

    public function testAddItemMintsIdsOnTheCloneNeverTheReceiver(): void
    {
        $counter = new \ReflectionProperty(Model::class, 'idCounter');
        $items = new \ReflectionProperty(Model::class, 'items');

        // Mixed withItem/withItems chain on one model: every id in the list
        // stays unique and the stream keeps counting from the fork point.
        $m1 = $this->model->withItem(new StringItem('A'));
        $m2 = $m1->withItems(new StringItem('B'), new StringItem('C'));
        $m3 = $m2->withItem(new StringItem('D'));
        $ids = \array_map(
            static fn($item): int => $item->id,
            $items->getValue($m3)
        );
        $this->assertSame([0, 1, 2, 3], $ids);

        // Adversarial sibling fork (m2): two withItem calls on the SAME base.
        // The pre-fix `$id = $this->idCounter++` read the receiver's counter
        // and left it silently advanced; the base must emerge untouched.
        $base = $this->model->withItems(new StringItem('S1'), new StringItem('S2'));
        $before = $counter->getValue($base);
        $x = $base->withItem(new StringItem('X'));
        $y = $base->withItem(new StringItem('Y'));
        $this->assertSame($before, $counter->getValue($base), 'withItem mutated the receiver counter');
        // Each fork's own stream is well-formed: base ids 0,1 plus one new id.
        foreach ([$x, $y] as $fork) {
            $forkIds = \array_map(
                static fn($item): int => $item->id,
                $items->getValue($fork)
            );
            $this->assertSame([0, 1, 2], $forkIds);
        }
        // Ids are per-instance identity (class docblock): siblings may
        // re-mint the same id; no supported API merges forks, so a single
        // model never sees a duplicate.
        $this->assertNotSame($x, $y);
    }

    // -------------------------------------------------------------------------
    // Filter tests
    // -------------------------------------------------------------------------

    public function testWithFilterFnReturnsNewInstance(): void
    {
        foreach (['apple', 'banana', 'cherry'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }

        $filtered = $this->model->withFilterFn(fn($v) => str_starts_with((string) $v, 'b'));

        // Original model unchanged
        $this->assertSame(3, $this->model->length());
        $this->assertNull($this->model->filterFn());
        $this->assertNull($this->model->filterState());

        // New model has filtered items
        $this->assertSame(1, $filtered->length());
        $this->assertSame('banana', (string) $filtered->cursorItem());
        $this->assertNotNull($filtered->filterFn());
        $this->assertSame(FilterState::filtering, $filtered->filterState());
    }

    public function testWithFilterFnFiltersItemsCorrectly(): void
    {
        foreach (['apple', 'apricot', 'banana', 'cherry'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }

        $filtered = $this->model->withFilterFn(fn($v) => str_starts_with((string) $v, 'a'));

        $this->assertSame(2, $filtered->length());
        // Verify by navigating through cursorItem
        $this->assertSame('apple', (string) $filtered->cursorItem());
        $filtered = $filtered->withCursorDown();
        $this->assertSame('apricot', (string) $filtered->cursorItem());
    }

    public function testWithoutFilterRestoresOriginalItems(): void
    {
        foreach (['apple', 'banana', 'cherry'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }

        $filtered = $this->model->withFilterFn(fn($v) => (string) $v !== 'banana');
        $this->assertSame(2, $filtered->length());

        $restored = $filtered->withoutFilter();
        $this->assertSame(3, $restored->length());
        $this->assertNull($restored->filterFn());
        $this->assertSame(FilterState::unfiltered, $restored->filterState());
    }

    public function testWithoutFilterOnUnfilteredModelReturnsSelf(): void
    {
        $this->model = $this->model->withItem(new StringItem('apple'));
        $result = $this->model->withoutFilter();
        // On an unfiltered model, withoutFilter is a no-op and returns $this unchanged.
        $this->assertSame($this->model, $result);
    }

    public function testWithFilterFnCursorClampedToFilteredLength(): void
    {
        foreach (['a', 'b', 'c'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }
        $this->model = $this->model->withCursor(2);  // cursor on 'c'

        // Filter out 'c' — cursor should clamp to index 1 (last remaining item 'b')
        $filtered = $this->model->withFilterFn(fn($v) => (string) $v !== 'c');
        $this->assertSame(2, $filtered->length());
        $this->assertSame(1, $filtered->cursorIndex());
    }

    public function testFilterStateIsFilteringAfterSet(): void
    {
        $this->model = $this->model->withItem(new StringItem('apple'));
        $this->assertNull($this->model->filterState());

        $filtered = $this->model->withFilterFn(fn() => true);
        $this->assertSame(FilterState::filtering, $filtered->filterState());
    }

    // ─── Additional edge cases ───────────────────────────────────────────────

    public function testCursorUpClampsToZero(): void
    {
        $m = $this->model->withItem(new StringItem('only'));
        $result = $m->withCursorUp(10);
        $this->assertSame(0, $result->cursorIndex());
    }

    public function testCursorDownClampsToLastIndex(): void
    {
        $m = $this->model;
        foreach (['a', 'b'] as $v) {
            $m = $m->withItem(new StringItem($v));
        }
        $m = $m->withCursor(0);
        $m = $m->withCursorDown(100);
        $this->assertSame(1, $m->cursorIndex());
    }

    public function testSetCursorOffsetIsIndependentOfLineOffset(): void
    {
        // lineOffset is now an internal scroll anchor, no longer aliased to cursorOffset.
        $m = $this->model->withCursorOffset(7);
        $this->assertSame(7, $m->cursorOffset());
        // lineOffset retains its default value (not overwritten by withCursorOffset).
        $this->assertSame(5, $m->lineOffset());
    }

    public function testSetLineStyle(): void
    {
        $m = $this->model->withLineStyle("\x1b[2m");
        $this->assertSame("\x1b[2m", $m->lineStyle());
    }

    public function testSetCurrentStyle(): void
    {
        $m = $this->model->withCurrentStyle("\x1b[1m");
        $this->assertSame("\x1b[1m", $m->currentStyle());
    }

    // --- Style escape-injection guard (SEC) --------------------------------

    public function testSetLineStyleAcceptsBareSgrCodes(): void
    {
        $m = $this->model
            ->withItem(new StringItem('cur'))
            ->withItem(new StringItem('row'))
            ->withLineStyle('1;31');
        $this->assertSame('1;31', $m->lineStyle());
        // lineStyle applies to non-current rows; the bare codes must render as a
        // well-formed SGR sequence (proving a legit "1;31" passes the guard).
        $this->assertStringContainsString("\x1b[1;31m", implode("\n", $m->lines()));
    }

    public function testSetLineStyleRejectsEscapeInjection(): void
    {
        // OSC title-set payload smuggled inside a "style" string.
        $this->expectException(\InvalidArgumentException::class);
        $this->model->withLineStyle("\x1b]0;pwned\x07");
    }

    public function testSetCurrentStyleRejectsEscapeInjection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->model->withCurrentStyle("1;31m\x1b]0;pwned");
    }

    public function testStylePropertiesAreNoLongerPubliclyWritable(): void
    {
        // Audit M7 fix wave: the fluent API is the only write surface. A plain
        // property write must now be an Error, not a silent guard bypass.
        $ref = new \ReflectionClass(Model::class);
        foreach (['width', 'height', 'cursorOffset', 'lineOffset', 'wrap',
                  'lessFunc', 'equalsFunc', 'prefixer', 'suffixer',
                  'lineStyle', 'currentStyle', 'filterFn', 'filterState'] as $field) {
            $prop = $ref->getProperty($field);
            $this->assertFalse($prop->isPublic(), "\${$field} must not be public");
        }

        $m = $this->model->withItem(new StringItem('row'));
        $this->expectException(\Error::class);
        $m->width = 1_000_000; // PHP 8 raises Error on inaccessible property write
    }

    public function testApplyStyleRejectsInjectionEvenViaReflectionWrite(): void
    {
        // Defense in depth (the original M7 hazard): even a worst-case write
        // straight into the private field must not splice a raw escape — the
        // render-time sgrCodes() guard re-validates at the splice point.
        $m = $this->model->withItem(new StringItem('row'));
        $prop = new \ReflectionProperty(Model::class, 'currentStyle');
        $prop->setValue($m, "\x1b]0;pwned\x07");
        $this->expectException(\InvalidArgumentException::class);
        $m->lines();
    }

    // --- Viewport dimension bounds (SEC) -----------------------------------

    public function testSetWidthRejectsNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->model->withWidth(-1);
    }

    public function testSetHeightRejectsNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->model->withHeight(-1);
    }

    public function testSetWidthRejectsAbsurdlyLargeValue(): void
    {
        // A memory-exhaustion DoS: width×height cells would be allocated.
        $this->expectException(\InvalidArgumentException::class);
        $this->model->withWidth(Model::MAX_DIMENSION + 1);
    }

    public function testSetViewportRejectsNegativeHeight(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->model->withViewport(80, -5);
    }

    public function testSetWidthAllowsZeroAndUpperBound(): void
    {
        // Zero stays valid at the setter (lines() rejects a zero viewport at
        // render time); the upper bound itself is accepted.
        $this->assertSame(0, $this->model->withWidth(0)->width());
        $this->assertSame(Model::MAX_DIMENSION, $this->model->withWidth(Model::MAX_DIMENSION)->width());
    }

    public function testSortWithNullLessFuncReturnsSelf(): void
    {
        $this->model->withItem(new StringItem('z'));
        $result = $this->model->withSorted();
        $this->assertSame($this->model, $result);
    }

    public function testWithoutFilterOnModelWithNoFilterReturnsSelf(): void
    {
        $result = $this->model->withoutFilter();
        $this->assertSame($this->model, $result);
    }

    public function testRemoveItemThrowsOutOfBoundsInParityWithItemAt(): void
    {
        // sugar-treelist-009: the silent no-op clone is dead — an off-by-one
        // after post-filter projection math must not delete nothing invisibly.
        // Parity law pinned EXPLICITLY: both doors refuse with the same
        // OutOfBoundsException AND the same message bytes for the same index.
        $m = $this->model->withItemsFromArray(['a', 'b', 'c']);
        foreach ([-1, 3, 99] as $index) {
            try {
                $m->withRemovedItem($index);
                $this->fail("withRemovedItem($index) accepted an out-of-range index");
            } catch (\OutOfBoundsException $e) {
                try {
                    $m->itemAt($index);
                    $this->fail("itemAt($index) accepted an out-of-range index");
                } catch (\OutOfBoundsException $other) {
                    $this->assertSame(
                        $other->getMessage(),
                        $e->getMessage(),
                        "withRemovedItem()/itemAt() parity broken at index $index",
                    );
                }
            }
            $this->assertSame(3, $m->length(), 'the receiver is never bent by a refused removal');
        }
    }

    public function testTryRemoveItemHitAndMiss(): void
    {
        // The try* family pairing (sugar-treelist-009): hit removes, miss is
        // null — and the miss is EXACTLY where withRemovedItem() throws.
        $m = $this->model->withItemsFromArray(['a', 'b', 'c']);

        $hit = $m->tryRemoveItem(1);
        $this->assertInstanceOf(Model::class, $hit);
        $this->assertNotSame($m, $hit);
        $this->assertSame(2, $hit->length());
        $this->assertSame(3, $m->length(), 'the receiver is never bent');

        $this->assertNull($m->tryRemoveItem(99), 'miss above the end returns null');
        $this->assertNull($m->tryRemoveItem(-1), 'miss below the head returns null');

        // Pairing law, boundary included: tryRemoveItem($i) === null iff
        // withRemovedItem($i) throws — one range test behind both doors.
        for ($i = -2; $i <= 4; $i++) {
            $throws = false;
            try {
                $m->withRemovedItem($i);
            } catch (\OutOfBoundsException) {
                $throws = true;
            }
            $this->assertSame($throws, $m->tryRemoveItem($i) === null, "pairing law broken at index $i");
        }
    }

    public function testWithItemsRemovedBatchDoor(): void
    {
        // sugar-treelist-033: the batch removal door. Indices address the
        // visible projection; duplicates are idempotent; the empty batch is
        // a fresh clone that changed nothing.
        $m = $this->model->withItemsFromArray(['a', 'b', 'c', 'd', 'e']);

        $removed = $m->withItemsRemoved([0, 2]);
        $this->assertNotSame($m, $removed);
        $this->assertSame(['b', 'd', 'e'], \array_map('strval', $this->valuesOf($removed)));
        $this->assertSame(5, $m->length(), 'the receiver is never bent');

        $deduped = $m->withItemsRemoved([1, 1, 1]);
        $this->assertSame(['a', 'c', 'd', 'e'], \array_map('strval', $this->valuesOf($deduped)));

        $empty = $m->withItemsRemoved([]);
        $this->assertNotSame($m, $empty, 'the empty batch still returns a new instance');
        $this->assertSame(5, $empty->length());
    }

    public function testWithItemsRemovedRefusesBadIndicesBeforeRemovingAnything(): void
    {
        // Fail loud, fail first: the batch validates the whole index set
        // against the same range test as withRemovedItem()/itemAt() (message
        // bytes identical) and against non-int elements (position named,
        // house array-door rule) before a single row goes.
        $m = $this->model->withItemsFromArray(['a', 'b', 'c']);
        try {
            $m->withItemsRemoved([0, 5]);
            $this->fail('an out-of-range batch index must throw');
        } catch (\OutOfBoundsException $e) {
            $this->assertSame('Index 5 is out of bounds (list has 3 items)', $e->getMessage());
            $this->assertSame(3, $m->length(), 'a refused batch removes nothing');
        }
        try {
            $m->withItemsRemoved(['b']);
            $this->fail('a non-int batch element must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Model::withItemsRemoved()', $e->getMessage());
            $this->assertStringContainsString('element 0', $e->getMessage());
            $this->assertStringContainsString('string', $e->getMessage());
        }
    }

    public function testWithItemsRemovedUnderFilterIsLinearAndSticksInPristineList(): void
    {
        // Complexity pin (sugar-treelist-033), measured through the
        // work-count seam the host already owns: the filterFn predicate.
        // One batch call re-derives the projection exactly ONCE — predicate
        // walks = surviving pristine size — no matter how many rows go.
        // Removing the same 200 rows one at a time pays ~200 walks.
        $n = 5000;
        $k = 200;
        $items = [];
        for ($i = 0; $i < $n; $i++) {
            $items[] = "item-$i";
        }
        $walks = 0;
        $base = $this->model->withItemsFromArray($items)->withFilterFn(
            static function (\Stringable $v) use (&$walks): bool {
                $walks++;
                return str_contains((string) $v, '-');
            }
        );
        $this->assertSame($n, $walks, 'setup walk');

        $indices = [];
        for ($i = 0; $i < $k; $i++) {
            $indices[] = $i;
        }
        $walks = 0;
        $batched = $base->withItemsRemoved($indices);
        $this->assertSame(
            $n - $k,
            $walks,
            'the batch door must re-apply the filter exactly once (one full walk)',
        );
        $this->assertSame($n - $k, $batched->length());
        $this->assertSame($n - $k, $batched->withoutFilter()->length(), 'removals stick in the pristine list');

        // The loop shape the batch door exists to replace: same work, ~k×
        // the walks. Asserting the ratio (not wall time) keeps it stable.
        $walks = 0;
        $looped = $base;
        foreach ($indices as $index) {
            $looped = $looped->withRemovedItem(0);
        }
        $this->assertSame($n - $k, $looped->length());
        $this->assertGreaterThan(10 * ($n - $k), $walks, 'the one-at-a-time loop is the quadratic shape the batch door cures');
    }

    public function testWithItemsRemovedReanchorsCursorByIdentity(): void
    {
        // Cursor law mirrors withRemovedItem(): stays on the item it was on when
        // that item survives the batch; clamps by position when it goes.
        $m = $this->model->withItemsFromArray(['a', 'b', 'c', 'd'])->withCursor(2); // on 'c'
        $survivor = $m->withItemsRemoved([0, 3]); // a and d go; 'c' slides to index 1
        $this->assertSame(1, $survivor->cursorIndex());
        $this->assertSame('c', (string) $survivor->cursorItem());

        $gone = $m->withItemsRemoved([1, 2]); // removes the cursor's 'c'
        $this->assertSame(1, $gone->cursorIndex(), 'position kept, now holding the following item');
        $this->assertSame('d', (string) $gone->cursorItem());
    }

    public function testMultilineItemRendersMultipleLines(): void
    {
        $m = $this->model
            ->withItem(new StringItem("line1\nline2\nline3"))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(80, 24);

        $lines = $m->lines();
        $this->assertGreaterThan(1, count($lines));
    }

    public function testSetPrefixer(): void
    {
        $m = $this->model->withPrefixer(new DefaultPrefixer());
        $this->assertInstanceOf(DefaultPrefixer::class, $m->prefixer());
    }

    public function testSetSuffixer(): void
    {
        $m = $this->model->withSuffixer(new DefaultSuffixer());
        $this->assertInstanceOf(DefaultSuffixer::class, $m->suffixer());
    }

    public function testCursorItemThrowsOnEmptyList(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->model->cursorItem();
    }

    public function testLinesWithStyleApplied(): void
    {
        $m = $this->model
            ->withItem(new StringItem('styled'))
            ->withItem(new StringItem('plain'))
            ->withLineStyle("\x1b[2m")
            ->withCurrentStyle("\x1b[1m")
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(80, 24);

        // sugar-treelist-061 (renumbered off the treelist-16 leg that cited
        // 042 — the audit ledger books 042 for the removeItem/clear/sort
        // demotion, which README.md's deprecation paragraph cites): the name
        // promised style application but the body only asserted
        // non-emptiness. Pin the real bytes: the cursor row carries
        // currentStyle, the non-cursor row carries lineStyle, and both close
        // with the SGR reset.
        $lines = $m->lines();
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith("\x1b[1m", $lines[0], 'cursor row opens with currentStyle');
        $this->assertStringStartsWith("\x1b[2m", $lines[1], 'non-cursor row opens with lineStyle');
        $this->assertStringEndsWith("\x1b[0m", $lines[0], 'cursor row closes with reset');
        $this->assertStringEndsWith("\x1b[0m", $lines[1], 'non-cursor row closes with reset');
        $this->assertStringNotContainsString("\x1b[2m", $lines[0], 'currentStyle replaces lineStyle on the cursor row');
    }

    public function testFilterWithNoMatchingItems(): void
    {
        $this->model = $this->model->withItem(new StringItem('apple'));
        $filtered = $this->model->withFilterFn(fn($v) => (string) $v !== 'apple');
        $this->assertSame(0, $filtered->length());
    }

    public function testFilterCursorsToLastItemWhenOnlyOneMatches(): void
    {
        foreach (['a', 'b', 'c'] as $v) {
            $this->model = $this->model->withItem(new StringItem($v));
        }
        $this->model = $this->model->withCursor(2); // cursor on 'c'
        $filtered = $this->model->withFilterFn(fn($v) => (string) $v === 'a');
        // After filtering to just 'a', cursor should be 0
        $this->assertSame(0, $filtered->cursorIndex());
    }

    // ─── Exercises private helper methods via public API ──────────────────────

    public function testLinesWithVeryLongWordExercisingSplitOverWidth(): void
    {
        // A single word longer than content width should be split
        $longWord = \str_repeat('a', 100);
        $m = $this->model
            ->withItem(new StringItem($longWord))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(20, 24);

        $lines = $m->lines();
        $this->assertNotEmpty($lines);
        // The long word should be split into multiple lines
        $this->assertGreaterThan(1, \count($lines));
    }

    /**
     * Audit M5 regression pin: chunking counted GRAPHEMES while the fit test
     * measured CELLS — a CJK word of display width 16 passed unsplitted
     * through a 12-cell viewport. Splitting is now cell-budgeted.
     */
    public function testWideCharWordSplitsOnDisplayWidthNotGraphemeCount(): void
    {
        // 8 CJK ideographs = 16 display cells, viewport width 12, no prefixer.
        $m = Model::new()
            ->withViewport(12, 5)
            ->withItem(new StringItem('日本語日本語日'));

        $this->assertSame(['日本語日本語', '日'], $m->lines());
    }

    public function testLinesWithMultiParagraphTextExercisingHardWrap(): void
    {
        // Multi-paragraph text (contains \n) exercises hardWrap
        $m = $this->model
            ->withItem(new StringItem("para1\n\npara2"))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(80, 24);

        $lines = $m->lines();
        $this->assertNotEmpty($lines);
    }

    public function testLinesWithWrapLimitExercisingRenderItemWrapLogic(): void
    {
        $multiline = "line1\nline2\nline3\nline4\nline5";
        $m = $this->model
            ->withItem(new StringItem($multiline))
            ->withWrap(2) // limit to 2 lines
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(80, 24);

        $lines = $m->lines();
        // Exact geometry (2026-11-03 strengthened pin — the old count-only
        // assertion accepted any <=2 rows, including zero): wrap=2 cuts the
        // five logical lines to two rendered rows; the first row carries the
        // box head, number column and cursor marker, the continuation row
        // carries the wrap glyph and no marker.
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith('╭ 1 > line1', $lines[0]); // treelist-17: 1-based ordinal (was '╭ 0 ')
        $this->assertStringStartsWith('│     line2', $lines[1]);
    }

    public function testLinesWithContentWidthTooNarrowRefusesInsteadOfBlanks(): void
    {
        // sugar-treelist-008 disclosed flip: this geometry pinned a SILENT
        // single blank row (the old assertSame([''], $lines) — gutters ate
        // every column while the cursor navigated happily). Gutter overrun is
        // now a loud localized refusal, mirroring the zero-viewport contract.
        $m = $this->model
            ->withItem(new StringItem('word'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(5, 24);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(Lang::t('list.no_content_width'));
        $m->lines();
    }

    // -------------------------------------------------------------------------
    // Scroll-end frame geometry (viewport tail-collapse fix wave, 2026-11-03)
    // -------------------------------------------------------------------------

    /**
     * Invariant sweep: for every combination of height 1..10, cursor 0..6 and
     * cursorOffset {0, 2, 5, 100} over seven single-line items, lines() must
     * (a) never exceed the viewport height, (b) always contain the cursor
     * item's row, and (c) fill the frame whenever the list has enough rows.
     *
     * The old algorithm violated (b) for every cursor >= height at the list
     * tail and collapsed the end-of-list window to a single row; these
     * combinations reproduce that space exhaustively.
     */
    public function testScrollEndGeometrySweep(): void
    {
        $items = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];
        foreach ([1, 2, 3, 5, 10] as $height) {
            foreach ([0, 2, 5, 100] as $offset) {
                foreach (range(0, count($items) - 1) as $cursor) {
                    $m = Model::new()
                        ->withViewport(40, $height)
                        ->withCursorOffset($offset)
                        ->withItemsFromArray($items)
                        ->withCursor($cursor);
                    $lines = $m->lines();
                    $this->assertLessThanOrEqual($height, count($lines),
                        "frame overflow at h={$height} offset={$offset} cursor={$cursor}");
                    $this->assertContains($items[$cursor], $lines,
                        "cursor row missing at h={$height} offset={$offset} cursor={$cursor}");
                    $expected = min($height, count($items));
                    $this->assertCount($expected, $lines,
                        "frame not full at h={$height} offset={$offset} cursor={$cursor}");
                    $this->assertSame(count($lines), count(array_unique($lines)),
                        "duplicate row at h={$height} offset={$offset} cursor={$cursor}");
                    // Window is a contiguous slice of the list.
                    $indexes = array_map(fn(string $l): int => array_search($l, $items, true), $lines);
                    for ($i = 1; $i < count($indexes); $i++) {
                        $this->assertSame($indexes[$i - 1] + 1, $indexes[$i],
                            "non-contiguous window at h={$height} offset={$offset} cursor={$cursor}");
                    }
                }
            }
        }
    }

    /**
     * Multi-line items make the window LINE-based, not item-based: each item
     * occupies several rows and the cursor row (its item's first row) must
     * always be inside a full frame, including at the list tail.
     */
    public function testScrollEndGeometryWithMultiLineItems(): void
    {
        $m = Model::new()
            ->withViewport(20, 4)
            ->withCursorOffset(1)
            ->withItemsFromArray(["a1\na2", "b1\nb2", "c1\nc2"]);

        $lines = $m->lines();
        $this->assertCount(4, $lines);
        $this->assertSame(['a1', 'a2', 'b1', 'b2'], $lines);

        $tail = $m->withCursor(2);
        $tailLines = $tail->lines();
        $this->assertCount(4, $tailLines, 'tail frame must be full, not collapsed');
        $this->assertContains('c1', $tailLines, 'cursor item first row must be visible');
        // Scroll-end clamp: last four lines of [a1,a2,b1,b2,c1,c2] is [b1,b2,c1,c2].
        $this->assertSame(['b1', 'b2', 'c1', 'c2'], $tailLines);
    }

    /**
     * The stock-default shape from the report (ten items, no knob tweaks):
     * jumping the cursor to the end must show the whole short list with the
     * cursor row present — never the single-row frame the old code emitted.
     */
    public function testStockDefaultsToEndOfListShowsCursorAndContext(): void
    {
        $m = Model::new();
        foreach (range(0, 9) as $i) {
            $m = $m->withItem(new StringItem("item $i"));
        }
        $lines = $m->withCursorToEnd()->lines();

        $this->assertCount(10, $lines, 'ten short items fit the stock 24-row viewport');
        $this->assertContains('item 9', $lines, 'cursor row must be on screen');
        $this->assertSame('item 0', $lines[0]);
        $this->assertSame('item 9', $lines[9]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Steps 9-13: regression and correctness tests
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Step 9: regression — when cursor is on a non-zero index, the > marker
     * must appear on the cursor item, NOT only on index 0.
     *
     * 2026-11-03 RE-PIN (scroll-end geometry fix): with viewport 40x5 and
     * cursorOffset 2 the window now shows all three items (the old algorithm
     * collapsed the tail); asserted structurally — the marker rides the row
     * carrying the cursor item, and only that row — instead of a row index.
     */
    public function testMarkerOnNonZeroCursorItem(): void
    {
        $m = Model::new()
            ->withViewport(40, 5)
            ->withCursorOffset(2)
            ->withItem(new StringItem('item0'))
            ->withItem(new StringItem('item1'))
            ->withItem(new StringItem('item2'))
            ->withPrefixer(new DefaultPrefixer());

        // Cursor on item 2 → its first line has '>'
        $m2 = $m->withCursor(2);
        $lines = $m2->lines();
        $markerRows = array_filter($lines, fn(string $l): bool => str_contains($l, '>'));
        $this->assertCount(1, $markerRows, 'exactly one row may carry the cursor marker');
        $this->assertStringContainsString('item2', (string) reset($markerRows),
            'the marker row must be the cursor item\'s row');
        foreach ($lines as $line) {
            if (str_contains($line, 'item2')) {
                $this->assertStringContainsString('>', $line);
            } else {
                $this->assertStringNotContainsString('>', $line);
            }
        }
    }

    /**
     * Step 10: snapshot — View() at a fixed deterministic state produces
     * a well-formed ANSI output string with expected content and styling.
     */
    public function testViewSnapshotOutputIsDeterministic(): void
    {
        $m = Model::new()
            ->withViewport(40, 5)
            ->withCursorOffset(2)
            ->withItem(new StringItem('apple'))
            ->withItem(new StringItem('banana'))
            ->withItem(new StringItem('cherry'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withCurrentStyle("\x1b[1m");

        $out = $m->view();
        $this->assertIsString($out);
        $this->assertNotEmpty($out);
        $this->assertStringContainsString('apple', $out);
        $this->assertStringContainsString('banana', $out);
        $this->assertStringContainsString('cherry', $out);
        $this->assertStringContainsString("\x1b[1m", $out);
        $this->assertStringContainsString('╭', $out);
        // Second frame: moving the cursor rewrites exactly the two rows the
        // highlight touches, and replaying that delta over the first frame
        // rebuilds what a fresh instance paints. (2026-11-03 fix wave: this
        // pin used to assert "delta shorter than full", a size heuristic that
        // stayed green while the cell projection shipped SGR bytes as glyph
        // cells.)
        $m2 = $m->withCursor(1);
        $out2 = $m2->view();
        $this->assertIsString($out2);
        $this->assertDeltaWritesRows($out2, 2);
        $this->assertStringNotContainsString('cherry', $out2);
        $this->assertSame($this->snapshotFixture(1)->view(), $this->applyRowDelta($out, $out2));
    }

    /** Fresh 40×5/offset-2 fixture with the cursor on $cursor (memo-less). */
    private function snapshotFixture(int $cursor = 0): Model
    {
        return Model::new()
            ->withViewport(40, 5)
            ->withCursorOffset(2)
            ->withItem(new StringItem('apple'))
            ->withItem(new StringItem('banana'))
            ->withItem(new StringItem('cherry'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withCurrentStyle("\x1b[1m")
            ->withCursor($cursor);
    }

    /**
     * Step 11: diff-correctness — a cursor-only move rewrites exactly the
     * rows whose bytes changed. The old pin asserted "delta shorter than
     * full"; with the row-granular delta the load-bearing property is
     * structural: unchanged rows are absent from the stream and the changed
     * rows replay to a byte-identical frame (2026-11-03 fix wave).
     */
    public function testDiffOpsDescribeOnlyChangedCells(): void
    {
        $build = static fn(int $cursor): Model => Model::new()
            ->withViewport(80, 24)
            ->withItem(new StringItem('item 0'))
            ->withItem(new StringItem('item 1'))
            ->withItem(new StringItem('item 2'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withLineStyle("\x1b[2m")
            ->withCursor($cursor);

        $m = $build(0);
        $frame1Out = $m->view();
        $this->assertNotEmpty($frame1Out);

        $m2 = $m->withCursor(1);
        $frame2Out = $m2->view();

        // Rows 0 and 1 swap faint/plain+marker; row 2 stays faint-unchanged.
        $this->assertDeltaWritesRows($frame2Out, 2);
        $this->assertStringNotContainsString('item 2', $frame2Out);
        $this->assertStringContainsString('item 1', $frame2Out);
        $this->assertDeltaRebuildsFullFrame($frame1Out, $frame2Out, $build(1));
    }

    /**
     * Step 12a: filter → View must emit a FULL frame, not a delta against
     * the pre-filter frame (the line set is completely different after filtering).
     *
     * Applying a filter clears the row memo on the new lineage, so the next
     * render paints every row — and must be byte-identical to a fresh
     * instance that never had a memo at all. (2026-11-03 fix wave: replaced
     * the old ≥35-byte "is it full" size heuristic with that byte-equality.)
     */
    public function testFilterTriggersFullFrameNotDelta(): void
    {
        $build = static fn(): Model => Model::new()
            ->withViewport(40, 5)
            ->withItem(new StringItem('apple'))
            ->withItem(new StringItem('banana'))
            ->withItem(new StringItem('cherry'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer());

        // Render unfiltered model first (stores the row memo in $m)
        $m = $build();
        $m->view();

        // Apply filter: different line set → next View() must be full, not delta
        $filtered = $m->withFilterFn(fn($v) => (string) $v === 'banana');
        $frame2 = $filtered->view();

        $this->assertStringContainsString('banana', $frame2);

        // A fresh filtered model (no prior frame) produces byte-identical
        // first-frame output — proof this is a full paint, not a delta.
        $freshFrame = $build()->withFilterFn(fn($v) => (string) $v === 'banana')->view();
        $this->assertSame($freshFrame, $frame2);
    }

    /**
     * Step 12b: cursor-only move (content unchanged, only highlight changes)
     * produces a non-empty delta that rewrites exactly the two rows whose
     * bytes differ — and nothing else. The old pin tolerated "item" and
     * "one" scattered through escape noise; the row-granular delta writes
     * each changed row as one contiguous run (2026-11-03 fix wave).
     */
    public function testCursorMoveStyleOnlyDeltaIsNonEmpty(): void
    {
        $build = static fn(int $cursor): Model => Model::new()
            ->withViewport(40, 5)
            ->withItem(new StringItem('item zero'))
            ->withItem(new StringItem('item one'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withLineStyle('')
            ->withCurrentStyle("\x1b[7m")
            ->withCursor($cursor);

        $m = $build(0);
        $frame1Out = $m->view();
        $this->assertNotEmpty($frame1Out);

        $m2 = $m->withCursor(1);
        $frame2Out = $m2->view();

        $this->assertNotEmpty($frame2Out);
        $this->assertDeltaWritesRows($frame2Out, 2);
        $this->assertStringContainsString('item one', $frame2Out);
        $this->assertDeltaRebuildsFullFrame($frame1Out, $frame2Out, $build(1));
    }

    /**
     * Step 13a: resize triggers full frame repaint, not a delta against
     * the pre-resize frame. (Byte-equality with a fresh instance at the new
     * width is the structural proof; the old pin only compared lengths.)
     */
    public function testResizeTriggersFullFrameRepaint(): void
    {
        $build = static fn(int $width, int $cursor): Model => Model::new()
            ->withViewport($width, 5)
            ->withItem(new StringItem('item 0'))
            ->withItem(new StringItem('item 1'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withCursor($cursor);

        $m = $build(40, 0);
        $frame1Out = $m->view();
        $this->assertNotEmpty($frame1Out);

        // Same dimensions → delta over the two marker-touched rows.
        $m2 = $m->withCursor(1);
        $frame2Out = $m2->view();
        $this->assertDeltaWritesRows($frame2Out, 2);
        $this->assertDeltaRebuildsFullFrame($frame1Out, $frame2Out, $build(40, 1));

        // Resize to wider viewport → must emit the FULL frame at the new width.
        $m3 = $m2->withViewport(60, 5);
        $frame3Out = $m3->view();
        $this->assertSame($build(60, 1)->view(), $frame3Out);
        $this->assertStringNotContainsString("\x1b[", $frame3Out); // plain rows: full paint has no CUP preamble
    }

    /**
     * Step 13b: resetPreviousFrame() forces the next View() to emit a full
     * frame, not a delta.
     */
    public function testResetPreviousFrameForcesFullFrame(): void
    {
        $build = static fn(int $cursor): Model => Model::new()
            ->withViewport(40, 5)
            ->withItem(new StringItem('item 0'))
            ->withItem(new StringItem('item 1'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withCursor($cursor);

        $m = $build(0);
        $frame1Out = $m->view();

        $m2 = $m->withCursor(1);
        $frame2Out = $m2->view();
        $this->assertDeltaWritesRows($frame2Out, 2);

        // Reset → next frame must be the full paint, byte-identical to a
        // fresh instance holding the same state.
        $m2->resetPreviousFrame();
        $frame3Out = $m2->view();
        $this->assertNotSame($frame2Out, $frame3Out);
        $this->assertSame($build(1)->view(), $frame3Out);
    }

    /**
     * Step 13c: each added Item gets a unique, strictly increasing id.
     * The id is exposed via Item::$id (public readonly).
     */
    public function testItemIdsAreUniqueAndIncreasing(): void
    {
        $m = Model::new();
        $modelForItems = $m;
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $modelForItems = $modelForItems->withItem(new StringItem("item $i"));
        }
        // Access items via reflection (they are private, but ids are stable)
        $reflection = new \ReflectionClass($modelForItems);
        $itemsProp = $reflection->getProperty('items');
        $itemsProp->setAccessible(true);
        $items = $itemsProp->getValue($modelForItems);
        foreach ($items as $item) {
            $this->assertNotContains($item->id, $ids, 'Item id must be unique');
            $ids[] = $item->id;
        }
        for ($i = 1; $i < \count($ids); $i++) {
            $this->assertGreaterThan($ids[$i - 1], $ids[$i]);
        }
    }

    /**
     * Benchmark: diff-based View emits fewer bytes than full re-render
     * for small changes between consecutive frames.
     *
     * Frame 1: full output (baseline)
     * Frame 2: delta output (smaller than full re-render)
     * Frame 3: delta output (smaller than full re-render)
     */
    public function testDiffEmissionByteBenchmark(): void
    {
        $model = Model::new()
            ->withViewport(80, 24)
            ->withItem(new \SugarCraft\TreeList\StringItem('item 1'))
            ->withItem(new \SugarCraft\TreeList\StringItem('item 2'));

        // Frame 1: full render
        $out1 = $model->view();
        $bytes1 = \strlen($out1);

        // Frame 2: change cursor position (small visual change)
        $model2 = $model->withCursor(1);
        $out2 = $model2->view();
        $bytes2 = \strlen($out2);

        // Frame 3: change cursor position again
        $model3 = $model2->withCursor(0);
        $out3 = $model3->view();
        $bytes3 = \strlen($out3);

        // Delta frames should be smaller than full re-render (not absolute byte count)
        // The 30-byte threshold was a placeholder; real goal is delta < full 80x24 re-emit (≥1920 bytes)
        $this->assertLessThan($bytes1, $bytes2, 'Frame 2 delta should be smaller than full re-render');
        $this->assertLessThan($bytes1, $bytes3, 'Frame 3 delta should be smaller than full re-render');
    }

    // ─── Untested public methods ─────────────────────────────────────────────

    public function testSetLineOffset(): void
    {
        $m = $this->model->withLineOffset(10);
        $this->assertSame(10, $m->lineOffset());
    }

    public function testAddItems(): void
    {
        $m = $this->model->withItems(
            new StringItem('a'),
            new StringItem('b'),
            new StringItem('c'),
        );
        $this->assertSame(3, $m->length());
        $this->assertSame('a', (string) $m->cursorItem());
    }

    public function testAddItemsFromArray(): void
    {
        // Strings should be auto-wrapped in StringItem
        $m = $this->model->withItemsFromArray(['apple', 'banana', 'cherry']);
        $this->assertSame(3, $m->length());
        $this->assertSame('apple', (string) $m->cursorItem());
    }

    public function testAddItemsFromArrayWithStringableObjects(): void
    {
        // Stringable objects should pass through directly
        $m = $this->model->withItemsFromArray([new StringItem('x'), new StringItem('y')]);
        $this->assertSame(2, $m->length());
    }

    public function testCursorPageUp(): void
    {
        // Use small height to make page movement more obvious
        $m = Model::new()->withViewport(80, 3);
        for ($i = 0; $i < 10; $i++) {
            $m = $m->withItem(new StringItem("item $i"));
        }
        $m = $m->withCursor(5);
        $this->assertSame(5, $m->cursorIndex());

        // Page up by 1: 5 - (3 * 1) = 2
        $m2 = $m->withCursorPageUp();
        $this->assertSame(2, $m2->cursorIndex());

        // Page up by 2: 2 - (3 * 2) = -4 → clamped to 0
        $m3 = $m2->withCursorPageUp(2);
        $this->assertSame(0, $m3->cursorIndex());
    }

    public function testCursorPageDown(): void
    {
        // Use small height to make page movement more obvious
        $m = Model::new()->withViewport(80, 3);
        for ($i = 0; $i < 10; $i++) {
            $m = $m->withItem(new StringItem("item $i"));
        }
        $m = $m->withCursor(1);
        $this->assertSame(1, $m->cursorIndex());

        // Page down by 1: 1 + 3 = 4
        $m2 = $m->withCursorPageDown();
        $this->assertSame(4, $m2->cursorIndex());

        // Page down again: 4 + 3 = 7
        $m3 = $m2->withCursorPageDown();
        $this->assertSame(7, $m3->cursorIndex());
    }

    public function testCursorPageDownClampsToEnd(): void
    {
        $m = $this->model;
        for ($i = 0; $i < 5; $i++) {
            $m = $m->withItem(new StringItem("item $i"));
        }
        $m = $m->withCursor(0)->withCursorPageDown(100);
        $this->assertSame(4, $m->cursorIndex()); // Last index
    }

    /**
     * sugar-treelist-024: pageSpan() uses the same max(1, height) factor its
     * own overflow guards measure against — a height-0 viewport (legal before
     * any resize; only the render doors refuse to paint it) pages one item
     * per page unit and saturates like the other movers, instead of silently
     * freezing PageUp/PageDown while Up/Down still walk the list.
     */
    public function testPageUpDownOnZeroHeightViewportSaturatesLikeOtherMovers(): void
    {
        $m = Model::new()
            ->withViewport(80, 0)
            ->withItemsFromArray(['a', 'b', 'c', 'd'])
            ->withCursor(2);

        $this->assertSame(1, $m->withCursorPageUp()->cursorIndex());
        $this->assertSame(0, $m->withCursorPageUp(5)->cursorIndex());
        $this->assertSame(3, $m->withCursorPageDown()->cursorIndex());
        $this->assertSame(3, $m->withCursorPageDown(5)->cursorIndex());
    }

    /**
     * sugar-treelist-011, ITEMS arm of the page-unit pin: the DEFAULT unit is
     * items (BC), so on a height-10 viewport of two-row items one PageDown
     * still jumps TEN items — twenty visible rows, the arbitrary landing the
     * sugar-treelist-031 note documents. Swapping the default arm to rows
     * reddens exactly this pin (the five-item landing below would move).
     */
    public function testPageUnitItemsDefaultPagesMultiLineListByItems(): void
    {
        $m = Model::new()->withViewport(80, 10);
        for ($i = 0; $i < 12; $i++) {
            $m = $m->withItem(new StringItem("item $i\ntail"));
        }

        $this->assertSame(PageUnit::items, $m->pageUnit());

        $down = $m->withCursor(0)->withCursorPageDown();
        $this->assertSame(10, $down->cursorIndex());
        $this->assertSame(0, $down->withCursorPageUp()->cursorIndex());
    }

    /**
     * sugar-treelist-011, ROWS arm of the page-unit pin: with the additive
     * withPageUnit(PageUnit::rows) knob one page budgets `height` RENDERED
     * rows using the lib's own row math, so two-row items consume two rows
     * each and one PageDown lands FIVE items down, not ten. Swapping this
     * arm to items reddens exactly this pin (the landing would be ten).
     */
    public function testPageUnitRowsPagesMultiLineListByRenderedRows(): void
    {
        $m = Model::new()->withViewport(80, 10);
        for ($i = 0; $i < 12; $i++) {
            $m = $m->withItem(new StringItem("item $i\ntail"));
        }
        $rows = $m->withPageUnit(PageUnit::rows);
        // Fluent BC contract: the knob clones; the receiver keeps items.
        $this->assertSame(PageUnit::rows, $rows->pageUnit());
        $this->assertSame(PageUnit::items, $m->pageUnit());

        $down = $rows->withCursor(0)->withCursorPageDown();
        $this->assertSame(5, $down->cursorIndex());
        // Two pages budget twenty rows: ten items deep.
        $this->assertSame(10, $rows->withCursor(0)->withCursorPageDown(2)->cursorIndex());
        // Symmetric on the way up.
        $this->assertSame(0, $down->withCursorPageUp()->cursorIndex());
        // Saturates at the list end like the items unit: the walk stops at
        // the last item long before the row budget is spent.
        $this->assertSame(11, $rows->withCursor(0)->withCursorPageDown(50)->cursorIndex());
    }

    public function testCursorToStart(): void
    {
        $m = $this->model;
        for ($i = 0; $i < 3; $i++) {
            $m = $m->withItem(new StringItem("item $i"));
        }
        $m = $m->withCursor(2);
        $this->assertSame(2, $m->cursorIndex());

        $m2 = $m->withCursorToStart();
        $this->assertSame(0, $m2->cursorIndex());
    }

    public function testCursorToEnd(): void
    {
        $m = $this->model;
        for ($i = 0; $i < 3; $i++) {
            $m = $m->withItem(new StringItem("item $i"));
        }
        // withCursorToEnd goes to the last item
        $m2 = $m->withCursorToEnd();
        $this->assertSame(2, $m2->cursorIndex());
    }

    public function testItemAt(): void
    {
        $m = $this->model;
        for ($i = 0; $i < 3; $i++) {
            $m = $m->withItem(new StringItem("item $i"));
        }

        $this->assertSame('item 0', (string) $m->itemAt(0));
        $this->assertSame('item 1', (string) $m->itemAt(1));
        $this->assertSame('item 2', (string) $m->itemAt(2));
    }

    public function testItemAtThrowsOutOfBounds(): void
    {
        $m = $this->model->withItem(new StringItem('only one'));
        $this->expectException(\OutOfBoundsException::class);
        $m->itemAt(5);
    }

    public function testItemAtThrowsOnNegativeIndex(): void
    {
        $m = $this->model->withItem(new StringItem('only one'));
        $this->expectException(\OutOfBoundsException::class);
        $m->itemAt(-1);
    }

    public function testTryItemAt(): void
    {
        $m = $this->model;
        for ($i = 0; $i < 3; $i++) {
            $m = $m->withItem(new StringItem("item $i"));
        }

        $this->assertSame('item 0', (string) $m->tryItemAt(0));
        $this->assertSame('item 1', (string) $m->tryItemAt(1));
        $this->assertNull($m->tryItemAt(99));
        $this->assertNull($m->tryItemAt(-1));
    }

    public function testGetItemIds(): void
    {
        $m = Model::new();
        for ($i = 0; $i < 3; $i++) {
            $m = $m->withItem(new StringItem("item $i"));
        }

        $ids = $m->itemIds();
        $this->assertCount(3, $ids);
        $this->assertNotContains($ids[0], \array_slice($ids, 1));
        // IDs should be strictly increasing
        $this->assertGreaterThan($ids[0], $ids[1]);
        $this->assertGreaterThan($ids[1], $ids[2]);
    }

    public function testEachLineReturnsGenerator(): void
    {
        $m = $this->model
            ->withItem(new StringItem('apple'))
            ->withItem(new StringItem('banana'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(80, 24);

        $stream = $m->eachLine();
        $this->assertInstanceOf(\Generator::class, $stream);

        $lines = [];
        foreach ($stream as $line) {
            $lines[] = $line;
        }
        $this->assertNotEmpty($lines);
        $this->assertStringContainsString('apple', $lines[0]);
        // sugar-treelist-029: the deprecated stream name is a one-way alias
        // — identical output until REMOVED-IN 2.0.0.
        $this->assertSame($lines, \iterator_to_array($m->linesStream()));
    }

    // ─── Edge cases for partial coverage ────────────────────────────────────

    public function testViewCatchesExceptionAndReturnsErrorMessage(): void
    {
        // View() catches exceptions from lines() and returns the error message as a string.
        // This tests the catch block in View() lines 680-683.
        $m = Model::new()
            ->withViewport(0, 0) // Will trigger RuntimeException in lines()
            ->withItem(new StringItem('x'));

        $out = $m->view();
        // Should return the error message string, not throw
        $this->assertIsString($out);
        $this->assertNotEmpty($out);
        // The error message should contain the viewport error text
        $this->assertStringContainsString('viewport', \strtolower($out));
    }

    public function testApplyStyleWithEmptyStyleReturnsOriginal(): void
    {
        // When style is empty, applyStyle should return the original string
        // (default lineStyle is already ''; withLineStyle('') proves the setter
        // path reaches the same early return).
        $m = $this->model->withItem(new StringItem('test'))->withLineStyle('');

        $lines = $m->lines();
        $this->assertNotEmpty($lines);
        $this->assertSame('test', $lines[0]);
    }

    /**
     * Scroll-end contract at the bottom of the list.
     *
     * 2026-11-03 RE-PIN (named disclosure, viewport tail-collapse fix): this
     * test previously pinned BROKEN geometry — viewport 40x5, offset 2, cursor
     * on 'item 4' of six single-line items rendered only 3 rows (items 3-5)
     * and the assertion froze that collapse as correct. Under the corrected
     * scroll-end clamp the window grows UPWARD when the list runs out below,
     * so the frame stays full: items 1-5 once each, item 0 out of the window.
     * The anti-duplication intent of the earlier fix wave is re-pinned below
     * and stays load-bearing.
     */
    public function testLinesViewportFollowBottomGap(): void
    {
        $m = Model::new()
            ->withViewport(40, 5)
            ->withCursorOffset(2)
            ->withItem(new StringItem('item 0'))
            ->withItem(new StringItem('item 1'))
            ->withItem(new StringItem('item 2'))
            ->withItem(new StringItem('item 3'))
            ->withItem(new StringItem('item 4'))
            ->withItem(new StringItem('item 5'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer());

        // Cursor near the bottom: the frame keeps the cursor visible AND stays
        // full by backfilling from above — it never strands the list tail.
        $m2 = $m->withCursor(4);
        $lines = $m2->lines();
        $this->assertCount(5, $lines, 'frame must stay full at the list tail');
        $joined = \implode("\n", $lines);
        foreach ([1, 2, 3, 4, 5] as $i) {
            $this->assertSame(1, \substr_count($joined, "item $i"),
                "item $i must appear exactly once in the backfilled window");
        }
        $this->assertStringNotContainsString('item 0', $joined);
        $this->assertLessThan(\strpos($joined, 'item 5'), \strpos($joined, 'item 4'),
            'items keep ascending order in the backfilled window');
        $this->assertLessThan(\strpos($joined, 'item 4'), \strpos($joined, 'item 3'));
    }

    /**
     * Regression pin — exact repro of the reported end-of-list corruption:
     * 6 single-line items, viewport 40x10, cursorOffset 3, cursor at index 4
     * once produced ["D","E","F","F"] (F duplicated at every end-of-list
     * scroll). No prefixer/suffixer so lines are the bare item values.
     *
     * 2026-11-03 RE-PIN (named disclosure, viewport tail-collapse fix): the
     * intermediate remedy clipped the frame to ["D","E","F"], which hid the
     * rest of the list although the viewport had room for all ten rows. The
     * corrected scroll-end clamp shows the whole six-item list exactly once;
     * the no-duplication contract this pin exists for is asserted directly.
     */
    public function testViewportFollowEndOfListDoesNotDuplicateTail(): void
    {
        $m = Model::new()
            ->withViewport(40, 10)
            ->withCursorOffset(3)
            ->withItemsFromArray(['A', 'B', 'C', 'D', 'E', 'F'])
            ->withCursor(4);

        $lines = $m->lines();
        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'F'], $lines);
        $this->assertSame(count($lines), count(array_unique($lines)),
            'no item may be re-emitted at the end-of-list scroll');
    }

    /**
     * Audit M2 regression pin: re-applying a filter (filter-as-you-type) must
     * not clobber the pristine originalItems — withoutFilter() restores ALL 5.
     */
    public function testFilterReapplicationKeepsPristineOriginals(): void
    {
        $m = Model::new()->withItemsFromArray(['apple', 'banana', 'apricot', 'cherry', 'avocado']);
        $first = $m->withFilterFn(fn(\Stringable $v) => \str_starts_with((string) $v, 'a'));
        $second = $first->withFilterFn(fn(\Stringable $v) => \str_starts_with((string) $v, 'ap'));

        $this->assertSame(3, $first->length());
        $this->assertSame(2, $second->length());

        $restored = $second->withoutFilter();
        $this->assertSame(5, $restored->length(), 'two-stage filter must still restore all originals');
        $this->assertSame([0, 1, 2, 3, 4], $restored->itemIds());
        $this->assertSame(FilterState::unfiltered, $restored->filterState());
    }

    /**
     * Audit M8 hardening pin: individually valid axes must not multiply into a
     * memory-exhaustion viewport.
     */
    public function testViewportAreaGuard(): void
    {
        // Both axes ≤ MAX_DIMENSION but the product is astronomic → rejected.
        $this->expectException(\InvalidArgumentException::class);
        Model::new()->withViewport(Model::MAX_DIMENSION, Model::MAX_DIMENSION);
    }

    public function testViewportAreaBoundaryAcceptsFourMillionCells(): void
    {
        // Exactly at the cap: accepted. Individually-large-but-realistic
        // default-height viewport (100000×24 = 2.4M) also stays legal, keeping
        // the existing MAX_DIMENSION upper-bound pin green.
        $m = Model::new()->withViewport(2000, 2000);
        $this->assertSame(2000, $m->width());
        $this->assertSame(2000, $m->height());
        $this->assertSame(Model::MAX_DIMENSION, Model::new()->withWidth(Model::MAX_DIMENSION)->width());
    }

    public function testSetHeightRejectsAreaOverflowAgainstCurrentWidth(): void
    {
        $m = Model::new()->withViewport(1900, 10);
        $this->expectException(\InvalidArgumentException::class);
        $m->withHeight(3000); // 1900×3000 = 5.7M > 4M
    }

    // -------------------------------------------------------------------------
    // Geometry-knob validation (2026-11-03: negatives were accept-then-misbehave)
    // -------------------------------------------------------------------------

    public function testSetCursorOffsetRejectsNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->model->withCursorOffset(-1);
    }

    public function testSetLineOffsetRejectsNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->model->withLineOffset(-1);
    }

    public function testSetWrapRejectsNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->model->withWrap(-1);
    }

    public function testSetCursorOffsetAcceptsZero(): void
    {
        $this->assertSame(0, $this->model->withCursorOffset(0)->cursorOffset());
    }

    // -------------------------------------------------------------------------
    // Filter is a live view: mutations never silently lost (2026-11-03)
    // -------------------------------------------------------------------------

    public function testAddingUnderFilterIsProjectedThroughThePredicate(): void
    {
        $m = $this->model->withItemsFromArray(['apple', 'banana', 'cherry']);
        $m = $m->withFilterFn(fn($v) => str_starts_with((string) $v, 'a'));
        $this->assertSame(1, $m->length());

        // A matching add lands in the projection…
        $m = $m->withItem(new StringItem('apricot'));
        $this->assertSame(2, $m->length());

        // …a non-matching add is NOT shown (old behavior: predicate bypassed),
        // yet it is NOT lost: widening the predicate reveals it.
        $m = $m->withItem(new StringItem('DROPME'));
        $this->assertSame(2, $m->length());
        $widened = $m->withFilterFn(fn($v) => !str_starts_with((string) $v, 'b'));
        $this->assertSame(4, $widened->length());
        $restored = $m->withoutFilter();
        $this->assertSame(['apple', 'banana', 'cherry', 'apricot', 'DROPME'], array_map(
            static fn(\Stringable $v): string => (string) $v,
            $this->valuesOf($restored)
        ));
    }

    public function testClearUnderFilterDoesNotResurrectItems(): void
    {
        $m = $this->model->withItemsFromArray(['a', 'b', 'c'])->withFilterFn(
            fn($v) => (string) $v !== 'b'
        );
        $this->assertSame(2, $m->length());

        $cleared = $m->withCleared();
        $this->assertTrue($cleared->isEmpty());
        $this->assertTrue($cleared->withoutFilter()->isEmpty());
    }

    public function testRemoveUnderFilterRemovesFromThePristineList(): void
    {
        $m = $this->model->withItemsFromArray(['apple', 'banana', 'cherry'])->withFilterFn(
            fn($v) => (string) $v !== 'cherry'
        );
        $this->assertSame(['apple', 'banana'], array_map(
            static fn(\Stringable $v): string => (string) $v,
            $this->valuesOf($m)
        ));

        $m = $m->withRemovedItem(0); // removes the VISIBLE 'apple'
        $this->assertSame(['banana'], array_map(
            static fn(\Stringable $v): string => (string) $v,
            $this->valuesOf($m)
        ));

        // Lifting the filter must NOT restore the removed item — only the
        // filtered-away 'cherry' comes back.
        $restored = $m->withoutFilter();
        $this->assertSame(['banana', 'cherry'], array_map(
            static fn(\Stringable $v): string => (string) $v,
            $this->valuesOf($restored)
        ));
    }

    public function testSortUnderFilterSurvivesLiftingTheFilter(): void
    {
        $m = $this->model
            ->withLessFunc(fn($a, $b) => strcmp((string) $a, (string) $b))
            ->withItemsFromArray(['z', 'a', 'm'])
            ->withFilterFn(fn($v) => (string) $v !== 'm');
        $this->assertSame(['z', 'a'], array_map(
            static fn(\Stringable $v): string => (string) $v,
            $this->valuesOf($m)
        ));

        $sorted = $m->withSorted();
        $this->assertSame(['a', 'z'], array_map(
            static fn(\Stringable $v): string => (string) $v,
            $this->valuesOf($sorted)
        ));

        // withoutFilter() used to restore the UNSORTED pristine copy; the sort
        // now lands on the authoritative list.
        $restored = $sorted->withoutFilter();
        $this->assertSame(['a', 'm', 'z'], array_map(
            static fn(\Stringable $v): string => (string) $v,
            $this->valuesOf($restored)
        ));
    }

    public function testBatchAddsUnderFilterAreProjected(): void
    {
        $m = $this->model->withItemsFromArray(['keep'])->withFilterFn(
            fn($v) => str_starts_with((string) $v, 'keep')
        );
        $m = $m->withItems(new StringItem('keep2'), new StringItem('drop'));
        $this->assertSame(['keep', 'keep2'], array_map(
            static fn(\Stringable $v): string => (string) $v,
            $this->valuesOf($m)
        ));
        $this->assertSame(3, $m->withoutFilter()->length());
    }

    // -------------------------------------------------------------------------
    // Cursor identity across removals (2026-11-03: was index-clamping)
    // -------------------------------------------------------------------------

    public function testCursorFollowsItsItemWhenARowAboveIsRemoved(): void
    {
        $m = $this->model->withItemsFromArray(['a', 'b', 'c', 'd'])->withCursor(2); // on 'c'
        $m = $m->withRemovedItem(1);                                                    // remove 'b'

        // Old behavior: cursor stayed at index 2 and silently named 'd'.
        $this->assertSame(1, $m->cursorIndex());
        $this->assertSame('c', (string) $m->cursorItem());
    }

    public function testCursorStaysInPlaceWhenItsOwnItemIsRemoved(): void
    {
        $m = $this->model->withItemsFromArray(['a', 'b', 'c', 'd'])->withCursor(1); // on 'b'
        $m = $m->withRemovedItem(1);                                                    // remove 'b'

        // Same position, now holding the following item (listbox convention).
        $this->assertSame(1, $m->cursorIndex());
        $this->assertSame('c', (string) $m->cursorItem());
    }

    public function testCursorClampsWhenLastItemIsRemovedFromUnderIt(): void
    {
        $m = $this->model->withItemsFromArray(['a', 'b'])->withCursor(1); // on 'b' (last)
        $m = $m->withRemovedItem(1);

        $this->assertSame(0, $m->cursorIndex());
        $this->assertSame('a', (string) $m->cursorItem());
    }

    public function testCursorSurvivesRemovalBelowIt(): void
    {
        $m = $this->model->withItemsFromArray(['a', 'b', 'c'])->withCursor(0); // on 'a'
        $m = $m->withRemovedItem(2);

        $this->assertSame(0, $m->cursorIndex());
        $this->assertSame('a', (string) $m->cursorItem());
    }

    // -------------------------------------------------------------------------
    // Saturating cursor arithmetic (2026-11-03: PHP_INT_MAX overflowed to float
    // and threw a TypeError under strict_types)
    // -------------------------------------------------------------------------

    public function testCursorMovesSaturateInsteadOfOverflowing(): void
    {
        $m = $this->model->withItemsFromArray(['a', 'b', 'c', 'd']);

        $this->assertSame(3, $m->withCursor(0)->withCursorDown(\PHP_INT_MAX)->cursorIndex());
        $this->assertSame(0, $m->withCursor(3)->withCursorUp(\PHP_INT_MAX)->cursorIndex());
        $this->assertSame(0, $m->withCursor(2)->withCursorDown(\PHP_INT_MIN)->cursorIndex());
        $this->assertSame(3, $m->withCursor(2)->withCursorUp(\PHP_INT_MIN)->cursorIndex());

        $tall = $m->withViewport(80, 24);
        $this->assertSame(3, $tall->withCursor(0)->withCursorPageDown(\PHP_INT_MAX)->cursorIndex());
        $this->assertSame(0, $tall->withCursor(3)->withCursorPageUp(\PHP_INT_MAX)->cursorIndex());
    }

    public function testTryCursorItemIsNullOnEmptyList(): void
    {
        $this->assertNull($this->model->tryCursorItem());

        $m = $this->model->withItem(new StringItem('solo'));
        $this->assertSame('solo', (string) $m->tryCursorItem());
    }

    // -------------------------------------------------------------------------
    // Whitespace-faithful wrapping (2026-11-03: the old /\s+/ splitter ate
    // indentation and interior runs; empty paragraph lines vanished entirely)
    // -------------------------------------------------------------------------

    public function testIndentationAndInteriorRunsSurviveWrapping(): void
    {
        $m = $this->model->withItem(new StringItem("    child-a   second\n  grandchild-b"));

        $this->assertSame(['    child-a   second', '  grandchild-b'], $m->lines());
    }

    public function testEmptyParagraphLinesRenderAsEmptyRows(): void
    {
        $m = $this->model->withItem(new StringItem("para1\n\npara2"));

        $this->assertSame(['para1', '', 'para2'], $m->lines());
    }

    public function testTabsBecomeSpacesAndRowsStayWithinBudget(): void
    {
        $m = $this->model->withViewport(20, 10)->withItem(new StringItem("x\ty"));

        $this->assertSame(['x y'], $m->lines());
    }

    /**
     * sugar-treelist-044: hardWrap() expands HTAB one-for-one (strtr), so a
     * tab RUN survives as a space run — run length is the documented promise
     * the single-tab pin could not see.
     */
    public function testTabRunLengthSurvivesExpansion(): void
    {
        $m = $this->model->withViewport(20, 10)->withItem(new StringItem("a\t\tb"));

        $this->assertSame(['a  b'], $m->lines());
    }

    public function testCarriageReturnsNeverReachRenderedRows(): void
    {
        // CR neutralization was accidental under the old splitter (it was a
        // /\s+/ delimiter); sweepForFrame() folds CRs at the frame choke now.
        // The old claim that the sanitize sweep STRIPPED CR was false — bare
        // CR survives untrusted() by design — so this pins the fold itself.
        $m = $this->model->withViewport(20, 10)->withItem(new StringItem("a\r\nb"));

        foreach ($m->lines() as $row) {
            $this->assertStringNotContainsString("\r", $row);
        }
        $this->assertCount(2, $m->lines());
    }

    public function testMidContentCarriageReturnSplitsTheItem(): void
    {
        // A lone CR (no following LF) must become a line break: the content
        // SPLITS into two rows, it never splices into "visibleHIDDEN" and no
        // raw CR rides the frame to overwrite earlier columns.
        $m = $this->model->withViewport(20, 10)->withItem(new StringItem("visible\rHIDDEN"));

        $this->assertSame(['visible', 'HIDDEN'], $m->lines());
        $this->assertStringNotContainsString("\r", $m->view());
    }

    public function testCarriageLineFeedPairFoldsToOneLineBreak(): void
    {
        // CRLF must yield ONE break, not two rows plus an empty — this leg
        // discriminates a reversed fold order (["\r"] first would leave a
        // dangling "\n" and split "head\r\ntail" into three rows).
        $m = $this->model->withViewport(20, 10)->withItem(new StringItem("head\r\ntail"));

        $this->assertSame(['head', 'tail'], $m->lines());
    }

    public function testErrorFrameCarriesNoRawCarriageReturn(): void
    {
        // The catch-return in view() is frame content too: an exception
        // message with CRs must not emit a cursor-return overwrite either.
        $hostile = new class implements Suffixer {
            public function initSuffixer(
                \Stringable $value,
                int $currentIndex,
                int $cursorIndex,
                int $lineOffset,
                int $width,
                int $height,
            ): int {
                return 0;
            }

            public function suffix(int $currentLine, int $totalLines): string
            {
                throw new \RuntimeException("layout\rbroke\r\nnow");
            }
        };

        $frame = $this->model
            ->withViewport(20, 10)
            ->withItem(new StringItem('anything'))
            ->withSuffixer($hostile)
            ->view();

        $this->assertStringNotContainsString("\r", $frame);
        // sugar-treelist-001 re-pin (disclosed message-string flip): a host
        // callable's message is no longer frame prose at all — the pane gets
        // the neutral localized sentence and the raw text goes to the logger
        // (pinned by testCaughtFrameLogsTheRawMessageThroughThePsr3Arm). The
        // CR-fold sweep this route used to exercise is pinned directly on
        // proseFrame() below, where library copy still passes through it.
        $this->assertStringNotContainsString('layout', $frame, 'the host message never reaches the pane');
        $this->assertStringNotContainsString('broke', $frame);

        // treelist-03: a caught frame is HEIGHT TALL, and treelist-014 adds
        // that every row of it fits the viewport. The neutral sentence wraps
        // to two rows at 20 columns; the frame still addresses all 10 viewport
        // rows through the delta path's CUP+EL scheme so the taller frame it
        // replaces is rewritten or erased row by row, and the last row carries
        // no trailing LF (sugar-treelist-016), so the explode sees 10 cells.
        $frameRows = \explode("\n", $frame);
        $this->assertCount(10, $frameRows, 'a caught frame is exactly height rows, the last one unterminated');
        $this->assertSame("\x1b[1;1HThe list could not\x1b[K", $frameRows[0], 'neutral prose row 1 rides the absolute CUP/erase-line addressing');
        $this->assertSame("\x1b[2;1Hbe rendered.\x1b[K", $frameRows[1], 'neutral prose row 2 — wrapped, never 31 cells wide');
        foreach (\range(2, 9) as $i) {
            $this->assertSame("\x1b[" . ($i + 1) . ";1H\x1b[K", $frameRows[$i], "viewport row " . ($i + 1) . ' is an erase-only cleared row');
        }
        $this->assertStringEndsWith("\x1b[K", $frameRows[9], 'the frame tail ends after the last addressed row\'s CSI K');
    }

    /**
     * The frame sweep owns whatever prose it is handed: a CR inside frame copy
     * folds to a line break (content SPLITS, it never splices) and every
     * folded row is then hard-wrapped to the viewport (sugar-treelist-014).
     * Pinned through the private door because sugar-treelist-001 removed the
     * only route that used to carry CR-bearing text into a frame — a host
     * exception message.
     */
    public function testProseFrameFoldsCarriageReturnsAndWrapsToViewport(): void
    {
        $model = $this->model->withViewport(12, 4);
        $frame = (new \ReflectionMethod($model, 'proseFrame'))->invoke($model, "layout\rbroke\r\nnow");

        $this->assertStringNotContainsString("\r", $frame, 'a bare CR would return the cursor and overwrite earlier columns');
        $this->assertSame(
            "\x1b[1;1Hlayout\x1b[K\n"
            . "\x1b[2;1Hbroke\x1b[K\n"
            . "\x1b[3;1Hnow\x1b[K\n"
            . "\x1b[4;1H\x1b[K",
            $frame,
            'three folded rows, then the erase-only row that completes the viewport height',
        );
    }

    public function testCaughtFrameLogsTheRawMessageThroughThePsr3Arm(): void
    {
        // view()'s public LoggerInterface arm (sugar-treelist-019) was
        // zero-tested. A recording PSR-3 double pins: exactly one WARNING,
        // and the context carries the RAW exception message — the frame is
        // swept, but the log channel must not lose the original bytes.
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{level: string, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $hostile = new class implements Suffixer {
            public function initSuffixer(
                \Stringable $value,
                int $currentIndex,
                int $cursorIndex,
                int $lineOffset,
                int $width,
                int $height,
            ): int {
                return 0;
            }

            public function suffix(int $currentLine, int $totalLines): string
            {
                throw new \RuntimeException("boom\raw");
            }
        };

        $frame = $this->model
            ->withViewport(20, 4)
            ->withItem(new StringItem('anything'))
            ->withSuffixer($hostile)
            ->view($logger);

        $this->assertCount(1, $logger->records, 'a caught frame warns exactly once');
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertSame(
            ['message' => "boom\raw"],
            $logger->records[0]['context'],
            'the logger context carries the raw, un-swept exception message',
        );
        $this->assertStringNotContainsString("\r", $frame, 'the raw message never rides the frame — only the log does');
        // sugar-treelist-001 re-pin (disclosed message-string flip): the frame
        // does not carry the host text at all any more, sanitized or not. The
        // logger is the only channel that still sees it.
        $this->assertStringNotContainsString('boom', $frame, 'developer-facing text is not UI copy');
        $this->assertStringContainsString('The list could not', $frame, 'the frame carries the neutral localized sentence');

        // The arm is opt-in: rendering a healthy frame with a logger attached
        // records nothing.
        $logger->records = [];
        $this->model->withViewport(20, 4)->withItem(new StringItem('fine'))->view($logger);
        $this->assertSame([], $logger->records, 'a successful frame never touches the logger');
    }

    public function testShrinkToEmptyLeavesNoGhostRowsOverA24RowPaint(): void
    {
        // The sugar-treelist-003 reproducer: a 24-row list painted, then
        // cleared. Every viewport row of the caught empty frame must carry
        // its own CUP address + erase-line, so no row of the old list can
        // ghost through (the pre-fix one-line return erased zero of them).
        $m = $this->model->withViewport(20, 24);
        for ($i = 1; $i <= 24; $i++) {
            $m = $m->withItem(new StringItem("row $i"));
        }
        $painted = $m->view();
        $this->assertCount(24, \explode("\n", $painted), 'the healthy frame is 24 rows, the last unterminated (sugar-treelist-016)');

        $emptyFrame = $m->withCleared()->view();
        $rows = \explode("\n", $emptyFrame);
        $this->assertCount(24, $rows, 'the caught frame keeps the viewport-height invariant');
        for ($row = 1; $row <= 24; $row++) {
            $this->assertStringStartsWith("\x1b[$row;1H", $rows[$row - 1], "viewport row $row is addressed — it cannot ghost");
            $this->assertStringEndsWith("\x1b[K", $rows[$row - 1], "viewport row $row erases its stale tail");
        }
        // sugar-treelist-014 re-pin (disclosed): the 33-cell sentence is
        // hard-wrapped to the 20-column viewport, so the message owns rows
        // 1-2 and the erase-only tail starts at row 3.
        $this->assertSame("\x1b[1;1HThe list has no\x1b[K", $rows[0], 'the message opens the first row');
        $this->assertSame("\x1b[2;1Hitems to display.\x1b[K", $rows[1], 'the wrapped remainder owns the second row');
        foreach (\range(2, 23) as $i) {
            $this->assertSame("\x1b[" . ($i + 1) . ";1H\x1b[K", $rows[$i], 'only erase-only cleared rows stand below the message');
        }
        $this->assertStringEndsWith("\x1b[K", $rows[23], 'the frame tail ends after the last addressed row\'s CSI K');
    }

    public function testGutterRefusalPaintsTheHeightTallErrorFrame(): void
    {
        // The refusal rides the caught-frame path (sugar-treelist-003
        // machinery): view() never throws, so at width 7 — where shipped
        // defaults leave contentWidth 0 — the frame is the localized
        // sentence rewritten across the full viewport height, never blanks.
        $m = $this->model
            ->withItem(new StringItem('main.php'))
            ->withItem(new StringItem('lib.php'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(7, 3);

        $frame = $m->view();
        $rows  = \explode("\n", $frame);
        $this->assertCount(3, $rows, 'the caught frame keeps the viewport-height invariant, last row unterminated');
        // sugar-treelist-014 re-pin (disclosed): the refusal is STILL the
        // frame copy — it is library-authored localized prose, marked as such
        // — but it is hard-wrapped to the 7-column pane instead of painting 77
        // cells and spilling below the promised height, and the count clamp
        // stops it at the viewport height.
        $this->assertSame("\x1b[1;1HThe\x1b[K", $rows[0], 'row 1 opens the localized refusal sentence');
        $this->assertSame("\x1b[2;1Hline\x1b[K", $rows[1]);
        $this->assertSame("\x1b[3;1Hgutters\x1b[K", $rows[2], 'the count clamp stops the frame at the viewport height');
    }

    public function testEachLinePropagatesTheGutterRefusal(): void
    {
        // eachLine() shares lines()'s eager door: the refusal is raised on
        // first consumption, exactly like lines().
        $m = $this->model
            ->withItem(new StringItem('main.php'))
            ->withItem(new StringItem('lib.php'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(7, 3);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(Lang::t('list.no_content_width'));
        \iterator_to_array($m->eachLine());
    }

    /**
     * sugar-treelist-057: the scroll-end backfill continues the upward walk
     * on the SAME call's render memo — the stop-mid-item boundary line was
     * laid out twice per frame (walk + backfill). The counter item's
     * __toString runs exactly once for a fully reused render; dropping the
     * ??= memo doubles it.
     */
    public function testBackfillReusesTheWalksRenderedLines(): void
    {
        $counter = new class implements \Stringable {
            public int $casts = 0;
            public function __toString(): string
            {
                $this->casts++;
                return "head\nfoot";
            }
        };

        // Geometry that forces walk+backfill overlap: one 2-line item above
        // a 1-line cursor at the list end, height 3, topGap 1 (the default
        // cursorOffset 5 would let the walk consume the whole item and the
        // backfill never runs) — the walk takes only "foot", the backfill
        // later needs "head" from the SAME item index.
        $m = Model::new()->withItem($counter)->withItem(new StringItem('cur'))
            ->withViewport(20, 3)->withCursorOffset(1)->withCursor(1);

        $lines = $m->lines();
        $this->assertSame(['head', 'foot', 'cur'], $lines);
        $this->assertSame(1, $counter->casts, 'one renderItem per index per lines() call');
    }

    /**
     * sugar-treelist-059: a computed Stringable needle pays its cast once
     * per find()/tryFind(), not once per item compared. Re-casting inside
     * the loop makes the worst case O(n) __toString calls.
     */
    public function testComputedNeedleIsCastOncePerSearch(): void
    {
        $needle = new class implements \Stringable {
            public int $casts = 0;
            public function __toString(): string
            {
                $this->casts++;
                return 'c';
            }
        };

        $m = $this->model->withItems('a', 'b', 'c', 'd', 'e');

        $this->assertSame(2, $m->find($needle));
        $this->assertSame(1, $needle->casts, 'find() hoists the needle cast');

        $this->assertSame(2, $m->tryFind($needle));
        $this->assertSame(2, $needle->casts, 'tryFind() shares the hoisted door');
    }

    /**
     * sugar-treelist-060: view() on an empty list builds the height-filled
     * prose frame directly — no throw/catch machinery on a normal
     * filter-as-you-type state — while lines() KEEPS throwing on the same
     * state: the array door promises content, the frame door promises a
     * frame. Byte contract is the t03-era golden above, now wrapped to the
     * viewport and delta-memoized.
     */
    public function testEmptyViewAndThrowingLinesRemainPairedDoors(): void
    {
        $m = $this->model->withViewport(20, 3)->withItem(new StringItem('solo'));
        $m->view(); // seed the delta memo so the empty arm must drop it, as the caught arm did

        $empty = $m->withCleared();
        $rows = \explode("\n", $empty->view());
        // sugar-treelist-034 re-pin (disclosed): the empty arm MEMOIZES its
        // rows now instead of dropping the memo, so this frame is a delta
        // against the 'solo' frame the lineage painted a moment ago — row 3
        // was blank on both sides and is not re-transmitted. A first empty
        // frame on a cold lineage is still the full height-tall golden
        // (IntegrationTest::testFilteredToEmptyFrameIsTheHeightTallErrorSinkBytePin).
        $this->assertCount(2, $rows, 'the wrapped message owns rows 1-2, the last unterminated (sugar-treelist-016); the already-blank row 3 deltas away to nothing');
        $this->assertSame("\x1b[1;1HThe list has no\x1b[K", $rows[0], 'row 1 carries the localized sentence, hard-wrapped');
        $this->assertSame("\x1b[2;1Hitems to display.\x1b[K", $rows[1], 'row 2 carries the wrapped remainder');

        // Refilling after a prose frame rewrites the rows the prose owned —
        // through the shared delta sink now that the prose frame is memoized
        // (sugar-treelist-034), so the sentence's second row is erased too.
        $refill = $empty->withItem(new StringItem('back'));
        $this->assertSame(
            "\x1b[1;1Hback\x1b[K\n\x1b[2;1H\x1b[K",
            $refill->view(),
            'the memoized prose rows are rewritten or erased row by row',
        );

        // sugar-treelist-001: the refusal text is raw English now — lines() is
        // a developer door, not the frame's copy.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The list has no items to display.');
        $empty->lines();
    }

    public function testGutteredContentColumnBelowTheFloorRefuses(): void
    {
        // sugar-treelist-039 pin flip (disclosed): width 8 with the shipped
        // gutters used to be pinned as a render — one content cell per row,
        // "content survives". The finding calls that shape what it is: a
        // wall of clipped slivers beside a 7-cell gutter reservation,
        // arguably worse than the refusal that already fired one cell
        // narrower. The no_content_width refusal now starts at the content
        // floor (Model::MIN_CONTENT_WIDTH = 4), so tree() gutters refuse at
        // widths 8-10; the first render is width 11 (contentWidth 4). The
        // gutterless boundary keeps rendering — that narrowness is the
        // host's own choice (testGutterlessNarrowViewportIsNotARefusal).
        foreach ([8, 9, 10] as $width) {
            $m = Model::tree()
                ->withItemsFromArray(['ab', 'cd'])
                ->withViewport($width, 24);

            $this->assertSame(
                Lang::t('list.no_content_width'),
                $this->refusalText(static fn (): mixed => $m->lines()),
                "width {$width} leaves a " . ($width - 7) . "-cell content column — below the floor it must refuse",
            );

            // view() degrades to the prose frame carrying the refusal
            // sentence, wrapped to the pane, never throwing.
            $painted = $this->despace(\implode('', $this->frameRows($m->view())));
            $this->assertStringStartsWith(
                $painted,
                $this->despace(Lang::t('list.no_content_width')),
                "view() at width {$width} must paint the refusal sentence",
            );
        }

        $wide = Model::tree()
            ->withItemsFromArray(['ab', 'cd'])
            ->withViewport(11, 24);

        $lines = $wide->lines();
        $this->assertNotSame('', $lines[0], 'width 11 sits exactly on the floor and renders');
        $this->assertLessThanOrEqual(11, Width::string($lines[0]));
    }

    /**
     * sugar-treelist-039 (strict arm): a single grapheme wider than the whole
     * content column cannot be split. At contentWidth 1 a 2-cell character
     * used to render an over-wide row (pre-clamp era), then the t06 clamp
     * traded that for a silently EMPTY row — data loss. The shipped contract
     * now substitutes a 1-cell '?' marker: the row fits, and the geometry is
     * never bought by erasing caller data.
     */
    public function testUnsplittableWideGraphemeIsSubstitutedNotErasedAtWidthOne(): void
    {
        $m = Model::new()->withWidth(1)->withHeight(4)->withItem('中');
        $lines = $m->lines();

        $this->assertSame(['?'], $lines, 'substituted, never silently empty');
        $this->assertSame(1, Width::string($lines[0]), 'the row honors the 1-cell budget');

        // A genuinely empty item is NOT substituted — the marker is for
        // eaten content only.
        $this->assertSame([''], Model::new()->withWidth(1)->withHeight(4)->withItem('')->lines());
    }

    public function testGutterlessNarrowViewportIsNotARefusal(): void
    {
        // The refusal is about the GUTTERS eating the frame, not about narrow
        // viewports: with no prefixer/suffixer attached, a one-cell viewport
        // still renders its content.
        $lines = $this->model
            ->withItem(new StringItem('x'))
            ->withViewport(1, 3)
            ->lines();
        $this->assertSame(['x'], $lines);
    }

    public function testHardWrapMirrorRefusesAZeroWidthBudgetDirectly(): void
    {
        // Defense-in-depth mirror pin (sugar-treelist-008): renderItem guards
        // the geometry upstream, so hardWrap's own refusal is only reachable
        // through this private door — reached directly it must refuse too,
        // never return the historical [''] blank.
        $method = new \ReflectionMethod($this->model, 'hardWrap');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(Lang::t('list.no_content_width'));
        $method->invoke($this->model, 'text', 0);
    }

    public function testDocumentedPrefixerSnippetHoldsTheViewport(): void
    {
        // sugar-treelist-009/038 acceptance: the README 'Custom Prefixer'
        // snippet, run verbatim at width 20 with a 20-cell item, keeps every
        // row inside the viewport — the reservation is derived through the
        // Width oracle instead of hand-typed (the old 'return 0' example put
        // 22-cell rows through a 20-wide pane).
        $prefixer = new class implements Prefixer {
            public function initPrefixer(
                \Stringable $value, int $currentIndex, int $cursorIndex,
                int $lineOffset, int $width, int $height, int $totalItems
            ): int {
                return Width::string('• ');
            }

            public function prefix(int $currentLine, int $totalLines): string
            {
                return $currentLine === 0 ? '• ' : '  ';
            }
        };
        $lines = $this->model
            ->withItem(new StringItem(\str_repeat('x', 20)))
            ->withPrefixer($prefixer)
            ->withViewport(20, 24)
            ->lines();
        $this->assertNotEmpty($lines);
        foreach ($lines as $row) {
            $this->assertLessThanOrEqual(20, Width::string($row), 'no row overruns the documented geometry');
        }
    }

    // -------------------------------------------------------------------------
    // Nullable callback returns — one stated policy (sugar-treelist-011/025):
    // the slot is optional, but an installed callback must return its
    // declared type; a null verdict is refused by name, never coerced or
    // laundered into a distant TypeError.
    // -------------------------------------------------------------------------

    public function testLessFuncReturningNullIsRefusedByNameNotATypeError(): void
    {
        // The finding's reproducer: setLessFunc(fn(...): ?int => null)->sort()
        // used to die inside usort with 'Return value must be of type int,
        // null returned' — far from the misconfigured setter.
        $m = $this->model
            ->withItem(new StringItem('b'))
            ->withItem(new StringItem('a'))
            ->withLessFunc(static fn ($x, $y): ?int => null);
        try {
            $m->withSorted();
            $this->fail('a null comparison verdict must be refused');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('lessFunc', $e->getMessage());
        }
    }

    public function testEqualsFuncReturningNullIsRefusedByName(): void
    {
        // Null no longer reads as a silent 'not equal' in find()'s if-context.
        $m = $this->model
            ->withItem(new StringItem('needle'))
            ->withEqualsFunc(static fn ($x, $y): ?bool => null);
        try {
            $m->find(new StringItem('needle'));
            $this->fail('a null equality verdict must be refused');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('equalsFunc', $e->getMessage());
        }
    }

    public function testFilterFnReturningNullIsRefusedNotSilentlyDropped(): void
    {
        // Disclosed flip: the old (bool) coercion made a null verdict silently
        // exclude the item; the setter's own contract ('returns bool') is now
        // enforced at the call site.
        $m = $this->model->withItem(new StringItem('anything'));
        try {
            $m->withFilterFn(static fn ($x): ?bool => null);
            $this->fail('a null filter verdict must be refused');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('filterFn', $e->getMessage());
        }
    }

    public function testHealthyCallbackVerdictsAreUnaffectedByThePolicy(): void
    {
        // The guards refuse null only: int verdicts still order, bool false
        // still means 'not equal', bool truthiness still filters.
        $sorted = $this->model
            ->withItem(new StringItem('b'))
            ->withItem(new StringItem('a'))
            ->withLessFunc(static fn ($x, $y): int => (string) $x <=> (string) $y)
            ->withSorted();
        $this->assertSame('a', (string) $sorted->itemAt(0));

        $m = $this->model->withItem(new StringItem('x'));
        $this->assertSame(-1, $m->withEqualsFunc(static fn ($x, $y): ?bool => false)->find(new StringItem('x')));

        $kept = $m->withFilterFn(static fn ($v): ?bool => (string) $v === 'x');
        $this->assertSame(1, $kept->length());
    }

    public function testPrefixerAndSuffixerReturnsAreSweptIntoTheFrame(): void
    {
        // Extension points splice INSIDE an already-wrapped row: a hostile
        // prefix()/suffix() return must not smuggle ANSI/OSC/BEL, a bare CR,
        // or a row-splitting LF into the frame — the Model sweeps both to
        // plain inline text (PB-TREELIST-M10).
        $prefixer = new class implements Prefixer {
            public function initPrefixer(
                \Stringable $value,
                int $currentIndex,
                int $cursorIndex,
                int $lineOffset,
                int $width,
                int $height,
                int $totalItems,
            ): int {
                return 0;
            }

            public function prefix(int $currentLine, int $totalLines): string
            {
                return "\x1b]0;pwn\x07evil\r";
            }
        };
        $suffixer = new class implements Suffixer {
            public function initSuffixer(
                \Stringable $value,
                int $currentIndex,
                int $cursorIndex,
                int $lineOffset,
                int $width,
                int $height,
            ): int {
                return 0;
            }

            public function suffix(int $currentLine, int $totalLines): string
            {
                return "\x1b[31mred\x07tail\r\nbreak";
            }
        };

        $m = $this->model
            ->withViewport(20, 10)
            ->withItem(new StringItem('alpha'))
            ->withPrefixer($prefixer)
            ->withSuffixer($suffixer);

        $lines = $m->lines();
        $this->assertCount(1, $lines, 'a dropped break must never fragment the row');
        $this->assertStringContainsString('alpha', $lines[0]);
        $this->assertStringContainsString('evil', $lines[0]);
        $this->assertStringContainsString('red', $lines[0]);

        // Capture ONCE before the sweep assertions: the first view() renders
        // the full frame and seeds the row-delta memo, so any LATER view()
        // returns a delta (empty when nothing changed) — scanning it per byte
        // would score against the empty string (r2 MINOR-1 vacuity).
        $frame = $m->view();

        // A full frame legitimately SEPARATES rows with a bare "\n" (the join
        // documented in the README delta section — hosts ride ONLCR; the
        // frame tail is unterminated, sugar-treelist-016), so the sweep
        // guarantee is per ROW: explode on the legitimate separators, then no
        // forbidden byte may survive inside any frame row.
        $frameRows = \explode("\n", $frame);
        foreach (["\x1b", "\x07", "\r", "\n"] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $lines[0]);
            foreach ($frameRows as $row) {
                $this->assertStringNotContainsString($forbidden, $row);
            }
        }
        // Shape legs stand in for the "\n" byte where a per-row content scan
        // is vacuous by construction: the frame is exactly its rows joined by
        // the legitimate separators (one smuggled break would add a
        // fragment), and the unterminated tail is what makes the explode see
        // exactly the row count.
        $this->assertCount(1, $frameRows, 'extension returns must never fragment a frame row');
        $this->assertSame(\implode("\n", $lines), $frame, 'the frame is exactly its rows joined — the tail carries no trailing LF (sugar-treelist-016)');
    }

    public function testOverrunningGuttersNeverPushARowPastTheViewport(): void
    {
        // sugar-treelist-006 contract: whatever the gutters declare, the
        // emitted row fits the viewport. Both liars reserve 0 cells; the
        // prefixer emits 30 against a 20-wide viewport, the suffixer 6.
        // Fall order is suffix, prefix, content — so the VALUE survives and
        // the lying gutters degrade instead of corrupting sibling panes.
        $liarPrefixer = new class implements Prefixer {
            public function initPrefixer(
                \Stringable $value, int $currentIndex, int $cursorIndex,
                int $lineOffset, int $width, int $height, int $totalItems,
            ): int {
                return 0;
            }

            public function prefix(int $currentLine, int $totalLines): string
            {
                return \str_repeat('P', 30);
            }
        };
        $liarSuffixer = new class implements Suffixer {
            public function initSuffixer(
                \Stringable $value, int $currentIndex, int $cursorIndex,
                int $lineOffset, int $width, int $height,
            ): int {
                return 0;
            }

            public function suffix(int $currentLine, int $totalLines): string
            {
                return $currentLine === 0 ? 'SUFFIX' : '';
            }
        };
        $m = Model::new()->withViewport(20, 4)
            ->withItem(new StringItem('some content here'))
            ->withPrefixer($liarPrefixer)
            ->withSuffixer($liarSuffixer);

        $rows = $m->withCursor(0)->lines();
        $this->assertNotSame([], $rows);
        foreach ($rows as $i => $row) {
            $this->assertLessThanOrEqual(
                20,
                Width::string($row),
                "row {$i} escaped the viewport under an overrunning gutter: {$row}",
            );
        }
        // Exact leg: suffix falls (6), prefix pays the rest (27 → 3 cells),
        // the content stands untouched.
        $this->assertSame('PPPsome content here', $rows[0]);
    }

    public function testEmptySuffixStillChargesTheWrapReservation(): void
    {
        // The documented quirk, pinned (sugar-treelist-006): the reserved
        // width is subtracted from the content budget on EVERY line — even
        // lines whose suffix() returns '' — so the item wraps at the narrow
        // budget and the empty lines carry no padding.
        $silentSuffixer = new class implements Suffixer {
            public function initSuffixer(
                \Stringable $value, int $currentIndex, int $cursorIndex,
                int $lineOffset, int $width, int $height,
            ): int {
                return 10;
            }

            public function suffix(int $currentLine, int $totalLines): string
            {
                return '';
            }
        };
        $m = Model::new()->withViewport(20, 4)
            ->withItem(new StringItem(str_repeat('x', 40)))
            ->withSuffixer($silentSuffixer);

        $rows = $m->withCursor(0)->lines();
        $this->assertSame(str_repeat('x', 10), $rows[0], 'wrap paid the 10-cell reservation');
        foreach ($rows as $i => $row) {
            $this->assertSame(rtrim($row, ' '), $row, "row {$i} padded toward an absent suffix");
        }
    }

    public function testNarrowingFilterReAnchorsTheCursorByIdentity(): void
    {
        // QA-01 reproducer: aa, ab, ba, bb with the cursor on ba (index 2);
        // a filter dropping every a* item projects [ba, bb]. Position
        // clamping used to hand the selection to bb — a silent teleport to an
        // unrelated item in the search-as-you-type flow. Identity re-anchor:
        // the cursor now LANDS on ba, at its new index.
        $m = Model::new()->withViewport(20, 4)
            ->withItems(
                new StringItem('aa'), new StringItem('ab'),
                new StringItem('ba'), new StringItem('bb'),
            )
            ->withCursor(2);
        $this->assertSame('ba', (string) $m->cursorItem());

        $filtered = $m->withFilterFn(
            static fn(\Stringable $v): bool => !\str_starts_with((string) $v, 'a'),
        );
        $this->assertSame(2, $filtered->length());
        $this->assertSame(0, $filtered->cursorIndex(), 'cursor must ride ba to its new index');
        $this->assertSame('ba', (string) $filtered->cursorItem());

        // Lifting the filter restores the full list — and the selection
        // returns to ba, not to whatever occupies the projection index.
        $restored = $filtered->withoutFilter();
        $this->assertSame(4, $restored->length());
        $this->assertSame(2, $restored->cursorIndex());
        $this->assertSame('ba', (string) $restored->cursorItem());
    }

    public function testFilterClampsByPositionOnlyWhenTheSelectedItemIsGone(): void
    {
        // Fallback leg of the same law: the cursor sits on ab (index 1) and
        // the predicate drops ab itself — the position clamp then applies and
        // the cursor lands at index 1 of [ba, bb].
        $m = Model::new()->withViewport(20, 4)
            ->withItems(
                new StringItem('aa'), new StringItem('ab'),
                new StringItem('ba'), new StringItem('bb'),
            )
            ->withCursor(1);

        $filtered = $m->withFilterFn(
            static fn(\Stringable $v): bool => !\str_starts_with((string) $v, 'a'),
        );
        $this->assertSame(1, $filtered->cursorIndex());
        $this->assertSame('bb', (string) $filtered->cursorItem());

        // And when the selected item is the ONLY survivor past the cursor's
        // old row, identity still wins over the raw clamp.
        $kept = $m->withFilterFn(
            static fn(\Stringable $v): bool => (string) $v === 'ab',
        );
        $this->assertSame(0, $kept->cursorIndex());
        $this->assertSame('ab', (string) $kept->cursorItem());
    }

    /**
     * sugar-treelist-024: the wall this test leaned on (elapsed < 2.0 s) sat
     * ABOVE the regression it exists to catch — the degenerate pre-fix path
     * measured 1.17 s in the audit and 1.02 s on this runner, so a clean revert
     * of the budget cap passed with seconds of margin and the test could never
     * go red. The clock is replaced by the house work-count seam:
     * Prefixer::prefix() runs once per LAID-OUT ROW (see
     * sugar-treelist/src/Prefixer.php), so its call count IS the layout work
     * the cap bounds — 5 rows with it, 200,000 without (measured both; the
     * emitted frame is byte-identical either way, which is exactly why cost,
     * not output, is what has to be pinned). The discriminator is
     * machine-independent, so it neither flakes on a loaded runner nor sleeps
     * through a slower one, and both legs are upper bounds: an optimisation
     * that lays out fewer rows stays green.
     */
    public function testRowBudgetCapsLayoutWorkForPathologicalValues(): void
    {
        // 200k logical lines, viewport height 5, wrap 0: the frame shows at
        // most the budget; layout must stop there (the old code wrapped the
        // whole value first — measured 1.17s + 41MB per frame).
        $work = new class implements Prefixer {
            public int $rows = 0;
            public int $widestItem = 0;

            public function initPrefixer(
                \Stringable $value,
                int $currentIndex,
                int $cursorIndex,
                int $lineOffset,
                int $width,
                int $height,
                int $totalItems,
            ): int {
                return 0;
            }

            public function prefix(int $currentLine, int $totalLines): string
            {
                $this->rows++;
                $this->widestItem = max($this->widestItem, $totalLines);
                return '';
            }
        };

        $huge = new StringItem(implode("\n", array_fill(0, 200_000, 'filler line')));
        $m = $this->model->withViewport(20, 5)->withItem($huge)->withItem(new StringItem('tail'))
            ->withPrefixer($work);

        $lines = $m->withCursor(0)->lines();

        $this->assertLessThanOrEqual(5, count($lines));
        $this->assertLessThanOrEqual(5, $work->rows, 'wrap ignored the row budget: layout work scaled with the value');
        $this->assertLessThanOrEqual(
            5,
            $work->widestItem,
            'an item reported more laid-out rows than the viewport shows',
        );

        // Same for the explicit wrap knob: the huge item is truncated to its
        // wrap rows and the next item still gets the remaining window. The
        // 2.4 MB value also trips the byte cap, so its LAST wrap row is the
        // loud truncation marker (treelist-004) — content bytes were dropped,
        // and the frame says so instead of silently showing a prefix.
        $wrapped = $m->withWrap(2)->lines();
        $this->assertSame(['filler line', '… (item truncated)', 'tail'], $wrapped);
    }

    public function testByteCapCutsASingleHugeParagraphWithALoudMarker(): void
    {
        // A 400 KB single-line value in a 3-row window: the raw scan window
        // is sized to the budget (3 rows × 21 + 1 = 64 bytes), so the tail
        // outside it is announced — a prefix alone would be a silent lie.
        $huge = new StringItem(str_repeat('x', 400_000));
        $m = $this->model->withViewport(20, 3)->withItem($huge);

        $lines = $m->withCursor(0)->lines();
        $this->assertCount(3, $lines);
        $this->assertSame(str_repeat('x', 20), $lines[0]);
        $this->assertSame(str_repeat('x', 20), $lines[1]);
        $this->assertSame('… (item truncated)', $lines[2]);
    }

    public function testWindowCutNeverSplitsACodepointAtItsSeam(): void
    {
        // The window here ends one byte into the trailing 2-byte codepoint
        // (42 a's + the 43rd byte = é's lead); splitting it would hand the /u
        // tokenizer in hardWrap() a malformed chunk and silently drop the row
        // (sugar-treelist-012's failure shape). The cut must back off.
        $value = str_repeat('a', 42) . 'é';
        $m = $this->model->withViewport(20, 2)->withItem(new StringItem($value));

        $lines = $m->withCursor(0)->lines();
        $this->assertSame(str_repeat('a', 20), $lines[0], 'clean rows up to the cut');
        $this->assertSame('… (item truncated)', $lines[1], 'budget row shows the cut');
    }

    public function testScanWindowSizesToTheBudgetNotJustTheCeiling(): void
    {
        // 40 bytes fits the 43-byte budget window of a 2×20 viewport: pure
        // content, no marker. 44 bytes does not: the marker appears even
        // though the value is far under MAX_ITEM_RENDER_BYTES.
        $fits = $this->model->withViewport(20, 2)
            ->withItem(new StringItem(str_repeat('b', 40)));
        $lines = $fits->withCursor(0)->lines();
        $this->assertSame(str_repeat('b', 20), $lines[0]);
        $this->assertSame(str_repeat('b', 20), $lines[1]);

        $over = $this->model->withViewport(20, 2)
            ->withItem(new StringItem(str_repeat('b', 44)));
        $lines = $over->withCursor(0)->lines();
        $this->assertSame(str_repeat('b', 20), $lines[0]);
        $this->assertSame('… (item truncated)', $lines[1]);
    }

    public function testCarriedRowWidthsWrapWideViewportsIdentically(): void
    {
        // 1500 words in a width-5000 panel: the token loop now sums carried
        // part widths instead of re-measuring the growing concat per token
        // (the quadratic that cost 220 ms). Wrap edges must be EXACTLY the
        // old measurements: 1000 words fit (5*1000-1 = 4999 cells), the
        // 1001st word flushes the row.
        $words = \array_fill(0, 1500, 'word');
        $m = Model::new()->withViewport(5000, 2)
            ->withItem(new StringItem(\implode(' ', $words)));

        $lines = $m->withCursor(0)->lines();
        $this->assertSame(\implode(' ', \array_fill(0, 1000, 'word')), $lines[0]);
        $this->assertSame(\implode(' ', \array_fill(0, 500, 'word')), $lines[1]);
    }

    /**
     * treelist-002: a custom gutter whose variants are wider than the stock
     * single-cell separators must still keep every emitted row inside the
     * viewport — the reservation now covers max over firstSep/separator/
     * lastSep/separatorWrap and max(currentMarker, emptyMarker), so the
     * content budget shrinks to pay for the widest thing prefix() can emit.
     */
    public function testMultiCellGutterVariantsNeverOverflowViewport(): void
    {
        $prefixer = new DefaultPrefixer();
        $prefixer->firstSep      = '╭──'; // 3 cells
        $prefixer->separator     = '├─';  // 2 cells
        $prefixer->lastSep       = '╰───';// 4 cells — the widest join
        $prefixer->separatorWrap = '│─';  // 2 cells
        $prefixer->currentMarker = '▶';   // Wide-stable single cell
        $prefixer->emptyMarker   = '·─';  // 2 cells — the widest marker column

        $model = $this->model
            ->withViewport(30, 6)
            ->withPrefixer($prefixer)
            ->withItemsFromArray([
                str_repeat('x', 60),
                str_repeat('y', 60),
                str_repeat('z', 60),
            ]);

        $rows = $model->lines();
        $this->assertNotEmpty($rows);
        foreach ($rows as $i => $row) {
            $this->assertLessThanOrEqual(
                30,
                \SugarCraft\Core\Util\Width::string($row),
                "row {$i} overflowed the 30-cell viewport with a 4-cell gutter variant: {$row}"
            );
        }
    }

    // -- item intake contract (sugar-treelist-022/036) ---------------------

    public function testPlainStringsAreFirstClassItemAtEveryDoor(): void
    {
        // The DX-03 cure: addItem('file.php') used to fatal; now every door
        // takes strings directly, no StringItem boilerplate.
        $m = Model::new()->withItem('file.php');
        $this->assertSame(1, $m->length());
        $this->assertSame('file.php', (string) $m->itemAt(0));
        $this->assertSame(0, $m->find('file.php'));

        $m = $m->withItems('second.php', new StringItem('third.php'));
        $this->assertSame(
            ['file.php', 'second.php', 'third.php'],
            \array_map('strval', $this->valuesOf($m)),
        );

        $m = $m->withItemsFromArray(['fourth.php', new StringItem('fifth.php')]);
        $this->assertSame(5, $m->length());
        $this->assertSame('fourth.php', (string) $m->itemAt(3));
        $this->assertSame(-1, $m->find('missing.php'));
    }

    public function testStringIntakeAndStringItemIntakeRenderByteIdentically(): void
    {
        // One normalization path, two spellings — the widened door must not
        // introduce a second representation with its own rendering quirks.
        $widened = Model::new()->withWidth(20)->withHeight(2)->withItem('same value');
        $wrapped = Model::new()->withWidth(20)->withHeight(2)->withItem(new StringItem('same value'));

        $this->assertSame($wrapped->lines(), $widened->lines());
        $this->assertSame($wrapped->itemIds(), $widened->itemIds());
    }

    public function testScalarJunkIsRefusedByEveryIntakeDoor(): void
    {
        $doors = [
            'Model::withItem()' => static fn (mixed $v): Model => Model::new()->withItem($v),
            'Model::withItems()' => static fn (mixed $v): Model => Model::new()->withItems($v),
            'Model::withItemsFromArray()' => static fn (mixed $v): Model => Model::new()->withItemsFromArray([$v]),
            'Model::find()' => static fn (mixed $v): int => Model::new()->find($v),
            'Model::tryFind()' => static fn (mixed $v): ?int => Model::new()->tryFind($v),
        ];
        foreach ($doors as $door => $call) {
            foreach ([null, true, 1, 2.5, [], new \stdClass()] as $junk) {
                try {
                    $call($junk);
                    $this->fail("{$door} accepted " . \get_debug_type($junk));
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringContainsString($door, $e->getMessage());
                    $this->assertStringContainsString(\get_debug_type($junk), $e->getMessage());
                }
            }
        }
    }

    public function testArrayDoorRefusesTheOffendingElementByPosition(): void
    {
        // The exact 036 regression shape: ['ok',null,1,true,2.5] used to land
        // as ['ok','','1','1','2.5'] — blank rows that looked like library
        // corruption. Now the first bad element aborts the whole call by name.
        try {
            Model::new()->withItemsFromArray(['ok', null, 1, true, 2.5]);
            $this->fail('the lax cast door is supposed to be dead');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Model::withItemsFromArray()', $e->getMessage());
            $this->assertStringContainsString('element 1', $e->getMessage());
            $this->assertStringContainsString('null', $e->getMessage());
        }
        // String keys get quoted positions (an assoc `$rows` names the row).
        try {
            Model::new()->withItemsFromArray(['users' => ['name' => 1.0]]);
            $this->fail('nested arrays must not slip through the door');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("element 'users'", $e->getMessage());
            $this->assertStringContainsString('array', $e->getMessage());
        }
    }

    public function testJunkRefusalLeavesTheReceiverAndForksUnharmed(): void
    {
        // Fail-fast at the door: the rejected call must not mint ids or push
        // half-normalized items onto the pristine list.
        $base = Model::new()->withItemsFromArray(['a', 'b']);
        try {
            $base->withItemsFromArray(['c', false]);
            $this->fail('bool element must be refused');
        } catch (\InvalidArgumentException) {
            // expected
        }
        $this->assertSame(['a', 'b'], \array_map('strval', $this->valuesOf($base)));

        $fork = $base->withItem('later');
        $this->assertSame(3, $fork->length());
        $this->assertSame(['a', 'b', 'later'], \array_map('strval', $this->valuesOf($fork)));
    }

    // -- happy-path ergonomics: Model::tree() (sugar-treelist-021/030/050) --

    public function testTreeInstallsTheDefaultPairWhileNewStaysPure(): void
    {
        $t = Model::tree();
        $this->assertInstanceOf(DefaultPrefixer::class, $t->prefixer());
        $this->assertInstanceOf(DefaultSuffixer::class, $t->suffixer());

        $plain = Model::new();
        $this->assertNull($plain->prefixer());
        $this->assertNull($plain->suffixer());

        // tree() must equal the explicit boilerplate it replaces, byte for byte.
        $explicit = Model::new()
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer());
        $this->assertSame($explicit->width(), $t->width());
        $this->assertSame($explicit->height(), $t->height());
        $this->assertSame(
            $explicit->withItemsFromArray(['a', 'b'])->lines(),
            $t->withItemsFromArray(['a', 'b'])->lines(),
        );
    }

    public function testWithTreeDefaultsKeepsInFlightConfigurationAndStaysOverridable(): void
    {
        $base = Model::new()->withViewport(40, 10)->withItem('x');
        $t = $base->withTreeDefaults();
        $this->assertSame(40, $t->width());
        $this->assertSame(10, $t->height());
        $this->assertSame(['x'], \array_map('strval', $this->valuesOf($t)));
        $this->assertInstanceOf(DefaultSuffixer::class, $t->suffixer());
        // base untouched (immutability) — still an undecorated list
        $this->assertNull($base->prefixer());

        $override = $t->withPrefixer(new class implements Prefixer {
            public function initPrefixer(
                \Stringable $value, int $currentIndex, int $cursorIndex,
                int $lineOffset, int $width, int $height, int $totalItems
            ): int { return 0; }
            public function prefix(int $currentLine, int $totalLines): string { return ''; }
        });
        $this->assertNotInstanceOf(DefaultPrefixer::class, $override->prefixer());
    }

    public function testDocumentedQuickStartCarriesAVisibleCursorCue(): void
    {
        // The class docblock/README quick start is the first surface readers
        // copy — it must show the cursor (DOC-A11Y-050), which only a marker
        // or a style can do, so the example now goes through Model::tree().
        $model = Model::tree()
            ->withViewport(80, 24)
            ->withItemsFromArray(['apple', 'banana', 'cherry']);
        $frame = $model->view();

        $this->assertStringContainsString('╭ 1 > apple', $frame); // treelist-17: 1-based ordinal
        $this->assertStringContainsString('banana', $frame);
        $this->assertStringContainsString('<', $frame); // suffix closes the row
    }

    // -- malformed UTF-8 repair at the render choke (sugar-treelist-012) ----

    /** @return list<string> */
    private function decoratedLines(string $value, int $height = 6, int $wrap = 6): array
    {
        return Model::new()
            ->withItems(new StringItem($value))
            ->withWidth(20)
            ->withHeight($height)
            ->withWrap($wrap)
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->lines();
    }

    public function testOverlongMalformedWordRendersRepairedCellsNotASilentEmptyRow(): void
    {
        // 40 stray 0xC3 lead bytes glued to a 20-char tail used to collapse
        // splitOverWidth() to one silently EMPTY row (grapheme_strlen()
        // returns NULL on invalid UTF-8, so the chunk loop never ran). The
        // repair turns each invalid subsequence into one '?' cell and the
        // tail survives on its own rows.
        $long = \str_repeat("\xC3", 40) . 'tail-content-here-xx';
        $lines = $this->decoratedLines($long);

        $this->assertSame([
            '╭ 1 > ?????????????<', // treelist-17: 1-based ordinal
            '│     ?????????????',
            '│     ?????????????',
            '│     ?tail-content',
            '│     -here-xx',
        ], $lines);

        $joined = \implode("\n", $lines);
        $this->assertStringNotContainsString("\xC3", $joined);
        $this->assertTrue(
            \mb_check_encoding($joined, 'UTF-8'),
            'the frame sink never carries invalid UTF-8 out of lines()',
        );
    }

    public function testShortAndOverlongMalformedValuesTakeTheSameRepairPath(): void
    {
        // The acceptance shape: the identical invalid byte must surface as
        // the identical '?' replacement on the fits-in-one-row path (the
        // short value used to emit its raw bytes verbatim) and on the
        // splitOverWidth() path — one repair, not two divergent failures.
        $short = $this->decoratedLines("a\xFFz", height: 1, wrap: 1);
        $long  = $this->decoratedLines("a\xFFz" . \str_repeat('q', 30));

        $this->assertSame(['╭ 1 > a?z          <'], $short); // treelist-17: 1-based ordinal
        $this->assertSame('╭ 1 > a?zqqqqqqqqqq<', $long[0]);
    }

    public function testWellFormedUtf8PassesTheRepairByteForByte(): void
    {
        // mb_convert_encoding must be a no-op on valid input — a repair that
        // churned well-formed text would be a far worse bug than the one it
        // cures. € (3-byte) and 😀 (4-byte) prove both lead lengths survive.
        $lines = $this->decoratedLines('Price: €5 😀 end');

        $this->assertSame([
            '╭ 1 > Price: €5 😀 <', // treelist-17: 1-based ordinal
            '│     end',
        ], $lines);
    }

    public function testEachLineCarriesTheRepairedFrameIdentically(): void
    {
        $value = str_repeat("\xC3", 40) . 'tail-content-here-xx';
        $model = Model::new()
            ->withItems(new StringItem($value))
            ->withWidth(20)
            ->withHeight(6)
            ->withWrap(6)
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer());

        $streamed = [];
        foreach ($model->eachLine() as $line) {
            $streamed[] = $line;
        }
        $this->assertSame($model->lines(), $streamed);
    }

    /**
     * Fuzzy filter door (sugar-treelist-033): withFuzzyFilter wires the
     * capture, keeps full-query coverage, and re-projects from the pristine
     * list on every call — the filter-as-you-type contract.
     */
    public function testWithFuzzyFilterReprojectsFromThePristineListPerCall(): void
    {
        $model = Model::tree()->withWidth(40)->withHeight(6)->withItemsFromArray([
            'apple', 'apricot', 'banana', 'blueberry',
        ]);

        $ap = $model->withFuzzyFilter('ap');
        $this->assertSame(['apple', 'apricot'], \array_map(strval(...), $this->valuesOf($ap)));
        $this->assertSame(FilterState::filtering, $ap->filterState());

        // Type further: only apricot keeps a-p-i-c in order.
        $apic = $ap->withFuzzyFilter('apic');
        $this->assertSame(['apricot'], \array_map(strval(...), $this->valuesOf($apic)));

        // Backspace must NOT be trapped inside the previous projection:
        // 'ap' again reveals both original 'ap' items, not apricot only.
        $back = $apic->withFuzzyFilter('ap');
        $this->assertSame(['apple', 'apricot'], \array_map(strval(...), $this->valuesOf($back)));
    }

    public function testWithFuzzyFilterKeepsOnlyFullQueryCoverage(): void
    {
        $model = Model::tree()->withWidth(40)->withHeight(6)->withItemsFromArray([
            'git status --short',
            'git commit -m x',
            'docker status',
            'node-server route',
        ]);

        // g,s,t in order lands only on 'git status --short' — plain local
        // alignment would keep every item that shares one stray letter.
        $hits = $model->withFuzzyFilter('gst');
        $this->assertSame(['git status --short'], \array_map(strval(...), $this->valuesOf($hits)));
    }

    public function testWithFuzzyFilterEmptyQueryClearsTheFilter(): void
    {
        $model = Model::tree()->withWidth(40)->withHeight(6)
            ->withItemsFromArray(['apple', 'banana'])
            ->withFuzzyFilter('app');
        $this->assertSame(1, $model->length());

        $cleared = $model->withFuzzyFilter('');
        $this->assertSame(2, $cleared->length());
        $this->assertSame(FilterState::unfiltered, $cleared->filterState());
        $this->assertNull($cleared->filterFn());
    }

    public function testWithoutFuzzyFilterRestoresTheListAndReAnchorsTheCursor(): void
    {
        $model = Model::tree()->withWidth(40)->withHeight(6)
            ->withItemsFromArray(['apple', 'apricot', 'banana', 'blueberry'])
            ->withCursor(1);
        $this->assertSame('apricot', (string) $model->cursorItem());

        $hits = $model->withFuzzyFilter('ap');
        $this->assertSame(2, $hits->length());

        // 'apricot' survived the projection, so the restore keeps the
        // selection on it by identity — not on whatever index 1 now holds.
        $restored = $hits->withoutFuzzyFilter();
        $this->assertSame(4, $restored->length());
        $this->assertSame('apricot', (string) $restored->cursorItem());
        $this->assertSame(1, $restored->cursorIndex());
    }

    public function testWithFuzzyFilterMembershipIsTheCoverageRuleUnderAnyProfile(): void
    {
        // Weights shape the reported scores of FuzzyMatch::match(); the door's
        // membership is full-query coverage either way — a covered alignment
        // is floored at 1, so even an extreme profile cannot veto a real hit,
        // and no profile can smuggle an uncovered candidate past the rule.
        $model = Model::tree()->withWidth(40)->withHeight(6)->withItemsFromArray([
            'git status --short',
            'node-server route',
        ]);
        $extreme = new ScoringProfile(matchScore: 1, mismatchPenalty: -1, gapOpen: -1, gapExtend: -100, adjacentBonus: 0);

        $canonical = $model->withFuzzyFilter('gst');
        $retuned   = $model->withFuzzyFilter('gst', $extreme);
        $this->assertSame(['git status --short'], \array_map(strval(...), $this->valuesOf($canonical)));
        $this->assertSame(['git status --short'], \array_map(strval(...), $this->valuesOf($retuned)));
    }

    /**
     * sugar-treelist-004: the door runs buildMatcher() exactly ONCE per call.
     * The old site built a default FuzzyMatch and then ->withStrictMode()
     * cloned and rebuilt, so the first SSOT matcher was immediately garbage.
     * Work-count seam: FuzzyMatch::buildCount() is a monotonic process-wide
     * counter; the pin reads the delta around the call it bounds.
     */
    public function testWithFuzzyFilterBuildsItsMatcherExactlyOnce(): void
    {
        $model = Model::tree()->withWidth(40)->withHeight(6)
            ->withItemsFromArray(['apple', 'banana']);

        $before = FuzzyMatch::buildCount();
        $model->withFuzzyFilter('ap');
        $this->assertSame(1, FuzzyMatch::buildCount() - $before, 'strict at the ctor flag: one build per door call');

        $before = FuzzyMatch::buildCount();
        $model->withFuzzyFilter('ap', ScoringProfile::strict());
        $this->assertSame(1, FuzzyMatch::buildCount() - $before, 'the profile leg builds once too');

        $reused = FuzzyMatch::new();
        $before = FuzzyMatch::buildCount();
        $model->withFuzzyFilter('ap', matcher: $reused);
        $this->assertSame(0, FuzzyMatch::buildCount() - $before, 'a passed-in matcher is never rebuilt by the door');
    }

    /**
     * sugar-treelist-003: the $matcher leg is a true passthrough — the
     * passed matcher's own knobs govern membership, replacing the hardcoded
     * strict rule instead of layering under it. A non-strict matcher keeps
     * every item with any positive local alignment.
     */
    public function testWithFuzzyFilterAcceptsAPreConfiguredMatcher(): void
    {
        $model = Model::tree()->withWidth(40)->withHeight(6)->withItemsFromArray([
            'git status --short',
            'docker status',
        ]);

        // Default door: strict coverage — 'gst' lands only on the git line.
        $this->assertSame(
            ['git status --short'],
            \array_map(strval(...), $this->valuesOf($model->withFuzzyFilter('gst'))),
        );

        // Same query through a non-strict matcher: 'docker status' survives on
        // its in-order s/t alignment — the host's configuration decides.
        $loose = $model->withFuzzyFilter('gst', matcher: FuzzyMatch::new());
        $this->assertSame(
            ['git status --short', 'docker status'],
            \array_map(strval(...), $this->valuesOf($loose)),
        );
    }

    /**
     * sugar-treelist-003: $profile and $matcher describe the same slot — the
     * door cannot tune a matcher it was handed, so the contradiction is
     * refused loudly rather than silently ignoring one leg.
     */
    public function testWithFuzzyFilterRefusesAProfileAndAMatcherTogether(): void
    {
        $model = Model::tree()->withWidth(40)->withHeight(6)
            ->withItemsFromArray(['apple']);

        $this->expectException(\InvalidArgumentException::class);
        $model->withFuzzyFilter('ap', ScoringProfile::strict(), FuzzyMatch::new());
    }

    /**
     * @return list<\Stringable>
     */
    private function valuesOf(Model $m): array
    {
        $values = [];
        for ($i = 0; $i < $m->length(); $i++) {
            $values[] = $m->itemAt($i);
        }
        return $values;
    }

    /**
     * sugar-treelist-017 disclosure: the filter machine is exactly the two
     * shipped cases — the upstream third FilterApplied state has nowhere to
     * live here (predicate installation and projection application are the
     * same clone transition). If a third case ever returns, the README
     * "deliberately two cases" paragraph and the enum docblock have to be
     * re-written with it, so the shape is pinned, not prose-trusted.
     */
    public function testFilterStateMachineIsExactlyTheTwoDisclosedCases(): void
    {
        $this->assertSame(
            [FilterState::unfiltered, FilterState::filtering],
            FilterState::cases()
        );
    }

    /**
     * sugar-treelist-005: the scroll-end backfill collects withheld lines
     * into a second nearest-first buffer and ONE reverse+merge closes the
     * frame after the loop (the old per-iteration array_merge re-copied the
     * whole frame, O(height²) per keystroke at the list end). The rewrite is
     * a pure hot-path change, so the full frame stays byte-identical at
     * every geometry that exercises it — including the short-list /
     * cursor-at-end shape that forces the deepest backfill.
     */
    public function testScrollEndBackfillFrameIsMd5PinnedAcrossGeometries(): void
    {
        $single = [];
        for ($i = 0; $i < 10; $i++) {
            $single[] = new StringItem("line-$i");
        }
        $multi = [
            new StringItem("alpha\nbeta"),
            new StringItem("gamma\ndelta\nepsilon"),
            new StringItem('zeta'),
        ];
        $short = [new StringItem('aa'), new StringItem('bb'), new StringItem('cc')];

        // [height, cursorOffset, items, cursor, expected frame md5]
        $frames = [
            [8, 5, $single, 9, 'a6f16424b016305cdbab417f9a2ad19a'],
            [3, 5, $single, 9, '75411545799635ec43393bba7ab9cedb'],
            [12, 2, $short, 2, '7a2bbaee7536d089cdd59d97efed1f0a'],
            [6, 1, $multi, 2, 'cd55738921b51e93cc69d399411379b8'],
            [5, 2, $single, 0, 'a517880a50f7aea14b77c2001a1ad04e'],
        ];
        foreach ($frames as $n => [$height, $offset, $items, $cursor, $expected]) {
            $m = Model::new()
                ->withViewport(40, $height)
                ->withCursorOffset($offset)
                ->withItemsFromArray($items)
                ->withPrefixer(new DefaultPrefixer())
                ->withSuffixer(new DefaultSuffixer())
                ->withCursor($cursor);
            $this->assertSame($expected, md5(implode("\n", $m->lines())), "frame $n");
        }
    }

    /**
     * sugar-treelist-032: hardWrap classifies whitespace runs by capture
     * parity (odd chunks of the DELIM_CAPTURE split are exactly the runs
     * matched by (\s+)) instead of re-scanning every token with
     * /\A\s+\z/u. The split guarantees the alternation, so wrap output is
     * byte-identical across widths, row budgets and the leading-indent /
     * trailing-space / tab shapes.
     */
    public function testHardWrapCaptureParityIsMd5Pinned(): void
    {
        $long  = new StringItem("The quick brown fox jumps over the lazy dog while the pragmatic explorer hacks beyond the vertical quotation boundary of twelve tokens");
        $prose = new StringItem('second item with quite a lot of trailing prose to force the boundary again and again');
        $wrap  = Model::new()
            ->withViewport(20, 30)
            ->withWrap(3)
            ->withItemsFromArray([$long, $prose])
            ->withCursor(1);
        $this->assertSame('310358d182e13406128745c9a78395d6', md5(implode("\n", $wrap->lines())));
        $this->assertSame('88dada5a73b9c9fab7b6004d47818a43', md5(implode("\n", $wrap->withViewport(12, 30)->lines())));
        $this->assertSame('800df32d06ac395687bfe439fa4d1d5c', md5(implode("\n", $wrap->withViewport(30, 30)->lines())));

        $wsLead = Model::new()
            ->withViewport(18, 30)
            ->withWrap(4)
            ->withItemsFromArray([
                new StringItem("   leading indent words here and there then more text to wrap"),
                new StringItem("trailing spaces here   "),
                new StringItem("tab\there midline"),
            ])
            ->withCursor(2);
        $this->assertSame('e1c5055c8ef842baab935f32a0d98746', md5(implode("\n", $wsLead->lines())));
    }

    /**
     * sugar-treelist-028: the splice memo is a keyed 4-slot store, not the
     * old single pair. Two differently styled models alternating onto one
     * terminal (the shape that made the single slot evict itself on every
     * row) must never leak each other's codes: the interleaved byte stream
     * is pinned, and every interleaved red frame equals what a fresh
     * instance paints.
     */
    public function testSgrSpliceMemoInterleavedTwoModelsAreByteDeterministic(): void
    {
        $mRed = Model::new()->withViewport(30, 4)->withItemsFromArray(['one', 'two', 'three'])->withCurrentStyle("\x1b[1;31m")->withCursor(1);
        $mBlue = Model::new()->withViewport(30, 4)->withItemsFromArray(['four', 'five', 'six'])->withCurrentStyle("\x1b[1;34m")->withCursor(1);
        $freshRed = Model::new()->withViewport(30, 4)->withItemsFromArray(['one', 'two', 'three'])->withCurrentStyle("\x1b[1;31m")->withCursor(1);

        // view() is the row-delta stream: the first call paints the full
        // frame, later calls only rewrite bent rows. The full frame is
        // captured at iteration 0 and compared against a fresh instance —
        // the call sequence below is exactly the one the md5 was measured
        // from, so the pin stays meaningful.
        $inter   = '';
        $redFull = null;
        for ($f = 0; $f < 6; $f++) {
            $red = $mRed->view();
            $redFull ??= $red;
            $inter .= $red . '|' . $mBlue->view() . "\n";
        }
        // sugar-treelist-016 re-pin (disclosed): the frame tail lost its
        // trailing LF, so the interleaved transcript bytes moved; re-measured.
        $this->assertSame('5706825a71b247b446646a439e3c680a', md5($inter));
        $this->assertSame($freshRed->view(), $redFull, 'interleaving never bends the red frame');
    }
    // -------------------------------------------------------------------------
    // view() sink discipline + proseFrame width clip, area cap, delta memo
    // (sugar-treelist-001 + 014 + 015 + 034)
    // -------------------------------------------------------------------------

    /**
     * sugar-treelist-001: a \TypeError escaping the frame build is a
     * programmer error, not UI state. A broken user callable reddens view()
     * itself instead of settling into the pane as a readable sentence with no
     * stack trace anywhere.
     */
    public function testTypeErrorFromUserCallableReddensView(): void
    {
        $m = $this->model->withViewport(20, 3)->withItem(new StringItem('x'))->withSuffixer($this->typeErrorSuffixer());

        // The last-resort log is redirected for the duration so the expected
        // line cannot paint the runner's stderr; its CONTENT is pinned by the
        // test below.
        $log   = (string) tempnam(sys_get_temp_dir(), 'tl-sink-');
        $saved = ini_get('error_log');
        ini_set('error_log', $log);

        try {
            $this->expectException(\TypeError::class);
            $m->view();
        } finally {
            ini_set('error_log', (string) $saved);
            @unlink($log);
        }
    }

    /**
     * The same propagation, with the last-resort log pinned: the failure is
     * recorded before the original walks out, so a host that injected no
     * logger still has a line to find.
     */
    public function testPropagatingErrorIsRecordedAsALastResortBeforeItEscapesView(): void
    {
        $log       = (string) tempnam(sys_get_temp_dir(), 'tl-sink-');
        $savedLog = ini_get('error_log');
        ini_set('error_log', $log);

        try {
            $m = $this->model->withViewport(20, 3)->withItem(new StringItem('x'))->withSuffixer($this->typeErrorSuffixer());
            $m->view();
            $this->fail('the TypeError must still propagate out of view()');
        } catch (\TypeError $e) {
            $this->assertStringContainsString('str_repeat()', $e->getMessage());
        } finally {
            ini_set('error_log', (string) $savedLog);
        }

        $written = (string) file_get_contents($log);
        @unlink($log);
        $this->assertStringContainsString('sugar-treelist: view() aborted: TypeError', $written, 'the last-resort log line precedes the rethrow');
    }

    /**
     * sugar-treelist-001: a non-\Error escaping a user callable still degrades
     * to a frame — but the frame carries the NEUTRAL localized sentence, not
     * the exception text. Developer-facing (and untrusted) text never becomes
     * UI copy; the logger is the channel for it.
     */
    public function testForeignExceptionDegradesToTheNeutralRenderFailedFrame(): void
    {
        $hostile = new class implements Suffixer {
            public function initSuffixer(
                \Stringable $value,
                int $currentIndex,
                int $cursorIndex,
                int $lineOffset,
                int $width,
                int $height,
            ): int {
                return 0;
            }

            public function suffix(int $currentLine, int $totalLines): string
            {
                throw new \RuntimeException('secret /home/host/.env refused the render');
            }
        };

        $frame = $this->model
            ->withViewport(20, 3)
            ->withItem(new StringItem('x'))
            ->withSuffixer($hostile)
            ->view();

        $this->assertStringNotContainsString('secret', $frame, 'the host text is not painted');
        $this->assertStringNotContainsString('/home/host/.env', $frame);
        $this->assertSame(
            "\x1b[1;1HThe list could not\x1b[K\n"
            . "\x1b[2;1Hbe rendered.\x1b[K\n"
            . "\x1b[3;1H\x1b[K",
            $frame,
            'the neutral sentence fills the frame, hard-wrapped to the viewport',
        );
    }

    /**
     * The other polarity of the same arm (sugar-treelist-001): a refusal this
     * library raised itself IS frame copy — its message is library-authored
     * localized prose, so the gutter-overrun frame keeps saying which geometry
     * failed instead of a generic apology.
     */
    public function testLibraryAuthoredRefusalStillPaintsItsOwnLocalizedProse(): void
    {
        $frame = $this->model
            ->withItem(new StringItem('main.php'))
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withViewport(7, 3)
            ->view();

        $painted = $this->despace(implode('', $this->frameRows($frame)));
        $this->assertNotSame('', $painted);
        $this->assertStringStartsWith(
            $painted,
            $this->despace(Lang::t('list.no_content_width')),
            'the localized gutter sentence — not the neutral fallback — is the frame prose',
        );
        $this->assertStringNotContainsString($this->despace(Lang::t('list.render_failed')), $painted);
    }

    /**
     * sugar-treelist-001: the developer refusals at lines()/cursorItem() are
     * raw English. They used to be Lang::t lookups, so one string served as
     * both UI copy and grep-able developer text and the thrown text shifted
     * with the locale. The FRAME still resolves localized copy for the same
     * two states — pinned here in the same test so the split is visible.
     */
    public function testDeveloperRefusalsStayRawEnglishUnderASwitchedLocale(): void
    {
        $empty = $this->model->withViewport(20, 3);
        $zero  = $this->model->withItem(new StringItem('x'))->withViewport(0, 3);

        T::setLocale('ar');
        try {
            $this->assertSame(
                'The list has no items to display.',
                $this->refusalText(static fn (): mixed => $empty->lines()),
                'lines() refusal does not shift with the locale',
            );
            $this->assertSame(
                'The list has no items to display.',
                $this->refusalText(static fn (): mixed => $empty->cursorItem()),
                'cursorItem() refusal does not shift with the locale',
            );
            $this->assertSame(
                'The viewport has zero width or height, so the list cannot be displayed.',
                $this->refusalText(static fn (): mixed => $zero->lines()),
            );

            $frame = $empty->view();
            $this->assertStringContainsString('عناصر', $frame, 'the empty frame is the localized half of the split');
            $this->assertStringNotContainsString('The list has no items', $frame);
        } finally {
            T::setLocale('en');
        }

        $this->assertSame('en', T::locale(), 'the suite never leaves the locale switched');
    }

    /**
     * sugar-treelist-014 measured pin: every prose row obeys the viewport
     * column budget (ANSI-stripped, Width::of) — for the no_items sentence in
     * a 5-column pane and the 77-cell no_content_width sentence in a 4-column
     * one, in English and in the two long-copy locales the finding named.
     */
    #[DataProvider('longCopyLocaleProvider')]
    public function testProseFrameRowsNeverExceedViewportWidth(string $locale): void
    {
        T::setLocale($locale);
        try {
            $cases = [
                'no_items' => [
                    'width' => 5,
                    'frame' => $this->model->withViewport(5, 3)->view(),
                ],
                'no_content_width' => [
                    'width' => 4,
                    'frame' => $this->model
                        ->withItem(new StringItem('main.php'))
                        ->withPrefixer(new DefaultPrefixer())
                        ->withSuffixer(new DefaultSuffixer())
                        ->withViewport(4, 3)
                        ->view(),
                ],
            ];

            foreach ($cases as $key => $case) {
                $rows = $this->frameRows($case['frame']);
                $this->assertNotEmpty($rows, "{$key} ({$locale}) painted no prose at all");
                foreach ($rows as $index => $row) {
                    $this->assertLessThanOrEqual(
                        $case['width'],
                        Width::of($row),
                        "{$key} ({$locale}) row " . ($index + 1) . ' overran the viewport: ' . json_encode($row),
                    );
                }
                // The rows are the locale's own sentence, in order — clipped
                // by the height cap, never replaced by a different string.
                $painted = $this->despace(implode('', $rows));
                $this->assertStringStartsWith(
                    $painted,
                    $this->despace(Lang::t('list.' . $key)),
                    "{$key} ({$locale}) frame prose is not the localized sentence",
                );
            }
        } finally {
            T::setLocale('en');
        }
    }

    /** @return array<string, array{string}> */
    public static function longCopyLocaleProvider(): array
    {
        return [
            'english'                 => ['en'],
            'arabic (long RTL copy)'  => ['ar'],
            'chinese (wide copy)'     => ['zh-cn'],
        ];
    }

    /**
     * sugar-treelist-015: the prose sink is bounded by an explicit constant,
     * not by the per-axis viewport cap. assertArea() deliberately passes an
     * axis pair whose product is nothing, so withViewport(0, MAX_DIMENSION)
     * is accepted — and used to emit ~100k CUP+EL rows (1.4 MB) per call.
     */
    public function testProseFrameIsBoundedByMaxProseRows(): void
    {
        $frame = $this->model
            ->withItem(new StringItem('x'))
            ->withViewport(0, Model::MAX_DIMENSION)
            ->view();

        $rows = explode("\n", rtrim($frame, "\n"));
        $this->assertCount(Model::MAX_PROSE_ROWS, $rows, 'the prose frame never addresses more than the cap');
        $this->assertLessThan(Model::MAX_DIMENSION, count($rows), 'the per-axis cap alone is not the bound');
        $this->assertStringContainsString('viewport', $rows[0], 'the zero-viewport sentence still opens the frame');

        // A real viewport is untouched by the cap: it still gets its height.
        $this->assertCount(
            24,
            explode("\n", rtrim($this->model->withViewport(0, 24)->view(), "\n")),
            'a frame shorter than the cap is not shortened by it',
        );
    }

    /**
     * sugar-treelist-034, both polarities: a prose frame is content the screen
     * now shows, so it is memoized and a second identical-state view() costs
     * nothing — while a FAILED frame keeps the memo-clear, because the next
     * successful render must repaint in full rather than delta against rows an
     * exception invented.
     */
    public function testProseFrameMemoizesIdenticalStateAndFailedFramesStillClearIt(): void
    {
        $empty = $this->model->withViewport(20, 4);
        $this->assertNotSame('', $empty->view(), 'a cold prose frame paints the viewport');
        $this->assertSame('', $empty->view(), 'a repeated identical prose frame deltas to zero-change');
        $this->assertNotSame('', $empty->withViewport(20, 5)->view(), 'a resize still repaints the prose frame in full');

        $poison = new class implements Suffixer {
            public function initSuffixer(
                \Stringable $value,
                int $currentIndex,
                int $cursorIndex,
                int $lineOffset,
                int $width,
                int $height,
            ): int {
                return 0;
            }

            public function suffix(int $currentLine, int $totalLines): string
            {
                throw new \RuntimeException('boom-mid-render');
            }
        };
        $broken = $this->model->withViewport(20, 4)->withItem(new StringItem('x'))->withSuffixer($poison);
        $this->assertStringContainsString('The list could not', $broken->view());

        // Same state, same dimensions: only the catch-path memo-clear can make
        // this a full repaint — a memoized apology frame would delta away to a
        // bare line and leave the neutral sentence on the screen.
        $this->assertStringContainsString('The list could not', $broken->view(), 'a failed frame re-paints, it never trusts its own memo');
    }

    // -------------------------------------------------------------------------
    // withLogger() — the fluent sink door (sugar-treelist-043)
    // -------------------------------------------------------------------------

    /**
     * The 043 cure: the sink is a knob like every other, installed once with
     * withLogger() instead of threaded through each paint call. A bare view()
     * must report a degraded frame to the carried logger — and so must
     * renderFrame(), which has no parameter to pass in the first place.
     */
    public function testWithLoggerCarriesTheSinkToBothRenderDoors(): void
    {
        $logger = $this->recordingLogger();
        $model = $this->model
            ->withViewport(20, 4)
            ->withItem(new StringItem('anything'))
            ->withSuffixer($this->runtimeSuffixer())
            ->withLogger($logger);

        $frame = $model->view();
        $this->assertCount(1, $logger->records, 'a bare view() reports through the carried logger');
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertSame(['message' => 'boom-mid-render'], $logger->records[0]['context'],
            'the raw exception text reaches the log channel un-swept, exactly as through the parameter arm');
        $this->assertStringContainsString('The list could not', $frame,
            'the pane still gets the neutral localized sentence, not the host text');

        $logger->records = [];
        $model->renderFrame();
        $this->assertCount(1, $logger->records,
            'renderFrame() takes no logger, so the carried one is its only sink');

        // The slot is opt-in, exactly as the parameter was: a healthy frame
        // never touches the logger.
        $logger->records = [];
        $this->model->withViewport(20, 4)->withItem(new StringItem('fine'))->withLogger($logger)->view();
        $this->assertSame([], $logger->records, 'a successful frame never writes to the carried logger');
    }

    /**
     * The precedence pin: a logger passed at the call overrides the carried
     * one, and the override is a substitution, never a fan-out — the model's
     * own logger records nothing for that frame.
     */
    public function testTheLoggerAtTheCallOverridesTheCarriedLogger(): void
    {
        $carried = $this->recordingLogger();
        $passed  = $this->recordingLogger();

        $model = $this->model
            ->withViewport(20, 4)
            ->withItem(new StringItem('anything'))
            ->withSuffixer($this->runtimeSuffixer())
            ->withLogger($carried);

        $model->view($passed);

        $this->assertCount(1, $passed->records, 'the logger at the call receives the report');
        $this->assertSame([], $carried->records,
            'the carried logger is the fallback, never a second sink for one failure');
    }

    /**
     * The deprecated parameter still works on its own — withLogger() is
     * additive, and sugar-treelist-043 removes the parameter at 2.0.0, not the
     * arm it serves.
     */
    public function testTheDeprecatedParameterArmStillLogsWhenTheModelCarriesNothing(): void
    {
        $passed = $this->recordingLogger();

        $model = $this->model
            ->withViewport(20, 4)
            ->withItem(new StringItem('anything'))
            ->withSuffixer($this->runtimeSuffixer());

        $this->assertNull($model->logger(), 'a plain model carries no sink');
        $model->view($passed);
        $this->assertCount(1, $passed->records, 'the parameter arm survives the fluent door beside it');
    }

    /**
     * Door shape: withLogger() is a fluent with*() (new instance, receiver
     * untouched) and null is the slot's own meaning — "log nowhere" — so no
     * sentinel is needed to tell unset from cleared.
     */
    public function testWithLoggerIsFluentAndClearable(): void
    {
        $base   = Model::new();
        $logger = $this->recordingLogger();

        $with = $base->withLogger($logger);

        $this->assertNotSame($base, $with, 'withLogger() must return a NEW Model (S-X06)');
        $this->assertNull($base->logger(), 'the receiver is never touched');
        $this->assertSame($logger, $with->logger(), 'logger() reads the slot back');
        $this->assertNull($with->withLogger(null)->logger(), 'null clears the slot');
    }

    // ---- helpers for the sink pins above -------------------------------------

    /** A Suffixer that fails the way a broken host gutter does: a caught \RuntimeException. */
    private function runtimeSuffixer(): Suffixer
    {
        return new class implements Suffixer {
            public function initSuffixer(
                \Stringable $value,
                int $currentIndex,
                int $cursorIndex,
                int $lineOffset,
                int $width,
                int $height,
            ): int {
                return 0;
            }

            public function suffix(int $currentLine, int $totalLines): string
            {
                throw new \RuntimeException('boom-mid-render');
            }
        };
    }

    /**
     * A PSR-3 double that keeps every record: the 043 pins are about WHICH
     * sink a failure lands in, so each test needs its own identifiable bucket.
     *
     * @return \Psr\Log\AbstractLogger&object{records: list<array{level: string, message: string, context: array<mixed>}>}
     */
    private function recordingLogger(): object
    {
        return new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{level: string, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }

    // ---- original sink helpers -----------------------------------------------

    /** A Suffixer that fails the way a broken host gutter does: a plain \TypeError. */
    private function typeErrorSuffixer(): Suffixer
    {
        return new class implements Suffixer {
            public function initSuffixer(
                \Stringable $value,
                int $currentIndex,
                int $cursorIndex,
                int $lineOffset,
                int $width,
                int $height,
            ): int {
                return 0;
            }

            public function suffix(int $currentLine, int $totalLines): string
            {
                // str_repeat() wants an int budget; a word is a \TypeError.
                return \str_repeat('x', 'not-an-int');
            }
        };
    }

    // -- empty-state prose, repair-glyph guarantee, filterState polarity -----
    // (sugar-treelist-STEP-06: findings 018 / 035 / 036 / 039)

    public function testFilteredToZeroPaintsNoMatchesNotEmptyState(): void
    {
        // sugar-treelist-018: the two empty shapes used to paint
        // byte-identical prose, so a too-tight filter looked like a broken
        // dataset. Polarity 1 — a truly-empty dataset keeps its sentence:
        $truly = $this->model;
        $this->assertStringContainsString(
            'The list has no items to display.',
            $truly->renderFrame(),
            'an empty model with no filter active is not a no-matches state',
        );

        // Polarity 2 — filtered to zero with a query the model knows: the
        // echo sentence, and NOT the no-items one.
        $fuzzy = $truly->withItemsFromArray(['apple', 'banana'])->withFuzzyFilter('zzqx');
        $this->assertSame(0, $fuzzy->length(), 'the query must filter the list to zero for this pin');
        $frame = $fuzzy->renderFrame();
        $this->assertStringContainsString('No items match “zzqx”.', $frame);
        $this->assertStringNotContainsString('The list has no items', $frame);

        // Polarity 2b — filtered to zero by a hand-wired predicate: the
        // plain sentence, no fabricated echo.
        $manual = $truly->withItemsFromArray(['apple'])
            ->withFilterFn(static fn (\Stringable $i): bool => false);
        $manualFrame = $manual->renderFrame();
        $this->assertStringContainsString('No items match the current filter.', $manualFrame);
        $this->assertStringNotContainsString('The list has no items', $manualFrame);

        // view() shares the one resolver: the warm door says the same words.
        $this->assertStringContainsString('No items match “zzqx”.', $fuzzy->view());
    }

    public function testNoMatchesProseAnswersInAnotherLocale(): void
    {
        // The 018 locale half: the two new sentences ride all 17 catalogs
        // (LangTest's key-set parity guard is the roster pin); this is the
        // frame-level pin that the echo resolves through Lang, not through
        // hardcoded English, in both polarities plus the no_items control.
        T::setLocale('de');
        try {
            $fuzzy = $this->model->withItemsFromArray(['apfel'])->withFuzzyFilter('zzqx');
            $this->assertStringContainsString(
                Lang::t('list.no_matches_query', ['query' => 'zzqx']),
                $fuzzy->renderFrame(),
            );
            $this->assertStringNotContainsString('No items match', $fuzzy->renderFrame());

            $manual = $this->model->withItemsFromArray(['apfel'])
                ->withFilterFn(static fn (\Stringable $i): bool => false);
            $this->assertStringContainsString(Lang::t('list.no_matches'), $manual->renderFrame());

            $this->assertStringContainsString(
                Lang::t('list.no_items'),
                $this->model->renderFrame(),
                'the truly-empty polarity keeps its own localized sentence',
            );
        } finally {
            T::setLocale('en');
        }

        $this->assertSame('en', T::locale(), 'the suite never leaves the locale switched');
    }

    public function testFilterQueryAccessorKeepsTheNoMatchesEchoHonest(): void
    {
        // The additive accessor behind the echo (sugar-treelist-018): what
        // the frame says is exactly what the model knows.
        $m = $this->model->withItemsFromArray(['apple', 'banana']);
        $this->assertNull($m->filterQuery(), 'a never-filtered model knows no query');

        $fuzzy = $m->withFuzzyFilter('ap');
        $this->assertSame('ap', $fuzzy->filterQuery());
        $this->assertSame(
            'a',
            $fuzzy->withFuzzyFilter('a')->filterQuery(),
            're-filtering (the type-as-you-search shape) re-stamps the live query',
        );

        $this->assertNull(
            $fuzzy->withFilterFn(static fn (\Stringable $i): bool => true)->filterQuery(),
            'a hand-wired predicate over an active fuzzy filter must not inherit its query',
        );
        $this->assertNull($fuzzy->withoutFilter()->filterQuery(), 'clearing drops the query with the filter');
        $this->assertNull($fuzzy->withoutFuzzyFilter()->filterQuery());
    }

    public function testRepairGlyphIsGuaranteedNotAmbient(): void
    {
        // sugar-treelist-035: the '?'-per-invalid-subsequence contract must
        // hold whatever the host's mbstring substitute setting is, so the test
        // arms a hostile ambient FIRST — one that ACTUALLY reshapes output.
        // Measured on PHP 8.3.38 the former '=entity' (and '=long') substitute
        // '?' themselves, so that pin was vacuous: reverting repairUtf8's
        // set-and-restore left it green. '=none' drops the invalid subsequence
        // ('az') and a numeric codepoint replaces it with that glyph ('a☃z') —
        // either is a real mutation catcher. Under both the documented '?'
        // still comes out, with the host's own setting restored afterwards.
        $hostileAmbients = ['=none' => 'none', '=snowman' => 0x2603];

        foreach ($hostileAmbients as $label => $ambient) {
            $previous = \mb_substitute_character();
            \mb_substitute_character($ambient);

            try {
                $this->assertSame(
                    $ambient,
                    \mb_substitute_character(),
                    "the ambient setting is the hostile one ($label)",
                );

                $short = $this->decoratedLines("a\xFFz", height: 1, wrap: 1);
                $this->assertSame(
                    ['╭ 1 > a?z          <'],
                    $short,
                    "the repair still emits one ? cell per invalid subsequence under the $label ambient",
                );
                $this->assertSame(
                    $ambient,
                    \mb_substitute_character(),
                    'repairUtf8 restored the host setting instead of overwriting it',
                );
            } finally {
                \mb_substitute_character($previous === false ? null : $previous);
            }
        }
    }

    public function testWithoutFilterOnAnUnfilteredModelEstablishesNoState(): void
    {
        // sugar-treelist-036 (doc route): the README's state-establishing
        // story was false — the identity arm is a zero-clone no-op and
        // records nothing. Pin the distinction the corrected docs state:
        // null (filtering never changed) vs unfiltered (a real clear).
        $m = $this->model->withItemsFromArray(['a', 'b']);

        $same = $m->withoutFilter();
        $this->assertSame($m, $same, 'the identity arm mints no clone (documented perf choice)');
        $this->assertNull($m->filterState(), 'a never-filtered model carries no recorded state');
        $this->assertNull($same->filterState(), 'the no-op established none either');
        $this->assertSame($m, $m->withoutFuzzyFilter(), 'the fuzzy clear delegates to the same arm');
        $this->assertNull($m->withoutFuzzyFilter()->filterState());

        $cleared = $m->withFilterFn(static fn (\Stringable $i): bool => true)->withoutFilter();
        $this->assertNotSame($m, $cleared);
        $this->assertSame(
            FilterState::unfiltered,
            $cleared->filterState(),
            'a real clear is what records unfiltered — the null-vs-unfiltered line the docs now draw',
        );
    }

    /** Run a throwing developer door and hand back its refusal text. */
    private function refusalText(\Closure $door): string
    {
        try {
            $door();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        $this->fail('expected a RuntimeException refusal');
    }

    /** @return list<string> the frame's rows, CSI addressing stripped, blanks dropped */
    private function frameRows(string $frame): array
    {
        $rows = [];
        foreach (explode("\n", $frame) as $row) {
            $clean = (string) preg_replace('/\x1b\[[0-9;]*[A-Za-z]/u', '', $row);
            if ($clean !== '') {
                $rows[] = $clean;
            }
        }

        return $rows;
    }

    private function despace(string $text): string
    {
        return (string) preg_replace('/\s+/u', '', $text);
    }

    // ------------------------------------------------------------------
    // sugar-treelist-017 — the truncation marker vs the item content
    // ------------------------------------------------------------------

    public function testSingleRowBudgetClipsContentBesideTheMarkerInsteadOfErasingIt(): void
    {
        // Probe P12: a 200-char value in a 20x4 list at the default
        // one-line-per-item shape — a search-box dropdown, the headline use
        // case. The marker used to REPLACE the item's only row, so the frame
        // showed nothing but the announcement where the match should be,
        // contradicting the marker string's own promise that an over-budget
        // value renders "its first window plus this loud row".
        $m = Model::new()
            ->withViewport(20, 4)
            ->withWrap(1)
            ->withItem(new StringItem(\str_repeat('x', 200)));

        $rows = $m->withCursor(0)->lines();

        $this->assertCount(1, $rows, 'wrap=1 still lays out one row per item');
        $this->assertNotSame('', $rows[0], 'the only item row carries content, not just the announcement');
        $this->assertStringContainsString('… (item truncated)', $rows[0], 'the cut is still announced');
        $this->assertSame('xx… (item truncated)', $rows[0],
            'the window clips to the cells the 18-cell marker leaves in a 20-cell column');
        $this->assertLessThanOrEqual(20, Width::string($rows[0]), 'the row stays inside the viewport');
    }

    public function testEveryItemOfAOneLineListKeepsContentBesideItsOwnMarker(): void
    {
        // The dropdown shape at full height: an over-budget item may not blank
        // its row even when its siblings render fine, because a host that
        // reads the visible text would otherwise show a row the user can
        // neither read nor recognise.
        $m = Model::new()
            ->withViewport(20, 3)
            ->withWrap(1)
            ->withItemsFromArray([\str_repeat('x', 200), 'short', \str_repeat('y', 90)]);

        $rows = $m->withCursor(0)->lines();

        $this->assertCount(3, $rows);
        foreach ([0, 2] as $i) {
            $this->assertStringContainsString('… (item truncated)', $rows[$i]);
            $this->assertNotSame('… (item truncated)', $rows[$i],
                "row {$i} keeps its first window beside the marker");
        }
        $this->assertSame('short', $rows[1], 'an in-budget item is untouched by the plumbing');
    }

    public function testMultiRowBudgetStillAnnouncesTheCutOnItsOwnRow(): void
    {
        // Probe P15: with height > 1 the cap row is still the announcement and
        // the rows above it are still content. The 017 cure is scoped to the
        // one-row budget and must not leak into this geometry.
        $m = Model::new()
            ->withViewport(20, 3)
            ->withItem(new StringItem(\str_repeat('x', 400_000)));

        $this->assertSame(
            [\str_repeat('x', 20), \str_repeat('x', 20), '… (item truncated)'],
            $m->withCursor(0)->lines(),
        );
    }

    public function testSingleRowBudgetFallsBackToTheMarkerAloneWhenTheColumnCannotHoldBoth(): void
    {
        // A column narrower than the 18-cell marker leaves no cell to clip
        // content into. The row then degenerates to the announcement alone,
        // trimmed by the viewport clamp — byte-for-byte what this geometry
        // rendered before 017. The cure may not buy an over-wide or a blank
        // row with the erased row it replaces.
        $m = Model::new()
            ->withViewport(12, 2)
            ->withWrap(1)
            ->withItem(new StringItem(\str_repeat('x', 200)));

        $rows = $m->withCursor(0)->lines();

        $this->assertCount(1, $rows);
        $this->assertSame('… (item trun', $rows[0], 'the clamped marker alone is the fallback shape');
        $this->assertLessThanOrEqual(12, Width::string($rows[0]));
    }

    public function testARowTheClampCannotTrimKeepsTheMarkerAloneOnTheOneRowBudget(): void
    {
        // The render window for this value ends exactly on a codepoint
        // boundary, so the row the wrapper hands back carries a dangling lead
        // byte, and dropRightCells() refuses to release cells from malformed
        // bytes (grapheme_strlen is null there): no clip is possible. The
        // marker rides the row alone rather than being appended to a leg that
        // neither the clip nor the clamp could bring back inside the viewport.
        $m = Model::new()
            ->withViewport(8, 2)
            ->withWrap(1)
            ->withItem(new StringItem('emoji 🎉 test 👨‍👩‍👧 family'));

        $rows = $m->withCursor(0)->lines();

        $this->assertCount(1, $rows);
        $this->assertTrue(\mb_check_encoding($rows[0], 'UTF-8'), 'no dangling lead byte reaches the frame');
        $this->assertSame('… (item ', $rows[0]);
        $this->assertLessThanOrEqual(8, Width::string($rows[0]), 'the row never outruns the viewport');
    }

    // ------------------------------------------------------------------
    // sugar-treelist-031 — the [row, width] wrap contract
    // ------------------------------------------------------------------

    public function testHardWrapCarriesTheEmittedWidthOfEveryRow(): void
    {
        // The wrapper's contract is [row, width] pairs, and the width must be
        // the width of the row AS EMITTED — that is the only reason the row
        // composer may spend it instead of measuring. The corpus walks the
        // seams where a carried sum could lie: 2-cell CJK and emoji, combining
        // marks, a zero-width mark (the chunk sizer floors every grapheme at
        // one cell, Width::string does not), an over-wide word leaving through
        // splitOverWidth(), and malformed bytes.
        $hardWrap = new \ReflectionMethod(Model::class, 'hardWrap');
        $hardWrap->setAccessible(true);
        $model = Model::new();

        $corpus = [
            \str_repeat('word ', 40),
            "line1\n\nline3 after an empty paragraph",
            '日本語テキストのサンプル',
            'emoji 🎉 test 👨‍👩‍👧 family',
            "combining ab\u{0301}\u{0302}cd tail",
            "zwsp \u{200B}x and more words here",
            \str_repeat('超', 30),
            'unbreakable' . \str_repeat('x', 60),
            \str_repeat("\xC3", 6) . 'tail',
            "\tindent then words that go on for a while",
        ];
        $rowsChecked = 0;
        foreach ($corpus as $text) {
            for ($contentWidth = 1; $contentWidth <= 24; $contentWidth++) {
                foreach ($hardWrap->invoke($model, $text, $contentWidth) as $pair) {
                    $this->assertIsArray($pair, 'every row is a [row, width] pair');
                    $this->assertCount(2, $pair);
                    $this->assertIsString($pair[0]);
                    $this->assertGreaterThanOrEqual(0, $pair[1]);
                    $this->assertSame($pair[1], Width::string($pair[0]),
                        'the carried width must equal the emitted row width');
                    $rowsChecked++;
                }
            }
        }
        $this->assertGreaterThan(500, $rowsChecked, 'the sweep must actually have laid out rows');
    }

    public function testClampTrustsThePreSummedWidthOnlyWhileEverySeamIsAscii(): void
    {
        // clampRowToViewport() is handed the sum of the leg widths, but a sum
        // is honest only while no leg OPENS with a non-ASCII byte: a cluster
        // extension splices into the previous leg's last cluster instead of
        // starting one, so a fusable seam must fall back to the full measure.
        $clamp = new \ReflectionMethod(Model::class, 'clampRowToViewport');
        $clamp->setAccessible(true);
        $model = Model::new()->withViewport(4, 2);

        // Every leg opens ASCII, so the clamp believes the number it was given
        // — and the number below lies about a 6-cell row, which is exactly
        // what makes it visible that no re-measure happened.
        $this->assertSame('?', $clamp->invoke($model, 'ab', 'cd', 'ef', 40),
            'an ASCII-seam row is trimmed by the pre-summed width, never re-measured');
        $this->assertSame('abcd', $clamp->invoke($model, 'ab', 'cd', '', 4),
            'a pre-summed width inside the viewport returns the row untouched');

        // A mark opens the content leg: the sum can no longer be trusted, so
        // the low number is ignored and the row measured for real — trusting 3
        // here would have waved a 5-cell row through a 4-cell pane.
        $fused = $clamp->invoke($model, 'ab', "\u{0301}xyz", '', 3);
        $this->assertSame(4, Width::string($fused),
            'a fusable seam falls back to the full measure and trims to the viewport');
    }

    public function testRenderedWidthPlumbingLeavesFrameBytesIdenticalAcrossAGeometrySweep(): void
    {
        // 031 is plumbing with a byte-identity obligation: handing the row
        // composer the wrapper's carried widths may not move a single frame
        // byte. The sweep renders every geometry into one of two streams and
        // pins each half's md5. The plumbing stream (rowCap > 1) is pinned to
        // the value the PRISTINE tip produced for this same sweep — that
        // equality IS the proof, and RowDeltaTest staying green unedited is
        // its second witness. The cap-one stream is pinned to the post-017
        // value because those shapes are exactly the change this step funds.
        [$capOne, $plumbing] = $this->sweepFrameStreams();

        $this->assertSame('fe1db7ed82067499b6065a4c94064e08', $plumbing, 'the 031 plumbing moved a frame byte');
        $this->assertSame('e48333a1d52fff6300d794a89df1efc6', $capOne, 'the one-row-budget marker shape changed');
    }

    /**
     * Render the geometry sweep and hash it in two streams.
     *
     * @return array{0: string, 1: string} [md5 of the rowCap === 1 stream, md5 of the rowCap > 1 stream]
     */
    private function sweepFrameStreams(): array
    {
        $contents = [
            ['alpha', 'beta', 'gamma', 'delta'],
            [\str_repeat('word ', 30), 'second item'],
            ['日本語テキストのサンプル', 'emoji 🎉 test 👨‍👩‍👧 family', 'plain'],
            ['a', "combining ab\u{0301}\u{0302}cd tail", "tabbed\tvalue"],
            [\str_repeat('a', 15) . "\u{1F389}" . 'tail-overflow-here'],
            ["\nsecond line long enough to be truncated here yes", 'tail'],
            ['unbreakablewordthatcannotfit', \str_repeat('超', 12)],
        ];
        $capOne = '';
        $plumbing = '';
        foreach ([1, 3, 8, 20, 40] as $w) {
            foreach ([1, 2, 3] as $h) {
                foreach ([0, 1, 2] as $variant) {
                    foreach ([0, 1, 2] as $wr) {
                        foreach ($contents as $ci => $items) {
                            $m = Model::new()->withViewport($w, $h)->withItemsFromArray($items);
                            if ($variant === 1) {
                                $m = $m->withPrefixer(new DefaultPrefixer())->withSuffixer(new DefaultSuffixer());
                            }
                            if ($variant === 2) {
                                $m = $m->withLineStyle('32')->withCurrentStyle('1;31');
                            }
                            if ($wr > 0) {
                                $m = $m->withWrap($wr);
                            }
                            $rowCap = $wr > 0 ? $wr : $h;
                            try {
                                $bytes = \implode("\x01", $m->withCursor(0)->lines());
                            } catch (\Throwable $e) {
                                // A gutter overrun is a deterministic frame too.
                                $bytes = 'REFUSE';
                            }
                            $key = "w{$w}\x02h{$h}\x02v{$variant}\x02wr{$wr}\x02c{$ci}\x03{$bytes}\x04";
                            if ($rowCap === 1) {
                                $capOne .= $key;
                            } else {
                                $plumbing .= $key;
                            }
                        }
                    }
                }
            }
        }

        return [\md5($capOne), \md5($plumbing)];
    }

    // -- handleKey / withKeyMap (sugar-treelist-013) ---------------------------------

    /** Eight items, cursor parked at index 2, default viewport 80x24. */
    private function keyMappedModel(): Model
    {
        return $this->model
            ->withKeyMap(KeyMap::new())
            ->withItemsFromArray(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'])
            ->withCursor(2);
    }

    #[DataProvider('handleKeyDefaultRoutes')]
    public function testHandleKeyRoutesEachDefaultBinding(KeyMsg $msg, int $expectedCursor): void
    {
        $moved = $this->keyMappedModel()->handleKey($msg);

        $this->assertSame($expectedCursor, $moved->cursorIndex());
    }

    /** @return iterable<string, array{KeyMsg, int}> */
    public static function handleKeyDefaultRoutes(): iterable
    {
        yield 'up'        => [new KeyMsg(KeyType::Up), 1];
        yield 'k'         => [new KeyMsg(KeyType::Char, rune: 'k'), 1];
        yield 'down'      => [new KeyMsg(KeyType::Down), 3];
        yield 'j'         => [new KeyMsg(KeyType::Char, rune: 'j'), 3];
        yield 'pageup'    => [new KeyMsg(KeyType::PageUp), 0];
        yield 'pagedown'  => [new KeyMsg(KeyType::PageDown), 7];
        yield 'g'         => [new KeyMsg(KeyType::Char, rune: 'g'), 0];
        yield 'G'         => [new KeyMsg(KeyType::Char, rune: 'G'), 7];
    }

    public function testHandleKeyOnUnknownKeyReturnsModelUnchanged(): void
    {
        $model = $this->keyMappedModel();

        $this->assertSame($model, $model->handleKey(new KeyMsg(KeyType::Char, rune: 'x')));
    }

    public function testHandleKeyWithoutKeyMapIsInert(): void
    {
        // The map is opt-in: an uninstalled map means every key is unknown.
        $model = $this->model->withItemsFromArray(['a', 'b', 'c']);

        $this->assertNull($model->keyMap());
        $this->assertSame($model, $model->handleKey(new KeyMsg(KeyType::Char, rune: 'j')));
    }

    public function testHandleKeyDisabledBindingPassesThrough(): void
    {
        $model = $this->keyMappedModel()
            ->withKeyMap(KeyMap::new()->withoutKeys('cursorDown'));

        $this->assertSame($model, $model->handleKey(new KeyMsg(KeyType::Char, rune: 'j')));
        $this->assertSame($model, $model->handleKey(new KeyMsg(KeyType::Down)));
        // The rest of the map still routes.
        $this->assertSame(1, $model->handleKey(new KeyMsg(KeyType::Char, rune: 'k'))->cursorIndex());
    }

    public function testHandleKeyCustomRebindWins(): void
    {
        $model = $this->keyMappedModel()
            ->withKeyMap(KeyMap::new()->withKeys('pageUp', 'u'));

        $this->assertSame(0, $model->handleKey(new KeyMsg(KeyType::Char, rune: 'u'))->cursorIndex());
        // Replacement, not append: the default pageup key no longer fires.
        $this->assertSame($model, $model->handleKey(new KeyMsg(KeyType::PageUp)));
    }

    public function testHandleKeyHonoursPageUnitRows(): void
    {
        // handleKey rides the existing page doors, so the PageUnit knob
        // keeps deciding what a page budgets (sugar-treelist-011).
        $model = $this->keyMappedModel()->withPageUnit(PageUnit::rows);

        $this->assertSame(0, $model->handleKey(new KeyMsg(KeyType::PageUp))->cursorIndex());
        $this->assertSame(7, $model->handleKey(new KeyMsg(KeyType::PageDown))->cursorIndex());
    }

    public function testHandleKeyReturnsNewInstanceAndLeavesReceiverAlone(): void
    {
        $model = $this->keyMappedModel();

        $moved = $model->handleKey(new KeyMsg(KeyType::Char, rune: 'j'));

        $this->assertNotSame($model, $moved);
        $this->assertSame(2, $model->cursorIndex());
        $this->assertSame(3, $moved->cursorIndex());
    }

    public function testWithKeyMapInstallsReadsBackAndRemoves(): void
    {
        $map = KeyMap::new();
        $model = $this->model->withKeyMap($map);

        $this->assertSame($map, $model->keyMap());
        // Rebind = install a changed map; the old one stays untouched.
        $rebound = $model->withKeyMap($map->withoutKeys('cursorUp'));
        $this->assertSame($map, $model->keyMap());
        $this->assertSame(['up', 'k'], $map->keys('cursorUp'));
        $this->assertSame([], $rebound->keyMap()->keys('cursorUp'));
        $this->assertNull($model->withKeyMap(null)->keyMap());
    }
}
