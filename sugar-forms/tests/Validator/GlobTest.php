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
}
