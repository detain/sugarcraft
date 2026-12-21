<?php

declare(strict_types=1);

namespace SugarCraft\TreeList\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\TreeList\FilterState;
use SugarCraft\TreeList\Model;

/**
 * The filter state machine, pinned on the Model doors that move it.
 *
 * sugar-treelist-023 deleted the two enum tautologies this file used to
 * carry: each assigned one case, then matched over BOTH with arms returning
 * the literal it had just asserted — green under a rename, a case deletion or
 * a full behavior inversion. testAllCases went with them (see its note
 * below): what had no direct pin was the transition pair the enum exists to
 * name, so this file now pins exactly that.
 */
final class FilterStateTest extends TestCase
{
    /**
     * The ladder the enum docblock and README:29 promise: null (never moved)
     * → filtering (a predicate installed) → unfiltered (a real clear).
     *
     * sugar-treelist-023: the legs overlap ModelTest's own door tests (a
     * filter clone at :324, a restore at :354, the 036 no-op arm at :3883)
     * because those pins are scattered across door narratives; the whole
     * machine as ONE transition table — including the null-vs-unfiltered line
     * sugar-treelist-036 drew — lived nowhere. Kept deliberately, not
     * re-derived per door.
     *
     * The dropped testAllCases (assertCount(2, FilterState::cases())) had a
     * strictly stronger twin in ModelTest::testFilterStateMachineIsExactlyThe
     * TwoDisclosedCases (sugar-treelist-017), which asserts the ORDERED case
     * list; keeping the weaker copy here would have been the only signal this
     * file had left, so the enum surface is pinned there and not here.
     */
    public function testFilterDoorsWalkTheDocumentedStateLadder(): void
    {
        $m = Model::new()->withItemsFromArray(['apple', 'banana', 'cherry']);

        // Never touched by a filter door: the slot is empty, not "unfiltered".
        $this->assertNull($m->filterState(), 'filterState() !== null means a door CHANGED filtering');

        // unfiltered → filtering: installing a predicate records the state.
        $filtered = $m->withFilterFn(static fn (\Stringable $v): bool => \str_starts_with((string) $v, 'b'));
        $this->assertSame(FilterState::filtering, $filtered->filterState());
        $this->assertNull($m->filterState(), 'the receiver keeps the state it had (immutability)');

        // filtering → unfiltered: a real clear is what records unfiltered.
        $cleared = $filtered->withoutFilter();
        $this->assertNotSame($filtered, $cleared, 'a real clear mints a clone');
        $this->assertSame(FilterState::unfiltered, $cleared->filterState());

        // The from-null legs: the identity arm is a zero-clone no-op that
        // establishes nothing (sugar-treelist-036, doc route).
        $this->assertSame($m, $m->withoutFilter(), 'withoutFilter() on a never-filtered model is $this');
        $this->assertNull($m->withoutFilter()->filterState(), 'and it records no state');
        $this->assertSame($m, $m->withoutFuzzyFilter(), 'the fuzzy clear delegates to the same arm');
        $this->assertNull($m->withoutFuzzyFilter()->filterState());
    }

    /**
     * sugar-treelist-023: the one leg of the pair with no direct assertSame
     * anywhere in the suite. ModelTest's withoutFuzzyFilter test pinned the
     * RESTORE (length, cursor re-anchor) and never the recorded state, so the
     * fuzzy door's own transition back to unfiltered was only implied by its
     * delegation to withoutFilter().
     */
    public function testWithoutFuzzyFilterFromFilteringRecordsUnfiltered(): void
    {
        $m = Model::new()->withItemsFromArray(['apple', 'apricot', 'banana']);

        $hits = $m->withFuzzyFilter('ap');
        $this->assertSame(FilterState::filtering, $hits->filterState());
        $this->assertSame('ap', $hits->filterQuery(), 'the fuzzy door names its query (sugar-treelist-018)');

        $restored = $hits->withoutFuzzyFilter();
        $this->assertNotSame($hits, $restored, 'a fuzzy clear from filtering is a real clear, not the no-op arm');
        $this->assertSame(FilterState::unfiltered, $restored->filterState());
        $this->assertNull($restored->filterQuery(), 'the clear drops the query the empty frame would echo');
    }
}
