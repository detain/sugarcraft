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
    #[TestWith([' !ls', false, false])]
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
    #[TestWith(['//status', false, false])]
    #[TestWith(['/ status', false, false])]
    #[TestWith(['/2 of them', false, true])]
    #[TestWith(['', false, false])]
    public function testACommandIsKnownByItsBeginning(string $text, bool $isShell, bool $is): void
    {
        self::assertSame($isShell, CommandLine::isShell($text));
        self::assertSame($is, CommandLine::is($text));
    }

    #[TestWith(['one', 'two', true])]
    #[TestWith(['!', 'touch the-subject', false])]
    #[TestWith(['one', '!', false])]
    #[TestWith(["!ls\nls", 'two', false])]
    #[TestWith(['/foo.', 'two', false])]
    #[TestWith(['one', '/foo.', false])]
    #[TestWith(['/ foo', 'two', false])]
    #[TestWith(['//foo', 'two', false])]
    #[TestWith(['mcp auth', 'two', false])]
    #[TestWith(['one', 'mcp auth', false])]
    #[TestWith(['mcp', 'auth example', false])]
    #[TestWith(['one', '', true])]
    public function testTextsJoinOnlyWhereNoCommandCanComeOfIt(string $before, string $text, bool $joins): void
    {
        self::assertSame($joins, CommandLine::joins($before, $text));
    }
}
