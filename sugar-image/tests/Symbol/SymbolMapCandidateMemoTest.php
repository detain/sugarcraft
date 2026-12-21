<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests\Symbol;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\Renderer\SymbolMapRenderer;
use SugarCraft\Image\Symbol\SymbolMap;

/**
 * Rank 31: the per-cell Hamming walk is memoised on (bitmap, allowInverse,
 * limit), and a blank cell answers from a slot of its own.
 *
 * si-S11: the WIDE joint walk carries the same door — bounded by the same
 * ceiling, keyed on (bitmapLeft, bitmapRight, allowInverse, limit), with a
 * slot of its own for the fully blank pair — and the exhaustive wide trial
 * list is built once per map instead of re-mapped for every pair the row
 * walk trials. Every pin here is an ANSWER pin: the memo may change when a
 * walk happens, never what it returns.
 *
 * @covers \SugarCraft\Image\Symbol\SymbolMap::findCandidates
 * @covers \SugarCraft\Image\Symbol\SymbolMap::findWideCandidates
 * @covers \SugarCraft\Image\Symbol\SymbolMap::exhaustiveWideCandidates
 */
final class SymbolMapCandidateMemoTest extends TestCase
{
    private function memo(SymbolMap $map, string $property): array
    {
        $prop = new \ReflectionProperty(SymbolMap::class, $property);

        return $prop->getValue($map);
    }

    public function testRepeatedQueryAnswersFromTheMemoWithoutRescanning(): void
    {
        $map    = SymbolMap::new();
        $bitmap = 0x0F0F0F0F0F0F0F0F;

        $first = $map->findCandidates($bitmap, true, 8);
        $this->assertCount(1, $this->memo($map, 'candidateMemo'), 'the first ask fills one memo slot');

        // A second ask must return the identical list and must not grow the memo:
        // it was answered from the stored entry, not walked again.
        $second = $map->findCandidates($bitmap, true, 8);
        $this->assertSame($first, $second);
        $this->assertCount(1, $this->memo($map, 'candidateMemo'));
    }

    public function testMemoKeyIncludesInverseAndLimit(): void
    {
        $map    = SymbolMap::new();
        $bitmap = 0x00000000FFFFFFFF;

        $map->findCandidates($bitmap, true, 8);
        $map->findCandidates($bitmap, false, 8);
        $map->findCandidates($bitmap, true, 2);

        $this->assertCount(3, $this->memo($map, 'candidateMemo'), 'three distinct keys, three slots');
    }

    public function testMemoizedAnswerMatchesAFreshMapWalk(): void
    {
        $bitmap = 0x3C3C3C3C3C3C3C3C;

        $memoised = SymbolMap::new();
        $memoised->findCandidates($bitmap, true, 8);
        $fresh = SymbolMap::new()->findCandidates($bitmap, true, 8);

        $this->assertSame(
            array_map(static fn (array $e): array => [$e[0]->char, $e[1]], $fresh),
            array_map(static fn (array $e): array => [$e[0]->char, $e[1]], $memoised->findCandidates($bitmap, true, 8)),
        );
    }

    public function testBlankCellUsesItsOwnSlotAndIsNotCountedAgainstTheBoundedMemo(): void
    {
        $map = SymbolMap::new();

        $blank = $map->findCandidates(0, true, 8);
        $this->assertNotEmpty($blank);
        $this->assertCount(0, $this->memo($map, 'candidateMemo'), 'a blank cell never enters the bounded memo');
        $this->assertCount(1, $this->memo($map, 'blankCandidateMemo'));

        $this->assertSame($blank, $map->findCandidates(0, true, 8));
        $this->assertCount(1, $this->memo($map, 'blankCandidateMemo'), 'the second blank ask hits the same slot');
    }

    public function testInvalidLimitIsRefusedBeforeAnyMemoWrite(): void
    {
        $map = SymbolMap::new();

        $this->expectException(\InvalidArgumentException::class);
        try {
            $map->findCandidates(0x1234, true, 0);
        } finally {
            $this->assertCount(0, $this->memo($map, 'candidateMemo'));
        }
    }

    // ---------------------------------------------------------- wide leg ----

    /**
     * Read (and optionally pre-fill) one of the wide memo tables. Filling
     * to the ceiling costs no walks: the cap is a count guard, so dummy
     * keys put the door exactly one query past its bound.
     *
     * @param array<array-key, mixed> $fill
     *
     * @return array<string, mixed>
     */
    private function wideMemo(SymbolMap $map, string $property, ?array $fill = null): array
    {
        $prop = new \ReflectionProperty(SymbolMap::class, $property);
        if ($fill !== null) {
            $prop->setValue($map, $fill);
        }

        return $prop->getValue($map);
    }

    private function kanaMap(): SymbolMap
    {
        return SymbolMap::new()->withKana();
    }

    /**
     * The identity of a candidate answer the way a caller observes it:
     * glyph plus inverse flag, in order. Object identity is not part of
     * the contract — the same def object must not be handed to two
     * callers that mutate, and it is not — but the ANSWER is frozen.
     *
     * @param list<array{0:mixed, 1:bool}> $answer
     *
     * @return list<array{0:string, 1:bool}>
     */
    private function answerChars(array $answer): array
    {
        return array_map(static fn (array $e): array => [$e[0]->char, $e[1]], $answer);
    }

    public function testRepeatedWideQueryAnswersFromTheMemoWithoutRescanning(): void
    {
        $map = $this->kanaMap();
        $left = 0x0F0F0F0F0F0F0F0F;
        $right = 0x0F0F0F0F0F0F0F00;

        $first = $map->findWideCandidates($left, $right, true, 8);
        $this->assertNotEmpty($first, 'the kana corpus answers a joint query');
        $this->assertCount(1, $this->wideMemo($map, 'wideCandidateMemo'), 'the first ask fills one wide slot');

        $second = $map->findWideCandidates($left, $right, true, 8);
        $this->assertSame($first, $second);
        $this->assertCount(1, $this->wideMemo($map, 'wideCandidateMemo'), 'the second ask hit the slot, no rescan');
    }

    public function testWideMemoKeyCarriesBothHalvesInverseAndLimit(): void
    {
        $map = $this->kanaMap();
        $l = 0x3C3C3C3C3C3C3C3C;
        $r = 0x0C0C0C0C0C0C0C0C;

        $map->findWideCandidates($l, $r, true, 8);
        $map->findWideCandidates($l, $r, false, 8);
        $map->findWideCandidates($l, $r, true, 2);
        $map->findWideCandidates($r, $l, true, 8);
        // Adversarial pair: concatenated without a separator these two
        // keys are the same string, and one shared slot would be a wrong
        // answer handed to the second caller.
        $map->findWideCandidates(1, 23, true, 8);
        $map->findWideCandidates(12, 3, true, 8);

        $this->assertCount(6, $this->wideMemo($map, 'wideCandidateMemo'), 'six distinct keys, six slots');
    }

    public function testBlankWidePairUsesItsOwnSlotAndIsNotCountedAgainstTheBoundedMemo(): void
    {
        $map = $this->kanaMap();

        $blank = $map->findWideCandidates(0, 0, true, 8);
        $this->assertNotEmpty($blank);
        $this->assertCount(0, $this->wideMemo($map, 'wideCandidateMemo'), 'a blank pair never enters the bounded memo');
        $this->assertCount(1, $this->wideMemo($map, 'blankWideCandidateMemo'));

        $this->assertSame($blank, $map->findWideCandidates(0, 0, true, 8));
        $this->assertCount(1, $this->wideMemo($map, 'blankWideCandidateMemo'), 'the second blank ask hits the same slot');

        // Only a FULLY blank pair is the blank case: one lit half is a
        // glyph query and belongs in the bounded memo.
        $map->findWideCandidates(0, 0xFF, true, 8);
        $this->assertCount(1, $this->wideMemo($map, 'wideCandidateMemo'), 'a half-blank pair is not the blank pair');
        $this->assertCount(1, $this->wideMemo($map, 'blankWideCandidateMemo'));
    }

    public function testWideMemoizedAnswerMatchesAFreshMapWalk(): void
    {
        $l = 0x1234567890ABCDEF;
        $r = ~0x0123456789ABCDEF;

        $memoised = $this->kanaMap();
        $memoised->findWideCandidates($l, $r, true, 8);
        $fresh = $this->kanaMap()->findWideCandidates($l, $r, true, 8);

        $this->assertSame(
            $this->answerChars($fresh),
            $this->answerChars($memoised->findWideCandidates($l, $r, true, 8)),
            'the warm answer is the cold walk',
        );
    }

    public function testTheWideMemoStopsGrowingPastItsCap(): void
    {
        $cap = (new \ReflectionClass(SymbolMap::class))->getConstant('CANDIDATE_MEMO_MAX');
        $this->assertIsInt($cap);

        $fill = [];
        for ($k = 0; $k < $cap; $k++) {
            $fill['dummy-' . $k] = [];
        }

        $map = $this->kanaMap();
        $this->wideMemo($map, 'wideCandidateMemo', $fill);

        $oracle = $this->kanaMap()->findWideCandidates(0x1234567890ABCDEF, ~0x0123456789ABCDEF, true, 8);
        $this->assertNotEmpty($oracle, 'the oracle query must actually answer');
        $past = $map->findWideCandidates(0x1234567890ABCDEF, ~0x0123456789ABCDEF, true, 8);

        $this->assertSame($this->answerChars($oracle), $this->answerChars($past), 'past the cap the walk still answers correctly');
        $this->assertCount($cap, $this->wideMemo($map, 'wideCandidateMemo'), 'and the table stops growing');

        // The blank slot is a separate door and is never capped.
        $this->assertNotEmpty($map->findWideCandidates(0, 0, true, 8));
        $this->assertCount(1, $this->wideMemo($map, 'blankWideCandidateMemo'), 'the blank pair answers past the cap');

        $body = (string) file_get_contents((new \ReflectionClass(SymbolMap::class))->getFileName());
        $this->assertMatchesRegularExpression(
            '/if \(count\(\$this->wideCandidateMemo\) < self::CANDIDATE_MEMO_MAX\)/',
            $body,
            'the cap guard must stay in findWideCandidates',
        );
    }

    public function testInvalidWideLimitIsRefusedBeforeAnyMemoWrite(): void
    {
        $map = $this->kanaMap();

        $this->expectException(\InvalidArgumentException::class);
        try {
            $map->findWideCandidates(1, 2, true, 0);
        } finally {
            $this->assertCount(0, $this->wideMemo($map, 'wideCandidateMemo'));
            $this->assertCount(0, $this->wideMemo($map, 'blankWideCandidateMemo'));
        }
    }

    public function testTheExhaustiveWideListIsTheWholeCorpusDirectAndBuiltOnce(): void
    {
        $map = $this->kanaMap();
        $corpus = $map->wideCorpus();
        $expected = array_map(static fn ($def): array => [$def->char, false], $corpus);

        // Sorting the corpus is not the same as building the trial list:
        // the hoist must stay lazy, or a map nobody renders for pays it.
        $field = new \ReflectionProperty(SymbolMap::class, 'exhaustiveWideCandidates');
        $this->assertNull($field->getValue($map), 'the list is lazy, not built by wideCorpus()');

        $this->assertSame($expected, $this->answerChars($map->exhaustiveWideCandidates()), 'every def, direct trial, scan order');
        $this->assertGreaterThan(8, count($corpus), 'the exhaustive list is the corpus, not the 8-slot window');
        $this->assertLessThan(count($corpus), count($map->findWideCandidates(0, 0, true, 8)), 'and it is wider than the fast leg');

        $map->exhaustiveWideCandidates();
        $this->assertIsArray($field->getValue($map), 'the first ask caches it for every later trial');
        $this->assertSame($expected, $this->answerChars($map->exhaustiveWideCandidates()));
    }

    public function testTheExhaustiveWideListIsStructurallyEmptyWithoutAWideSelection(): void
    {
        // The byte-freeze door the C never needed: no wide tier means no
        // wide trial on EITHER leg, so a narrow-only map can never commit
        // a pair.
        $this->assertSame([], SymbolMap::new()->exhaustiveWideCandidates());
        $this->assertSame([], SymbolMap::new()->findWideCandidates(0, 0, true, 8));
    }

    public function testTheRendererAsksTheMapForTheExhaustiveListInsteadOfRebuildingIt(): void
    {
        // The hoist is the seat's second leg: pickWide runs once per
        // adjacent pair, so the tuple list must come from the map, not
        // from an array_map over the corpus in the trial body.
        $body = (string) file_get_contents((new \ReflectionClass(SymbolMapRenderer::class))->getFileName());

        $this->assertStringContainsString('$this->map->exhaustiveWideCandidates()', $body);
        $this->assertStringNotContainsString('array_map(static fn (WideSymbolDef $def)', $body, 'the per-trial rebuild must not come back');
    }
}
