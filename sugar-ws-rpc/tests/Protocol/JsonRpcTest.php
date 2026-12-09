<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Protocol;

use JsonException;
use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Protocol\ErrorCode;
use SugarCraft\WsRpc\Protocol\JsonRpc;
use SugarCraft\WsRpc\Protocol\Request;
use SugarCraft\WsRpc\Protocol\RpcError;
use SugarCraft\WsRpc\Protocol\RpcResponse;

/**
 * The JSON-RPC 2.0 codec: every encoder's wire shape, every decoder
 * refusal, and the never-throws contract of decode().
 */
final class JsonRpcTest extends TestCase
{
    public function testEncodeRequestCarriesVersionIdMethodAndParams(): void
    {
        $wire = JsonRpc::encodeRequest('ping', ['n' => 1], 7);
        $decoded = json_decode($wire, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('2.0', $decoded['jsonrpc']);
        self::assertSame(7, $decoded['id']);
        self::assertSame('ping', $decoded['method']);
        self::assertSame(['n' => 1], $decoded['params']);
    }

    public function testEncodeRequestRefusesTheEmptyStringId(): void
    {
        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('ids must not be the empty string');

        JsonRpc::encodeRequest('m', [], '');
    }

    public function testEncodeNotificationOmitsTheIdAndEmptyParamsBecomeAnObject(): void
    {
        $wire = JsonRpc::encodeNotification('notify');
        $decoded = json_decode($wire, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('2.0', $decoded['jsonrpc']);
        self::assertSame('notify', $decoded['method']);
        self::assertArrayNotHasKey('id', $decoded);
        self::assertSame([], $decoded['params']);
        self::assertStringContainsString('"params":{}', $wire);
    }

    public function testEncodeResultCarriesTheResultPayload(): void
    {
        $wire = JsonRpc::encodeResult('abc', ['ok' => true]);
        $decoded = json_decode($wire, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('abc', $decoded['id']);
        self::assertSame(['ok' => true], $decoded['result']);
        self::assertArrayNotHasKey('error', $decoded);
    }

    public function testEncodeErrorWritesTheErrorObjectAndNullIdForUnknownTargets(): void
    {
        $error = RpcError::methodNotFound('gone');
        $wire = JsonRpc::encodeError(null, $error);
        $decoded = json_decode($wire, true, 512, JSON_THROW_ON_ERROR);

        self::assertNull($decoded['id']);
        self::assertSame(ErrorCode::MethodNotFound->value, $decoded['error']['code']);
        self::assertSame(['method' => 'gone'], $decoded['error']['data']);
    }

    public function testEncodeBatchGluesFramesIntoOneArray(): void
    {
        $frames = [
            JsonRpc::encodeNotification('a'),
            JsonRpc::encodeRequest('b', [], 2),
        ];
        $wire = JsonRpc::encodeBatch($frames);
        $decoded = json_decode($wire, true, 512, JSON_THROW_ON_ERROR);

        self::assertCount(2, $decoded);
        self::assertSame('a', $decoded[0]['method']);
        self::assertSame(2, $decoded[1]['id']);
    }

    public function testEncodeBatchRefusesAnEmptyFrameList(): void
    {
        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('at least one frame');

        JsonRpc::encodeBatch([]);
    }

    public function testDecodeSingleRequestRoundTrips(): void
    {
        $wire = JsonRpc::encodeRequest('sum', ['a' => 1, 'b' => 2], 42);
        $inbound = JsonRpc::decode($wire);

        self::assertTrue($inbound->isRequests());
        self::assertFalse($inbound->batch);

        $request = $inbound->requestList()[0];
        self::assertInstanceOf(Request::class, $request);
        self::assertSame('sum', $request->method());
        self::assertSame(['a' => 1, 'b' => 2], $request->params());
        self::assertSame(42, $request->id());
        self::assertTrue($request->hasId());
        self::assertFalse($request->isNotification());
    }

    public function testDecodeNotificationHasNoIdFlag(): void
    {
        $inbound = JsonRpc::decode(JsonRpc::encodeNotification('tick', ['t' => 1]));

        $request = $inbound->requestList()[0];
        self::assertFalse($request->hasId());
        self::assertTrue($request->isNotification());
        self::assertNull($request->id());
    }

    public function testDecodeResponseRoundTripsResultAndError(): void
    {
        $ok = JsonRpc::decode(JsonRpc::encodeResult(1, 'value'));
        self::assertTrue($ok->isResponses());
        $response = $ok->responseList()[0];
        self::assertTrue($response->hasResult());
        self::assertSame('value', $response->result());

        $failed = JsonRpc::decode(JsonRpc::encodeError(2, RpcError::invalidParams('bad')));
        $failure = $failed->responseList()[0];
        self::assertTrue($failure->isError());
        self::assertSame(ErrorCode::InvalidParams->value, $failure->error()?->code());
    }

    public function testDecodeBatchPreservesOrderAndBatchFlag(): void
    {
        $wire = JsonRpc::encodeBatch([
            JsonRpc::encodeRequest('first', [], 'a'),
            JsonRpc::encodeNotification('second'),
        ]);
        $inbound = JsonRpc::decode($wire);

        self::assertTrue($inbound->isRequests());
        self::assertTrue($inbound->batch);

        [$first, $second] = $inbound->requestList();
        self::assertSame('first', $first->method());
        self::assertSame('a', $first->id());
        self::assertSame('second', $second->method());
        self::assertTrue($second->isNotification());
    }

    public function testDecodeMalformedJsonIsAParseErrorNeverAnException(): void
    {
        $inbound = JsonRpc::decode('{not json');

        self::assertTrue($inbound->isError());
        self::assertSame(ErrorCode::ParseError->value, $inbound->protocolError()->code());
        self::assertNull($inbound->echoId);
    }

    public function testDecodeScalarJsonIsRejectedAsInvalidRequest(): void
    {
        $inbound = JsonRpc::decode('42');

        self::assertTrue($inbound->isError());
        self::assertSame(ErrorCode::InvalidRequest->value, $inbound->protocolError()->code());
        self::assertStringContainsString('object or batch', $inbound->protocolError()->getMessage());
    }

    public function testDecodeEmptyBatchIsRejected(): void
    {
        $inbound = JsonRpc::decode('[]');

        self::assertTrue($inbound->isError());
        self::assertStringContainsString('empty batches', $inbound->protocolError()->getMessage());
    }

    public function testDecodeNestedBatchIsRejected(): void
    {
        $inbound = JsonRpc::decode('[[]]');

        self::assertTrue($inbound->isError());
        self::assertStringContainsString('nested batches', $inbound->protocolError()->getMessage());
    }

    public function testDecodeMixedBatchIsRejectedInBothOrders(): void
    {
        $mixedOne = JsonRpc::decode('[{"jsonrpc":"2.0","method":"m","id":1},{"jsonrpc":"2.0","result":2,"id":1}]');
        self::assertTrue($mixedOne->isError());
        self::assertStringContainsString('must not mix', $mixedOne->protocolError()->getMessage());

        $mixedTwo = JsonRpc::decode('[{"jsonrpc":"2.0","result":2,"id":1},{"jsonrpc":"2.0","method":"m","id":1}]');
        self::assertTrue($mixedTwo->isError());
        self::assertStringContainsString('must not mix', $mixedTwo->protocolError()->getMessage());
    }

    public function testDecodeVersionMismatchEchoesTheUsableId(): void
    {
        $inbound = JsonRpc::decode('{"jsonrpc":"1.0","method":"m","id":"e7"}');

        self::assertTrue($inbound->isError());
        self::assertStringContainsString('version', $inbound->protocolError()->getMessage());
        self::assertSame('e7', $inbound->echoId);
    }

    public function testDecodeRequestWithExplicitNullIdIsRejectedWithoutEcho(): void
    {
        $inbound = JsonRpc::decode('{"jsonrpc":"2.0","method":"m","id":null}');

        self::assertTrue($inbound->isError());
        self::assertStringContainsString('non-empty strings or numbers', $inbound->protocolError()->getMessage());
        self::assertNull($inbound->echoId);
    }

    public function testDecodeRequestRefusesEmptyMethodAndNonArrayParams(): void
    {
        $emptyMethod = JsonRpc::decode('{"jsonrpc":"2.0","method":"","id":1}');
        self::assertTrue($emptyMethod->isError());
        self::assertStringContainsString('method must be a non-empty string', $emptyMethod->protocolError()->getMessage());

        $badParams = JsonRpc::decode('{"jsonrpc":"2.0","method":"m","params":5,"id":3}');
        self::assertTrue($badParams->isError());
        self::assertStringContainsString('params must be an object or array', $badParams->protocolError()->getMessage());
        self::assertSame(3, $badParams->echoId);
    }

    public function testDecodeResponseRefusesBothMembersAndMissingIds(): void
    {
        $both = JsonRpc::decode('{"jsonrpc":"2.0","result":1,"error":{"code":-1,"message":"x"},"id":9}');
        self::assertTrue($both->isError());
        self::assertStringContainsString('not both', $both->protocolError()->getMessage());
        self::assertSame(9, $both->echoId);

        $noId = JsonRpc::decode('{"jsonrpc":"2.0","result":1}');
        self::assertTrue($noId->isError());
        self::assertStringContainsString('responses must carry an id', $noId->protocolError()->getMessage());

        $nullId = JsonRpc::decode('{"jsonrpc":"2.0","result":1,"id":null}');
        self::assertTrue($nullId->isError());
        self::assertStringContainsString('response ids', $nullId->protocolError()->getMessage());
        self::assertNull($nullId->echoId);
    }

    public function testDecodeResponseRefusesMalformedErrorObjects(): void
    {
        $asString = JsonRpc::decode('{"jsonrpc":"2.0","error":"nope","id":1}');
        self::assertTrue($asString->isError());
        self::assertStringContainsString('error member must be an object', $asString->protocolError()->getMessage());

        $missingMembers = JsonRpc::decode('{"jsonrpc":"2.0","error":{},"id":1}');
        self::assertTrue($missingMembers->isError());
        self::assertStringContainsString('malformed error object', $missingMembers->protocolError()->getMessage());

        $badData = JsonRpc::decode('{"jsonrpc":"2.0","error":{"code":-1,"message":"x","data":5},"id":1}');
        self::assertTrue($badData->isError());
        self::assertStringContainsString('error data must be an object or array', $badData->protocolError()->getMessage());
    }

    public function testDecodeUnknownShapeIsRejected(): void
    {
        $inbound = JsonRpc::decode('{"jsonrpc":"2.0"}');

        self::assertTrue($inbound->isError());
        self::assertStringContainsString('neither a request nor a response', $inbound->protocolError()->getMessage());
    }

    public function testDecodePreservesExplicitNullResult(): void
    {
        $inbound = JsonRpc::decode('{"jsonrpc":"2.0","result":null,"id":3}');

        self::assertTrue($inbound->isResponses());
        $response = $inbound->responseList()[0];
        self::assertTrue($response->hasResult());
        self::assertNull($response->result());
    }

    public function testEncodeRefusesUnencodablePayloadsLoudly(): void
    {
        $this->expectException(JsonException::class);

        JsonRpc::encodeResult(1, NAN);
    }

    public function testDecodeCarriesRpcResponseObjectsForBatches(): void
    {
        $wire = JsonRpc::encodeBatch([
            JsonRpc::encodeResult('a', 1),
            JsonRpc::encodeError('b', RpcError::internal('boom')),
        ]);
        $inbound = JsonRpc::decode($wire);

        self::assertTrue($inbound->isResponses());
        self::assertTrue($inbound->batch);
        self::assertCount(2, $inbound->responseList());
        self::assertContainsOnlyInstancesOf(RpcResponse::class, $inbound->responseList());
    }
}
