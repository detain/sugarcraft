<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Fuzzy\ScoringProfile;
use PHPUnit\Framework\TestCase;

#[CoversClass(ScoringProfile::class)]
#[CoversClass(SmithWatermanMatcher::class)]
final class ScoringProfileTest extends TestCase
{
    #[Test]
    public function testDefaultValuesMatchHistoricalConstants(): void
    {
        // These MUST equal the pre-SSOT hard-coded SmithWatermanMatcher constants
        // (MATCH_SCORE=3, MISMATCH_PENALTY=-3, GAP_OPEN=-5, GAP_EXTEND=-1,
        // ADJACENT_BONUS=5) or matcher output would change — the bit-equivalence
        // guarantee for the whole ecosystem rides on this.
        $p = ScoringProfile::canonical();

        $this->assertSame(3, $p->matchScore);
        $this->assertSame(-3, $p->mismatchPenalty);
        $this->assertSame(-5, $p->gapOpen);
        $this->assertSame(-1, $p->gapExtend);
        $this->assertSame(5, $p->adjacentBonus);
    }

    #[Test]
    public function testConstructorDefaultsEqualDefaultFactory(): void
    {
        $this->assertEquals(new ScoringProfile(), ScoringProfile::canonical());
    }

    #[Test]
    public function testNewFactoryEqualsConstructor(): void
    {
        $this->assertEquals(
            new ScoringProfile(4, -4, -6, -2, 6),
            ScoringProfile::new(4, -4, -6, -2, 6),
        );
    }

    #[Test]
    public function testNewFactoryForwardsEverythingToTheConstructor(): void
    {
        // audit finding 6 (LOW): new() must not re-list the defaults — the
        // constructor's promoted defaults are the single source. Unset named
        // params therefore resolve through the constructor signature.
        $this->assertEquals(new ScoringProfile(), ScoringProfile::new());
        $this->assertEquals(
            new ScoringProfile(matchScore: 4, gapExtend: -2),
            ScoringProfile::new(matchScore: 4, gapExtend: -2),
        );

        $this->expectException(\TypeError::class);
        ScoringProfile::new(matchScore: 'not-an-int');
    }

    #[Test]
    public function testStrictValues(): void
    {
        $p = ScoringProfile::strict();

        $this->assertSame(4, $p->matchScore);
        $this->assertSame(-4, $p->mismatchPenalty);
        $this->assertSame(-6, $p->gapOpen);
        $this->assertSame(-2, $p->gapExtend);
        $this->assertSame(6, $p->adjacentBonus);
    }

    #[Test]
    public function testLenientValues(): void
    {
        $p = ScoringProfile::lenient();

        $this->assertSame(2, $p->matchScore);
        $this->assertSame(-2, $p->mismatchPenalty);
        $this->assertSame(-3, $p->gapOpen);
        $this->assertSame(-1, $p->gapExtend);
        $this->assertSame(3, $p->adjacentBonus);
    }

    #[Test]
    public function testProfilesAreDistinct(): void
    {
        $this->assertNotEquals(ScoringProfile::canonical(), ScoringProfile::strict());
        $this->assertNotEquals(ScoringProfile::canonical(), ScoringProfile::lenient());
        $this->assertNotEquals(ScoringProfile::strict(), ScoringProfile::lenient());
    }

    #[Test]
    public function testWithMatchScoreIsImmutable(): void
    {
        $base = ScoringProfile::canonical();
        $mutated = $base->withMatchScore(9);

        $this->assertSame(3, $base->matchScore, 'original must be unchanged');
        $this->assertSame(9, $mutated->matchScore);
        // Other fields carried over
        $this->assertSame($base->adjacentBonus, $mutated->adjacentBonus);
    }

    #[Test]
    public function testAllWithersReturnNewInstances(): void
    {
        $base = ScoringProfile::canonical();

        $this->assertSame(-9, $base->withMismatchPenalty(-9)->mismatchPenalty);
        $this->assertSame(-9, $base->withGapOpen(-9)->gapOpen);
        $this->assertSame(-9, $base->withGapExtend(-9)->gapExtend);
        $this->assertSame(9, $base->withAdjacentBonus(9)->adjacentBonus);

        // base untouched
        $this->assertEquals(ScoringProfile::canonical(), $base);
    }

    #[Test]
    public function testEmptyHitShapeIsCharacterizedNotAccidental(): void
    {
        // finding sugar-fuzzy-009 (fz-S07): a POSITIVE gapOpen turns gap steps
        // into score producers while the traceback emits matchedIndices only
        // for genuine diagonal matches — the EMPTY-HIT shape the ScoringProfile
        // class docblock now names (score > 0 with matchedIndices === [], so
        // isMatched() is true while isEmpty() is true: a "hit" that highlights
        // nothing). Every value below is a live-probe figure, never
        // hand-computed. Mutation: a Phase-5 ctor guard rejecting the unsound
        // combination, or a traceback change, reddens this pin — that is the
        // recorded flip path.
        $exotic = new ScoringProfile(
            matchScore: 1,
            mismatchPenalty: 0,
            gapOpen: 5,
            gapExtend: 1,
            adjacentBonus: 0,
        );
        $m = new SmithWatermanMatcher($exotic);

        $hit = $m->match('a', 'bc');

        $this->assertNotNull($hit, 'the exotic profile scores the gap path positively');
        $this->assertSame(6, $hit->score);
        $this->assertSame([], $hit->matchedIndices);
        $this->assertTrue($hit->isEmpty(), 'no character was genuinely matched');
        $this->assertTrue($hit->isMatched(), 'yet the score is positive — the named unsound pair');
        $this->assertSame(6, $m->score('a', 'bc'), 'score() sees the same positive gap path');

        // The canonical presets provably never produce the shape: a pair
        // sharing no folded char is screened to null (noMatchMeansZero).
        $this->assertNull((new SmithWatermanMatcher())->match('a', 'bc'));
    }
}
