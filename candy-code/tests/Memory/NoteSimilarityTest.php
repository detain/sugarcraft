<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Memory;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Memory\MemoryEntry;
use SugarCraft\Code\Memory\NoteSimilarity;

final class NoteSimilarityTest extends TestCase
{
    private const NOTE = 'Reviewers end every report with a verdict line that the router parses, PASS or FAIL.';
    private const REWORDED = 'Every reviewer report must end with a verdict line, PASS or FAIL, which the router parses.';

    public function testARewordedNoteOfTheSameScopeIsFound(): void
    {
        $notes = NoteSimilarity::over([self::note('a', 'Deploys run from the release branch after the smoke suite.'), self::note('b', self::NOTE)]);

        self::assertSame('b', $notes->closest(self::REWORDED, 'project')?->id());
        self::assertNull($notes->closest(self::REWORDED, 'user'));
        self::assertNull($notes->closest('The router starts a fixer when a report ends in FAIL and a lane is free.', 'project'));
        self::assertNull(NoteSimilarity::over([])->closest(self::NOTE, 'project'));
    }

    public function testTheClosestOfSeveralIsNamed(): void
    {
        $notes = NoteSimilarity::over([self::note('near', self::NOTE . ' The parser ignores case.'), self::note('nearer', self::NOTE)]);

        self::assertSame('nearer', $notes->closest(self::REWORDED, 'project')?->id());
    }

    public function testShortNotesAreComparedByTheirWholeText(): void
    {
        $notes = NoteSimilarity::over([self::note('a', 'Lint with composer lint')]);

        self::assertNull($notes->closest('Test with composer test', 'project'));
        self::assertSame('a', $notes->closest("  lint with\ncomposer   LINT ", 'project')?->id());
    }

    /** @return iterable<string, array{string, string}> */
    public static function differentFacts(): iterable
    {
        yield 'swapped around not' => ['Indent every PHP source file in this repository with tabs, not spaces.', 'Indent every PHP source file in this repository with spaces, not tabs.'];
        yield 'before and after' => ['Run the linter over changed files before the commit is written.', 'Run the linter over changed files after the commit is written.'];
        yield 'a contraction' => ['The nightly export job does retry failed uploads to archive storage.', "The nightly export job doesn't retry failed uploads to archive storage."];
        yield 'only' => ['The release script publishes library packages from master builds.', 'The release script publishes only library packages from master builds.'];
        yield 'off' => ['Session tracing is on for every worker process in staging clusters.', 'Session tracing is off for every worker process in staging clusters.'];
        yield 'the number moved' => ['Raise the worker limit from 8 to 32 when the queue grows long.', 'Raise the worker limit from 32 to 8 when the queue grows long.'];
        yield 'another name' => ['The figures for the suite live in tests/figures.json and need a refresh each release.', 'The figures for the suite live in docs/figures.json and need a refresh each release.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('differentFacts')]
    public function testNotesThatDifferInWhatTurnsOrLimitsThemAreTwoNotes(string $one, string $other): void
    {
        self::assertNull(NoteSimilarity::over([self::note('a', $one)])->closest($other, 'project'));
        self::assertNull(NoteSimilarity::over([self::note('a', $other)])->closest($one, 'project'));
        self::assertSame('a', NoteSimilarity::over([self::note('a', $one)])->closest(strtoupper($one), 'project')?->id());
    }

    public function testAnExactRepeatIsToldApartFromACloseOne(): void
    {
        $notes = NoteSimilarity::over([self::note('a', self::NOTE)]);

        self::assertTrue($notes->holds(strtoupper(self::NOTE), 'project'));
        self::assertFalse($notes->holds(self::NOTE, 'user'));
        self::assertFalse($notes->holds(self::REWORDED, 'project'));
        self::assertNull($notes->without('a')->closest(self::NOTE, 'project'));
    }

    public function testAStandingIntentIsNeverTheMatch(): void
    {
        self::assertNull(NoteSimilarity::over([self::note('a', self::NOTE, 'intent')])->closest(self::NOTE, 'project'));
    }

    public function testAChangedNoteReplacesTheOneWithItsId(): void
    {
        $before = NoteSimilarity::over([self::note('a', self::NOTE)]);
        $after = $before->with(self::note('a', 'Something else entirely.'));

        self::assertNull($after->closest(self::NOTE, 'project'));
        self::assertSame('a', $before->closest(self::NOTE, 'project')?->id(), 'the original is untouched');
    }

    private static function note(string $id, string $content, string $type = 'pattern'): MemoryEntry
    {
        $at = new \DateTimeImmutable('2026-12-01');

        return new MemoryEntry($id, $type, [], 'project', $content, $at, $at);
    }
}
