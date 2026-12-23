<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Bridge\CommandLine;

final class CommandLineTest extends TestCase
{
    #[TestWith(['!ls -l', true, true])]
    #[TestWith(["! ls\n", true, true])]
    #[TestWith(["!ls\nrm x", false, false])]
    #[TestWith(["!ls\rrm x", false, false])]
    #[TestWith(['!', false, false])]
    #[TestWith([' !ls', true, true])]
    #[TestWith(["\u{200B} !ls", false, false])]
    #[TestWith(['what does !ls do', false, false])]
    #[TestWith(['/status', false, true])]
    #[TestWith(["/review the\nlast change", false, true])]
    #[TestWith(['/plugin:über-skill now', false, true])]
    #[TestWith(['/deploy/staging now', false, true])]
    #[TestWith(['/v1.2', false, true])]
    #[TestWith(['/2fa', false, true])]
    #[TestWith(['/_x', false, true])]
    #[TestWith(['/foo.', false, true])]
    #[TestWith(['/etc/hosts is wrong', false, true])]
    #[TestWith(['mcp auth example', false, true])]
    #[TestWith(["mcp  auth", false, true])]
    #[TestWith(['mcp authors', false, false])]
    #[TestWith(['the mcp auth', false, false])]
    #[TestWith(["\u{E0041}!ls", true, true])]
    #[TestWith(["\u{E0041}/status", false, true])]
    #[TestWith([" \u{E0041} !ls", true, true])]
    #[TestWith(["\u{200B}!ls", true, true])]
    #[TestWith(["\u{FEFF}\u{2060}/status", false, true])]
    #[TestWith(["\u{202E}mcp\u{200B} auth", false, true])]
    #[TestWith(["\u{200D}\u{202E}/2fa", false, true])]
    #[TestWith(["\u{00AD}/2fa", false, false])]
    #[TestWith(['//status', false, false])]
    #[TestWith(['/ status', false, false])]
    #[TestWith(['/2 of them', false, true])]
    #[TestWith(['', false, false])]
    public function testACommandIsKnownByItsBeginning(string $text, bool $isShell, bool $is): void
    {
        self::assertSame($isShell, CommandLine::isShell($text));
        self::assertSame($is, CommandLine::is($text));
    }

    #[TestWith(['one', false])]
    #[TestWith(['what does !ls do', false])]
    #[TestWith(['mcp', false])]
    #[TestWith(['!', true])]
    #[TestWith(["\u{200B}!", true])]
    #[TestWith(["!ls\nls", true])]
    #[TestWith(['/ foo', true])]
    #[TestWith(['//foo', true])]
    #[TestWith(['mcp auth', true])]
    public function testATextThatBeginsLikeACommandIsNotPutWithOthers(string $text, bool $alone): void
    {
        self::assertSame($alone, CommandLine::standsAlone($text));
    }

    public function testTextsSentTogetherBeginWithALineOfTheBridge(): void
    {
        self::assertSame('one', CommandLine::together(['one']));
        self::assertSame("Messages sent together:\n\n!\n\ntouch it", CommandLine::together(['!', 'touch it']));
    }
}
