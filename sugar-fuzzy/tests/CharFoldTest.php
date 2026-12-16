<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SugarCraft\Fuzzy\Matcher\CharFold;

#[CoversClass(CharFold::class)]
final class CharFoldTest extends TestCase
{
    /** Number of synthetic non-ASCII fold inputs for the memo-cap sweep. */
    private const SWEEP_COUNT = 8200;

    #[Test]
    public function testEmptyStringFoldsToEmptyList(): void
    {
        $this->assertSame([], CharFold::foldSplit(''));
    }

    #[Test]
    public function testAsciiFastPathEqualsPerCodePointFold(): void
    {
        $ascii = '';
        for ($b = 0; $b < 128; $b++) {
            $ascii .= chr($b);
        }

        $expected = array_map(CharFold::fold(...), mb_str_split($ascii, 1, 'UTF-8'));
        $this->assertSame($expected, CharFold::foldSplit($ascii));
        $this->assertSame(['a', 'b', 'c', '_', '1'], CharFold::foldSplit('AbC_1'));
    }

    #[Test]
    public function testNonAsciiStaysOneElementPerCodePoint(): void
    {
        $folded = CharFold::foldSplit('AİB中');

        $this->assertCount(4, $folded);
        $this->assertSame(['a', mb_strtolower('İ', 'UTF-8'), 'b', '中'], $folded);
    }

    #[Test]
    public function testFoldSplitFoldsMixedCaseNonAsciiInPlace(): void
    {
        // Finding sugar-fuzzy-040 moved the non-ASCII branch to an in-place
        // fold; these pins hold the exact folded list and the list contract
        // (keys stay 0..n-1 — a stray unset/append in the loop would shift
        // every later index).
        $folded = CharFold::foldSplit('ÀÉab');

        $this->assertSame(['à', 'é', 'a', 'b'], $folded);
        $this->assertTrue(array_is_list($folded));
        // Pure function: a second call is not polluted by the first's in-place
        // mutation (the input string itself is never rewritten).
        $this->assertSame($folded, CharFold::foldSplit('ÀÉab'));
    }

    #[Test]
    public function testFoldRejectsMultiCodePointInput(): void
    {
        // Finding sugar-fuzzy-022: the single-code-point contract was
        // advertised but not enforced — a multi-code-point argument was
        // lowercased whole-string (reintroducing the U+0130 expansion this
        // class exists to prevent) and memoized. It must throw instead.
        try {
            CharFold::fold('ab');
            $this->fail('multi-code-point input must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('CharFold::fold() takes a single code point, 2 given.', $e->getMessage());
        }

        try {
            CharFold::fold('İx');
            $this->fail('multi-code-point input must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('CharFold::fold() takes a single code point, 2 given.', $e->getMessage());
        }
    }

    #[Test]
    public function testRefusedFoldLeavesTheMemoUntouched(): void
    {
        // Finding sugar-fuzzy-022: the refusal happens before the memo write,
        // so a rejected argument neither poisons an entry nor squats a slot.
        $this->resetMemo();
        $this->assertSame('é', CharFold::fold('É'));
        $this->assertCount(1, $this->memo());

        try {
            CharFold::fold('not a single char');
            $this->fail('multi-code-point input must be refused');
        } catch (InvalidArgumentException) {
        }

        $this->assertCount(1, $this->memo());
    }

    #[Test]
    public function testMemoStopsAtTheCapAndFoldingStaysCorrectPastSaturation(): void
    {
        // Finding sugar-fuzzy-030: the MEMO_LIMIT branch was never exercised.
        // Saturate the cache deliberately, then pin (i) it stops at exactly
        // the cap, (ii) folding past saturation stays correct, (iii) further
        // results are not written. The 8,200 code points start at 0x80 and
        // stop long before the surrogate range, so every one is encodable
        // and distinct (the sweep is ONE test with a loop, per the plan's
        // assertion-count disclosure).
        $this->resetMemo();

        $inputs = [];
        for ($cp = 0x80; count($inputs) < self::SWEEP_COUNT; $cp++) {
            $inputs[] = mb_chr($cp, 'UTF-8');
        }
        $this->assertCount(self::SWEEP_COUNT, $inputs);

        foreach ($inputs as $char) {
            $this->assertSame(mb_strtolower($char, 'UTF-8'), CharFold::fold($char));
        }

        $this->assertSame(8192, count($this->memo()));

        // A fresh code point past the cap: computed correctly, never stored.
        $overflow = mb_chr(0x2FF00, 'UTF-8');
        $this->assertSame(mb_strtolower($overflow, 'UTF-8'), CharFold::fold($overflow));
        $this->assertSame(8192, count($this->memo()));

        // Memoized entries keep answering correctly while the cap holds.
        $this->assertSame('à', CharFold::fold('À'));
    }

    /**
     * @return array<string, string>
     */
    private function memo(): array
    {
        return (new ReflectionClass(CharFold::class))->getStaticPropertyValue('memo');
    }

    private function resetMemo(): void
    {
        (new ReflectionClass(CharFold::class))->setStaticPropertyValue('memo', []);
    }
}
