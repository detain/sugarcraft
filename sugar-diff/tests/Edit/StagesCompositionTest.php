<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests\Edit;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Edit\EditMatcher;
use SugarCraft\Diff\Edit\ExactMatcher;
use SugarCraft\Diff\Edit\MatchCandidate;
use SugarCraft\Diff\Edit\MatchStage;

/**
 * sugar-diff-015: {@see EditMatcher::withStages()} — a caller-supplied
 * chain runs under the chain's own discipline.
 *
 * The door is only safe if the rule that makes the shipped chain trustworthy —
 * a stage reports EVERY place it would match, the chain enforces uniqueness and
 * proportionality — belongs to the chain and not to each built-in stage. Every
 * stage driven here is FOREIGN: written outside the library, handing the matcher
 * nothing it is entitled to believe. The shipped chain's order and per-stage
 * pins live in {@see EditMatcherChainTest} and are untouched by this file.
 */
final class StagesCompositionTest extends TestCase
{
    /**
     * A foreign stage whose candidate list repeats a span (the shape a host
     * stage gets when it unions two passes that agree on one place): the chain's
     * duplicate-span collapse still runs, and what survives is still more than
     * one place, so the answer is the ambiguity refusal — never a pick.
     */
    public function testAForeignStageWithDuplicateOffsetsStillYieldsTheAmbiguousRefusal(): void
    {
        $content = "one\ntwo\nthree\n";

        $match = EditMatcher::withStages([new HostRepeatStage()])->match($content, 'old', 'X');

        self::assertNotNull($match);
        self::assertTrue($match->isRefused(), 'several places is a refusal for a foreign stage too');
        self::assertSame('host-repeat', $match->stage, 'the refusal names the stage that produced it');
        self::assertSame(2, $match->count, 'the repeated span is collapsed: the count is places, not list entries');
        self::assertSame([1, 3], $match->lines, 'one line per surviving candidate');
        self::assertStringContainsString(
            'loosely, it matches 2 places (starting at lines 1, 3)',
            (string) $match->refusal,
            'an unknown stage name reads as loosely, and the refusal keeps its shape',
        );
    }

    /**
     * A foreign stage that proves an ANCHOR and hands back the whole enclosing
     * block is the case the proportionality test exists for: the chain measures
     * its single candidate against `old_string` and refuses it, so a host stage
     * cannot widen an edit past what the model read.
     */
    public function testAnOverDisproportionateForeignStageIsRefusedTheSameWay(): void
    {
        $content = str_repeat('long text ', 20);

        $match = EditMatcher::withStages([new HostGreedyStage()])->match($content, 'short', 'X');

        self::assertNotNull($match);
        self::assertTrue($match->isRefused());
        self::assertSame('host-greedy', $match->stage);
        self::assertSame(1, $match->count, 'the refusal is proportionality, not ambiguity');
        self::assertStringContainsString('the only near match (lines 1-1)', (string) $match->refusal);
        self::assertStringContainsString('too different to apply without guessing', (string) $match->refusal);

        try {
            $match->applyTo($content);
            self::fail('a foreign refusal is a refusal: applyTo() must throw on it');
        } catch (\LogicException $e) {
            self::assertStringContainsString('refused disproportion match', $e->getMessage());
        }
    }

    /**
     * The positive leg: a foreign single-hit stage composes end to end — its
     * candidate's span becomes the match's `old_string` in the file's own
     * spelling, its replacement is what the note is built from, and applyTo()
     * edits at the place the host stage proved.
     */
    public function testAForeignSingleHitStageFlowsItsCandidateThroughToApplyTo(): void
    {
        $content = "keep\nTARGET\nlast\n";

        $match = EditMatcher::withStages([new HostCaseFoldStage()])->match($content, 'target', 'changed');

        self::assertNotNull($match);
        self::assertFalse($match->isRefused());
        self::assertSame('host-case-fold', $match->stage);
        self::assertSame('TARGET', $match->oldString, 'the span is the file\'s spelling, not the model\'s');
        self::assertSame(5, $match->offset);
        self::assertSame('host-case-fold match: case folded to agree', $match->note);
        self::assertSame("keep\nchanged\nlast\n", $match->applyTo($content));
    }

    /**
     * sugar-diff-015 (sd-S04's own clause): an empty chain is refused at the wiring site. A matcher
     * with no stages can only answer `null`, and `null` is the lib's "the file
     * has no such text" — the caller's hint machinery would explain an absence
     * the caller itself created.
     */
    public function testAnEmptyStageListIsRefusedWithANamedException(): void
    {
        try {
            EditMatcher::withStages([]);
            self::fail('an empty chain must be refused at the door, not silently never-match');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('withStages()', $e->getMessage(), 'the message names the door');
            self::assertStringContainsString('at least one stage', $e->getMessage());
        }
    }

    /** The same fail-fast for a list element that is not a stage at all. */
    public function testAListElementThatIsNotAMatchStageIsRefusedAtTheDoor(): void
    {
        try {
            EditMatcher::withStages([new ExactMatcher(), 'not a stage']);
            self::fail('a chain of non-stages must be refused at the door');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('MatchStage implementations', $e->getMessage());
            self::assertStringContainsString('string given', $e->getMessage());
        }
    }

    /**
     * The door is additive: the caller's order is what runs, a shipped stage
     * keeps its name-keyed rules inside a foreign chain, and `new()`'s default
     * is unchanged by the door existing.
     */
    public function testTheSuppliedChainRunsInGivenOrderAndTheDefaultChainIsUntouched(): void
    {
        self::assertSame(
            ['host-case-fold', 'exact'],
            EditMatcher::withStages([new HostCaseFoldStage(), new ExactMatcher()])->stages(),
        );

        $exactOnly = EditMatcher::withStages([new ExactMatcher()]);
        $multi = $exactOnly->match("a\na\n", 'a', 'b');
        self::assertNotNull($multi);
        self::assertSame(2, $multi->count, 'a stage named exact keeps the counting path, not the uniqueness rule');
        self::assertNull($multi->refusal, 'and reports every occurrence for the caller to decide on');

        self::assertSame(
            ['exact', 'uniform-indent', 'line-trimmed', 'whitespace-normalised', 'block-anchor', 'unicode-normalised'],
            EditMatcher::new()->stages(),
            'the shipped six-stage chain is byte-identical after the door opened',
        );
    }
}

/**
 * Stands in for a host stage that unions two passes: the same span arrives
 * twice, which is exactly the emission the chain must not take on trust.
 */
final class HostRepeatStage implements MatchStage
{
    public function name(): string
    {
        return 'host-repeat';
    }

    public function find(string $content, string $old, string $new): array
    {
        return [
            new MatchCandidate(0, 3, $new, 'first pass'),
            new MatchCandidate(0, 3, $new, 'second pass, same place'),
            new MatchCandidate(8, 5, $new, 'first pass again'),
        ];
    }
}

/** Stands in for a host stage that anchors on the block's ends and returns it whole. */
final class HostGreedyStage implements MatchStage
{
    public function name(): string
    {
        return 'host-greedy';
    }

    public function find(string $content, string $old, string $new): array
    {
        return [new MatchCandidate(0, strlen($content), $new, 'the whole file')];
    }
}

/** A genuinely useful host stage: case-insensitive matching, which the lib does not ship. */
final class HostCaseFoldStage implements MatchStage
{
    public function name(): string
    {
        return 'host-case-fold';
    }

    public function find(string $content, string $old, string $new): array
    {
        $candidates = [];
        $haystack = strtolower($content);
        $needle = strtolower($old);
        $offset = 0;
        while (false !== ($at = strpos($haystack, $needle, $offset))) {
            $candidates[] = new MatchCandidate($at, strlen($old), $new, 'case folded to agree');
            $offset = $at + 1;
        }

        return $candidates;
    }
}
