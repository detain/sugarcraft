<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SugarCraft\Fuzzy\Matcher\SahilmMatcher;
use SugarCraft\QuickPick\FilteredItem;
use SugarCraft\QuickPick\Item;
use SugarCraft\QuickPick\QuickPick;

/**
 * P2-10 (AUD §7 rank 59): when a keystroke EXTENDS the previous filter, the
 * substring walk may seed itself from the last pass's survivor list instead of
 * re-walking the whole corpus — but only when the result is provably identical.
 *
 * The soundness law the pins below defend: the fold is context-free per
 * codepoint (mb_strtolower), so the folded previous needle is a prefix of the
 * folded new needle, so every true hit of the new needle was already a hit of
 * the old one — the survivor list is a superset of the new true-hit set. Any
 * implementation that narrows outside those bounds (seeding from
 * anchor-passed items only, from fn-passed items only, from a SHORTENED
 * needle's list, or from a stale corpus after withItems) drops or keeps
 * survivors a full walk would not, and reddens one of the parity legs here.
 */
final class NarrowingParityTest extends TestCase
{
    /** @return list<Item> */
    private function narrowingCorpus(): array
    {
        return [
            new FilteredItem(1, 'apple pie'),
            new FilteredItem(2, 'Pineapple jam'),
            new FilteredItem(3, 'grape'),
            new FilteredItem(4, 'GRAPEfruit'),
            new FilteredItem(5, 'grape'),
            new FilteredItem(6, 'cherry pie'),
            new FilteredItem(7, 'Éclair'),
            new FilteredItem(8, 'naïve date'),
            new FilteredItem(9, '日本語'),
            new FilteredItem(10, 'elderberry'),
        ];
    }

    /** @return list<string> */
    private function valuesOf(QuickPick $pick): array
    {
        return array_map(static fn(Item $item): string => $item->value(), $pick->items());
    }

    private function readState(QuickPick $pick, string $name): mixed
    {
        $property = new ReflectionProperty(QuickPick::class, $name);

        return $property->getValue($pick);
    }

    /**
     * @return array<string, array{0: list<string>}>
     */
    public static function extensionNeedles(): array
    {
        return [
            // ASCII prefix growth through an anchor boundary.
            'apple'  => [['a'], ['ap'], ['app'], ['appl'], ['apple']],
            // Late-position hits: 'gr' seeds a set that 'gra' narrows twice.
            'grape'  => [['g'], ['gr'], ['gra'], ['grap'], ['grape']],
            // Mid-word anchors get DROPPED, not rejected: 'err' and 'ry' live
            // inside cherry/elderberry past the half-length anchor line.
            'drop'   => [['e'], ['er'], ['err'], ['erre']],
            // Multi-byte fold: É and ñ match through their lowercased forms.
            'accent' => [['É'], ['Éc'], ['Écl'], ['Écla']],
            // CJK growth — codepoint-by-codepoint, not byte-by-byte.
            'cjk'    => [['日'], ['日本'], ['日本語']],
            // Whole-needle hit inside a longer label ('pie' at two positions).
            'pie'    => [['p'], ['pi'], ['pie']],
            // A terminal extension that empties the list.
            'doomed' => [['g'], ['gr'], ['gro']],
        ];
    }

    /**
     * Char-by-char typing (each keystroke narrowing from the last survivor
     * list) must answer EXACTLY like one whole-string type() on a fresh
     * instance — same order, same duplicates, same anchor census.
     */
    public function testIncrementalNarrowingMatchesAWholeStringFilterPass(): void
    {
        foreach (self::extensionNeedles() as $case => $steps) {
            $whole = QuickPick::new($this->narrowingCorpus());
            $whole = $whole->type(implode('', array_map(static fn(array $step): string => $step[0], $steps)));

            $incremental = QuickPick::new($this->narrowingCorpus());
            foreach ($steps as [$char]) {
                $incremental = $incremental->type($char);
            }

            $this->assertSame(
                $this->valuesOf($whole),
                $this->valuesOf($incremental),
                "case $case: survivor order diverged from the full-corpus walk"
            );
            $this->assertSame(
                $this->readState($whole, 'anchorDropped'),
                $this->readState($incremental, 'anchorDropped'),
                "case $case: anchor census diverged from the full-corpus walk"
            );
            $this->assertSame(
                $whole->itemCount(),
                $incremental->itemCount(),
                "case $case: survivor count diverged"
            );
        }
    }

    /**
     * State pin: after each extending keystroke the seed is the CURRENT full
     * hit set — narrowFrom equals the filter text, and the survivor orders
     * shrink monotonically (subset, ascending) while hits are dropped.
     */
    public function testTheSeedTracksTheCurrentNeedleAndOnlyShrinks(): void
    {
        $pick = QuickPick::new($this->narrowingCorpus());

        // Exact expected survivor sets, by corpus order, for each step —
        // derived from the table in narrowingCorpus() above. Pinning the full
        // list (not just sizes) catches a seed narrowed WRONG: anchor-gated
        // survivors, fn-gated survivors, or a mis-ordered re-walk.
        $expected = [
            'e'    => [0, 1, 2, 3, 4, 5, 7, 9],
            'er'   => [5, 9],
            'err'  => [5, 9],
            'erre' => [],
        ];

        $previous = null;
        foreach ($expected as $text => $orders) {
            $pick      = $pick->type($text === 'e' ? 'e' : substr($text, -1));
            $survivors = $this->readState($pick, 'narrowOrders');

            $this->assertSame($text, $this->readState($pick, 'narrowFrom'));
            $this->assertSame($text, $pick->filterText());
            $this->assertSame($orders, $survivors, "seed after typing to $text");
            if ($previous !== null) {
                $this->assertEmpty(
                    array_diff($survivors, $previous),
                    "seed for $text escaped the previous pass's survivor set"
                );
            }
            $previous = $survivors;
        }
    }

    /**
     * Shortening NEVER narrows from the longer list: backspace re-walks the
     * corpus and the widened answer must equal a full walk of the shorter
     * needle, including everything the dropped characters had excluded.
     */
    public function testBackspaceWidensThroughAFullWalkAndReExtensionStaysExact(): void
    {
        $wide = QuickPick::new($this->narrowingCorpus())->type('app');
        $pick = $wide->backspace()->backspace(); // 'a'

        $this->assertSame($this->valuesOf(QuickPick::new($this->narrowingCorpus())->type('a')), $this->valuesOf($pick));

        $again = $pick->type('p')->type('p');
        $this->assertSame($this->valuesOf($wide), $this->valuesOf($again), 're-typing after backspace must match the first pass');

        // Seed dropped at the empty filter: a fresh type after full backspace
        // walks the corpus, not a stale survivor list.
        $emptied = $again->backspace()->backspace()->backspace();
        $this->assertNull($this->readState($emptied, 'narrowFrom'));
        $this->assertSame([], $this->readState($emptied, 'narrowOrders'));
        $this->assertSame($this->valuesOf(QuickPick::new($this->narrowingCorpus())->type('a')), $this->valuesOf($emptied->type('a')));
    }

    /**
     * A corpus swap invalidates every order the old list indexed: withItems()
     * keeps the filter text, re-filters from the NEW corpus, and the next
     * extension narrows from that fresh survivor set.
     */
    public function testWithItemsReseedsTheNarrowingSetFromTheNewCorpus(): void
    {
        $verbs = [
            new FilteredItem(1, 'appear'),
            new FilteredItem(2, 'apply'),
            new FilteredItem(3, 'appease'),
            new FilteredItem(4, 'grape'),
        ];

        $pick = QuickPick::new($this->narrowingCorpus())->type('app')->withItems($verbs);
        $this->assertSame($this->valuesOf(QuickPick::new($verbs)->type('app')), $this->valuesOf($pick), 're-filter after swap must match a fresh instance');

        $extended = $pick->type('ea');
        $this->assertSame(
            $this->valuesOf(QuickPick::new($verbs)->type('appea')),
            $this->valuesOf($extended),
            'extension after a corpus swap must walk the NEW survivor set only'
        );
    }

    /**
     * The ranked path neither chains nor seeds: it cannot be reached from a
     * substring survivor list (ordering differs) and it must not become the
     * seed for a later substring walk. A ranker round-trip therefore has to
     * answer exactly like a plain fresh full walk.
     */
    public function testRankerRoundTripResetsTheSeedAndRestoresFullWalkResults(): void
    {
        $ranked = QuickPick::new($this->narrowingCorpus())->type('gr')->withRanker(new SahilmMatcher());
        $this->assertNull($this->readState($ranked, 'narrowFrom'), 'the ranked pass must drop the seed');

        $plainAgain = $ranked->withRanker(null);
        $freshSeed  = QuickPick::new($this->narrowingCorpus())->type('gr');
        $this->assertSame(
            $this->readState($freshSeed, 'narrowOrders'),
            $this->readState($plainAgain, 'narrowOrders'),
            'returning from a ranker must re-seed from a full walk, exactly like a fresh pass'
        );

        $extended = $plainAgain->type('ape');
        $this->assertSame(
            $this->valuesOf(QuickPick::new($this->narrowingCorpus())->type('grape')),
            $this->valuesOf($extended)
        );
    }

    /**
     * The custom filterFn is re-evaluated inside every pass, so it may not
     * survive into the seed as a shortcut: installing an fn mid-typing and
     * then extending must match an instance that had the fn from the start.
     */
    public function testFilterFnInstalledMidTypingIsReEvaluatedOnExtension(): void
    {
        $rejectGrapefruit = static fn(Item $item): bool => $item->value() !== 'GRAPEfruit';

        $midInstall = QuickPick::new($this->narrowingCorpus())->type('gra')->withFilterFn($rejectGrapefruit);
        $this->assertSame(
            ['grape', 'grape'],
            $this->valuesOf($midInstall),
            'the fn pass re-runs on install — the excluded label is gone'
        );

        $extended = $midInstall->type('pe');
        $this->assertSame(
            $this->valuesOf(QuickPick::new($this->narrowingCorpus(), null, $rejectGrapefruit)->type('grape')),
            $this->valuesOf($extended)
        );
    }

    /**
     * show() and clear() assign the reset state directly instead of routing
     * through applyFilter(), so they must drop the seed explicitly — a stale
     * list after either reset would skip the re-widen a host expects.
     */
    public function testShowAndClearResetsDropTheSeed(): void
    {
        $typed = QuickPick::new($this->narrowingCorpus())->type('app');

        foreach (['show', 'clear'] as $reset) {
            $after = $typed->$reset();
            $this->assertNull($this->readState($after, 'narrowFrom'), "$reset() must drop the narrowing seed");
            $this->assertSame([], $this->readState($after, 'narrowOrders'), "$reset() must empty the survivor list");
            $this->assertSame(
                $this->valuesOf(QuickPick::new($this->narrowingCorpus())->type('apple')),
                $this->valuesOf($after->type('app')->type('le')),
                "$reset() then narrowing again must equal a fresh full walk"
            );
        }
    }
}
