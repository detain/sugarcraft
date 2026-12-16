<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SugarCraft\Fuzzy\Matcher\SahilmMatcher;

/**
 * Witness for the separator "roster of record" sync law (finding
 * sugar-fuzzy-007): SEPARATOR_CHARS is the list, SEPARATOR_LOOKUP is its
 * isset index, and the docblocks say "keep the two in sync" — until this
 * file nothing enforced it. Desyncing either constant (adding a char to one
 * side only, dropping one) reddens the reflection pin, and the per-char
 * sweep below closes the "_-only" coverage hole by walking ALL SEVEN
 * separators through the live bonus leg with exact scores.
 *
 * Every score figure here was derived from a live probe against the shipped
 * matcher (SahilmScoring::canonical(): matchScore=1, lowerCaseBonus=1,
 * separatorBonus=10), not from memory:
 *   match('b', '<SEP>b') === 12 for each of _ - space . / \ :
 *   match('b', 'xb')     === 2  (control: no separator before the match)
 */
#[CoversClass(SahilmMatcher::class)]
final class SeparatorRosterTest extends TestCase
{
    /**
     * Direction 1: every character of the roster of record is present in the
     * live lookup set. Direction 2: every key of the lookup set is present in
     * the roster. A one-sided edit to either private constant fails exactly
     * one of the two array_diff legs.
     */
    #[Test]
    public function testSeparatorRosterAndLookupAgreeInBothDirections(): void
    {
        $class = new ReflectionClass(SahilmMatcher::class);

        $roster = $class->getConstant('SEPARATOR_CHARS');
        $lookup = $class->getConstant('SEPARATOR_LOOKUP');

        $this->assertIsArray($roster, 'SEPARATOR_CHARS must remain an array constant');
        $this->assertIsArray($lookup, 'SEPARATOR_LOOKUP must remain an array constant');

        $lookupKeys = array_keys($lookup);

        // The roster must be duplicate-free or array_flip silently shrinks it.
        $this->assertCount(7, $roster);
        $this->assertCount(7, array_flip($roster));
        $this->assertCount(7, $lookupKeys);

        // Roster ⊆ lookup, then lookup ⊆ roster — set equality, both ways.
        $this->assertSame([], array_values(array_diff(array_keys(array_flip($roster)), $lookupKeys)));
        $this->assertSame([], array_values(array_diff($lookupKeys, array_keys(array_flip($roster)))));
    }

    /**
     * The documented seven-char roster, pinned byte-for-byte so a silent
     * removal from either constant cannot slide past the equality leg above
     * by mutating both sides at once.
     */
    #[Test]
    public function testDocumentedRosterIsTheSevenShippedSeparators(): void
    {
        $class = new ReflectionClass(SahilmMatcher::class);

        $this->assertSame(
            ['_', '-', ' ', '.', '/', '\\', ':'],
            $class->getConstant('SEPARATOR_CHARS'),
        );
        $this->assertSame(
            ['_' => true, '-' => true, ' ' => true, '.' => true, '/' => true, '\\' => true, ':' => true],
            $class->getConstant('SEPARATOR_LOOKUP'),
        );
    }

    /**
     * Per-char sweep: each of the SEVEN separators earns separatorBonus
     * (10) on the live leg. Probe figures: separator arm scores 12
     * (matchScore 1 + lowerCaseBonus 1 + separatorBonus 10), the 'x'
     * control scores 2, so the delta is exactly the canonical bonus.
     *
     * @return array<string, array{string}>
     */
    public static function separatorCharacters(): array
    {
        return [
            'underscore' => ['_'],
            'hyphen' => ['-'],
            'space' => [' '],
            'dot' => ['.'],
            'slash' => ['/'],
            'backslash' => ['\\'],
            'colon' => [':'],
        ];
    }

    #[Test]
    #[DataProvider('separatorCharacters')]
    public function testEverySeparatorCharEarnsTheSeparatorBonus(string $sep): void
    {
        $matcher = SahilmMatcher::new();

        $bonus = $matcher->match('b', $sep . 'b');
        $control = $matcher->match('b', 'xb');

        $this->assertNotNull($bonus);
        $this->assertNotNull($control);
        // Live probe: 12 with the separator, 2 without, delta = separatorBonus.
        $this->assertSame(12, $bonus->score);
        $this->assertSame(2, $control->score);
        $this->assertSame(10, $bonus->score - $control->score);
        $this->assertSame([1], $bonus->matchedIndices);
    }

    /**
     * The guard side of the sweep: chars that are NOT on the roster must not
     * earn the bonus (same 2 as the 'x' control), so widening the lookup
     * beyond the roster cannot pass silently.
     *
     * @return array<string, array{string}>
     */
    public static function nonSeparatorCharacters(): array
    {
        return [
            'letter' => ['x'],
            'semicolon' => [';'],
            'comma' => [','],
            'hash' => ['#'],
            'at' => ['@'],
            'digit' => ['1'],
        ];
    }

    #[Test]
    #[DataProvider('nonSeparatorCharacters')]
    public function testNonSeparatorCharsEarnNoBonus(string $char): void
    {
        $matcher = SahilmMatcher::new();

        $result = $matcher->match('b', $char . 'b');

        $this->assertNotNull($result);
        // Live probe: 2 for every non-roster char — matchScore + lowerCaseBonus only.
        $this->assertSame(2, $result->score);
    }
}
