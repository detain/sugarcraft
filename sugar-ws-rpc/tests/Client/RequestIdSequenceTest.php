<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Client;

use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Client\RequestIdSequence;

final class RequestIdSequenceTest extends TestCase
{
    public function testIdsStartAtOneAndGrowMonotonically(): void
    {
        $sequence = new RequestIdSequence();

        self::assertSame(1, $sequence->next());
        self::assertSame(2, $sequence->next());
        self::assertSame(3, $sequence->next());
    }

    public function testTwoSequencesAreIndependentObjects(): void
    {
        $first = new RequestIdSequence();
        $second = new RequestIdSequence();

        self::assertSame(1, $first->next());
        self::assertSame(1, $second->next());
        self::assertSame(2, $first->next());
    }
}
