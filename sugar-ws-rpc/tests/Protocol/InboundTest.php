<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Protocol;

use LogicException;
use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Protocol\Inbound;
use SugarCraft\WsRpc\Protocol\Request;
use SugarCraft\WsRpc\Protocol\RpcError;
use SugarCraft\WsRpc\Protocol\RpcResponse;

final class InboundTest extends TestCase
{
    public function testAResponsesInboundExposesItsListAndBatchFlag(): void
    {
        $response = RpcResponse::ok(1, 'x');
        $inbound = Inbound::responses([$response], true);

        self::assertSame(Inbound::KIND_RESPONSES, $inbound->kind);
        self::assertTrue($inbound->isResponses());
        self::assertFalse($inbound->isRequests());
        self::assertFalse($inbound->isError());
        self::assertTrue($inbound->batch);
        self::assertSame([$response], $inbound->responseList());
    }

    public function testReadingTheWrongShapeFailsLoudly(): void
    {
        $inbound = Inbound::responses([RpcResponse::ok(1, 'x')], false);

        self::assertFalse($inbound->batch);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('inbound message holds no requests');

        $inbound->requestList();
    }

    public function testARequestsInboundCarriesItsRequestList(): void
    {
        $request = new Request('m', [], 1, true);
        $inbound = Inbound::requests([$request], false);

        self::assertSame(Inbound::KIND_REQUESTS, $inbound->kind);
        self::assertTrue($inbound->isRequests());
        self::assertSame([$request], $inbound->requestList());
    }

    public function testAnErrorInboundCarriesTheErrorAndOptionalEchoId(): void
    {
        $error = RpcError::parseError();
        $inbound = Inbound::error($error, 'e7');

        self::assertSame(Inbound::KIND_ERROR, $inbound->kind);
        self::assertTrue($inbound->isError());
        self::assertSame($error, $inbound->protocolError());
        self::assertSame('e7', $inbound->echoId);
    }

    public function testACleanInboundRefusesProtocolErrorReads(): void
    {
        $inbound = Inbound::responses([RpcResponse::ok(1, 'x')], false);

        self::assertNull($inbound->error);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('inbound message carries no protocol error');

        $inbound->protocolError();
    }
}
