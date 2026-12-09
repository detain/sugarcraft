<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Protocol;

use JsonException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\WsRpc\Protocol\ErrorCode;
use SugarCraft\WsRpc\Protocol\RpcError;

final class RpcErrorTest extends TestCase
{
    public function testItIsAThrowableCarryingCodeAndData(): void
    {
        $error = new RpcError(-32000, 'backend down', ['retry' => true]);

        self::assertInstanceOf(RuntimeException::class, $error);
        self::assertSame(-32000, $error->code());
        self::assertSame('backend down', $error->getMessage());
        self::assertSame(['retry' => true], $error->data);
    }

    public function testTheStandardStaticsCarryTheirCodes(): void
    {
        self::assertSame(ErrorCode::ParseError->value, RpcError::parseError()->code());
        self::assertSame(ErrorCode::InvalidRequest->value, RpcError::invalidRequest('why')->code());
        self::assertSame(ErrorCode::MethodNotFound->value, RpcError::methodNotFound('m')->code());
        self::assertSame(ErrorCode::InvalidParams->value, RpcError::invalidParams('why')->code());
        self::assertSame(ErrorCode::InternalError->value, RpcError::internal('why')->code());
    }

    public function testTheDefaultMessagesComeFromTheErrorCodeTable(): void
    {
        self::assertSame(
            ErrorCode::ParseError->defaultMessage(),
            RpcError::parseError()->getMessage(),
        );
        self::assertSame(
            ErrorCode::InvalidRequest->defaultMessage(),
            RpcError::invalidRequest()->getMessage(),
        );
        self::assertSame('why', RpcError::invalidRequest('why')->getMessage());
    }

    public function testMethodNotFoundNamesTheOffendingMethodInItsData(): void
    {
        self::assertSame(['method' => 'nope'], RpcError::methodNotFound('nope')->data);
    }

    public function testInternalCarriesThePreviousThrowable(): void
    {
        $previous = new RuntimeException('root cause');
        $error = RpcError::internal('wrapped', $previous);

        self::assertSame($previous, $error->getPrevious());
    }

    public function testStandardCodeMapsOnlyTheFiveProtocolCodes(): void
    {
        self::assertSame(ErrorCode::InternalError, RpcError::internal('x')->standardCode());
        self::assertNull((new RpcError(-32000, 'server range'))->standardCode());
    }

    public function testWireArrayOmitsEmptyDataAndKeepsPopulatedData(): void
    {
        $bare = RpcError::invalidParams('bad')->wireArray();
        self::assertSame(
            ['code' => ErrorCode::InvalidParams->value, 'message' => 'bad'],
            $bare,
        );

        $withData = (new RpcError(-32001, 'custom', ['x' => 1]))->wireArray();
        self::assertSame(['code' => -32001, 'message' => 'custom', 'data' => ['x' => 1]], $withData);
    }

    public function testFromWireParsesAWellFormedErrorObject(): void
    {
        $error = RpcError::fromWire(['code' => -32601, 'message' => 'gone', 'data' => ['method' => 'm']]);

        self::assertSame(-32601, $error->code());
        self::assertSame('gone', $error->getMessage());
        self::assertSame(['method' => 'm'], $error->data);
        self::assertSame(ErrorCode::MethodNotFound, $error->standardCode());
    }

    public function testFromWireRefusesMissingOrMisshapenMembers(): void
    {
        $cases = [
            'missing code' => ['message' => 'x'],
            'missing message' => ['code' => -1],
            'non-int code' => ['code' => '-1', 'message' => 'x'],
            'non-string message' => ['code' => -1, 'message' => 5],
        ];

        foreach ($cases as $label => $wire) {
            try {
                RpcError::fromWire($wire);
                self::fail("{$label} must be refused");
            } catch (JsonException $exception) {
                self::assertStringContainsString('int code and string message', $exception->getMessage());
            }
        }
    }

    public function testFromWireRefusesNonArrayData(): void
    {
        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('error data must be an object or array');

        RpcError::fromWire(['code' => -1, 'message' => 'x', 'data' => 'scalar']);
    }

    public function testFromWireToleratesAnAbsentDataMember(): void
    {
        $error = RpcError::fromWire(['code' => -1, 'message' => 'x']);

        self::assertSame([], $error->data);
    }
}
