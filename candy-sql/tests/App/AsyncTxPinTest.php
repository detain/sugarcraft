<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests\App;

use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationToken;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Forms\TextArea\TextArea;
use SugarCraft\Sql\Admin\AdminQueryCache;
use SugarCraft\Sql\Admin\AsyncConnection;
use SugarCraft\Sql\Admin\ServerContext;
use SugarCraft\Sql\App;
use SugarCraft\Sql\App\ConnectionState;
use SugarCraft\Sql\App\QueryState;
use SugarCraft\Sql\App\UiState;
use SugarCraft\Sql\Core\Msg\QueryRowsLoadedMsg;
use SugarCraft\Sql\Core\Msg\TxStateMsg;
use SugarCraft\Sql\Db\Flavor;
use SugarCraft\Sql\Lang;
use SugarCraft\Sql\Pane;
use SugarCraft\Sql\Tests\Admin\FakeDatabase;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * D26 (option A): `:tx` on the async transport rides ONE pinned connection.
 *
 * The shipped answer was option B — a blanket refusal naming the sync path.
 * The decision reversed it: transactions on the async transport, one pinned
 * connection per transaction, never the admin pool (the one-second admin
 * tick shares that wrapper — the SQL-O12 docblock's own hazard). These pins
 * hold the whole law: the begin is a dispatch whose dial is fresh, the fold
 * badges only on success, query-pane statements ride the pin while it lives
 * (pool untouched), closers close-and-clear ONLY on success (a failed closer
 * leaves badge AND pin standing — the session is still inside the
 * transaction), the rollback keeps the D-M27 two-press arm, a reply for a
 * superseded pin is dropped without touching the live one, a bound-parameter
 * statement cannot ride the pin and is refused by name (its sync leg would
 * silently execute outside the transaction), and both async flavors (MySQL
 * and PostgreSQL) open the pinned path. The sync legs stay byte-for-byte
 * what TxWorkflowTest pins; fakes stand in for both drivers because the
 * CI box has no live server — the real-ctor driver branches ride the
 * existing React*Connection tests' A07 door coverage.
 */
final class AsyncTxPinTest extends TestCase
{
    protected function setUp(): void
    {
        AdminQueryCache::reset();
    }

    protected function tearDown(): void
    {
        AdminQueryCache::reset();
    }

    public function testAsyncBeginIsADispatchNotARefusal(): void
    {
        $pin = $this->recorder();
        $db = new FakeDatabase();
        $app = $this->pinnedApp($pin, ':tx', db: $db);

        [$next, $cmd] = $this->fireRun($app);

        $this->assertNotNull($cmd, 'the async begin is a dispatch, not a refusal');
        $this->assertFalse($next->ui->txOpen, 'the badge waits for the fold');
        $this->assertNotSame(Lang::t('tx.async_refusal'), $next->ui->status);
        $this->assertSame([], $pin->legs, 'dispatch alone never dials');
        $this->assertSame([], $db->execLog(), 'the async legs never touch the sync session');
    }

    public function testBeginPromiseDialsAFreshConnectionAndCarriesIt(): void
    {
        $pin = $this->recorder();
        $app = $this->pinnedApp($pin, ':tx');

        $msg = $this->awaitTx($this->txLeg($app, 'begin'));

        $this->assertTrue($msg->succeeded);
        $this->assertSame('begin', $msg->leg);
        $this->assertSame($pin, $msg->connection, 'the reply carries the dialed connection itself');
        $this->assertSame(['BEGIN'], $pin->legs);
        $this->assertSame(0, $pin->closes, 'success must not close here — the pin lives until a closer');
    }

    public function testBeginFoldOpensBadgePinsTheConnectionAndConsumesTheEditor(): void
    {
        $pin = $this->recorder();
        $app = $this->pinnedApp($pin, ':tx');

        [$folded] = $app->update(new TxStateMsg($pin, 'begin', true));

        $this->assertTrue($folded->ui->txOpen);
        $this->assertSame($pin, $folded->ui->txConnection);
        $this->assertSame(Lang::t('tx.opened'), $folded->ui->status);
        $this->assertNull($folded->ui->error);
        $this->assertNull($folded->ui->armedDestructive);
        $this->assertSame('', $folded->editor()->value(), 'the command text is consumed');
    }

    public function testARacedBeginFoldClosesTheLoserAndLeavesTheLivePin(): void
    {
        $pin = $this->recorder();
        $folded = $this->openPin($this->pinnedApp($pin, ':tx'), $pin);
        $loser = $this->recorder();

        [$next] = $folded->update(new TxStateMsg($loser, 'begin', true));

        $this->assertSame(1, $loser->closes, 'a second begin must retire its own dial');
        $this->assertSame($pin, $next->ui->txConnection, 'the live pin is never replaced');
        $this->assertSame($folded, $next);
    }

    public function testQueryPaneStatementsRideThePinNeverThePool(): void
    {
        $pin = $this->recorder();
        $folded = $this->openPin($this->pinnedApp($pin, ':tx'), $pin);
        // Seed the pool with its own recorder under the key the dsn would
        // derive: if any query-pane leg consulted it, its legs would fill.
        $pool = $this->recorder();
        AdminQueryCache::instance()->connection(
            'mysql||' . '|' . hash('sha256', ''),
            static fn (): AsyncConnection => $pool,
        );

        $loaded = $this->awaitRows($this->queryLeg($folded, 'SELECT 1', 7));

        $this->assertSame(['BEGIN', 'SELECT 1'], $pin->legs, 'the pinned session answers the statement');
        $this->assertSame([], $pool->legs, 'the pool is never consulted while a pin lives');
        $this->assertSame('SELECT 1', $loaded->sql);
        $this->assertSame(7, $loaded->queryGen, 'the generation rides the pin leg unchanged');
        $this->assertNull($loaded->error);
    }

    public function testCommitPromiseLegThenFoldClosesThePinAndClearsTheBadge(): void
    {
        $pin = $this->recorder();
        $folded = $this->openPin($this->pinnedApp($pin, ':tx'), $pin);

        $msg = $this->awaitTx($this->txLeg($folded, 'commit'));
        $this->assertSame(['BEGIN', 'COMMIT'], $pin->legs);
        $this->assertSame($pin, $msg->connection);
        $this->assertSame(0, $pin->closes, 'the promise side never closes; the fold does');

        [$done] = $folded->update($msg);

        $this->assertSame(1, $pin->closes, 'the commit retired the dedicated session');
        $this->assertFalse($done->ui->txOpen);
        $this->assertNull($done->ui->txConnection);
        $this->assertSame(Lang::t('tx.committed'), $done->ui->status);
        $this->assertNull($done->ui->armedDestructive);
    }

    public function testRollbackArmsOnTheFirstPressAndDispatchesOnTheSecond(): void
    {
        $pin = $this->recorder();
        $folded = $this->openPin($this->pinnedApp($pin, ':tx'), $pin);
        [$typed] = $folded->update(new PasteMsg(':tx rollback'));

        [$armed, $firstCmd] = $this->fireRun($typed);

        $this->assertNull($firstCmd, 'the first press is an arm, never a dispatch');
        $this->assertSame(':tx rollback', $armed->ui->armedDestructive);
        $this->assertSame(Lang::t('tx.arm_rollback'), $armed->ui->status);
        $this->assertTrue($armed->ui->txOpen);
        $this->assertSame(['BEGIN'], $pin->legs, 'arming dials nothing new');

        [$second, $cmd] = $this->fireRun($armed);

        $this->assertNotNull($cmd, 'the confirming press fires the closer');
    }

    public function testRollbackFoldClosesThePinAndReportsRolledBack(): void
    {
        $pin = $this->recorder();
        $folded = $this->openPin($this->pinnedApp($pin, ':tx'), $pin);
        [$armed] = $this->fireRun($this->paste($folded, ':tx rollback'));
        [$armed] = $this->fireRun($armed);
        $msg = $this->awaitTx($this->txLeg($armed, 'rollback'));

        $this->assertSame(['BEGIN', 'ROLLBACK'], $pin->legs);

        [$done] = $armed->update($msg);

        $this->assertSame(1, $pin->closes);
        $this->assertFalse($done->ui->txOpen);
        $this->assertNull($done->ui->txConnection);
        $this->assertSame(Lang::t('tx.rolled_back'), $done->ui->status);
    }

    public function testFailedBeginKeepsTheBadgeShutAndClosesTheDeadDial(): void
    {
        $pin = $this->recorder();
        $pin->rejects = true;
        $app = $this->pinnedApp($pin, ':tx');

        $msg = $this->awaitTx($this->txLeg($app, 'begin'));

        $this->assertFalse($msg->succeeded);
        $this->assertNull($msg->connection, 'a dead dial is never offered to the model');
        $this->assertSame('dial exploded', $msg->errorMessage);
        $this->assertSame(1, $pin->closes);

        [$folded] = $app->update($msg);

        $this->assertFalse($folded->ui->txOpen);
        $this->assertNull($folded->ui->txConnection);
        $this->assertSame(
            Lang::t('tx.failed', ['message' => 'dial exploded']),
            $folded->ui->error,
        );
    }

    public function testFailedCommitLeavesBadgeAndPinStanding(): void
    {
        $pin = $this->recorder();
        $folded = $this->openPin($this->pinnedApp($pin, ':tx'), $pin);

        [$next] = $folded->update(new TxStateMsg($pin, 'commit', false, 'boom'));

        $this->assertTrue($next->ui->txOpen, 'a failed COMMIT still leaves the session inside the tx');
        $this->assertSame($pin, $next->ui->txConnection, 'the pin must live so a retry can ride it');
        $this->assertSame(0, $pin->closes);
        $this->assertSame(Lang::t('tx.failed', ['message' => 'boom']), $next->ui->error);
        $this->assertNull($next->ui->status);
    }

    public function testFailedRollbackKeepsThePinAndConsumesTheArm(): void
    {
        $pin = $this->recorder();
        $folded = $this->openPin($this->pinnedApp($pin, ':tx'), $pin);
        [$armed] = $this->fireRun($this->paste($folded, ':tx rollback'));

        [$next] = $armed->update(new TxStateMsg($pin, 'rollback', false, 'boom'));

        $this->assertTrue($next->ui->txOpen);
        $this->assertSame($pin, $next->ui->txConnection);
        $this->assertSame(0, $pin->closes);
        $this->assertNull($next->ui->armedDestructive, 'the press already fired; the arm is consumed');
        $this->assertSame(Lang::t('tx.failed', ['message' => 'boom']), $next->ui->error);
    }

    public function testReplyForASupersededPinIsDroppedWithoutTouchingTheLiveOne(): void
    {
        $pin = $this->recorder();
        $folded = $this->openPin($this->pinnedApp($pin, ':tx'), $pin);
        $stranger = $this->recorder();

        [$next] = $folded->update(new TxStateMsg($stranger, 'commit', true));

        $this->assertSame($folded, $next);
        $this->assertSame(0, $stranger->closes, 'a reply for a superseded pin may not close anything');
        $this->assertTrue($next->ui->txOpen);
        $this->assertSame($pin, $next->ui->txConnection);
    }

    public function testBoundStatementMidPinIsRefusedAndNeverEscapesToTheSyncSession(): void
    {
        $pin = $this->recorder();
        $db = new FakeDatabase();
        $app = $this->pinnedApp($pin, '', db: $db, paramValues: ['1']);
        $folded = $this->openPin($app, $pin);
        [$typed] = $folded->update(new PasteMsg('SELECT * FROM t WHERE id = ?'));

        [$next, $cmd] = $this->fireRun($typed);

        $this->assertNull($cmd, 'the bound leg neither rides the pin nor runs sync while it lives');
        $this->assertSame(Lang::t('tx.async_refusal'), $next->ui->error);
        $this->assertNull($next->ui->status);
        $this->assertSame([], $db->execLog(), 'running it on the sync session would execute outside the tx');
        $this->assertSame(['BEGIN'], $pin->legs, 'the pin saw only its own BEGIN — the bound statement never rode it');
        $this->assertTrue($next->ui->txOpen, 'the refusal leaves the transaction intact');
    }

    public function testPostgresFlavorOpensThePinnedPathToo(): void
    {
        $pin = $this->recorder();
        $app = $this->pinnedApp($pin, ':tx', flavor: Flavor::Postgres);

        [$next, $cmd] = $this->fireRun($app);

        $this->assertNotNull($cmd, 'D26: PostgreSQL rides the async transport always');
        $this->assertFalse($next->ui->txOpen);
    }

    private function recorder(): RecordedPin
    {
        return new RecordedPin();
    }

    private function pinnedApp(
        RecordedPin $pin,
        string $editorText,
        ?FakeDatabase $db = null,
        Flavor $flavor = Flavor::MySQL,
        ?array $paramValues = null,
    ): App {
        $db ??= new FakeDatabase();
        $query = (new QueryState())->withEditor(
            TextArea::new()->setValue($editorText)->focus()[0],
        );
        if ($paramValues !== null) {
            $query = $query->withParamValues($paramValues);
        }

        return new App(
            connection: ConnectionState::new(
                $db,
                $flavor,
                new ServerContext($db),
                asyncConnectionDial: static fn (): AsyncConnection => $pin,
            ),
            query: $query,
            ui: (new UiState())->withPane(Pane::Query),
        );
    }

    /** @param array{self, ?\SugarCraft\Core\Cmd} $pair */
    private function fireRun(App $app): array
    {
        return $app->update(new KeyMsg(KeyType::Char, 'r', ctrl: true));
    }

    /** @return array{self, ?\SugarCraft\Core\Cmd} */
    private function paste(App $app, string $text): App
    {
        [$next] = $app->update(new PasteMsg($text));

        return $next;
    }

    private function openPin(App $app, RecordedPin $pin): App
    {
        $msg = $this->awaitTx($this->txLeg($app, 'begin'));
        $this->assertTrue($msg->succeeded, 'the seeded pin dials BEGIN successfully');
        [$folded] = $app->update($msg);
        $this->assertSame($pin, $folded->ui->txConnection);

        return $folded;
    }

    /** @return PromiseInterface<TxStateMsg> */
    private function txLeg(App $app, string $leg): PromiseInterface
    {
        $method = new \ReflectionMethod($app, 'createAsyncTxPromise');
        $method->setAccessible(true);

        return $method->invoke($app, $leg);
    }

    /** @return PromiseInterface<QueryRowsLoadedMsg> */
    private function queryLeg(App $app, string $sql, int $gen): PromiseInterface
    {
        $method = new \ReflectionMethod($app, 'createQueryPromise');
        $method->setAccessible(true);

        return $method->invoke($app, $sql, $gen, null);
    }

    private function awaitTx(PromiseInterface $promise): TxStateMsg
    {
        $settled = null;
        $promise->then(static function (TxStateMsg $msg) use (&$settled): void {
            $settled = $msg;
        });
        $this->assertInstanceOf(
            TxStateMsg::class,
            $settled,
            'a resolved fake answers synchronously — the leg must never hang',
        );

        return $settled;
    }

    private function awaitRows(PromiseInterface $promise): QueryRowsLoadedMsg
    {
        $settled = null;
        $promise->then(static function (QueryRowsLoadedMsg $msg) use (&$settled): void {
            $settled = $msg;
        });
        $this->assertInstanceOf(QueryRowsLoadedMsg::class, $settled);

        return $settled;
    }
}

/**
 * D26 test double: one AsyncConnection recording every statement that rode
 * it and every close(), with a scripted rejection polarity. Named (not
 * anonymous) so typed property access stays honest under analysis.
 */
final class RecordedPin implements AsyncConnection
{
    /** @var list<string> */
    public array $legs = [];

    public int $closes = 0;

    public bool $rejects = false;

    public function query(string $sql, ?CancellationToken $cancellation = null): PromiseInterface
    {
        $this->legs[] = $sql;

        return $this->rejects ? reject(new \RuntimeException('dial exploded')) : resolve([]);
    }

    /** Records the drop; the law under test is WHEN close arrives, not if. */
    public function close(): void
    {
        ++$this->closes;
    }
}
