<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Protocol\ErrorCode;

final class ErrorCodeTest extends TestCase
{
    public function testTheFiveStandardCodesMatchTheJsonRpcSpecification(): void
    {
        self::assertSame(-32700, ErrorCode::ParseError->value);
        self::assertSame(-32600, ErrorCode::InvalidRequest->value);
        self::assertSame(-32601, ErrorCode::MethodNotFound->value);
        self::assertSame(-32602, ErrorCode::InvalidParams->value);
        self::assertSame(-32603, ErrorCode::InternalError->value);
    }

    public function testFromIntResolvesOnlyTheStandardCodes(): void
    {
        foreach (ErrorCode::cases() as $case) {
            self::assertSame($case, ErrorCode::fromInt($case->value));
        }

        self::assertNull(ErrorCode::fromInt(-32000));
        self::assertNull(ErrorCode::fromInt(0));
        self::assertNull(ErrorCode::fromInt(1));
    }

    public function testDefaultMessagesCoverEveryCase(): void
    {
        $expected = [
            ErrorCode::ParseError->value => 'Invalid JSON was received by the server',
            ErrorCode::InvalidRequest->value => 'The JSON sent is not a valid Request object',
            ErrorCode::MethodNotFound->value => 'The method does not exist / is not available',
            ErrorCode::InvalidParams->value => 'Invalid method parameter(s)',
            ErrorCode::InternalError->value => 'Internal JSON-RPC error',
        ];

        foreach (ErrorCode::cases() as $case) {
            self::assertSame($expected[$case->value], $case->defaultMessage());
        }
    }
}
