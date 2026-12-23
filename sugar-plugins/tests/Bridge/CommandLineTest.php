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
    #[TestWith(['/etc/hosts is wrong', false, false])]
    #[TestWith(['//status', false, false])]
    #[TestWith(['/ status', false, false])]
    #[TestWith(['/2 of them', false, false])]
    #[TestWith(['', false, false])]
    public function testACommandIsKnownByItsBeginning(string $text, bool $isShell, bool $is): void
    {
        self::assertSame($isShell, CommandLine::isShell($text));
        self::assertSame($is, CommandLine::is($text));
    }
}
