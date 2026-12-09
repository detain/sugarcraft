<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Protocol\Request;

final class RequestTest extends TestCase
{
    public function testAnUnidentifiedRequestIsANotification(): void
    {
        $request = new Request('ping');

        self::assertSame('ping', $request->method());
        self::assertSame([], $request->params());
        self::assertNull($request->id());
        self::assertFalse($request->hasId());
        self::assertTrue($request->isNotification());
    }

    public function testAnIdCarryingRequestIsNotANotification(): void
    {
        $request = new Request('sum', ['a' => 1], 5, true);

        self::assertSame(['a' => 1], $request->params());
        self::assertSame(5, $request->id());
        self::assertTrue($request->hasId());
        self::assertFalse($request->isNotification());
    }

    public function testStringIdsAreSupported(): void
    {
        $request = new Request('m', [], 'abc', true);

        self::assertSame('abc', $request->id());
        self::assertTrue($request->hasId());
    }
}
