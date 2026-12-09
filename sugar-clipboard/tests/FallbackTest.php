<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Fallback;

final class FallbackTest extends TestCase
{
    public function testCaseValues(): void
    {
        self::assertSame('always', Fallback::Always->value);
        self::assertSame('when_unsupported', Fallback::WhenUnsupported->value);
        self::assertSame('never', Fallback::Never->value);
    }

    public function testExactlyThreePolicies(): void
    {
        self::assertCount(3, Fallback::cases());
    }
}
