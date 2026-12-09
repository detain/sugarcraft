<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Client;

use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Client\CallResult;
use TypeError;

/**
 * The correlation pair request() resolves with: every response carries back
 * the id that was sent, even though callers never choose ids themselves.
 */
final class CallResultTest extends TestCase
{
    public function testCarriesTheAssignedIdAndPayload(): void
    {
        $result = new CallResult(7, ['answer' => 42]);

        self::assertSame(7, $result->id());
        self::assertSame(['answer' => 42], $result->payload());
    }

    public function testStringIdsAndNullPayloadsRoundTrip(): void
    {
        $result = new CallResult('abc-1', null);

        self::assertSame('abc-1', $result->id());
        self::assertNull($result->payload());
    }

    public function testRejectsAnIdTypeTheWireCannotCarry(): void
    {
        $this->expectException(TypeError::class);

        /** @psalm-suppress InvalidArgument */
        new CallResult(1.5, 'x');
    }
}
