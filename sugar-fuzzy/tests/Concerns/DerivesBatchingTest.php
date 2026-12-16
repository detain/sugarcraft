<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests\Concerns;

use ArrayIterator;
use PHPUnit\Framework\TestCase;
use SugarCraft\Fuzzy\Concerns\DerivesBatching;
use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Fuzzy\MatchResult;
use SugarCraft\Fuzzy\MatchResultSorter;
use SugarCraft\Fuzzy\Matcher\SahilmMatcher;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;

/**
 * Pins for {@see DerivesBatching}: the derivation must be EQUIVALENCE, not
 * invention (finding sugar-fuzzy-012, STEP-17 acceptance).
 *
 * Three legs:
 *  1. a fixture ranker consuming the trait (one match() to implement) equals
 *     a hand-rolled full-surface twin over a corpus — byte-equal rows,
 *     generator === array;
 *  2. the same trait derivation wrapped around each SHIPPED matcher's
 *     match() equals that matcher's own matchAll()/score()/
 *     matchAllGenerator() doors (minScore legs at >= 1, where the match()
 *     gate and the shipped batch filter provably agree under canonical
 *     weights; the minScore:0 asymmetry is documented in the trait, not
 *     reproduced);
 *  3. the candidateKey carry rule: array inputs key their rows, non-array
 *     iterables yield null.
 */
final class DerivesBatchingTest extends TestCase
{
    /**
     * Candidate corpus: ties, digit-only haystacks (numeric-string tiebreak),
     * UTF-8, camelCase, separators, the empty-candidate leg.
     *
     * @return list<string>
     */
    private static function candidates(): array
    {
        return [
            '9', '10', '2a',
            'abc', 'ABC', 'foobar', 'aXbxc',
            '中文测试', 'foo_bar', 'fooBar',
            'hello', 'hi', 'İstanbul', 'The Black Knight',
            '',
        ];
    }

    /**
     * @return list<string>
     */
    private static function queries(): array
    {
        return ['', 'a', 'fo', 'bar', 'ist', '文测', 'fb', 'xyz', 'an', 'hello'];
    }

    /**
     * @param array<MatchResult> $results
     * @return list<array{string, string, int, list<int>, int|string|null}>
     */
    private static function rows(array $results): array
    {
        return array_map(
            static fn(MatchResult $r): array => [$r->needle, $r->haystack, $r->score, $r->indices(), $r->candidateKey],
            $results,
        );
    }

    public function testTraitFixtureEqualsHandRolledTwinOverCorpus(): void
    {
        $fixture = new TraitRankerFixture();
        $twin = new HandRolledTwinRanker();

        $limits = [null, 0, 2, 3, -1];
        $minScores = [1, 12];

        foreach (self::queries() as $query) {
            foreach ($limits as $limit) {
                foreach ($minScores as $minScore) {
                    $expected = $twin->matchAll($query, self::candidates(), $limit, $minScore);
                    $actual = $fixture->matchAll($query, self::candidates(), $limit, $minScore);
                    self::assertSame(
                        self::rows($expected),
                        self::rows($actual),
                        "fixture/twin divergence at query '{$query}' limit " . var_export($limit, true) . " minScore {$minScore}",
                    );
                    // Generator === array, per side: same rows, same order
                    // (compared through rows(): two separate calls build two
                    // sets of MatchResult instances, so identity is out of
                    // reach; the byte-equal row is the pin).
                    self::assertSame(
                        self::rows($expected),
                        self::rows(iterator_to_array($twin->matchAllGenerator($query, self::candidates(), $limit, $minScore))),
                    );
                    self::assertSame(
                        self::rows($actual),
                        self::rows(iterator_to_array($fixture->matchAllGenerator($query, self::candidates(), $limit, $minScore))),
                    );
                }
            }

            foreach (self::candidates() as $candidate) {
                self::assertSame(
                    $twin->score($query, $candidate),
                    $fixture->score($query, $candidate),
                );
                // The plain-mode contract sentence, taken literally.
                self::assertSame(
                    $fixture->match($query, $candidate)?->score ?? 0,
                    $fixture->score($query, $candidate),
                );
            }
        }
    }

    public function testDerivedDoorsEqualShippedMatcherBehavior(): void
    {
        $shipped = [
            'sahilm' => new SahilmMatcher(),
            'smith-waterman' => new SmithWatermanMatcher(),
        ];

        foreach ($shipped as $name => $matcher) {
            $derived = new ShippedMatchViaTrait($matcher);

            foreach (self::queries() as $query) {
                foreach ([null, 0, 2, -1] as $limit) {
                    foreach ([1, 5, 10] as $minScore) {
                        $expected = $matcher->matchAll($query, self::candidates(), $limit, $minScore);
                        self::assertSame(
                            self::rows($expected),
                            self::rows($derived->matchAll($query, self::candidates(), $limit, $minScore)),
                            "{$name}: derived matchAll diverged at query '{$query}' limit " . var_export($limit, true) . " minScore {$minScore}",
                        );
                        self::assertSame(
                            self::rows($expected),
                            self::rows(iterator_to_array($derived->matchAllGenerator($query, self::candidates(), $limit, $minScore))),
                            "{$name}: derived generator not === derived array",
                        );
                    }
                }

                foreach (self::candidates() as $candidate) {
                    self::assertSame(
                        $matcher->score($query, $candidate),
                        $derived->score($query, $candidate),
                        "{$name}: derived score diverged at pair ({$query}, {$candidate})",
                    );
                }
            }
        }
    }

    public function testCandidateKeyCarriedFromArraysAndNullFromIterables(): void
    {
        $fixture = new TraitRankerFixture();

        // Identical text under two keys: candidateKey is the disambiguator.
        // All three rows score 12 for 'an' at first-hit indices [1,2];
        // haystack asc puts 'banana' ('a' at position 3) before 'bandana'
        // ('d' there), and the two 'banana' perfect ties keep input order
        // (stable sort): zeta, then alpha.
        $map = ['zeta' => 'banana', 'alpha' => 'banana', 'beta' => 'bandana'];
        $rows = self::rows($fixture->matchAll('an', $map));
        self::assertSame(
            [
                ['an', 'banana', 12, [1, 2], 'zeta'],
                ['an', 'banana', 12, [1, 2], 'alpha'],
                ['an', 'bandana', 12, [1, 2], 'beta'],
            ],
            $rows,
            'array input must carry each candidate\'s key, ranked with stable ties',
        );

        // Non-array iterable: keys are iterator-defined, so null everywhere.
        $rows = self::rows($fixture->matchAll('an', new ArrayIterator(['banana', 'bandana'])));
        self::assertSame(['banana', 'bandana'], array_column($rows, 1), 'ranked rows, haystack-asc tie');
        foreach ($rows as $row) {
            self::assertNull($row[4], 'non-array iterables yield null candidateKey');
        }
    }

    public function testEmptyQueryDerivesToEmptyBatchAndZeroScore(): void
    {
        $fixture = new TraitRankerFixture();

        self::assertSame([], $fixture->matchAll('', self::candidates()));
        self::assertSame([], iterator_to_array($fixture->matchAllGenerator('', self::candidates())));
        self::assertSame(0, $fixture->score('', 'anything'));
        self::assertSame(0, $fixture->score('a', ''));
    }

    public function testFixtureConsumesTraitAloneAndSatisfiesTheInterface(): void
    {
        $fixture = new TraitRankerFixture();

        self::assertInstanceOf(FuzzyMatcher::class, $fixture);
        self::assertContains(DerivesBatching::class, array_keys(class_uses($fixture)), 'batch doors come from the trait');

        // A trait-supplied method reports the USING class as its declaring
        // class, so the provenance door is the method's source FILE: the
        // trait's file for the derived doors, the consumer's for match().
        $traitFile = (new \ReflectionClass(DerivesBatching::class))->getFileName();
        foreach (['score', 'matchAll', 'matchAllGenerator'] as $door) {
            self::assertSame(
                $traitFile,
                (new \ReflectionMethod($fixture, $door))->getFileName(),
                "{$door} must come from the trait, not be re-declared by the consumer",
            );
        }
        self::assertNotSame(
            $traitFile,
            (new \ReflectionMethod($fixture, 'match'))->getFileName(),
            'match() is the consumer\'s own abstract door',
        );
    }
}

/**
 * Trait consumer: ONE match() to implement, everything else derived.
 * str_contains logic mirrors the sugar-quickpick QuickPickTest.php:1204-1235
 * hand-roll (the collapse candidate the finding cites).
 */
final class TraitRankerFixture implements FuzzyMatcher
{
    use DerivesBatching;

    public function match(string $query, string $candidate): ?MatchResult
    {
        if ($query === '' || $candidate === '') {
            return null;
        }
        $pos = mb_stripos($candidate, $query);
        if ($pos === false) {
            return null;
        }

        return new MatchResult(
            needle: $query,
            haystack: $candidate,
            score: 10 + mb_strlen($query, 'UTF-8'),
            matchedIndices: range($pos, $pos + mb_strlen($query, 'UTF-8') - 1),
        );
    }
}

/**
 * Hand-rolled full-surface twin: all four doors written out by hand,
 * following the interface's prose recipes (:64-70, :101-108) exactly as a
 * pre-STEP-17 consumer would. Equivalence with the fixture is the pin.
 */
final class HandRolledTwinRanker implements FuzzyMatcher
{
    public function match(string $query, string $candidate): ?MatchResult
    {
        if ($query === '' || $candidate === '') {
            return null;
        }
        $pos = mb_stripos($candidate, $query);
        if ($pos === false) {
            return null;
        }

        return new MatchResult(
            needle: $query,
            haystack: $candidate,
            score: 10 + mb_strlen($query, 'UTF-8'),
            matchedIndices: range($pos, $pos + mb_strlen($query, 'UTF-8') - 1),
        );
    }

    public function score(string $query, string $candidate): int
    {
        return $this->match($query, $candidate)?->score ?? 0;
    }

    public function matchAll(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): array
    {
        $isArray = is_array($candidates);
        $results = [];
        foreach ($candidates as $key => $candidate) {
            $result = $this->match($query, $candidate);
            if ($result === null || $result->score < $minScore) {
                continue;
            }
            if ($isArray) {
                $result = new MatchResult(
                    needle: $result->needle,
                    haystack: $result->haystack,
                    score: $result->score,
                    matchedIndices: $result->indices(),
                    candidateKey: $key,
                );
            }
            $results[] = $result;
        }

        return MatchResultSorter::sortAndSlice($results, $limit);
    }

    public function matchAllGenerator(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): \Generator
    {
        foreach ($this->matchAll($query, $candidates, $limit, $minScore) as $result) {
            yield $result;
        }
    }
}

/**
 * Trait derivation wrapped around a SHIPPED matcher's match(): the
 * equivalence leg proving the trait's recipes reproduce the shipped
 * matchers' batch behavior rather than inventing new semantics.
 */
final class ShippedMatchViaTrait implements FuzzyMatcher
{
    use DerivesBatching;

    public function __construct(private readonly FuzzyMatcher $inner)
    {
    }

    public function match(string $query, string $candidate): ?MatchResult
    {
        return $this->inner->match($query, $candidate);
    }
}
