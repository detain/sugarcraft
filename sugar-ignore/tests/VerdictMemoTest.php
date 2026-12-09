<?php

declare(strict_types=1);

namespace SugarCraft\Ignore\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SugarCraft\Ignore\IgnoreRules;

/**
 * The verdict memo must never outrun its ceiling, and taking something out of
 * it must never change an answer. The memo exists because a repository walk
 * names the same directories over and over; a walk that instead names ten
 * thousand DISTINCT paths would turn an unbounded memo into a leak, so the
 * bound is a law of the cache, not an optimization hint.
 *
 * Each pin here reddens a specific mutation:
 * - drop the eviction loop        -> the flood test's ceiling assert trips
 * - drop the recall touch         -> the flood test's "still walking this"
 *                                    key gets evicted as if it were stale
 * - key memo entries by path only -> the file/dir separation test answers a
 *                                    file ask from a directory verdict
 * - recompute a hidden verdict    -> the eviction identity test sees the
 *                                    deciding-rule text or the undecidable
 *                                    report drift between asks
 */
final class VerdictMemoTest extends TestCase
{
    private static function memoRules(string $gitignoreBody): IgnoreRules
    {
        return IgnoreRules::fromPaths(['.gitignore' => $gitignoreBody]);
    }

    /** @return array<string, array{0: ?bool, 1: ?string}> */
    private static function memoOf(IgnoreRules $rules): array
    {
        $property = new ReflectionProperty(IgnoreRules::class, 'verdictMemo');

        /** @var array<string, array{0: ?bool, 1: ?string}> $memo */
        $memo = $property->getValue($rules);

        return $memo;
    }

    public function testTheMemoStaysInsideItsCeilingUnderAPathFlood(): void
    {
        $rules = self::memoRules("*.z\n");
        $capacity = IgnoreRules::VERDICT_MEMO_CAP;
        $paths = $capacity * 2;

        for ($i = 0; $i < $paths; $i++) {
            self::assertTrue($rules->isIgnored("walk/file$i.z", false), "file$i.z must be hidden by *.z");
        }

        $memo = self::memoOf($rules);
        self::assertLessThanOrEqual($capacity, count($memo), 'the memo outlived its ceiling');
        // The flood genuinely pushed the memo past capacity: the shared parent
        // directory (touched on every ask) and the newest leaf must still be
        // resident, and the very first leaf must have been evicted.
        self::assertArrayHasKey("walk\0d", $memo, 'a directory re-asked on every step is not stale');
        self::assertArrayHasKey("walk/file" . ($paths - 1) . ".z\0f", $memo, 'the freshest verdict must be resident');
        self::assertArrayNotHasKey("walk/file0.z\0f", $memo, 'the oldest verdict must have been evicted');
    }

    public function testAnEvictedVerdictIsRecomputedIdentically(): void
    {
        $rules = self::memoRules("*.log\n!keep.log\n");
        $hidden = $rules->ignores('a/x.log', false);
        $reincluded = $rules->ignores('a/keep.log', false);

        self::assertSame('.gitignore: *.log', $hidden);
        self::assertNull($reincluded, 'the negation must keep keep.log visible');

        for ($i = 0; $i <= IgnoreRules::VERDICT_MEMO_CAP; $i++) {
            self::assertNull($rules->ignores("flood$i/plain.php", false));
        }

        self::assertSame($hidden, $rules->ignores('a/x.log', false), 'eviction must replay the same deciding rule');
        self::assertNull($rules->ignores('a/keep.log', false), 'eviction must replay the same re-inclusion');
    }

    public function testFileAndDirectoryVerdictsNeverShareAMemoKey(): void
    {
        foreach (['dir first', 'file first'] as $order) {
            $rules = self::memoRules("foo/\n");
            $dirFirst = $order === 'dir first';

            if ($dirFirst) {
                self::assertSame('.gitignore: foo/', $rules->ignores('foo', true));
            }

            self::assertNull($rules->ignores('foo', false), "$order: a directory-only rule must not hide a same-named file");

            if (!$dirFirst) {
                self::assertSame('.gitignore: foo/', $rules->ignores('foo', true), "$order: the file ask must not hide the directory verdict");
            }
        }
    }

    public function testTheHostileUndecidableStorySurvivesMemoEviction(): void
    {
        $hostile = str_repeat('*a', 1000) . '*c';
        $rules = self::memoRules($hostile . "\n");
        $path = str_repeat('x', 300) . '/' . str_repeat('y', 300) . '/one.txt';

        self::assertSame('.gitignore: ' . $hostile, $rules->ignores($path, false), 'undecidable must fail CLOSED toward hiding');
        self::assertSame(['.gitignore: ' . $hostile], $rules->undecidablePatterns());

        for ($i = 0; $i <= IgnoreRules::VERDICT_MEMO_CAP; $i++) {
            self::assertNull($rules->ignores('q' . $i, false));
        }

        self::assertSame('.gitignore: ' . $hostile, $rules->ignores($path, false), 'eviction must not soften the fail-closed answer');
        self::assertCount(1, $rules->undecidablePatterns(), 'recomputing an undecidable verdict must not double-report it');
    }
}
