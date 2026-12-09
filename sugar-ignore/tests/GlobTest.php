<?php

declare(strict_types=1);

namespace SugarCraft\Ignore\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Ignore\Glob;

/**
 * Pins the {@see Glob} one-line door: the shape table re-asserts the
 * gitignore(5) reading this library's Pattern already commits to, and the
 * run shapes prove the door's own laws — polarity belongs to the ruleset,
 * a skipped line is decidable-false, null is reserved for undecidable, and
 * the answer does not change when the fast path errors.
 *
 * Each test reddens under one mutation and why it does is named in the test:
 * drop the dir-only guard and the 'build/'-on-file rows flip; answer null
 * for skipped lines and the comment rows flip; route a pcre-errored match
 * as "no match" and the starved run flips; let `!` invert the body and the
 * polarity rows flip.
 */
final class GlobTest extends TestCase
{
    /**
     * Shape table: [pattern line, path, isDir, expected].
     *
     * @return array<string, array{0: string, 1: string, 2: bool, 3: bool}>
     */
    public static function shapeTable(): array
    {
        return [
            'star reaches the name at any depth' => ['*.log', 'x.log', false, true],
            'bare pattern walks any parent' => ['*.log', 'a/b/x.log', false, true],
            'star does not splice inside a name' => ['*.log', 'x.logs', false, false],
            'anchored slash accepts the top name' => ['/top', 'top', false, true],
            'anchored slash refuses the nested name' => ['/top', 'a/top', false, false],
            'bare name reaches nested copies' => ['top', 'a/top', false, true],
            'dir-only rule accepts a dir' => ['build/', 'build', true, true],
            'dir-only rule refuses the same-named file' => ['build/', 'build', false, false],
            'dir-only bare name still walks parents' => ['build/', 'x/build', true, true],
            'double star bridges segments' => ['a/**/b', 'a/b', false, true],
            'double star bridges deep' => ['a/**/b', 'a/x/y/b', false, true],
            'anchored pattern refuses earlier roots' => ['a/**/b', 'x/a/b', false, false],
            'leading double star reaches depth' => ['**/foo', 'x/y/foo', false, true],
            'leading double star keeps whole names' => ['**/foo', 'foobar', false, false],
            'the body stops at the named segment' => ['**/foo', 'x/foo/bar', false, false],
            'trailing double star takes contents' => ['foo/**', 'foo/x', false, true],
            'trailing double star skips the dir itself' => ['foo/**', 'foo', false, false],
            'braces are literal in gitignore' => ['{a,b}', '{a,b}', false, true],
            'braces do not expand' => ['{a,b}', 'a', false, false],
            'hash escapes to a literal' => ['\#hash', '#hash', false, true],
            'bang escapes to a literal' => ['\!bang', '!bang', false, true],
            'polarity lives in the ruleset (body answers)' => ['!keep', 'keep', false, true],
            'polarity body still matches whole names' => ['!keep', 'keep.txt', false, false],
            'comment line never fires' => ['#comment', 'comment', false, false],
            'blank line never fires' => ['', 'x', false, false],
            'bare bang never fires' => ['!', 'x', false, false],
            'whitespace-only never fires' => ['   ', 'x', false, false],
            'class and one-star shape' => ['l?g[0-9]*.t*t', 'log7a.txt', false, true],
            'class refuses the wrong character' => ['l?g[0-9]*.t*t', 'logX.txt', false, false],
            'unescaped trailing space is trimmed' => ['foo   ', 'foo', false, true],
            'escaped trailing space survives' => ['foo\ ', 'foo ', false, true],
            'split stars cross segments' => ['a**b', 'a/x/b', false, true],
            'split stars keep the order' => ['a**b', 'ba', false, false],
            'triple star is a greedy glob' => ['***', 'x', false, true],
        ];
    }

    public function testTheTableAnswersEveryShape(): void
    {
        foreach (self::shapeTable() as $case => [$pattern, $path, $isDir, $expected]) {
            $answer = Glob::matches($pattern, $path, $isDir);
            $this->assertSame(
                $expected,
                $answer,
                "shape '{$case}' (pattern '{$pattern}' vs '{$path}')",
            );
        }
    }

    public function testTheTableAnswersIdenticallyWhenEveryRegexStarves(): void
    {
        // With backtrack budget at one, the PCRE path errors to null for every
        // pcre-classified row; each must fall through to the automaton and
        // return the SAME verdict. A door that reports a PCRE error as
        // "no match" flips exactly the rows whose truth is true-via-regex.
        $previous = (string) ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            foreach (self::shapeTable() as $case => [$pattern, $path, $isDir, $expected]) {
                $answer = Glob::matches($pattern, $path, $isDir);
                $this->assertSame(
                    $expected,
                    $answer,
                    "starved shape '{$case}' (pattern '{$pattern}' vs '{$path}')",
                );
            }
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }

    public function testAnUndecidablePatternAnswersNull(): void
    {
        // The hostile pair from this library's backtracking story: a 2,000-
        // token pattern over two long segments cannot finish inside the
        // automaton budget. The honest answer is null — an engine that
        // guessed false here would reveal files git hides.
        $pattern = \str_repeat('*a', 1000) . '*c';
        $path = \str_repeat('x', 300) . '/' . \str_repeat('y', 300) . '/one.txt';

        $this->assertNull(Glob::matches($pattern, $path));
    }

    public function testCheapPatternsAlwaysAnswer(): void
    {
        // The same duel shape, priced inside budget, must answer a bool —
        // pinning that null is reserved for real starvation, not laziness.
        $answer = Glob::matches('**a**a**c', 'xxc');

        $this->assertIsBool($answer);
        $this->assertFalse($answer);
    }

    public function testDirectoryAsksUseTheKnowledgeOnlyACallerHolds(): void
    {
        // 'build/' accepting the same path string as dir-yes/file-no proves
        // $isDir is load-bearing, not decoration.
        $this->assertTrue(Glob::matches('build/', 'build', true));
        $this->assertFalse(Glob::matches('build/', 'build', false));
    }

    public function testAnchoredDirectoryPatternCombinesBothLaws(): void
    {
        // '/top/' is anchored AND dir-only: accepts only the top-level dir.
        $this->assertTrue(Glob::matches('/top/', 'top', true));
        $this->assertFalse(Glob::matches('/top/', 'top', false));
        $this->assertFalse(Glob::matches('/top/', 'a/top', true));
    }
}
