<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests\Admin;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Sql\Admin\QueryCancelledException;

/**
 * Tests for QueryCancelledException.
 */
final class QueryCancelledExceptionTest extends TestCase
{
    public function testExceptionIsRuntimeException(): void
    {
        $exception = new QueryCancelledException();

        $this->assertInstanceOf(\RuntimeException::class, $exception);
    }

    public function testDefaultMessageIsEmpty(): void
    {
        $exception = new QueryCancelledException();

        $this->assertSame('', $exception->getMessage());
    }

    public function testDefaultCodeIsZero(): void
    {
        $exception = new QueryCancelledException();

        $this->assertSame(0, $exception->getCode());
    }

    public function testCustomMessage(): void
    {
        $exception = new QueryCancelledException('Query was cancelled by user');

        $this->assertSame('Query was cancelled by user', $exception->getMessage());
    }

    public function testCustomCode(): void
    {
        $exception = new QueryCancelledException('', 42);

        $this->assertSame(42, $exception->getCode());
    }

    public function testPreviousThrowable(): void
    {
        $previous = new \Exception('original');
        $exception = new QueryCancelledException('', 0, $previous);

        $this->assertSame($previous, $exception->getPrevious());
    }

    public function testCanBeThrownAndCaught(): void
    {
        $this->expectException(QueryCancelledException::class);

        throw new QueryCancelledException('User cancelled');
    }

    /**
     * P1-7c-sql: the domain alias must sit INSIDE the shared cancellation
     * family — callers catching OperationCancelledException generically see
     * query aborts too, and the inherited label channel survives the move.
     */
    public function testIsPartOfTheSharedOperationCancelledFamily(): void
    {
        $exception = new QueryCancelledException('m', 0, null, 'q');

        $this->assertInstanceOf(OperationCancelledException::class, $exception);
        $this->assertSame('q', $exception->label());
    }
}
