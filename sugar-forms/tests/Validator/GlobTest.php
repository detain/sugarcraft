<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Validator;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\Validator\Glob;

final class GlobTest extends TestCase
{
    public function testStarMatchesAcrossExtensions(): void
    {
        $v = new Glob('*.md');
        $this->assertSame(true, $v->validate('README.md'));
        $this->assertSame(true, $v->validate('a-b_c.1.md'));
        $this->assertSame(true, $v->validate('.md'));
        $this->assertSame('Input does not match the pattern *.md', $v->validate('notes.txt'));
        $this->assertSame('Input does not match the pattern *.md', $v->validate('md'));
    }

    public function testWholeStringAnchoring(): void
    {
        // Both anchors are load-bearing, one leg each: without ^ the leading
        // 'x' input would ride a substring match; without $ the trailing 'x'
        // input would (pattern exhausted early on a prefix of the subject).
        $v = new Glob('readme.md');
        $this->assertSame(true, $v->validate('readme.md'));
        $this->assertSame('Input does not match the pattern readme.md', $v->validate('xreadme.mdx'));
        $this->assertSame('Input does not match the pattern readme.md', $v->validate('readme.mdx'));
    }

    public function testQuestionMarkAndClasses(): void
    {
        $v = new Glob('page[0-9]?.html');
        $this->assertSame(true, $v->validate('page12.html'));
        $this->assertSame('Input does not match the pattern page[0-9]?.html', $v->validate('pageab.html'));
        $this->assertSame('Input does not match the pattern page[0-9]?.html', $v->validate('page123.html'));
    }

    public function testDotsAreLiteralsNotRegexWildcards(): void
    {
        // The escape-leg discriminator: an unescaped '.' would match 'xmdy'.
        $v = new Glob('x.md');
        $this->assertSame('Input does not match the pattern x.md', $v->validate('xmdy'));
    }

    public function testBasenameSemantics(): void
    {
        $v = new Glob('*.md');
        // Path inputs are judged by their file name: traversal does not
        // smuggle a .txt past the extension leg.
        $this->assertSame(true, $v->validate('notes/2024/todo.md'));
        $this->assertSame('Input does not match the pattern *.md', $v->validate('notes/todo.txt'));
        // pathinfo's basename of a trailing-slash path is the last DIRECTORY
        // segment — 'dir' is not a *.md entry.
        $this->assertSame('Input does not match the pattern *.md', $v->validate('dir/'));
    }

    public function testBacktrackingIsLiteral(): void
    {
        $v = new Glob('*');
        $this->assertSame(true, $v->validate('anything'));
        $this->assertSame(true, $v->validate('with*star'));
        $this->assertSame(true, $v->validate('a+b(c){d}^$|e\\f'));
    }

    public function testEmptyInputPassesThroughToRequiredLeg(): void
    {
        $v = new Glob('*.md');
        $this->assertSame(true, $v->validate(''));
    }

    public function testDoorRefusesEmptyPattern(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Glob pattern must not be empty.');
        new Glob('');
    }

    public function testDoorRefusesUnbalancedBracket(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unbalanced [] in a glob pattern: page[0-9');
        new Glob('page[0-9');
    }

    public function testDoorRefusesNestedBracketClass(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Nested [] classes are forbidden in a glob pattern: a[b[c]d]');
        new Glob('a[b[c]d]');
    }

    public function testTranslatedRegexIsIntrospectable(): void
    {
        $v = new Glob('a*?b.md');
        $this->assertSame('#^a.*.b\.md$#u', $v->regex);
    }

    // --- STEP-24 pins: delimiter escaping, compile probe, scoped PCRE budget ---

    public function testHashIsEscapedNotTreatedAsDelimiter(): void
    {
        // '#' is the translation's own delimiter: unescaped, 'notes#1*'
        // truncated the regex body mid-pattern ('Unknown modifier' warning)
        // and every input — including the real filename it names — read as a
        // mismatch. It must come back as a literal.
        $v = new Glob('notes#1*');
        $this->assertSame('#^notes\#1.*$#u', $v->regex);
        $this->assertSame(true, $v->validate('notes#1.txt'));
        $this->assertSame(true, $v->validate('notes#1'));
        $this->assertSame('Input does not match the pattern notes#1*', $v->validate('other.txt'));
    }

    public function testHashInsideClassIsLiteral(): void
    {
        // PHP's parser ends the body at an unescaped '#' even inside [...],
        // so the class leg needs the same escape.
        $v = new Glob('[a#b]x');
        $this->assertSame(true, $v->validate('#x'));
        $this->assertSame(true, $v->validate('ax'));
        $this->assertSame('Input does not match the pattern [a#b]x', $v->validate('zx'));
    }

    public function testDoorCompileProbesTranslation(): void
    {
        // [z-a] balances its [] but PCRE rejects the inverted range; without
        // the probe the invalid regex only surfaces as a match-time warning.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid regex pattern: #^page[z-a]$#u');
        new Glob('page[z-a]');
    }

    public function testBudgetIsScopedNotAmbient(): void
    {
        // A starved ambient pcre.backtrack_limit must not leak into the
        // match: the validator raises its own budget for the preg_match and
        // hands the ambient values back unchanged. Base run records the
        // unbounded today — with ambient '1' the pre-fix match exhausted and
        // this same valid input was rejected.
        $backBefore = ini_get('pcre.backtrack_limit');
        $recBefore  = ini_get('pcre.recursion_limit');
        try {
            $v = new Glob('*x*');
            ini_set('pcre.backtrack_limit', '1');
            // 50 chars ahead of the interior 'x' cost more than one backtrack.
            $this->assertSame(true, $v->validate(\str_repeat('a', 50) . 'x' . \str_repeat('a', 50)));
            $this->assertSame('1', ini_get('pcre.backtrack_limit'), 'ambient restored unchanged');
            $this->assertSame($recBefore, ini_get('pcre.recursion_limit'), 'ambient restored unchanged');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backBefore);
            ini_set('pcre.recursion_limit', (string) $recBefore);
        }
    }

    public function testBacktrackExhaustionFailsClosed(): void
    {
        // Many '*' legs against a long pasted value multiply into a
        // catastrophic backtracker the translation can emit. Under the scoped
        // budget the work is bounded and the answer is INVALID (fail closed)
        // even when the ambient ini is generous.
        $backBefore = ini_get('pcre.backtrack_limit');
        $pattern    = \str_repeat('*', 12) . 'x';
        try {
            $v = new Glob($pattern);
            ini_set('pcre.backtrack_limit', '10000000');
            $result = $v->validate('x' . \str_repeat('a', 200));
            $this->assertSame('Input does not match the pattern ' . $pattern, $result);
            $this->assertSame('10000000', ini_get('pcre.backtrack_limit'), 'ambient restored unchanged');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backBefore);
        }
    }
}
