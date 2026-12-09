<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Client;

use LogicException;
use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Client\BatchResults;
use SugarCraft\WsRpc\Protocol\RpcError;
use SugarCraft\WsRpc\Protocol\RpcResponse;

final class BatchResultsTest extends TestCase
{
    private function responses(): BatchResults
    {
        return BatchResults::from([
            RpcResponse::ok(1, 'A'),
            RpcResponse::failure(2, RpcError::methodNotFound('gone')),
            RpcResponse::ok(3, null),
        ]);
    }

    public function testIdsAreCarriedInSubmissionOrder(): void
    {
        self::assertSame([1, 2, 3], $this->responses()->ids());
    }

    public function testLookupById(): void
    {
        $results = $this->responses();

        self::assertTrue($results->has(1));
        self::assertFalse($results->has(99));
        self::assertSame('A', $results->result(1));
        self::assertNull($results->errorFor(1));
        self::assertNull($results->result(3));
        self::assertTrue($results->entry(3)->hasResult());
        self::assertSame(3, $results->count());
    }

    public function testPositionalLookupMirrorsTheIds(): void
    {
        $results = $this->responses();

        self::assertSame(1, $results->idAt(0));
        self::assertSame(3, $results->idAt(2));
        self::assertSame('A', $results->resultAt(0));
        self::assertNull($results->resultAt(2));
        self::assertNotNull($results->errorForAt(1));
        self::assertSame(-32601, $results->errorForAt(1)?->code());
        self::assertNull($results->errorForAt(0));
    }

    public function testErrorLegResultThrowsItsRpcError(): void
    {
        $results = $this->responses();

        try {
            $results->result(2);
            self::fail('expected the leg error');
        } catch (RpcError $error) {
            self::assertSame(-32601, $error->code());
        }

        try {
            $results->resultAt(1);
            self::fail('expected the leg error');
        } catch (RpcError $error) {
            self::assertSame('The method does not exist / is not available', $error->getMessage());
        }
    }

    public function testUnknownIdAndPositionRefuse(): void
    {
        $results = $this->responses();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('carry no entry for id');
        $results->result(99);
    }

    public function testPositionBeyondTheEndRefuses(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no id at position');
        $this->responses()->idAt(9);
    }

    public function testMissingDefaultsToTheAssignedIds(): void
    {
        $complete = BatchResults::from([
            RpcResponse::ok(1, 'A'),
            RpcResponse::ok(2, 'B'),
        ], [1, 2, 3]);

        self::assertSame([3], $complete->missing());
        self::assertSame([1, 2, 3], $complete->ids());
    }

    public function testMissingAcceptsAnExplicitExpectedList(): void
    {
        self::assertSame([4], $this->responses()->missing([1, 2, 3, 4]));
        self::assertSame([], $this->responses()->missing([1]));
    }

    public function testErrorsAndAllOk(): void
    {
        $results = $this->responses();

        self::assertSame([2 => $results->errorFor(2)], $results->errors());
        self::assertFalse($results->allOk());
        self::assertTrue(BatchResults::from([RpcResponse::ok(1, 'A')])->allOk());
    }
}
