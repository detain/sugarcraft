<?php

declare(strict_types=1);

namespace SugarCraft\Focus\Tests;

use BackedEnum;
use Countable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use SugarCraft\Focus\FocusRing;

use function array_diff;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function chr;
use function count;
use function get_debug_type;
use function in_array;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function ltrim;
use function preg_match;
use function sort;
use function str_repeat;
use function strlen;

use const JSON_THROW_ON_ERROR;

final class FocusRingTest extends TestCase
{
    public function testNewRingIsEmpty(): void
    {
        $ring = FocusRing::new();

        self::assertTrue($ring->isEmpty());
        self::assertSame(0, $ring->count());
        self::assertSame(-1, $ring->index());
        self::assertNull($ring->current());
        self::assertSame([], $ring->ids());
    }

    public function testOfFocusesFirstAndPreservesOrder(): void
    {
        $ring = FocusRing::of('sidebar', 'grid', 'filter');

        self::assertSame(['sidebar', 'grid', 'filter'], $ring->ids());
        self::assertSame('sidebar', $ring->current());
        self::assertSame(0, $ring->index());
        self::assertSame(3, $ring->count());
        self::assertFalse($ring->isEmpty());
    }

    public function testOfDropsDuplicatesKeepingFirstOccurrence(): void
    {
        $ring = FocusRing::of('a', 'b', 'a', 'c', 'b');

        self::assertSame(['a', 'b', 'c'], $ring->ids());
        self::assertSame('a', $ring->current());
    }

    public function testOfWithNoArgumentsIsEmpty(): void
    {
        self::assertTrue(FocusRing::of()->isEmpty());
        self::assertNull(FocusRing::of()->current());
    }

    public function testRegisterIntoEmptyRingFocusesIt(): void
    {
        $ring = FocusRing::new()->register('grid');

        self::assertSame(['grid'], $ring->ids());
        self::assertSame('grid', $ring->current());
        self::assertTrue($ring->isFocused('grid'));
    }

    public function testRegisterAppendsWithoutMovingFocus(): void
    {
        $ring = FocusRing::of('a', 'b')->register('c');

        self::assertSame(['a', 'b', 'c'], $ring->ids());
        self::assertSame('a', $ring->current(), 'focus stays on the first region');
    }

    public function testRegisterExistingIsANoOp(): void
    {
        $ring = FocusRing::of('a', 'b');
        $same = $ring->register('a');

        self::assertSame($ring, $same);
    }

    public function testNextWrapsAround(): void
    {
        $ring = FocusRing::of('a', 'b', 'c');

        $ring = $ring->next();
        self::assertSame('b', $ring->current());
        $ring = $ring->next();
        self::assertSame('c', $ring->current());
        $ring = $ring->next();
        self::assertSame('a', $ring->current(), 'wraps past the end');
    }

    public function testPreviousWrapsAround(): void
    {
        $ring = FocusRing::of('a', 'b', 'c');

        $ring = $ring->previous();
        self::assertSame('c', $ring->current(), 'wraps past the start');
        $ring = $ring->previous();
        self::assertSame('b', $ring->current());
    }

    public function testNextAndPreviousAreNoOpsBelowTwoRegions(): void
    {
        $empty = FocusRing::new();
        self::assertSame($empty, $empty->next());
        self::assertSame($empty, $empty->previous());

        $single = FocusRing::of('only');
        self::assertSame($single, $single->next());
        self::assertSame($single, $single->previous());
        self::assertSame('only', $single->current());
    }

    public function testFocusMovesToRegisteredRegion(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('c');

        self::assertSame('c', $ring->current());
        self::assertSame(2, $ring->index());
        self::assertTrue($ring->isFocused('c'));
        self::assertFalse($ring->isFocused('a'));
    }

    public function testFocusUnknownRegionIsANoOp(): void
    {
        $ring = FocusRing::of('a', 'b');
        $same = $ring->focus('missing');

        self::assertSame($ring, $same);
        self::assertSame('a', $same->current());
    }

    public function testFocusAlreadyFocusedRegionIsANoOp(): void
    {
        $ring = FocusRing::of('a', 'b');
        self::assertSame($ring, $ring->focus('a'));
    }

    public function testFocusDisabledRegionIsANoOp(): void
    {
        // focus() refuses disabled ids so it cannot teleport past the wall that
        // next()/previous() skip.
        $ring = FocusRing::of('a', 'b', 'c')->disable('b');

        $same = $ring->focus('b');

        self::assertSame($ring, $same);
        self::assertSame('a', $same->current());

        // Re-enabling makes the same focus() call land.
        self::assertSame('b', $ring->enable('b')->focus('b')->current());

        // Focus may still STAY on a region that becomes disabled afterwards.
        $parked = FocusRing::of('a', 'b')->focus('b')->disable('b');

        self::assertSame('b', $parked->current());
    }

    public function testCanFocusAndTryFocusAnswerEveryRefusal(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b');

        self::assertTrue($ring->canFocus('c'));
        self::assertFalse($ring->canFocus('a'), 'already focused is a refusal');
        self::assertFalse($ring->canFocus('b'), 'the enabled wall refuses too');
        self::assertFalse($ring->canFocus('zz'), 'unknown is a refusal');
        self::assertFalse($ring->canFocus(''), 'the empty id is just another unknown');

        $moved = $ring->tryFocus('c');
        self::assertNotNull($moved, 'canFocus yes <=> tryFocus moves');
        self::assertSame('c', $moved->current());
        self::assertNull($ring->tryFocus('a'), 'already focused answers null, not the identity ring');
        self::assertNull($ring->tryFocus('b'));
        self::assertNull($ring->tryFocus('zz'));
        self::assertNull(FocusRing::new()->tryFocus('a'), 'an empty ring refuses everything');

        self::assertSame($ring, $ring->focus('b'), 'focus() keeps its identity grammar beside the nullable ask');
    }

    /**
     * Click-to-focus glue: a pointer hit reaches the ring as a plain zone id
     * (the $zone->id sugar-mouse scanners answer, the named-zone pattern
     * sugar-navstack's Breadcrumb dispatches on). focusHit() is that verb —
     * every refusal focus() makes is focusHit's too, and a null hit (the
     * click landed outside every zone) is the same silent identity, so hosts
     * can pipe hit() straight in without pre-filtering.
     */
    public function testFocusHitSpeaksTheZoneGrammar(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('c');

        self::assertSame('b', $ring->focusHit('b')->current(), 'a hit on a registered, enabled region focuses it');
        self::assertSame($ring, $ring->focusHit(null), 'a click that hit no zone is a silent no-op');
        self::assertSame($ring, $ring->focusHit('gone'), 'an unregistered id is a silent no-op');
        self::assertSame($ring, $ring->focusHit('c'), 'the click obeys the same disabled wall Tab skips');

        $focused = $ring->focus('b');
        self::assertSame($focused, $focused->focusHit('b'), 'already focused returns the identity ring');

        $empty = FocusRing::new();
        self::assertSame($empty, $empty->focusHit('a'), 'an empty ring refuses hits');
        self::assertSame($empty, $empty->focusHit(null));
    }

    public function testUnregisterUnknownRegionIsANoOp(): void
    {
        $ring = FocusRing::of('a', 'b');
        self::assertSame($ring, $ring->unregister('missing'));
    }

    public function testUnregisterRegionBeforeFocusKeepsFocusedRegion(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('c'); // index 2
        $ring = $ring->unregister('a');

        self::assertSame(['b', 'c'], $ring->ids());
        self::assertSame('c', $ring->current(), 'still focuses the same region');
        self::assertSame(1, $ring->index());
    }

    public function testUnregisterRegionAfterFocusKeepsFocusedRegion(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b'); // index 1
        $ring = $ring->unregister('c');

        self::assertSame(['a', 'b'], $ring->ids());
        self::assertSame('b', $ring->current());
        self::assertSame(1, $ring->index());
    }

    public function testUnregisterFocusedRegionShiftsToNextInSlot(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b'); // index 1
        $ring = $ring->unregister('b');

        self::assertSame(['a', 'c'], $ring->ids());
        self::assertSame('c', $ring->current(), 'the region that took the slot is focused');
        self::assertSame(1, $ring->index());
    }

    public function testUnregisterFocusedLastRegionClampsToNewEnd(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('c'); // index 2
        $ring = $ring->unregister('c');

        self::assertSame(['a', 'b'], $ring->ids());
        self::assertSame('b', $ring->current(), 'clamps to the new last region');
        self::assertSame(1, $ring->index());
    }

    public function testUnregisterLastRemainingRegionEmptiesTheRing(): void
    {
        $ring = FocusRing::of('only')->unregister('only');

        self::assertTrue($ring->isEmpty());
        self::assertNull($ring->current());
        self::assertSame(-1, $ring->index());
    }

    public function testReRegisterAfterEmptyRefocuses(): void
    {
        $ring = FocusRing::of('only')->unregister('only')->register('again');

        self::assertSame('again', $ring->current());
        self::assertSame(0, $ring->index());
    }

    public function testHasReportsMembership(): void
    {
        $ring = FocusRing::of('a', 'b');

        self::assertTrue($ring->has('a'));
        self::assertTrue($ring->has('b'));
        self::assertFalse($ring->has('c'));
    }

    public function testEmptyRingSentinelsAnswerNoForTheEmptyStringId(): void
    {
        // "" is a legal id elsewhere in the API, so the membership pair must
        // answer honestly for it on a ring that never registered one, instead
        // of aliasing "not provided" semantics onto the sentinel.
        $ring = FocusRing::new();

        self::assertFalse($ring->has(''));
        self::assertFalse($ring->isFocused(''));
    }

    public function testPreviousFromFirstRegionOnTwoElementRingWraps(): void
    {
        $ring = FocusRing::of('a', 'b'); // index 0
        self::assertSame('b', $ring->previous()->current(), 'no off-by-one wrapping back from index 0');
    }

    public function testUnregisterAfterFocusedSlotWithFocusAtZero(): void
    {
        $ring = FocusRing::of('a', 'b', 'c'); // index 0 ('a')
        $ring = $ring->unregister('c');

        self::assertSame(['a', 'b'], $ring->ids());
        self::assertSame('a', $ring->current(), 'focus untouched when removing after the focused slot');
        self::assertSame(0, $ring->index());
    }

    public function testEmptyStringIdIsADistinctRegionNotTheEmptySentinel(): void
    {
        $ring = FocusRing::of('', 'b');

        self::assertTrue($ring->has(''));
        self::assertSame('', $ring->current(), 'an empty-string id is a real focused region, not "nothing"');
        self::assertFalse($ring->isEmpty());
        self::assertSame(0, $ring->index());
    }

    public function testMutatorsDoNotMutateTheReceiver(): void
    {
        $ring = FocusRing::of('a', 'b', 'c');

        $ring->next();
        $ring->focus('c');
        $ring->register('d');
        $ring->unregister('a');
        $ring->disable('b');
        $ring->enable('a');

        self::assertSame(['a', 'b', 'c'], $ring->ids(), 'original ring is unchanged');
        self::assertSame('a', $ring->current());
    }

    // ─── Step 2: ofStrict() ─────────────────────────────────────────────────

    public function testOfStrictBuildsRingFromUniqueIds(): void
    {
        $ring = FocusRing::ofStrict('a', 'b', 'c');

        self::assertSame(['a', 'b', 'c'], $ring->ids());
        self::assertSame('a', $ring->current());
        self::assertSame(0, $ring->index());
    }

    public function testOfStrictThrowsOnDuplicate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate region id "a" passed to FocusRing::ofStrict()');

        FocusRing::ofStrict('a', 'b', 'a');
    }

    public function testOfStrictWithNoArgumentsIsEmpty(): void
    {
        $ring = FocusRing::ofStrict();

        self::assertTrue($ring->isEmpty());
        self::assertNull($ring->current());
    }

    // ─── Step 3: reorder() ─────────────────────────────────────────────────

    public function testReorderPreservesFocusedRegionById(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('c');
        $ring = $ring->reorder('c', 'a', 'b');

        self::assertSame('c', $ring->current());
        self::assertSame(0, $ring->index());
    }

    public function testReorderToSetWithoutFocusedRegionFocusesFirst(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b');
        $ring = $ring->reorder('x', 'y');

        self::assertSame('x', $ring->current());
        self::assertSame(0, $ring->index());
    }

    public function testReorderToEmptyEmptiesTheRing(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->reorder();

        self::assertTrue($ring->isEmpty());
        self::assertNull($ring->current());
        self::assertSame(-1, $ring->index());
    }

    public function testReorderDropsDuplicates(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->reorder('x', 'a', 'x', 'y');

        self::assertSame(['x', 'a', 'y'], $ring->ids());
    }

    public function testReorderToIdenticalSetIsANoOp(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b');
        $same = $ring->reorder('a', 'b', 'c');

        self::assertSame($ring, $same);
    }

    // ─── Step 4: disable / enable / skip-aware traversal ───────────────────

    public function testDisableSkippedByNext(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b'); // focus 'a'

        $ring = $ring->next(); // should skip 'b', land on 'c'
        self::assertSame('c', $ring->current());
    }

    public function testDisableSkippedByPrevious(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('c')->disable('b');

        $ring = $ring->previous(); // should skip 'b', land on 'a'
        self::assertSame('a', $ring->current());
    }

    public function testEnableReinstatesRegionInTraversal(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b')->enable('b');

        $ring = $ring->next(); // back to normal traversal
        self::assertSame('b', $ring->current());
    }

    public function testNextIsNoOpWhenAllOtherRegionsDisabled(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('a')->disable('b')->disable('c');

        self::assertSame($ring, $ring->next(), 'no other enabled regions to move to');
    }

    public function testNextIsNoOpWhenEveryRegionDisabled(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('a')->disable('b')->disable('c');

        self::assertSame($ring, $ring->next(), 'all regions disabled — noOp');
        self::assertSame('a', $ring->current(), 'focus stays where it is even when focused region is disabled');
    }

    public function testDisableUnknownRegionIsANoOp(): void
    {
        $ring = FocusRing::of('a', 'b');

        self::assertSame($ring, $ring->disable('unknown'));
    }

    public function testEnableAlreadyEnabledIsANoOp(): void
    {
        $ring = FocusRing::of('a', 'b');

        self::assertSame($ring, $ring->enable('a'));
    }

    public function testUnregisterClearsDisabledFlag(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b')->unregister('b');

        // 'b' is no longer in the ring, so isEnabled returns false even though
        // the disabled flag was cleared (the flag only matters for ids in the ring)
        self::assertFalse($ring->isEnabled('b'), ' unregistered id is not in ring so not enabled');
        self::assertFalse($ring->has('b'), 'id is gone from ring');
    }

    public function testReRegisterAfterDisableReEnables(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b')->unregister('b');

        $ring = $ring->register('b');

        self::assertTrue($ring->isEnabled('b'), 're-registered id should be enabled');
    }

    public function testDisabledFocusedRegionStillReportedByCurrent(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('b');

        self::assertSame('b', $ring->current(), 'current() still names the focused id regardless of enabled state');
        self::assertFalse($ring->isEnabled('b'));
    }

    public function testDisableThenNextMovesOffDisabledFocus(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('b');

        self::assertSame('b', $ring->current(), 'focus stays on disabled id until traversal');
        $ring = $ring->next();
        self::assertSame('c', $ring->current(), 'next() moves off the disabled focused region');
    }

    public function testIsEnabledReturnsTrueForRegisteredEnabled(): void
    {
        $ring = FocusRing::of('a', 'b', 'c');

        self::assertTrue($ring->isEnabled('a'));
        self::assertTrue($ring->isEnabled('b'));
    }

    public function testIsEnabledReturnsFalseForDisabled(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b');

        self::assertFalse($ring->isEnabled('b'));
    }

    public function testIsEnabledReturnsFalseForUnregistered(): void
    {
        $ring = FocusRing::of('a', 'b');

        self::assertFalse($ring->isEnabled('unknown'));
    }

    public function testEnabledIdsReturnsOnlyEnabled(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b');

        self::assertSame(['a', 'c'], $ring->enabledIds());
    }

    // ─── disabledIds() ─────────────────────────────────────────────────────

    public function testDisabledIdsReturnsOnlyDisabledInTraversalOrder(): void
    {
        // Disable out of traversal order to prove the result is traversal-ordered,
        // not disable-ordered.
        $ring = FocusRing::of('a', 'b', 'c', 'd')->disable('d')->disable('b');

        self::assertSame(['b', 'd'], $ring->disabledIds());
    }

    public function testDisabledIdsIsEmptyWhenNothingDisabled(): void
    {
        self::assertSame([], FocusRing::of('a', 'b', 'c')->disabledIds());
        self::assertSame([], FocusRing::new()->disabledIds());
    }

    public function testDisabledIdsAndEnabledIdsPartitionTheRing(): void
    {
        $ring = FocusRing::of('a', 'b', 'c', 'd')->disable('b');

        self::assertSame(['a', 'c', 'd'], $ring->enabledIds());
        self::assertSame(['b'], $ring->disabledIds());
    }

    // ─── enabledCount() / disabledCount() ──────────────────────────────────

    public function testCountsOnAllEnabledRing(): void
    {
        $ring = FocusRing::of('a', 'b', 'c');

        self::assertSame(3, $ring->enabledCount());
        self::assertSame(0, $ring->disabledCount());
    }

    public function testCountsReflectDisableAndEnable(): void
    {
        $ring = FocusRing::of('a', 'b', 'c', 'd')->disable('b')->disable('c');

        self::assertSame(2, $ring->enabledCount());
        self::assertSame(2, $ring->disabledCount());

        $ring = $ring->enable('b');
        self::assertSame(3, $ring->enabledCount());
        self::assertSame(1, $ring->disabledCount());
    }

    public function testCountsOnEmptyRingAreZero(): void
    {
        $ring = FocusRing::new();

        self::assertSame(0, $ring->enabledCount());
        self::assertSame(0, $ring->disabledCount());
    }

    public function testEnabledPlusDisabledCountEqualsTotal(): void
    {
        $ring = FocusRing::of('a', 'b', 'c', 'd', 'e')->disable('a')->disable('e');

        self::assertSame($ring->count(), $ring->enabledCount() + $ring->disabledCount());
    }

    // ─── getIterator() ─────────────────────────────────────────────────────

    public function testGetIteratorYieldsIdsInTraversalOrder(): void
    {
        $ring = FocusRing::of('a', 'b', 'c');

        self::assertSame(['a', 'b', 'c'], iterator_to_array($ring));
    }

    public function testForeachOverRingWalksEveryRegionIncludingDisabled(): void
    {
        // getIterator yields the full traversal order — disabled regions are not
        // filtered out (that is enabledIds()'s job).
        $ring = FocusRing::of('a', 'b', 'c')->disable('b');

        $collected = [];
        foreach ($ring as $id) {
            $collected[] = $id;
        }

        self::assertSame(['a', 'b', 'c'], $collected);
    }

    public function testGetIteratorOnEmptyRingYieldsNothing(): void
    {
        self::assertSame([], iterator_to_array(FocusRing::new()));
    }

    // ─── jsonSerialize() ───────────────────────────────────────────────────

    public function testJsonSerializeCapturesIdsIndexAndDisabled(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('c');

        self::assertSame(
            ['ids' => ['a', 'b', 'c'], 'focused' => 'b', 'index' => 1, 'disabled' => ['c']],
            $ring->jsonSerialize(),
        );
    }

    public function testJsonSerializeOnEmptyRing(): void
    {
        self::assertSame(
            ['ids' => [], 'focused' => null, 'index' => -1, 'disabled' => []],
            FocusRing::new()->jsonSerialize(),
        );
    }

    public function testJsonEncodeProducesExpectedShape(): void
    {
        $ring = FocusRing::of('a', 'b')->disable('b');

        self::assertSame(
            '{"ids":["a","b"],"focused":"a","index":0,"disabled":["b"]}',
            json_encode($ring, JSON_THROW_ON_ERROR),
        );
    }

    // ─── PERF refactor: incremental enabledPositions maintenance ────────────

    /**
     * Load-bearing regression for the incremental-maintenance refactor: pin the
     * exact current() sequence over a scenario that mixes next()/previous() with
     * register/unregister/disable/enable. The sequence and enabled-skip semantics
     * must stay byte-identical to the O(n)-rebuild implementation — reverting the
     * incremental maintenance to a wrong cache diverges this sequence (or trips
     * the reflection invariant below).
     */
    public function testTraversalParityAcrossMutationScenario(): void
    {
        $ring = FocusRing::of('a', 'b', 'c', 'd', 'e'); // index 0 -> 'a'
        self::assertCacheConsistent($ring);

        $steps = [
            fn (FocusRing $r) => $r->disable('c'),   // 'a'
            fn (FocusRing $r) => $r->next(),         // 'b'
            fn (FocusRing $r) => $r->next(),         // 'd' (skips disabled 'c')
            fn (FocusRing $r) => $r->next(),         // 'e'
            fn (FocusRing $r) => $r->next(),         // 'a' (wrap)
            fn (FocusRing $r) => $r->previous(),     // 'e' (wrap back, skips 'c')
            fn (FocusRing $r) => $r->enable('c'),    // 'e'
            fn (FocusRing $r) => $r->next(),         // 'a' (wrap)
            fn (FocusRing $r) => $r->next(),         // 'b'
            fn (FocusRing $r) => $r->next(),         // 'c' (re-enabled)
            fn (FocusRing $r) => $r->unregister('a'), // 'c' (positions shift left)
            fn (FocusRing $r) => $r->next(),         // 'd'
            fn (FocusRing $r) => $r->disable('e'),   // 'd'
            fn (FocusRing $r) => $r->next(),         // 'b' (wrap, skips 'e')
            fn (FocusRing $r) => $r->previous(),     // 'd' (wrap back, skips 'e')
            fn (FocusRing $r) => $r->register('f'),  // 'd' (append enabled)
            fn (FocusRing $r) => $r->next(),         // 'f' (skips disabled 'e')
            fn (FocusRing $r) => $r->next(),         // 'b' (wrap)
        ];

        $expected = ['a', 'b', 'd', 'e', 'a', 'e', 'e', 'a', 'b', 'c', 'c', 'd', 'd', 'b', 'd', 'd', 'f', 'b'];

        foreach ($steps as $i => $step) {
            $ring = $step($ring);
            self::assertSame($expected[$i], $ring->current(), "step {$i} focus mismatch");
            // Invariant: the maintained cache equals a freshly-computed one.
            self::assertCacheConsistent($ring);
        }
    }

    public function testEnabledPositionsCacheMatchesRebuildAfterEnableDisableChurn(): void
    {
        $ring = FocusRing::of('a', 'b', 'c', 'd');
        self::assertCacheConsistent($ring);

        foreach (['b', 'd', 'a', 'c'] as $id) {
            $ring = $ring->disable($id);
            self::assertCacheConsistent($ring);
        }
        foreach (['c', 'a', 'd', 'b'] as $id) {
            $ring = $ring->enable($id);
            self::assertCacheConsistent($ring);
        }
    }

    /**
     * Read the private, incrementally-maintained enabledPositions and assert it
     * equals a list freshly computed from the ring's public state. This is the
     * white-box half of the parity guard: it holds regardless of whether runtime
     * assertions are enabled (zend.assertions may be -1 under phpunit).
     */
    private static function assertCacheConsistent(FocusRing $ring, string $context = ''): void
    {
        $ref = new ReflectionProperty(FocusRing::class, 'enabledPositions');
        /** @var list<int> $actual */
        $actual = $ref->getValue($ring);

        $disabled = array_fill_keys($ring->disabledIds(), true);
        $expected = [];
        foreach ($ring->ids() as $i => $id) {
            if (!isset($disabled[$id])) {
                $expected[] = $i;
            }
        }

        $tag = $context === '' ? '' : $context . ': ';
        self::assertSame(
            $expected,
            $actual,
            $tag . 'maintained enabledPositions must equal a freshly-computed list',
        );

        // The private disabled set may only name registered ids; a phantom entry
        // makes the counts disagree with the id lists.
        $disabledRef = new ReflectionProperty(FocusRing::class, 'disabled');
        /** @var array<string, true> $disabledSet */
        $disabledSet = $disabledRef->getValue($ring);
        self::assertSame(
            [],
            array_diff(array_map('strval', array_keys($disabledSet)), $ring->ids()),
            $tag . 'disabled set must not name an unregistered id',
        );
        self::assertSame(count($ring->enabledIds()), $ring->enabledCount(), $tag . 'enabled counts agree');
        self::assertSame(count($ring->disabledIds()), $ring->disabledCount(), $tag . 'disabled counts agree');
        self::assertSame($ring->disabledIds(), $ring->jsonSerialize()['disabled'], $tag . 'snapshot disabled list agrees');
    }

    // ─── SF-06 roster gate: every ring-returning member is walk-covered ───

    /**
     * The pinned, alphabetically sorted list of public methods whose declared
     * return type is the ring itself (factories included, nullable shapes like
     * fromJson()/tryFocus() included — they still mint rings). A mutator added
     * without joining this list and the walk plan below reddens the roster
     * assert: the gate has bite (a scratch method was proven red when the band
     * was authored). Accessors are outside it.
     */
    public function testRingReturningRosterIsPinnedAndWalkCovered(): void
    {
        $roster = [];
        foreach ((new ReflectionClass(FocusRing::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $type = (string) $method->getReturnType();
            if (in_array(ltrim($type, '?'), ['self', 'static', FocusRing::class], true)) {
                $roster[] = $method->getName();
            }
        }
        sort($roster);

        $pinned = [
            'disable',
            'enable',
            'focus',
            'focusFirst',
            'focusHit',
            'focusLast',
            'fromJson',
            'new',
            'next',
            'of',
            'ofEnum',
            'ofStrict',
            'previous',
            'register',
            'reorder',
            'restore',
            'tryFocus',
            'unregister',
        ];
        self::assertSame($pinned, $roster, 'a new ring-returning member must join this roster and the walk plan');
        self::assertSame($pinned, array_keys(self::ringWalkPlan()), 'the walk plan must cover exactly the roster');

        $base = FocusRing::of('a', 'b', 'c', 'd');
        foreach (self::ringWalkPlan() as $name => $step) {
            $result = $step($base);
            self::assertNotNull($result, $name);
            self::assertCacheConsistent($result, $name);
        }
    }

    /** @return array<string, callable(FocusRing): ?FocusRing> one small mutation per roster member */
    private static function ringWalkPlan(): array
    {
        return [
            'disable' => static fn (FocusRing $r): FocusRing => $r->disable('c'),
            'enable' => static fn (FocusRing $r): FocusRing => $r->disable('c')->enable('c'),
            'focus' => static fn (FocusRing $r): FocusRing => $r->focus('c'),
            'focusFirst' => static fn (FocusRing $r): FocusRing => $r->focusFirst(),
            'focusHit' => static fn (FocusRing $r): FocusRing => $r->focusHit('c'),
            'focusLast' => static fn (FocusRing $r): FocusRing => $r->focusLast(),
            'fromJson' => static fn (FocusRing $r): ?FocusRing => FocusRing::fromJson('{"ids":["a","b"],"focused":"b","disabled":["a"]}'),
            'new' => static fn (FocusRing $r): FocusRing => FocusRing::new(),
            'next' => static fn (FocusRing $r): FocusRing => $r->next(),
            'of' => static fn (FocusRing $r): FocusRing => FocusRing::of('a', 'b', 'a'),
            'ofEnum' => static fn (FocusRing $r): FocusRing => FocusRing::ofEnum(RingTestPane::class),
            'ofStrict' => static fn (FocusRing $r): FocusRing => FocusRing::ofStrict('d', 'c', 'b', 'a'),
            'previous' => static fn (FocusRing $r): FocusRing => $r->previous(),
            'register' => static fn (FocusRing $r): FocusRing => $r->register('e'),
            'reorder' => static fn (FocusRing $r): FocusRing => $r->reorder('d', 'c', 'b', 'a'),
            'restore' => static fn (FocusRing $r): FocusRing => FocusRing::restore(['ids' => ['a', 'b'], 'focused' => 'b']),
            'tryFocus' => static fn (FocusRing $r): ?FocusRing => $r->tryFocus('c'),
            'unregister' => static fn (FocusRing $r): FocusRing => $r->unregister('b'),
        ];
    }

    // ─── Coverage: next() / previous() wrap-around branches ─────────────────

    /**
     * next() on 3-element ring with focus on first (index 0): wraps to index 1.
     * This exercises the primary (currentEnabledIdx !== false) branch.
     */
    public function testNextFromFirstOnThreeElementRing(): void
    {
        $ring = FocusRing::of('a', 'b', 'c'); // index 0
        self::assertSame('b', $ring->next()->current());
    }

    /**
     * previous() on 2-element ring from first (index 0) wraps to index 1 ('b').
     * Exercises the currentEnabledIdx !== false wrap-around branch.
     */
    public function testPreviousFromFirstOnTwoElementRingWrapsToSecond(): void
    {
        $ring = FocusRing::of('a', 'b'); // index 0
        self::assertSame('b', $ring->previous()->current());
    }

    /**
     * previous() on 3-element ring from first (index 0) wraps to last (index 2).
     * Exercises the currentEnabledIdx !== false wrap-around branch.
     */
    public function testPreviousFromFirstOnThreeElementRingWrapsToLast(): void
    {
        $ring = FocusRing::of('a', 'b', 'c'); // index 0
        self::assertSame('c', $ring->previous()->current());
    }

    /**
     * previous() on 3-element ring from last (index 2) wraps to first (index 0).
     * Exercises the currentEnabledIdx !== false wrap-around branch.
     */
    public function testPreviousFromLastOnThreeElementRingWrapsToFirst(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('c'); // index 2
        self::assertSame('b', $ring->previous()->current());
    }

    /**
     * previous() on ring where current is disabled but another enabled exists
     * BEFORE current in traversal order. Exercises the "current is disabled,
     * find previous enabled" branch.
     */
    public function testPreviousWhenCurrentDisabledFindsEnabledBeforeCurrent(): void
    {
        // enabledPositions = [0, 2]; index = 1 ('b', disabled)
        // previous should find index 0 ('a')
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('b');
        self::assertSame('a', $ring->previous()->current());
    }

    /**
     * next() on ring where current is disabled but another enabled exists
     * AFTER current in traversal order. Exercises the "current is disabled,
     * find next enabled" branch.
     */
    public function testNextWhenCurrentDisabledFindsEnabledAfterCurrent(): void
    {
        // enabledPositions = [0, 2]; index = 1 ('b', disabled)
        // next should find index 2 ('c')
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('b');
        self::assertSame('c', $ring->next()->current());
    }

    /**
     * Regression: focus parked on a disabled region
     * with exactly one enabled region left must still be carried off by next().
     * The sole-enabled no-op guard used to fire first and strand the user on a
     * dimmed panel forever, contradicting the documented contract.
     */
    public function testNextFromDisabledFocusLandsOnSoleEnabledRegion(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('b')->disable('c');
        self::assertSame('b', $ring->current());

        $moved = $ring->next();
        self::assertSame('a', $moved->current(), 'next() wraps forward onto the sole enabled region');
        self::assertSame($moved, $moved->next(), 'once on the sole enabled region, next() is a no-op');
        self::assertCacheConsistent($moved);
    }

    /** previous() counterpart of the regression above. */
    public function testPreviousFromDisabledFocusLandsOnSoleEnabledRegion(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('b')->disable('a');
        self::assertSame('b', $ring->current());

        $moved = $ring->previous();
        self::assertSame('c', $moved->current(), 'previous() wraps backward onto the sole enabled region');
        self::assertSame($moved, $moved->previous(), 'once on the sole enabled region, previous() is a no-op');
    }

    /** Two-region ring: the size guard must not short-circuit the disabled-focus move either. */
    public function testTraversalFromDisabledFocusOnTwoRegionRing(): void
    {
        $ring = FocusRing::of('a', 'b')->disable('a');

        self::assertSame('b', $ring->next()->current());
        self::assertSame('b', $ring->previous()->current());
    }

    /** Every region disabled, focus included: traversal has nowhere to go. */
    public function testTraversalFromDisabledFocusWithNothingEnabledIsNoOp(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('a')->disable('b')->disable('c');

        self::assertSame($ring, $ring->next());
        self::assertSame($ring, $ring->previous());
    }

    /**
     * next() when current is enabled but all OTHER regions are disabled
     * (sole enabled → noOp).
     */
    public function testNextAllOtherRegionsDisabledIsNoOp(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('a')->disable('b')->disable('c');
        self::assertSame('a', $ring->current());
        self::assertSame($ring, $ring->next());
    }

    /**
     * previous() when current is enabled but all OTHER regions are disabled
     * (sole enabled → noOp).
     */
    public function testPreviousAllOtherRegionsDisabledIsNoOp(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('a')->disable('b')->disable('c');
        self::assertSame($ring, $ring->previous());
    }

    /**
     * Verify that disabling the currently-focused region does NOT move focus
     * (focus stays put, next traversal will move it). This is a key invariant.
     */
    public function testDisableFocusedRegionKeepsFocusUntilTraversal(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b');
        $ring = $ring->disable('b');

        self::assertSame('b', $ring->current(), 'focus stays on disabled region');
        self::assertTrue($ring->isFocused('b'));
        self::assertFalse($ring->isEnabled('b'));
    }

    /**
     * previous() wraps correctly through a long chain of disabled regions.
     */
    public function testPreviousWrapsThroughDisabledChain(): void
    {
        // All except 'a' are disabled. From 'a', previous wraps back to itself.
        $ring = FocusRing::of('a', 'b', 'c', 'd')->disable('b')->disable('c')->disable('d');
        self::assertSame('a', $ring->previous()->current(), 'sole enabled wraps to self');
    }

    /**
     * next() wraps correctly through a long chain of disabled regions.
     */
    public function testNextWrapsThroughDisabledChain(): void
    {
        $ring = FocusRing::of('a', 'b', 'c', 'd')->disable('b')->disable('c')->disable('d');
        self::assertSame('a', $ring->next()->current(), 'sole enabled wraps to self');
    }

    /**
     * next() from a disabled first region lands on the first enabled after it
     * (the second region in a 3-element ring). This exercises the "current is
     * disabled, find next enabled" loop branch.
     */
    public function testNextSkipsDisabledFirstToLandOnSecond(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('a')->disable('a');
        self::assertSame('b', $ring->next()->current());
    }

    /**
     * With 4 regions, disabling the first two causes next() to land on the
     * third (first enabled after both disabled). This verifies the disabled-
     * current loop branch runs to offset=2.
     */
    public function testNextSkipsDisabledFirstAndSecondToLandOnThird(): void
    {
        $ring = FocusRing::of('a', 'b', 'c', 'd')->focus('a')->disable('a')->disable('b');
        self::assertSame('c', $ring->next()->current());
    }

    /**
     * Edge: three regions, focus on middle, disable the last.
     * previous() should land on the first (skipping disabled last).
     */
    public function testPreviousSkipsDisabledLastToLandOnFirst(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('c');
        self::assertSame('a', $ring->previous()->current());
    }

    // ─── reorder() × disabled set ──────────────────────────────────────────

    /** Regression: reorder() must not leak the flag of an id it drops. */
    public function testReorderDroppingDisabledIdLeavesNoPhantomFlag(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b')->reorder('a', 'c');

        self::assertSame(['a', 'c'], $ring->ids());
        self::assertSame([], $ring->disabledIds());
        self::assertSame(0, $ring->disabledCount());
        self::assertSame(2, $ring->enabledCount());
        self::assertSame(count($ring->enabledIds()), $ring->enabledCount());
        self::assertSame(
            '{"ids":["a","c"],"focused":"a","index":0,"disabled":[]}',
            json_encode($ring, JSON_THROW_ON_ERROR),
        );
        self::assertCacheConsistent($ring);
    }

    /** A region dropped while disabled and re-added by reorder() comes back enabled, like register(). */
    public function testReorderReAddingDroppedDisabledIdReEnablesIt(): void
    {
        $viaReorder = FocusRing::of('a', 'b', 'c')->disable('b')->reorder('a', 'c')->reorder('a', 'b', 'c');
        $viaRegister = FocusRing::of('a', 'b', 'c')->disable('b')->unregister('b')->register('b');

        self::assertTrue($viaReorder->isEnabled('b'));
        self::assertTrue($viaRegister->isEnabled('b'));
        self::assertCacheConsistent($viaReorder);
    }

    /** A disabled id that survives the reorder keeps its flag at its new position. */
    public function testReorderKeepsDisabledFlagOnSurvivingIds(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b')->reorder('b', 'c', 'a', 'd');

        self::assertSame(['b'], $ring->disabledIds());
        self::assertTrue($ring->isEnabled('d'), 'an id new to the ring is enabled');
        self::assertSame('a', $ring->current());
        self::assertSame('d', $ring->next()->current());
        self::assertSame('c', $ring->next()->next()->current(), 'wrapping past the end skips the moved disabled id');
        self::assertCacheConsistent($ring);
    }

    /**
     * Fallback law: when the focused region is dropped, reorder() must not land
     * on a disabled head — the same wall focus() refuses. It advances to the
     * first ENABLED survivor.
     */
    public function testReorderFallbackSkipsDisabledHeadToFirstEnabled(): void
    {
        $ring = FocusRing::of('x', 'a', 'b')->disable('a')->reorder('a', 'b');

        self::assertSame('b', $ring->current(), 'the fallback skips the disabled head');
        self::assertSame(1, $ring->index());
        self::assertTrue($ring->isEnabled('b'));
        self::assertCacheConsistent($ring);
    }

    /** Polarity pair: with an enabled head there is no wall to skip, index 0 wins. */
    public function testReorderFallbackLandsOnEnabledHeadDirectly(): void
    {
        $ring = FocusRing::of('x', 'a', 'b')->disable('b')->reorder('a', 'b');

        self::assertSame('a', $ring->current());
        self::assertSame(0, $ring->index());
        self::assertCacheConsistent($ring);
    }

    /**
     * Exhaustive-disabled edge: every survivor is disabled, so no enabled landing
     * exists. Focus parks at index 0 — a legitimate parked-on-disabled state,
     * the same one disable() leaves behind (it never moves focus).
     */
    public function testReorderFallbackOnExhaustivelyDisabledSurvivorsParksAtZero(): void
    {
        $ring = FocusRing::of('x', 'a', 'b')->disable('a')->disable('b')->reorder('a', 'b');

        self::assertSame('a', $ring->current());
        self::assertSame(0, $ring->index());
        self::assertSame(0, $ring->enabledCount());
        self::assertSame($ring, $ring->next(), 'traversal is a no-op while nothing is enabled');
        self::assertCacheConsistent($ring);
    }

    public function testReorderChurnKeepsBookkeepingConsistent(): void
    {
        $ring = FocusRing::of('a', 'b', 'c', 'd')->disable('b')->disable('d');
        $orders = [['d', 'c', 'b', 'a'], ['a', 'c'], ['c', 'e', 'b', 'a'], ['e'], ['b', 'e']];

        foreach ($orders as $order) {
            $ring = $ring->reorder(...$order);
            self::assertSame($order, $ring->ids());
            self::assertCacheConsistent($ring);
        }
    }

    // ─── numeric-string ids ────────────────────────────────────────────────

    /** Regression: PHP key coercion must not turn "1" into int(1). */
    public function testJsonSerializeKeepsNumericStringDisabledIdsAsStrings(): void
    {
        $ring = FocusRing::of('0', '1', '2')->disable('1');

        self::assertSame(['1'], $ring->jsonSerialize()['disabled']);
        self::assertSame(
            '{"ids":["0","1","2"],"focused":"0","index":0,"disabled":["1"]}',
            json_encode($ring, JSON_THROW_ON_ERROR),
        );
    }

    public function testNumericStringIdsDedupeByExactString(): void
    {
        self::assertSame(['1', '01', '1.0'], FocusRing::of('1', '01', '1', '1.0')->ids());
        self::assertSame(['2', '02'], FocusRing::new()->reorder('2', '02', '2')->ids());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate region id "7"');
        FocusRing::ofStrict('7', '07', '7');
    }

    /** A snapshot fed back through the public API rebuilds an equivalent ring. */
    public function testJsonSnapshotRoundTripsThroughPublicApi(): void
    {
        $original = FocusRing::of('10', 'grid', '2', 'side')
            ->focus('2')
            ->disable('10')
            ->disable('side');

        /** @var array{ids: list<string>, index: int, disabled: list<string>} $snapshot */
        $snapshot = json_decode(json_encode($original, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        $restored = FocusRing::of(...$snapshot['ids'])->focus($snapshot['ids'][$snapshot['index']]);
        foreach ($snapshot['disabled'] as $id) {
            $restored = $restored->disable($id);
        }

        self::assertSame($original->jsonSerialize(), $restored->jsonSerialize());
        self::assertSame($original->next()->current(), $restored->next()->current());
    }

    // ─── unregister() × disabled landing: focus must not strand ────────────

    public function testUnregisterFocusedRegionAdvancesPastDisabledSlot(): void
    {
        // 'a' is focused, 'b' disabled. Removing 'a' would keep the slot only
        // to park on the wall; the landing must skip past it onto 'c'.
        $ring = FocusRing::of('a', 'b', 'c')->disable('b')->unregister('a');

        self::assertSame(['b', 'c'], $ring->ids());
        self::assertSame('c', $ring->current(), 'lands past the disabled slot-taker');
        self::assertTrue($ring->isEnabled($ring->current() ?? ''));
        self::assertCacheConsistent($ring);
    }

    public function testUnregisterFocusedRegionWrapsAroundPastTrailingDisabledRun(): void
    {
        // b disabled; removing focused 'a' skips b, lands c, proving the walk
        // continues into the survivor list rather than clamping blindly.
        $ring = FocusRing::of('a', 'b', 'c', 'd')->disable('b')->unregister('a');

        self::assertSame('c', $ring->current());
        self::assertCacheConsistent($ring);
    }

    public function testUnregisterFocusedRegionWrapsToFirstEnabledAtTheEnd(): void
    {
        // Focused 'c' is last; after removal the slot is gone (clamped) and the
        // only enabled survivor sits BEFORE the slot — landing wraps to it.
        $ring = FocusRing::of('a', 'b', 'c')->disable('b')->focus('c')->unregister('c');

        self::assertSame(['a', 'b'], $ring->ids());
        self::assertSame('a', $ring->current(), 'wraps to the first enabled survivor');
        self::assertCacheConsistent($ring);
    }

    public function testUnregisterFocusedRegionWithNothingEnabledParksOnTheSlot(): void
    {
        // Every survivor disabled: nowhere enabled to go, so focus keeps the
        // (clamped) slot — the parked state traversal carries off later.
        $ring = FocusRing::of('a', 'b', 'c')
            ->focus('a')->disable('b')->disable('c')->unregister('a');

        self::assertSame('b', $ring->current());
        self::assertSame(0, $ring->enabledCount());
        self::assertSame($ring, $ring->next(), 'traversal is a no-op while nothing is enabled');
        self::assertCacheConsistent($ring);
    }

    public function testUnregisterLandingLeavesTraversalImmediatelyUsable(): void
    {
        // Consequence pin for the strand bug: after a landing that skipped a
        // disabled wall, the very next Tab moves again (it cannot be stuck).
        $ring = FocusRing::of('a', 'b', 'c', 'd')->disable('b')->unregister('a');
        self::assertSame('c', $ring->current());

        $ring = $ring->next();
        self::assertSame('d', $ring->current(), 'the landing did not strand traversal');
    }

    /**
     * Trap pin (SF-05): reorder remaps focus BY ID, so a parked focus on a
     * disabled region survives the remap still parked. Anyone "tidying" the
     * remap to route through the enabled wall would silently teleport parked
     * focus — that refactor must redden this pin rather than slip through on
     * green neighbours.
     */
    public function testReorderKeepsAParkedFocusParkedOnItsDisabledSurvivor(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('b')->reorder('b', 'c', 'a');

        self::assertSame('b', $ring->current(), 'the by-id remap ignores the enabled set: parked focus stays put');
        self::assertNull($ring->enabledIndex());
        self::assertCacheConsistent($ring);
    }

    // ─── reorder() no-op identity on an empty ring ─────────────────────────

    public function testReorderOnEmptyRingIsIdentity(): void
    {
        $empty = FocusRing::new();

        self::assertSame($empty, $empty->reorder(), 'emptying an empty ring changes nothing');
        self::assertSame($empty, $empty->reorder(...[]));
    }

    // ─── restore(): the clamped inverse of jsonSerialize() ─────────────────

    public function testRestoreRoundTripsEveryEmittedSnapshot(): void
    {
        $original = FocusRing::of('10', 'grid', '2', 'side')
            ->focus('2')
            ->disable('10')
            ->disable('side');

        /** @var array<array-key, mixed> $snapshot */
        $snapshot = json_decode(json_encode($original, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $restored = FocusRing::restore($snapshot);

        self::assertSame($original->jsonSerialize(), $restored->jsonSerialize());
        self::assertSame($original->next()->current(), $restored->next()->current());
        self::assertCacheConsistent($restored);
    }

    public function testRestoreClampsAStaleIndexInsteadOfCrashing(): void
    {
        // A snapshot from a longer session must load, not TypeError the
        // constructor at startup.
        $ring = FocusRing::restore(['ids' => ['a', 'b'], 'index' => 7]);

        self::assertSame('b', $ring->current(), 'index clamped into range');

        $negative = FocusRing::restore(['ids' => ['a', 'b'], 'index' => -5]);
        self::assertSame('a', $negative->current(), 'negative legacy index clamps to the head');
    }

    public function testRestoreOfEmptySnapshotBuildsEmptyRing(): void
    {
        self::assertSame(FocusRing::new()->jsonSerialize(), FocusRing::restore(['ids' => [], 'index' => -1])->jsonSerialize());
    }

    public function testRestorePrefersFocusedIdAndDegradesUnknownGracefully(): void
    {
        $byId = FocusRing::restore(['ids' => ['a', 'b', 'c'], 'focused' => 'b', 'index' => 0]);
        self::assertSame('b', $byId->current(), 'the id leg wins over the positional leg');

        $unknown = FocusRing::restore(['ids' => ['a', 'b'], 'focused' => 'gone', 'index' => 1]);
        self::assertSame('a', $unknown->current(), 'an unknown focused id degrades to the first region, not the stale index');
    }

    /**
     * The focus leg is gated on is_string() BEFORE the lookup, so any
     * non-string value — including ones PHP might loose-match against a
     * string id such as "1" — is ignored and the positional leg decides.
     */
    public function testRestoreIgnoresNonStringFocusedLegs(): void
    {
        $object = new \stdClass();

        foreach ([1, 0, true, false, 2.5, [], $object] as $focused) {
            $ring = FocusRing::restore(['ids' => ['1', 'a'], 'focused' => $focused, 'index' => 1]);

            self::assertSame(
                'a',
                $ring->current(),
                'non-string focus (' . get_debug_type($focused) . ') must fall through to the index leg',
            );
        }
    }

    public function testRestoreIntOneDoesNotLooseMatchStringOneId(): void
    {
        // The discriminating shape: string "1" IS a member of the id list, so
        // only a strict gate — never a loose comparison — keeps int 1 from
        // selecting it.
        $ring = FocusRing::restore(['ids' => ['1', 'a'], 'focused' => 1, 'index' => 1]);

        self::assertSame('a', $ring->current());
    }

    public function testRestoreRestoresAParkedFocus(): void
    {
        $restored = FocusRing::restore(['ids' => ['a', 'b', 'c'], 'focused' => 'b', 'index' => 1, 'disabled' => ['b']]);

        self::assertSame('b', $restored->current(), 'focus may land on a disabled region (parked)');
        self::assertFalse($restored->isEnabled('b'));
        self::assertNull($restored->enabledIndex());
        self::assertCacheConsistent($restored);
        self::assertSame(
            '{"ids":["a","b","c"],"focused":"b","index":1,"disabled":["b"]}',
            json_encode($restored, JSON_THROW_ON_ERROR),
        );
    }

    public function testRestoreDropsStaleAndMalformedDisabledEntries(): void
    {
        $restored = FocusRing::restore(['ids' => ['a', 'b'], 'disabled' => ['gone', 3, 'b', null]]);

        self::assertSame(['b'], $restored->disabledIds(), 'only registered string ids keep a flag');
        self::assertCacheConsistent($restored);
    }

    public function testRestoreDegradesNonIterableDisabledFailSoft(): void
    {
        // A hand-edited or truncated session file can carry a non-iterable
        // top-level "disabled". restore() is fail-soft for everything but
        // malformed ids, so the walk must degrade to "no flags" — never emit
        // a PHP warning for foreach() over a scalar.
        foreach (['grid', 42, 3.5, true] as $hostile) {
            $restored = FocusRing::restore(['ids' => ['a', 'b'], 'focused' => 'b', 'disabled' => $hostile]);

            self::assertSame([], $restored->disabledIds(), 'non-array disabled degrades to the spec');
            self::assertSame('b', $restored->current());
            self::assertCacheConsistent($restored);
        }
    }

    public function testRestoreRejectsMalformedIdLists(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FocusRing::restore() requires "ids" to be a list of strings');

        FocusRing::restore(['ids' => ['a', 3]]);
    }

    public function testRestoreRejectsNonListIds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FocusRing::restore() requires "ids" to be a list of strings');

        FocusRing::restore(['ids' => ['a' => 'x']]);
    }

    public function testRestoreDedupesIdsLikeOfDoes(): void
    {
        self::assertSame(['a', 'b'], FocusRing::restore(['ids' => ['a', 'b', 'a']])->ids());
    }

    public function testRestoreUnknownFocusSkipsDisabledHead(): void
    {
        $ring = FocusRing::restore(['ids' => ['a', 'b', 'c'], 'focused' => 'gone', 'disabled' => ['a']]);

        self::assertSame('b', $ring->current(), 'the fallback lands on the first enabled region, never teleports onto a disabled head');
        self::assertSame(0, $ring->enabledIndex());
        self::assertCacheConsistent($ring);
    }

    public function testRestoreNoFocusLegHonorsTheEnabledWall(): void
    {
        $ring = FocusRing::restore(['ids' => ['a', 'b'], 'disabled' => ['a']]);

        self::assertSame('b', $ring->current(), 'a snapshot with no focus leg defaults onto the first enabled region');
        self::assertCacheConsistent($ring);
    }

    public function testRestoreExhaustivelyDisabledFallbackParksAtZero(): void
    {
        $ring = FocusRing::restore(['ids' => ['a', 'b'], 'focused' => 'zz', 'disabled' => ['a', 'b']]);

        self::assertSame('a', $ring->current(), 'index 0 is the legitimate parked state when nothing is enabled');
        self::assertNull($ring->enabledIndex());
        self::assertCacheConsistent($ring);
    }

    public function testRestoreWithoutIdsKeyFallsThroughToEmptyRing(): void
    {
        // A snapshot file that lost its "ids" leg entirely (truncated write,
        // hand-edited to nothing) is the `?? []` fall-through, not a throw:
        // the empty ring is what fromJson() callers rebuild their defaults on.
        $ring = FocusRing::restore([]);

        self::assertSame(FocusRing::new()->jsonSerialize(), $ring->jsonSerialize());
        self::assertTrue($ring->isEmpty());
        self::assertNull($ring->current());
        self::assertSame(-1, $ring->index());
    }

    public function testRestoreRejectsScalarIdsOnTheNotAnArrayLeg(): void
    {
        // A scalar "ids" (json_decode of {"ids":"abc"}) must hit the top-level
        // !is_array guard BEFORE the element walk, so the message is the
        // generic one — no offset/type suffix. assertSame on the full string
        // is what distinguishes this leg from the element-level throw, whose
        // message shares the same prefix (expectExceptionMessage would match
        // both).
        try {
            FocusRing::restore(['ids' => 'abc']);
            self::fail('scalar ids must throw InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertSame(
                'FocusRing::restore() requires "ids" to be a list of strings',
                $e->getMessage(),
                'the !is_array leg answers without the offset/type suffix',
            );
        }
    }

    public function testRestoreIgnoresStringIndexAndRoutesThroughTheEnabledWall(): void
    {
        // The positional leg is gated on is_int(), so a stringified index
        // (yaml/ini round-trips hand '2' as text) never enters the clamp — it
        // falls to the enabled-wall route instead. Without the gate, '2'
        // would loose-compare its way onto region 'c'.
        $plain = FocusRing::restore(['ids' => ['a', 'b', 'c'], 'index' => '2']);

        self::assertSame('a', $plain->current(), 'a string index is ignored: first region, not the clamped "2"');

        // And the route it lands on is the enabled wall, not a bare zero:
        // with a disabled head the fallback must skip it.
        $walled = FocusRing::restore(['ids' => ['a', 'b', 'c'], 'disabled' => ['a'], 'index' => '2']);

        self::assertSame('b', $walled->current(), 'the string index falls through to the enabled-wall route');
        self::assertSame(0, $walled->enabledIndex());
        self::assertCacheConsistent($walled);
    }

    // ─── fromJson(): the guarded decode convenience ────────────────────────

    public function testFromJsonRoundTripsThePersistedSnapshot(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('c');
        $decoded = FocusRing::fromJson(json_encode($ring));

        self::assertNotNull($decoded);
        self::assertSame($ring->jsonSerialize(), $decoded->jsonSerialize(), 'the round trip preserves the full spec incl. flags');
        self::assertSame('b', $decoded->current());
    }

    public function testFromJsonAnswersNullForRot(): void
    {
        // Text that does not decode to an array is expected disk rot — the
        // guard the README recipe used to hand-assemble.
        foreach (['', 'not json', '5', 'null', '"str"'] as $rot) {
            self::assertNull(FocusRing::fromJson($rot), $rot);
        }
    }

    public function testFromJsonStillThrowsOnStructuredNonsense(): void
    {
        // Documented split: parses to an array, but broken ids are a
        // producer-side bug — restore() keeps its guarantee.
        $this->expectException(InvalidArgumentException::class);

        FocusRing::fromJson('{"ids":5}');
    }

    // ─── nextOf() / previousOf(): pure traversal queries ───────────────────

    public function testNextOfAndPreviousOfMirrorTraversalWithoutMovingFocus(): void
    {
        $ring = FocusRing::of('a', 'b', 'c');

        self::assertSame('c', $ring->nextOf('b'));
        self::assertSame('a', $ring->nextOf('c'), 'wraps like next()');
        self::assertSame('a', $ring->previousOf('b'));
        self::assertSame('c', $ring->previousOf('a'), 'wraps like previous()');
        self::assertSame('a', $ring->current(), 'the query never moves focus');
    }

    public function testPeekAnswersAgreeWithTheMovers(): void
    {
        $parked = FocusRing::of('a', 'b', 'c')->focus('a')->disable('a');
        self::assertSame('b', $parked->peekNext(), 'a parked focus peeks to the nearest enabled ahead');
        self::assertSame('b', $parked->next()->current(), 'peek names exactly where next() lands');
        self::assertSame('c', $parked->peekPrevious(), 'behind a parked head wraps to the tail');
        self::assertSame('c', $parked->previous()->current());
        self::assertSame('a', $parked->current(), 'peeking never moved focus');

        $sole = FocusRing::of('a', 'b')->focus('a')->disable('b');
        self::assertSame('a', $sole->peekNext(), 'nowhere to move: the no-op shape answers the current id');
        self::assertSame($sole, $sole->next(), 'the mover agrees the step is a no-op');

        self::assertSame('a', FocusRing::of('a', 'b')->focus('b')->peekNext(), 'wraps like the mover');

        $empty = FocusRing::new();
        self::assertNull($empty->peekNext());
        self::assertNull($empty->peekPrevious());
    }

    public function testNextOfSkipsDisabledRegions(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b');

        self::assertSame('c', $ring->nextOf('a'), 'steps past the wall');
        self::assertSame('a', $ring->previousOf('c'));
    }

    public function testNextOfFromAParkedDisabledFocusCarriesItOff(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->focus('b')->disable('b');

        self::assertSame('c', $ring->nextOf('b'));
        self::assertSame('a', $ring->previousOf('b'));
    }

    public function testNextOfAnswersWithItselfWhenThereIsNowhereToGo(): void
    {
        $sole = FocusRing::of('a', 'b')->disable('b');
        self::assertSame('a', $sole->nextOf('a'), 'sole enabled mirrors the next() no-op');
        self::assertSame('a', $sole->previousOf('a'));

        $allOff = FocusRing::of('a', 'b')->disable('a')->disable('b');
        self::assertSame('a', $allOff->nextOf('a'), 'nothing enabled mirrors the no-op too');
    }

    public function testNextOfIsNullForUnregisteredIds(): void
    {
        $ring = FocusRing::of('a', 'b');

        self::assertNull($ring->nextOf('gone'));
        self::assertNull($ring->previousOf('gone'));
    }

    // ─── enabledIndex() / focusFirst() / focusLast() ───────────────────────

    public function testEnabledIndexCountsOnlyEnabledRegions(): void
    {
        $ring = FocusRing::of('a', 'b', 'c', 'd')->disable('b');

        self::assertSame(0, $ring->focus('a')->enabledIndex());
        self::assertSame(1, $ring->focus('c')->enabledIndex());
        self::assertSame(2, $ring->focus('d')->enabledIndex(), "'d' is third among enabled, despite being fourth registered");
    }

    public function testEnabledIndexIsNullWhenParkedOrEmpty(): void
    {
        self::assertNull(FocusRing::new()->enabledIndex(), 'empty ring has no ordinal');

        $parked = FocusRing::of('a', 'b')->focus('b')->disable('b');
        self::assertNull($parked->enabledIndex(), 'focus on a disabled region is not among the enabled');
    }

    public function testIsParkedNamesTheDisabledFocusStateInOneCall(): void
    {
        self::assertTrue(
            FocusRing::of('a', 'b')->focus('b')->disable('b')->isParked(),
            'disable() on the focused id parks it',
        );
        self::assertTrue(
            FocusRing::of('a', 'b')->focus('a')->disable('b')->unregister('a')->isParked(),
            'unregister() onto an all-disabled survivor parks it too',
        );
        self::assertTrue(
            FocusRing::restore(['ids' => ['a', 'b'], 'focused' => 'b', 'disabled' => ['b']])->isParked(),
            'a restored spec can carry a parked focus',
        );

        self::assertFalse(FocusRing::of('a', 'b')->isParked(), 'fresh focus is never parked');
        self::assertFalse(FocusRing::new()->isParked(), 'the empty ring parks nothing: there is no focus to park');
        self::assertFalse(
            FocusRing::of('a')->disable('b')->isParked(),
            'a sole enabled region is not parked even when others are off',
        );
    }

    public function testFocusFirstAndLastSkipDisabledEnds(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('a')->disable('c');

        self::assertSame('b', $ring->focusFirst()->current(), 'skips the disabled head');
        self::assertSame('b', $ring->focusLast()->current(), 'skips the disabled tail');

        $open = FocusRing::of('a', 'b', 'c');
        self::assertSame('c', $open->focusLast()->current());
        self::assertSame('a', $open->focusLast()->focusFirst()->current());
    }

    public function testFocusFirstAndLastAreIdentityWhenAlreadyThereOrNothingEnabled(): void
    {
        $ring = FocusRing::of('a', 'b');
        self::assertSame($ring, $ring->focusFirst(), 'already at the head');

        $last = $ring->focusLast();
        self::assertSame($last, $last->focusLast(), 'already at the tail');

        $allOff = FocusRing::of('a', 'b')->disable('a')->disable('b');
        self::assertSame($allOff, $allOff->focusFirst());
        self::assertSame($allOff, $allOff->focusLast());
    }

    // ─── ofStrict() error-message hardening ────────────────────────────────

    public function testOfStrictErrorMessageCannotSmuggleControlBytes(): void
    {
        $hostile = chr(27) . '[31;1mPOW' . chr(7) . 'ed';

        try {
            FocusRing::ofStrict($hostile, 'x', $hostile);
            self::fail('expected the duplicate to throw');
        } catch (InvalidArgumentException $e) {
            self::assertStringNotContainsString(chr(27), $e->getMessage());
            self::assertStringNotContainsString(chr(7), $e->getMessage());
            self::assertStringContainsString('\033', $e->getMessage(), 'control bytes arrive as printable escapes');
        }

        // Raw C1 is not C0: chr(0x9b) . 'H' is a complete 8-bit cursor-motion
        // sequence, and today's $hostile above cannot discriminate it.
        $c1 = 'pa' . chr(0x9b) . 'Hnel';

        try {
            FocusRing::ofStrict($c1, 'x', $c1);
            self::fail('expected the duplicate to throw');
        } catch (InvalidArgumentException $e) {
            self::assertStringNotContainsString(chr(0x9b), $e->getMessage(), 'raw C1 must not survive either');
            self::assertStringContainsString('\233', $e->getMessage(), 'C1 arrives as an octal escape');
        }
    }

    public function testOfStrictErrorMessageClipsAbsurdlyLongIds(): void
    {
        $long = str_repeat('y', 200);

        try {
            FocusRing::ofStrict($long, 'x', $long);
            self::fail('expected the duplicate to throw');
        } catch (InvalidArgumentException $e) {
            self::assertLessThan(200, strlen($e->getMessage()));
            self::assertStringContainsString('...', $e->getMessage());
        }
    }

    public function testOfStrictClipNeverSplitsAMultiByteCharacter(): void
    {
        // U+2FA1 survives the escape as raw bytes (no byte of \xe2\xbe\xa1 sits in
        // the escaped range), so a fixed 79-byte cut would dangle half of glyph
        // 27 and put invalid UTF-8 into a terminal-rendered error.
        $glyph = "\u{2FA1}";
        $id = str_repeat($glyph, 30);

        try {
            FocusRing::ofStrict($id, 'x', $id);
            self::fail('expected the duplicate to throw');
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            self::assertStringContainsString(str_repeat($glyph, 26) . '...', $msg, 'the clip lands on a character edge');
            self::assertSame(1, preg_match('//u', $msg), 'the clipped message must stay valid UTF-8');
            self::assertStringNotContainsString(str_repeat($glyph, 27), $msg, 'the half character must not survive');
        }

        $ascii = str_repeat('y', 100);

        try {
            FocusRing::ofStrict($ascii, 'x', $ascii);
            self::fail('expected the duplicate to throw');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString(str_repeat('y', 79) . '...', $e->getMessage(), 'ASCII still clips at the byte budget');
        }
    }

    public function testDescribeIdEchoesNonUtf8HostileIdsFullyEscaped(): void
    {
        // A lone continuation byte (\xa9) survives the control/C1 escape list
        // raw and would leave the whole message invalid UTF-8 at ANY clip
        // position; the id must come back as pure printable ASCII instead,
        // with the clip still refusing to cut inside an escape.
        $id = "\xA9" . str_repeat('y', 70) . "\xE2\xBE";

        try {
            FocusRing::ofStrict($id, 'x', $id);
            self::fail('expected the duplicate to throw');
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            self::assertSame(1, preg_match('//u', $msg), 'the message must be valid UTF-8 whatever the id smuggled');
            self::assertSame(1, preg_match('/^[\x20-\x7e]*$/', $msg), 'high bytes must all come back octal-escaped');
            self::assertStringContainsString('\251' . str_repeat('y', 70) . '\342...', $msg, 'complete escapes survive the clip; \276 is dropped whole');
            self::assertStringNotContainsString('\27', $msg, 'no partial escape tail may survive');
        }
    }

    public function testDescribeIdClipNeverStrandsAnOctalEscapeTail(): void
    {
        // \x1f escapes to the four bytes \037; the old fixed-79 cut dangled
        // "\03" before the ellipsis, so a host that reinterprets escapes (or a
        // reader) saw a truncated control sequence. The clip must walk out of
        // the escape entirely.
        $id = str_repeat('y', 76) . "\x1f" . str_repeat('y', 10);

        try {
            FocusRing::ofStrict($id, 'x', $id);
            self::fail('expected the duplicate to throw');
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            self::assertStringContainsString(str_repeat('y', 76) . '...', $msg, 'the escape is dropped whole, not half-kept');
            self::assertStringNotContainsString('\\0', $msg, 'no stranded \, \d or \dd tail');
        }
    }

    public function testDescribeIdEscapesNonUtf8BelowTheClipBudgetToo(): void
    {
        // The invalid-UTF-8 guard is not a clip concern: a short hostile id
        // reaches the message raw under the byte budget.
        try {
            FocusRing::ofStrict("\xA9abc", 'x', "\xA9abc");
            self::fail('expected the duplicate to throw');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('"\251abc"', $e->getMessage(), 'the whole id echoes fully escaped');
        }
    }

    public function testDescribeIdClipBoundaryAtTheExact80Edge(): void
    {
        // The budget is `strlen($id) <= 80` (IdDescriptor::describe). Every
        // other hostile-id case feeds 100/200-byte inputs that clip either
        // way, so a one-character regression (`<` for `<=`, or the budget
        // sliding to 79) is invisible — pin the edge itself: 79 and 80 land
        // whole, 81 clips on the documented budget.
        foreach ([str_repeat('y', 79), str_repeat('y', 80)] as $id) {
            try {
                FocusRing::ofStrict($id, 'x', $id);
                self::fail('expected the duplicate to throw');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('"' . $id . '"', $e->getMessage(), 'ids at or below the 80-byte budget land unclipped');
                self::assertStringNotContainsString('...', $e->getMessage(), 'no ellipsis may appear under the budget');
            }
        }

        $over = str_repeat('y', 81);

        try {
            FocusRing::ofStrict($over, 'x', $over);
            self::fail('expected the duplicate to throw');
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            self::assertStringContainsString(str_repeat('y', 79) . '...', $msg, 'the 81-byte id clips on the documented budget');
            self::assertStringNotContainsString($over, $msg, 'the full 81-byte id must not survive the clip');
        }
    }

    // ─── ofEnum (sugar-focus-024) ──────────────────────────────────────────

    /**
     * The enum-cycle adapter: ids are the case VALUES in DECLARATION order —
     * RingTestPane's cases are deliberately spelled in neither alphabetical
     * nor value-sorted order, so a refactor that sorted either way reddens
     * this pin. The built ring must also be the byte-identical snapshot of
     * the hand-unpacked `of(...$case->value)` ring it replaces, and traverse
     * the same.
     */
    public function testOfEnumBuildsRingInDeclarationOrder(): void
    {
        $ring = FocusRing::ofEnum(RingTestPane::class);

        self::assertSame(['grid', 'sidebar', 'filter'], $ring->ids(), 'declaration order, not sorted');
        self::assertSame('grid', $ring->current());
        self::assertSame(0, $ring->index());
        self::assertSame(
            json_encode(FocusRing::of('grid', 'sidebar', 'filter'), JSON_THROW_ON_ERROR),
            json_encode($ring, JSON_THROW_ON_ERROR),
            'the adapter ring is byte-identical to the hand-unpacked of() ring',
        );
        self::assertSame('sidebar', $ring->next()->current());
        self::assertSame('filter', $ring->previous()->current(), 'wraps backward like of()');

        // A caseless enum (legal since PHP 8.2) builds the empty ring, the
        // same answer of() gives with no ids.
        $empty = FocusRing::ofEnum(RingTestEmpty::class);
        self::assertSame([], $empty->ids());
        self::assertTrue($empty->isEmpty());
        self::assertNull($empty->current());

        self::assertCacheConsistent($ring, 'ofEnum build');
    }

    /**
     * Every refusal names the offending class through IdDescriptor with a
     * FIXED sentence: int-backed cases are refused, not coerced to "1"-style
     * ids; a unit enum, a plain class and an unloaded name all fail the
     * backed-enum door; and an interface that merely extends BackedEnum
     * reaches the named refusal instead of a fatal ::cases() Error. Hostile
     * bytes in the passed string are octal-escaped, never echoed raw.
     */
    public function testOfEnumRefusesNonStringBackedClassesWithFixedMessages(): void
    {
        $cases = [
            RingTestIntPane::class => 'FocusRing::ofEnum() requires string-backed cases, "%s" is int-backed',
            RingTestUnit::class => 'FocusRing::ofEnum() requires a backed enum class, "%s" is not one',
            RingTestPlain::class => 'FocusRing::ofEnum() requires a backed enum class, "%s" is not one',
            'No\\Such\\Klass' => 'FocusRing::ofEnum() requires a backed enum class, "%s" is not one',
            RingTestBackedInterface::class => 'FocusRing::ofEnum() requires a backed enum class, "%s" is not one',
        ];
        foreach ($cases as $class => $template) {
            try {
                FocusRing::ofEnum($class);
                self::fail("expected $class to be refused");
            } catch (InvalidArgumentException $e) {
                self::assertSame(sprintf($template, $class), $e->getMessage(), "exact sentence for $class");
            }
        }

        try {
            FocusRing::ofEnum("Bad\x1bName");
            self::fail('expected the hostile name to be refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Bad\033Name', $e->getMessage(), 'IdDescriptor escapes, never echoes raw');
        }
    }

    // ─── Countable ─────────────────────────────────────────────────────────

    /** Regression: count($ring) must work, not throw a TypeError. */
    public function testRingIsCountable(): void
    {
        $ring = FocusRing::of('a', 'b', 'c')->disable('b');

        self::assertInstanceOf(Countable::class, $ring);
        self::assertCount(3, $ring);
        self::assertSame(3, count($ring));
        self::assertSame(0, count(FocusRing::new()));
    }
}

/**
 * The ofEnum pins' test-local enum: case order is deliberately neither
 * alphabetical by name nor by value, so a build that sorted either way
 * reddens the declaration-order pin. File-local types are exempt from the
 * one-type-per-file law (the PSR-4 gate reads src/ only) and are used by no
 * other test file (the cross-file gate).
 */
enum RingTestPane: string
{
    case Grid = 'grid';
    case Sidebar = 'sidebar';
    case Filter = 'filter';
}

/** A caseless string-backed enum (legal since PHP 8.2) — the empty-ring leg. */
enum RingTestEmpty: string
{
}

/** int-backed: refused, not coerced — "1" is an id no caller wrote. */
enum RingTestIntPane: int
{
    case Grid = 1;
    case Sidebar = 2;
}

/** A unit enum: no values at all, so it fails the backed-enum door. */
enum RingTestUnit
{
    case Grid;
}

/** A plain class passed through the runtime-unenforced class-string door. */
final class RingTestPlain
{
}

/** An interface extending BackedEnum: is_subclass_of() is true, ::cases() would fatal. */
interface RingTestBackedInterface extends BackedEnum
{
}
