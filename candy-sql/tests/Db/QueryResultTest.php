<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests\Db;

use PHPUnit\Framework\TestCase;
use SugarCraft\Sql\Db\QueryResult;

/**
 * @see \SugarCraft\Sql\Db\QueryResult
 */
final class QueryResultTest extends TestCase
{
    public function testSelectAnswerKeepsRowsAndWireOrderColumns(): void
    {
        $result = QueryResult::fromAnswer([
            ['id' => 1, 'name' => 'a'],
            ['id' => 2, 'name' => 'b'],
        ]);

        $this->assertFalse($result->isDml);
        $this->assertSame(0, $result->affected);
        $this->assertCount(2, $result->rows);
        $this->assertSame(['id', 'name'], $result->columns());
        $this->assertSame('2 rows', $result->summary());
    }

    public function testSingleSelectRowUsesTheCountAwareCopy(): void
    {
        $result = QueryResult::fromAnswer([['x' => 1]]);

        $this->assertSame('1 row', $result->summary());
    }

    public function testEmptySelectKeepsThePluralAndNoColumns(): void
    {
        $result = QueryResult::fromAnswer([]);

        $this->assertFalse($result->isDml);
        $this->assertSame([], $result->columns());
        $this->assertSame('0 rows', $result->summary());
    }

    public function testDmlPseudoAnswerParsesToAnAffectedCount(): void
    {
        $result = QueryResult::fromAnswer([['affected' => 200]]);

        $this->assertTrue($result->isDml);
        $this->assertSame(200, $result->affected);
        $this->assertSame([], $result->rows, 'the pseudo-row is not a result row');
        $this->assertSame([], $result->columns());
        $this->assertSame('200 rows affected', $result->summary());
    }

    public function testDmlSingularAndZeroReadHonestly(): void
    {
        $this->assertSame('1 row affected', QueryResult::fromAnswer([['affected' => 1]])->summary());
        $this->assertSame('0 rows affected', QueryResult::fromAnswer([['affected' => 0]])->summary());
    }

    public function testAffectedIsOnlyReadAsDmlWhenItIsTheWholeRow(): void
    {
        $mixed = QueryResult::fromAnswer([['affected' => 1, 'other' => 2]]);

        $this->assertFalse($mixed->isDml, 'a row carrying more than the marker is a SELECT row');
        $this->assertSame(['affected', 'other'], $mixed->columns());
    }

    public function testTheProjectedAffectedColumnIsADeclaredAmbiguity(): void
    {
        // `SELECT 1 AS affected` answers exactly like a one-row UPDATE on the
        // wire (DatabaseInterface::query shape); the VO inherits the driver's
        // ambiguity instead of inventing a guess. Pinned as a boundary.
        $result = QueryResult::fromAnswer([['affected' => 7]]);

        $this->assertTrue($result->isDml);
        $this->assertSame(7, $result->affected);
    }
}
