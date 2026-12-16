<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use SugarCraft\Fuzzy\MatchResult;
use PHPUnit\Framework\TestCase;

#[CoversClass(MatchResult::class)]
final class MatchResultTest extends TestCase
{
    #[Test]
    public function testConstruction(): void
    {
        $result = new MatchResult('foo', 'foobar', 42, [0, 1, 2]);

        $this->assertSame('foo', $result->needle);
        $this->assertSame('foobar', $result->haystack);
        $this->assertSame(42, $result->score);
        $this->assertSame([0, 1, 2], $result->matchedIndices);
    }

    #[Test]
    public function testIsEmptyWithEmptyIndices(): void
    {
        $result = new MatchResult('xyz', 'foobar', 0, []);

        $this->assertTrue($result->isEmpty());
    }

    #[Test]
    public function testIsEmptyWithNonEmptyIndices(): void
    {
        $result = new MatchResult('foo', 'foobar', 10, [0, 1, 2]);

        $this->assertFalse($result->isEmpty());
    }

    #[Test]
    public function testIsMatchedWithPositiveScore(): void
    {
        $result = new MatchResult('foo', 'foobar', 10, [0, 1, 2]);

        $this->assertTrue($result->isMatched());
    }

    #[Test]
    public function testIsMatchedWithZeroScore(): void
    {
        $result = new MatchResult('foo', 'foobar', 0, [0, 1, 2]);

        $this->assertFalse($result->isMatched());
    }

    #[Test]
    public function testIndices(): void
    {
        $indices = [0, 1, 2, 5, 6];
        $result = new MatchResult('foo', 'foobar', 10, $indices);

        $this->assertSame($indices, $result->indices());
        // Deprecation-equivalence pin (sugar-fuzzy-034): the @deprecated
        // property stays byte-identical to the canonical accessor — the
        // doc-surface spelling changed, the data path did not.
        $this->assertSame($result->matchedIndices, $result->indices());
    }

    #[Test]
    public function testIndicesReturnsNewArray(): void
    {
        $result = new MatchResult('foo', 'foobar', 10, [0, 1, 2]);

        $indices = $result->indices();
        $indices[] = 99;

        // Original should be unchanged
        $this->assertSame([0, 1, 2], $result->indices());
    }

    #[Test]
    public function testCandidateKeyDefaultsToNullAndCarriesWhenGiven(): void
    {
        // Finding sugar-fuzzy-021: the new slot is appended with a default, so
        // every historical positional construction must stay byte-identical.
        $legacy = new MatchResult('foo', 'foobar', 10, [0, 1, 2]);
        $keyed = new MatchResult('foo', 'foobar', 10, [0, 1, 2], 'settings.theme');

        $this->assertNull($legacy->candidateKey);
        $this->assertSame('settings.theme', $keyed->candidateKey);
    }

    #[Test]
    public function testNoMatchCarriesThePassthroughFields(): void
    {
        // Finding sugar-fuzzy-010: the named ctor must equal the hand-rolled
        // candy-code passthrough body `new MatchResult($query, $label, 0, [])`
        // field for field — that is the collapse route it advertises.
        $result = MatchResult::noMatch('', 'settings.theme');

        $this->assertSame('', $result->needle);
        $this->assertSame('settings.theme', $result->haystack);
        $this->assertSame(0, $result->score);
        $this->assertSame([], $result->matchedIndices);
        $this->assertSame([], $result->indices());
        $this->assertNull($result->candidateKey);
        $this->assertEquals(
            new MatchResult('', 'settings.theme', 0, []),
            $result,
        );
    }

    #[Test]
    public function testNoMatchPolarityIsPinned(): void
    {
        // The escape hatch is a NON-match by both measures: a polarity flip
        // in either predicate would silently rank passthrough rows as hits.
        $result = MatchResult::noMatch('q', 'candidate');

        $this->assertTrue($result->isEmpty());
        $this->assertFalse($result->isMatched());
    }

    #[Test]
    public function testWithHaystackReplacesOnlyTheHaystack(): void
    {
        $original = new MatchResult('foo', 'foobar', 10, [0, 1, 2], 'k');
        $copy = $original->withHaystack('fooBARbaz');

        // Immutable+fluent law: a NEW instance, never $this.
        $this->assertNotSame($original, $copy);
        $this->assertSame('foobar', $original->haystack);
        $this->assertSame('fooBARbaz', $copy->haystack);
        $this->assertSame('foo', $copy->needle);
        $this->assertSame(10, $copy->score);
        $this->assertSame([0, 1, 2], $copy->indices());
        $this->assertSame('k', $copy->candidateKey);
    }

    #[Test]
    public function testWithIndicesReplacesOnlyTheIndexList(): void
    {
        $original = new MatchResult('foo', 'foobar', 10, [0, 1, 2]);
        $copy = $original->withIndices([3, 4, 5]);

        $this->assertNotSame($original, $copy);
        $this->assertSame([0, 1, 2], $original->indices());
        $this->assertSame([3, 4, 5], $copy->indices());
        // The deprecated property and the canonical accessor move together —
        // with* rebuilds through the ctor, so there is no second store.
        $this->assertSame([3, 4, 5], $copy->matchedIndices);
        $this->assertSame('foo', $copy->needle);
        $this->assertSame('foobar', $copy->haystack);
        $this->assertSame(10, $copy->score);
    }

    #[Test]
    public function testWithScoreReplacesOnlyTheScore(): void
    {
        $original = new MatchResult('foo', 'foobar', 10, [0, 1, 2]);
        $copy = $original->withScore(0);

        $this->assertNotSame($original, $copy);
        $this->assertSame(10, $original->score);
        $this->assertSame(0, $copy->score);
        $this->assertFalse($copy->isMatched());
        $this->assertSame([0, 1, 2], $copy->indices());
    }

    #[Test]
    public function testWithFamilyEqualsPositionalRebuild(): void
    {
        // Collapse-route pin (finding sugar-fuzzy-025): every with*() must be
        // indistinguishable from rebuilding the whole record positionally —
        // the CommandRegistry.php:353 / Renderer.php:7215 hand-rolls get
        // field-for-field identical results through the fluent door.
        $original = new MatchResult('foo', 'foobar', 10, [0, 1, 2], 'k');

        $this->assertEquals(
            new MatchResult('foo', 'replaced', 10, [0, 1, 2], 'k'),
            $original->withHaystack('replaced'),
        );
        $this->assertEquals(
            new MatchResult('foo', 'foobar', 10, [9], 'k'),
            $original->withIndices([9]),
        );
        $this->assertEquals(
            new MatchResult('foo', 'foobar', 7, [0, 1, 2], 'k'),
            $original->withScore(7),
        );
        // Chaining stays field-isolated.
        $this->assertEquals(
            new MatchResult('foo', 'B', 7, [9], 'k'),
            $original->withHaystack('B')->withScore(7)->withIndices([9]),
        );
    }
}
