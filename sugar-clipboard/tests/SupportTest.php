<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Support;

final class SupportTest extends TestCase
{
    public function testOnlyAcceptedIsCredible(): void
    {
        self::assertTrue(Support::Accepted->credible());
        self::assertFalse(Support::Conditional->credible());
        self::assertFalse(Support::Refused->credible());
        self::assertFalse(Support::Unknown->credible());
    }

    public function testCaseValues(): void
    {
        self::assertSame('accepted', Support::Accepted->value);
        self::assertSame('conditional', Support::Conditional->value);
        self::assertSame('refused', Support::Refused->value);
        self::assertSame('unknown', Support::Unknown->value);
    }

    public function testExactlyFourVerdicts(): void
    {
        self::assertCount(4, Support::cases());
    }
}
