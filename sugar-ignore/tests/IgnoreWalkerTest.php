<?php

declare(strict_types=1);

namespace SugarCraft\Ignore\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SugarCraft\Ignore\IgnoreRules;
use SugarCraft\Ignore\IgnoreWalker;

/**
 * Pruning never changes verdicts — that is the walker's whole contract, so
 * every answer is checked against the flat engine it short-circuits. The
 * effectiveness pins live separately (counters, not verdicts): a neutered
 * lattice still answers correctly, and would silently pass a verdict-only
 * suite, so they must be measured on their own.
 *
 * Mutation reasoning: dropping the underPrune() call zeroes prunedHits in
 * (2)/(3); making underPrune() a second authority (answering no-match for
 * non-recorded paths, or covering a same-named file) changes verdicts or
 * counters in (3)/(6); withRules() inheriting the lattice hides revealed
 * files in (3); removing the ceiling's eviction grows the set past the cap
 * in (4).
 */
final class IgnoreWalkerTest extends TestCase
{
    /**
     * One corpus, walked three ways: the walker, the raw rules, and the
     * visible stream — all must agree, entry by entry.
     *
     * @return array{0: IgnoreRules, 1: list<array{0: string, 1: bool}>}
     */
    private static function corpus(): array
    {
        $rules = IgnoreRules::fromPaths([
            '.gitignore' => "*.log\nbuild/\n!keep.log\n",
            'src/.gitignore' => "keep.log\n",
        ]);
        // Parent-first, the order a real walk asks things in.
        $entries = [
            ['build', true],
            ['build/deep', true],
            ['build/deep/secret.log', false],
            ['build/keep.log', false], // negation trap: the ancestor still hides it
            ['src', true],
            ['src/keep.log', false],   // deeper file wins: re-included
            ['root.log', false],
        ];

        return [$rules, $entries];
    }

    public function testTheWalkerStartsWithAnEmptyLattice(): void
    {
        $walker = IgnoreWalker::over(IgnoreRules::fromPaths(['.gitignore' => "build/\n"]));
        $this->assertSame(0, $walker->verdicts());
        $this->assertSame(0, $walker->prunedHits());

        $this->assertNull($walker->ignores('visible.txt', false));
        $this->assertSame(1, $walker->verdicts()); // one engine verdict paid for
        $this->assertSame(0, $walker->prunedHits()); // nothing was covering anything yet
    }

    public function testTheWalkerNeverChangesAVerdict(): void
    {
        [$rules, $entries] = self::corpus();
        $walker = IgnoreWalker::over($rules);

        foreach ($entries as [$path, $isDir]) {
            $this->assertSame(
                $rules->ignores($path, $isDir),
                $walker->ignores($path, $isDir),
                "walker answered a different verdict than the engine for $path"
            );
        }

        // The lattice actually worked during that walk: three paths under
        // the recorded 'build' never touched the engine. Without the
        // short-circuit every ask is a verdict and prunedHits stays 0.
        self::assertGreaterThan(0, $walker->prunedHits());
        self::assertLessThan(count($entries), $walker->verdicts());
    }

    public function testWithRulesStartsClean(): void
    {
        $hidden = IgnoreRules::fromPaths(['.gitignore' => "build/\n"]);
        $opened = IgnoreRules::new();
        $walker = IgnoreWalker::over($hidden);

        $this->assertSame('.gitignore: build/', $walker->enters('build'));
        $this->assertSame(1, $walker->verdicts());

        $fresh = $walker->withRules($opened);

        // A carried-over lattice would hide 'build/deep.txt' from rules
        // that no longer mention build at all — the one wrong-answer cache
        // this library refuses to have.
        $this->assertSame(0, $fresh->verdicts());
        $this->assertSame(0, $fresh->prunedHits());
        $this->assertNull($fresh->enters('build'));
        $this->assertNull($fresh->ignores('build/deep.txt', false));
        // The old walker is untouched by the fork (immutability of the surface).
        $this->assertSame(1, $walker->verdicts());
    }

    public function testTheLatticeStaysInsideItsCeiling(): void
    {
        $rules = IgnoreRules::fromPaths(['.gitignore' => "d/\n"]);
        $walker = IgnoreWalker::over($rules);

        for ($i = 0; $i <= IgnoreWalker::PRUNED_CAP * 2; $i++) {
            $this->assertSame('.gitignore: d/', $walker->enters("g$i/d"));
        }

        $pruned = (new ReflectionProperty(IgnoreWalker::class, 'pruned'))->getValue($walker);
        self::assertLessThanOrEqual(IgnoreWalker::PRUNED_CAP, count($pruned));
        self::assertGreaterThanOrEqual(IgnoreWalker::PRUNED_CAP, count($pruned)); // saturation, not a lazy zero

        // Evicted records are not wrong records: the engine re-answers them.
        $this->assertSame('.gitignore: d/', $walker->enters('g0/d'));
    }

    public function testVisibleIsExactlyTheFlatFilter(): void
    {
        [$rules, $entries] = self::corpus();

        $visible = iterator_to_array(IgnoreWalker::over($rules)->visible($entries), false);
        $expected = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => $rules->ignores($entry[0], $entry[1]) === null
        ));

        self::assertSame($expected, $visible);
    }

    public function testPrunedPathsAnswerWithTheRecordedRule(): void
    {
        $rules = IgnoreRules::fromPaths(['.gitignore' => "*.log\nbuild/\n!keep.log\n"]);
        $walker = IgnoreWalker::over($rules);

        $this->assertSame('.gitignore: build/', $walker->enters('build'));
        // git's re-include law, delivered by the lattice: !keep.log can re-
        // include a file under a non-excluded parent, but 'build' is recorded
        // hidden — every path beneath it is, whatever deeper rules say.
        $this->assertSame('.gitignore: build/', $walker->ignores('build/x/keep.log', false));
        $this->assertSame(1, $walker->verdicts());
        $this->assertSame(1, $walker->prunedHits());

        // The self-name subtlety: a file is not beneath a directory it only
        // shares a name with. Recording 'x' must not cause the FILE x to be
        // answered from the record.
        $other = IgnoreWalker::over(IgnoreRules::fromPaths(['.gitignore' => "x\n"]));
        $this->assertSame('.gitignore: x', $other->enters('x'));
        $this->assertSame('.gitignore: x', $other->ignores('x', false));
        $this->assertSame(2, $other->verdicts()); // the file went to the engine, not the lattice
        $this->assertSame(0, $other->prunedHits());
    }
}
