<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use SugarCraft\Fuzzy\Matcher\FuzzyMatcherFactory;
use SugarCraft\Fuzzy\Matcher\SahilmMatcher;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Fuzzy\SahilmScoring;
use SugarCraft\Fuzzy\ScoringProfile;
use PHPUnit\Framework\TestCase;

#[CoversClass(FuzzyMatcherFactory::class)]
#[CoversClass(SmithWatermanMatcher::class)]
#[CoversClass(SahilmMatcher::class)]
final class FuzzyMatcherFactoryTest extends TestCase
{
    #[Test]
    public function testCreateSmithWaterman(): void
    {
        $this->assertInstanceOf(SmithWatermanMatcher::class, FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SMITH_WATERMAN));
    }

    #[Test]
    public function testCreateSahilm(): void
    {
        $this->assertInstanceOf(SahilmMatcher::class, FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SAHILM));
    }

    #[Test]
    public function testUnknownTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown matcher: bogus; valid types are 'smith-waterman' and 'sahilm'");
        FuzzyMatcherFactory::named('bogus');
    }

    #[Test]
    public function testTypeConstantsCarryTheWireSpellings(): void
    {
        // sugar-fuzzy-023: the constants ARE the wire values — the match arms
        // and the refusal enumeration share one spelling source.
        $this->assertSame('smith-waterman', FuzzyMatcherFactory::TYPE_SMITH_WATERMAN);
        $this->assertSame('sahilm', FuzzyMatcherFactory::TYPE_SAHILM);
    }

    #[Test]
    public function testLiteralSpellingsStillRoute(): void
    {
        // Additive surface: pre-constant callers keep working byte-identically.
        $this->assertInstanceOf(SmithWatermanMatcher::class, FuzzyMatcherFactory::named('smith-waterman'));
        $this->assertInstanceOf(SahilmMatcher::class, FuzzyMatcherFactory::named('sahilm'));
    }

    #[Test]
    public function testSmithWatermanWithoutProfileIsBitEquivalentDefault(): void
    {
        $factory = FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SMITH_WATERMAN);
        $this->assertEquals(
            (new SmithWatermanMatcher())->match('foo', 'foobar'),
            $factory->match('foo', 'foobar'),
        );
    }

    #[Test]
    public function testSmithWatermanProfileIsApplied(): void
    {
        /** @var SmithWatermanMatcher $matcher */
        $matcher = FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SMITH_WATERMAN, ScoringProfile::strict());

        $this->assertInstanceOf(SmithWatermanMatcher::class, $matcher);
        $this->assertEquals(ScoringProfile::strict(), $matcher->profile());
        // Strict scores higher than default for the same match.
        $this->assertGreaterThan(
            (new SmithWatermanMatcher())->score('abc', 'abc'),
            $matcher->score('abc', 'abc'),
        );
    }

    /**
     * Regression: a ScoringProfile passed with 'sahilm' used to be dropped
     * silently, handing the caller an un-tuned matcher.
     */
    #[Test]
    public function testScoringProfileWithSahilmThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("ScoringProfile applies to 'smith-waterman' only");
        FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SAHILM, ScoringProfile::strict());
    }

    #[Test]
    public function testSahilmScoringWithSmithWatermanThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("SahilmScoring applies to 'sahilm' only");
        FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SMITH_WATERMAN, SahilmScoring::canonical());
    }

    #[Test]
    public function testSahilmScoringIsApplied(): void
    {
        $scoring = SahilmScoring::canonical()->withFirstCharBonus(100);
        /** @var SahilmMatcher $matcher */
        $matcher = FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SAHILM, $scoring);

        $this->assertInstanceOf(SahilmMatcher::class, $matcher);
        $this->assertSame($scoring, $matcher->scoring());
        $this->assertEquals(
            (new SahilmMatcher(false, $scoring))->match('foo', 'foobar'),
            $matcher->match('foo', 'foobar'),
        );
    }

    #[Test]
    public function testSahilmWithoutScoringIsCanonical(): void
    {
        $matcher = FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SAHILM);
        $this->assertEquals((new SahilmMatcher())->match('foo', 'foobar'), $matcher->match('foo', 'foobar'));
    }

    #[Test]
    public function testNamedKeepsScoringNamedArgument(): void
    {
        $this->assertEquals(
            FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SMITH_WATERMAN, ScoringProfile::strict()),
            FuzzyMatcherFactory::named(type: FuzzyMatcherFactory::TYPE_SMITH_WATERMAN, scoring: ScoringProfile::strict()),
        );
        $this->expectException(\InvalidArgumentException::class);
        FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SAHILM, ScoringProfile::strict());
    }

    #[Test]
    public function testBannedFactorySpellingsAreGone(): void
    {
        $this->assertFalse(\method_exists(FuzzyMatcherFactory::class, 'create'));
        $this->assertFalse(\method_exists(ScoringProfile::class, 'default'));
    }

    #[Test]
    public function testNamedPassesThroughFilteringShape(): void
    {
        // FUZZY-13 acceptance probe: the factory shape and the direct
        // construction are the same matcher — byte-identical on the whole-query
        // contract (partial hit 'ap' inside 'leopard' is rejected by both).
        $viaFactory = FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SMITH_WATERMAN, requireFullQuery: true);
        $direct = new SmithWatermanMatcher(requireFullQuery: true);

        $this->assertEquals($direct, $viaFactory);
        $this->assertNull($viaFactory->match('apr', 'leopard'));
        $this->assertNotNull($direct->match('leopa', 'leopard'));
        // Plain named() keeps partial alignment (all defaults byte-identical).
        $this->assertNotNull(FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SMITH_WATERMAN)->match('apr', 'leopard'));
    }

    #[Test]
    public function testNamedPassesThroughCapsAndSahilmCase(): void
    {
        $capped = FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SMITH_WATERMAN, maxQueryLength: 2);

        // 'hello' truncated to 'he' exactly like the ctor route (over-length pin
        // precedent in SmithWatermanMatcherTest): score 11 on 'hello'.
        $this->assertSame(11, $capped->score('hello', 'hello'));

        $caseSensitive = FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SAHILM, caseSensitive: true);

        $this->assertInstanceOf(SahilmMatcher::class, $caseSensitive);
        $this->assertTrue($caseSensitive->caseSensitive());
        $this->assertNull($caseSensitive->match('F', 'foo'));
    }

    #[Test]
    public function testNamedRejectsOptionsMismatchedToTheNamedType(): void
    {
        // Fail-fast law (FUZZY-13): silently ignoring a knob the named matcher
        // does not have would build an un-tuned matcher and lie about it.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("requireFullQuery/maxQueryLength/maxCandidateLength are 'smith-waterman' options");
        FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SAHILM, requireFullQuery: true);
    }

    #[Test]
    public function testNamedRejectsCaseSensitiveOnSmithWaterman(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("caseSensitive is a 'sahilm' option");
        FuzzyMatcherFactory::named(FuzzyMatcherFactory::TYPE_SMITH_WATERMAN, caseSensitive: true);
    }

    #[Test]
    public function testForFilteringPresetEqualsTheStrictConstructor(): void
    {
        // FUZZY-13 leg b: the three spellings of the filtering shape agree.
        $this->assertEquals(
            new SmithWatermanMatcher(requireFullQuery: true),
            SmithWatermanMatcher::forFiltering(),
        );
        $this->assertNull(SmithWatermanMatcher::forFiltering()->match('apr', 'leopard'));
    }

    #[Test]
    public function testNamedRoutesMaxCandidateLengthOntoTheMatcher(): void
    {
        // sugar-fuzzy-031: the cap pass-through is observable — an alignment
        // beyond the routed cap is refused, while the default cap still
        // searches the whole candidate.
        $capped = FuzzyMatcherFactory::named(
            FuzzyMatcherFactory::TYPE_SMITH_WATERMAN,
            requireFullQuery: true,
            maxCandidateLength: 4,
        );
        $this->assertInstanceOf(SmithWatermanMatcher::class, $capped);
        $this->assertSame(4, $capped->maxCandidateLength());
        $this->assertNull($capped->match('needle', 'xneedle'));

        $default = FuzzyMatcherFactory::named(
            FuzzyMatcherFactory::TYPE_SMITH_WATERMAN,
            requireFullQuery: true,
        );
        $this->assertNotNull($default->match('needle', 'xneedle'));
    }
}
