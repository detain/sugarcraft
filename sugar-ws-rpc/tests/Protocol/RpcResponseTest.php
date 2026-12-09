<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Protocol;

use LogicException;
use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Protocol\RpcError;
use SugarCraft\WsRpc\Protocol\RpcResponse;

final class RpcResponseTest extends TestCase
{
    public function testASuccessfulResponseCarriesItsResult(): void
    {
        $response = RpcResponse::ok(7, 'payload');

        self::assertSame(7, $response->id());
        self::assertFalse($response->isError());
        self::assertTrue($response->hasResult());
        self::assertSame('payload', $response->result());
        self::assertNull($response->error());
    }

    public function testAnExplicitNullResultIsStillAResult(): void
    {
        $response = RpcResponse::ok(1, null);

        self::assertTrue($response->hasResult());
        self::assertNull($response->result());
    }

    public function testAnErrorResponseRefusesResultReads(): void
    {
        $error = RpcError::methodNotFound('gone');
        $response = RpcResponse::failure('e1', $error);

        self::assertSame('e1', $response->id());
        self::assertTrue($response->isError());
        self::assertFalse($response->hasResult());
        self::assertSame($error, $response->error());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('error responses carry no result');

        $response->result();
    }

    public function testKeyCastsTheIdToItsStringForm(): void
    {
        self::assertSame('7', RpcResponse::ok(7, 1)->key());
        self::assertSame('7', RpcResponse::ok('7', 1)->key());
        self::assertSame('abc', RpcResponse::ok('abc', 1)->key());
    }
}
