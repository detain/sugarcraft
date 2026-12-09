<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Client;

use PHPUnit\Framework\TestCase;
use stdClass;
use SugarCraft\WsRpc\Client\BatchCall;

final class BatchCallTest extends TestCase
{
    public function testDefaultsToEmptyParams(): void
    {
        $call = new BatchCall('ping');

        self::assertSame('ping', $call->method);
        self::assertSame([], $call->params);
    }

    public function testOfMirrorsTheConstructor(): void
    {
        $call = BatchCall::of('sum', ['a' => 1]);

        self::assertSame('sum', $call->method);
        self::assertSame(['a' => 1], $call->params);
    }

    public function testWithParamsIsImmutableAndReplacesWholesale(): void
    {
        $call = BatchCall::of('sum', ['a' => 1]);
        $moved = $call->withParams(['b' => 2]);

        self::assertNotSame($call, $moved);
        self::assertSame(['a' => 1], $call->params);
        self::assertSame(['b' => 2], $moved->params);
        self::assertSame('sum', $moved->method);
    }

    public function testStdClassParamsSurviveRoundTrip(): void
    {
        $object = new stdClass();
        $object->name = 'value';
        $call = BatchCall::of('save', $object);

        self::assertInstanceOf(stdClass::class, $call->params);
    }
}
