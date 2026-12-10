<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests\App;

use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Forms\TextArea\TextArea;
use SugarCraft\Sql\App;
use SugarCraft\Sql\Core\Msg\QueryRowsLoadedMsg;
use SugarCraft\Sql\Db\Flavor;
use SugarCraft\Sql\Db\SqliteDatabase;
use SugarCraft\Sql\Pane;

/**
 * P4-5: both result ingresses (the sync runQuery fold and the async
 * QueryRowsLoadedMsg fold) parse the driver answer through QueryResult, so a
 * DML pseudo-row reports its affected count instead of a false row count.
 *
 * @see \SugarCraft\Sql\Db\QueryResult
 */
final class QueryResultIngestionTest extends TestCase
{
    private function appWithSql(string $sql): App
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE t (x INTEGER)');
        $pdo->exec('INSERT INTO t VALUES (1)');

        return App::builder()
            ->withDb(new SqliteDatabase($pdo))
            ->withFlavor(Flavor::Sqlite)
            ->withPane(Pane::Query)
            ->withQueryEditor(TextArea::new()->setValue($sql))
            ->build();
    }

    private function runQuery(App $app): App
    {
        $run = new ReflectionMethod($app, 'runQuery');
        $run->setAccessible(true);
        /** @var App $next */
        $next = $run->invoke($app);

        return $next;
    }

    public function testSyncDmlAnswerReportsAffectedRowsNotOneRow(): void
    {
        $next = $this->runQuery($this->appWithSql('INSERT INTO t VALUES (2)'));

        $this->assertSame('1 row affected', $next->ui->status);
        $this->assertSame([], $next->browse->rows, 'the pseudo-row is not a result row');
        $this->assertSame([], $next->browse->resultTable?->rows);
    }

    public function testSyncSelectAnswerKeepsTheRowCopy(): void
    {
        $next = $this->runQuery($this->appWithSql('SELECT x FROM t'));

        $this->assertSame('1 row', $next->ui->status);
        $this->assertSame([['x' => 1]], $next->browse->rows);
    }

    public function testAsyncDmlFoldReportsAffectedRows(): void
    {
        $app = $this->appWithSql('UPDATE t SET x = 2');
        /** @var App $folded */
        $folded = $app->update(new QueryRowsLoadedMsg(
            'UPDATE t SET x = 2',
            [['affected' => 3]],
            null,
            $app->query->queryGen,
        ))[0];

        $this->assertSame('3 rows affected', $folded->ui->status);
        $this->assertSame([], $folded->browse->rows);
        $this->assertSame([], $folded->browse->resultTable?->rows);
    }

    public function testAsyncSelectFoldKeepsTheRowCopy(): void
    {
        $app = $this->appWithSql('SELECT x FROM t');
        /** @var App $folded */
        $folded = $app->update(new QueryRowsLoadedMsg(
            'SELECT x FROM t',
            [['x' => 1], ['x' => 2]],
            null,
            $app->query->queryGen,
        ))[0];

        $this->assertSame('2 rows', $folded->ui->status);
        $this->assertCount(2, $folded->browse->rows);
    }
}
