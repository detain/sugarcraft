<?php

declare(strict_types=1);

namespace SugarCraft\ScriptUi\Tests\Completion;

use PHPUnit\Framework\TestCase;
use SugarCraft\ScriptUi\Completion\CompletionEscaper;

final class CompletionEscaperTest extends TestCase
{
    public function testSafeNameAcceptsValidIdentifiers(): void
    {
        $this->assertSame('style', CompletionEscaper::safeName('style'));
        $this->assertSame('choose', CompletionEscaper::safeName('choose'));
        $this->assertSame('my-command', CompletionEscaper::safeName('my-command'));
        $this->assertSame('my_command', CompletionEscaper::safeName('my_command'));
        $this->assertSame('format2', CompletionEscaper::safeName('format2'));
        $this->assertSame('a', CompletionEscaper::safeName('a'));
    }

    public function testSafeNameRejectsShellMetacharacters(): void
    {
        // Semicolon — command separator.
        $this->assertNull(CompletionEscaper::safeName('evil; rm -rf /'));
        // Dollar-substitution.
        $this->assertNull(CompletionEscaper::safeName('$(touch x)'));
        // Backtick substitution.
        $this->assertNull(CompletionEscaper::safeName('`ls`'));
        // Pipe.
        $this->assertNull(CompletionEscaper::safeName('a|b'));
        // Redirect.
        $this->assertNull(CompletionEscaper::safeName('a>/dev/null'));
        // Ampersand (background).
        $this->assertNull(CompletionEscaper::safeName('a&b'));
        // Newline.
        $this->assertNull(CompletionEscaper::safeName("a\nb"));
        // Single quote (shell injection).
        $this->assertNull(CompletionEscaper::safeName("a'b"));
        // Double quote.
        $this->assertNull(CompletionEscaper::safeName('a"b'));
        // Hash (comment).
        $this->assertNull(CompletionEscaper::safeName('a#b'));
        // Space.
        $this->assertNull(CompletionEscaper::safeName('a b'));
    }

    public function testFilterSafeListKeepsOnlyValidNames(): void
    {
        $input = ['style', 'evil; rm', 'choose', '$(echo)', 'confirm'];
        $expected = ['style', 'choose', 'confirm'];
        $this->assertSame($expected, CompletionEscaper::filterSafeList($input));
    }

    public function testFilterSafeListReturnsEmptyArrayWhenAllUnsafe(): void
    {
        $input = ['evil;', '$(x)', 'a>b'];
        $this->assertSame([], CompletionEscaper::filterSafeList($input));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function adversarialLabelProvider(): array
    {
        // HH-01 fixtures: each was the crafted-label shape that could reach
        // execution when the escape pass shared a statement with `eval`/
        // `set -- $line` instead of standing on its own data line.
        return [
            "unterminated quote x'" => ["x'"],
            'history flag x!y' => ['x!y'],
            'expansion flag x^y' => ['x^y'],
            'command separator x;y' => ['x;y'],
            'subshell paren x(y' => ['x(y'],
        ];
    }

    /**
     * @dataProvider adversarialLabelProvider
     */
    public function testRenderZshLabelRefusesAdversarialLabels(string $label): void
    {
        $this->assertNull(
            CompletionEscaper::renderZshLabel($label),
            'a crafted label must be refused outright, never emitted onto a line zsh parses',
        );
        $this->assertNull(CompletionEscaper::renderZshLabel('style', ['--' . $label]));
    }

    public function testRenderZshLabelEmitsPureQuotedDataLine(): void
    {
        $line = CompletionEscaper::renderZshLabel('style', ['--bold', '--foreground']);

        // Byte-exact candidate line: quoted data on its own statement line.
        $this->assertSame(
            "        'style:' \"(--bold\n                --foreground)\" \\",
            $line,
        );
        // The line must not carry the shell parser with it: no eval-join, no
        // word-splitting `set -- $line` sharing the statement.
        $this->assertStringNotContainsString('eval', (string) $line);
        $this->assertStringNotContainsString('set --', (string) $line);
    }

    public function testRenderZshLabelWithNoOptionsStillQuoted(): void
    {
        $this->assertSame(
            "        'choose:' \"()\" \\",
            CompletionEscaper::renderZshLabel('choose'),
        );
    }
}
