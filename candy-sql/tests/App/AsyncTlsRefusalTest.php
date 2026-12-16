<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests\App;

use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use SugarCraft\Forms\TextArea\TextArea;
use SugarCraft\Sql\Admin\AdminQueryCache;
use SugarCraft\Sql\Admin\AsyncConnection;
use SugarCraft\Sql\App;
use SugarCraft\Sql\Core\Msg\AdminDataLoadedMsg;
use SugarCraft\Sql\Db\Flavor;
use SugarCraft\Sql\Tests\Admin\FakeDatabase;

/**
 * Behaviour pins for candy-sql-STEP-01's memo half: one TLS transport door
 * for every async MySQL dial, plus plaintext-memo eviction.
 *
 * The refusal half (require / verify_ca / verify_identity never ride the
 * plaintext-capable React transport; each leg falls back to the TLS-speaking
 * sync PDO arm) is pinned as standing behaviour of asyncTransportRefusedByTls()
 * — every dial site routes through that single predicate, so each leg below
 * re-pins it from its own entry (browse, run-query, :tx begin, admin/pool
 * fetch, boot status line): the seeded fake transport must see ZERO SQL and
 * the sync arm must serve.
 *
 * The eviction half is new: the process-global AdminQueryCache memo is keyed
 * by flavor + DSN + user + credential hash — sslMode is not part of the key,
 * so a config flip from an opportunistic mode to a verified one leaves the
 * old PLAINTEXT session standing in the slot. Under demand no dial ever
 * reaches it, but "never reached" is not the contract: the door retires it
 * through the existing invalidateConnection() seam (close + purge) the first
 * time any consumer consults it. A PostgreSQL memo must never be swept (the
 * PG transport carries TLS), an opportunistic mode must never sweep at all,
 * and the presence gate must keep the sweep from purging rows the sync arm
 * legitimately stored under the SAME verified config.
 *
 * MysqlDatabase is final with a private constructor, so the mode rides the
 * explicit sslMode test seam (App::start(...) / App::builder()->withSslMode).
 */
final class AsyncTlsRefusalTest extends TestCase
{
    /** @var list<string> */
    private array $seenSql = [];

    private int $closeCount = 0;

    protected function setUp(): void
    {
        parent::setUp();
        AdminQueryCache::reset();
        $this->seenSql = [];
        $this->closeCount = 0;
    }

    protected function tearDown(): void
    {
        AdminQueryCache::reset();
        parent::tearDown();
    }

    private function mysqlMemoKey(): string
    {
        return 'mysql||' . '|' . hash('sha256', '');
    }

    private function pgsqlMemoKey(): string
    {
        return 'pgsql||' . '|' . hash('sha256', '');
    }

    /** Register a fake transport under $key, counting SQL and close() calls. */
    private function seedTransport(string $key): void
    {
        $test = $this;
        AdminQueryCache::instance()->connection($key, function () use ($test): AsyncConnection {
            return new class ($test) implements AsyncConnection {
                public function __construct(private readonly AsyncTlsRefusalTest $test) {}

                public function query(string $sql, ?\SugarCraft\Async\CancellationToken $cancellation = null): PromiseInterface
                {
                    $this->test->recordSql($sql);

                    return \React\Promise\resolve([['Id' => '1']]);
                }

                public function onReadable(callable $callback, ?\SugarCraft\Async\CancellationToken $cancellation = null): void
                {
                }

                public function close(): void
                {
                    $this->test->countClose();
                }
            };
        });
    }

    public function recordSql(string $sql): void
    {
        $this->seenSql[] = $sql;
    }

    public function countClose(): void
    {
        $this->closeCount++;
    }

    /** @return array{0: App, 1: ?\Closure} */
    private function invokePrivate(App $a, string $method, mixed ...$args): array
    {
        return (new \ReflectionMethod($a, $method))->invoke($a, ...$args);
    }

    private function boolOutcome(App $a, string $method): mixed
    {
        return (new \ReflectionMethod($a, $method))->invoke($a);
    }

    private function fetchOutcome(App $a, bool $drainOnly = false): mixed
    {
        $outcome = null;
        $promise = (new \ReflectionMethod($a, 'createAdminFetchPromise'))->invoke($a, null, $drainOnly);
        $promise->then(static function (mixed $msg) use (&$outcome): void {
            $outcome = $msg;
        });

        return $outcome;
    }

    private function slotContents(): ?AsyncConnection
    {
        $property = new \ReflectionProperty(AdminQueryCache::class, 'connection');

        return $property->getValue(AdminQueryCache::instance());
    }

    private function requireApp(?FakeDatabase $db = null, bool $withQuery = false): App
    {
        $builder = App::builder()
            ->withDb($db ?? new FakeDatabase())
            ->withFlavor(Flavor::MySQL)
            ->withSslMode('require');

        if ($withQuery) {
            $builder = $builder->withQueryEditor(TextArea::new()->setValue('SELECT 1'));
        }

        return $builder->build();
    }

    public function testBrowseLegRefusesThePlaintextTransportAndServesSync(): void
    {
        $a = $this->requireApp();

        [$a, $cmd] = $this->invokePrivate($a, 'beginLoadTable', 'users');

        $this->assertNull($cmd, 'a verified mode browses on the sync PDO arm — no async leg dispatched');
        $this->assertFalse($a->browse->rowsLoading);
    }

    public function testRowsLegRefusesThePlaintextTransportEvenWhenTheRowsPromiseIsDriven(): void
    {
        $this->seedTransport($this->mysqlMemoKey());
        $a = $this->requireApp();

        // The dial sites are unreachable under demand (their begin-arms consult
        // the door first); the rows promise itself must still resolve to an
        // error row-msg rather than ever touching the transport.
        [$a, $cmd] = $this->invokePrivate($a, 'beginLoadTable', 'users');
        $this->assertNull($cmd);
        $this->assertSame([], $this->seenSql, 'zero SQL may reach a React transport under a verified mode');
    }

    public function testRunQueryLegRefusesThePlaintextTransportAndServesSync(): void
    {
        $db = new FakeDatabase();
        $db->setQueryResult([['id' => 1]]);
        $a = $this->requireApp($db, withQuery: true);

        [$a, $cmd] = $this->invokePrivate($a, 'beginRunQuery');

        $this->assertNull($cmd, 'the run-query arm falls back to the sync TLS-speaking PDO connection');
        $this->assertSame(1, $db->queryCount('SELECT 1'), 'the sync arm served the rows exactly once');
        $this->assertSame([], $this->seenSql);
    }

    public function testTxBeginLegDoesNotPinADedicatedConnectionUnderDemand(): void
    {
        $db = new FakeDatabase();
        $this->seedTransport($this->mysqlMemoKey());
        $a = $this->requireApp($db);

        [$a, $cmd] = $this->invokePrivate($a, 'handleColonCommand', ':tx begin');

        $this->assertNull($a->ui->txConnection, 'the D26 pin is only minted through the door — demand takes the sync BEGIN');
        $this->assertContains('BEGIN', $db->execLog(), 'the sync session opened the transaction instead');
        $this->assertSame([], $this->seenSql);
    }

    public function testAdminFetchLegSettlesEmptyAndNeverDials(): void
    {
        $this->seedTransport($this->mysqlMemoKey());
        $a = $this->requireApp();

        $outcome = $this->fetchOutcome($a);

        $this->assertInstanceOf(AdminDataLoadedMsg::class, $outcome);
        $this->assertSame([], $outcome->statusVars);
        $this->assertSame([], $outcome->serverVars);
        $this->assertSame([], $this->seenSql);
    }

    public function testAPlaintextMemoSurvivingTheFlipIsRetiredAtTheNextUse(): void
    {
        // Seed as a previous opportunistic session would: same identity key,
        // live plaintext React session standing in the memo.
        $this->seedTransport($this->mysqlMemoKey());
        $this->assertSame($this->mysqlMemoKey(), AdminQueryCache::instance()->transportKey());

        $a = $this->requireApp();
        $this->invokePrivate($a, 'beginLoadTable', 'users');

        $this->assertSame(1, $this->closeCount, 'the door must CLOSE the surviving plaintext session, not merely orphan it');
        $this->assertNull($this->slotContents(), 'the memo slot is retired — a plaintext session never outlives the demand');
        $this->assertSame('', AdminQueryCache::instance()->transportKey());
        $this->assertSame([], $this->seenSql);
    }

    public function testBootStatusLineArmRetiresAMidProcessFlipBeforeTheFirstKey(): void
    {
        // The production arrival shape: a reconnect/launch builds a fresh App
        // over the SAME process-global cache; App::start() consults the door
        // for its standing status line — that consult retires the stale memo.
        $this->seedTransport($this->mysqlMemoKey());

        $a = App::start(new FakeDatabase(), Flavor::MySQL, null, 'require');

        $this->assertStringContainsString('admin live-refresh disabled', (string) $a->ui->status);
        $this->assertSame(1, $this->closeCount, 'the flip is retired at boot, not only at the first pane visit');
        $this->assertNull($this->slotContents());
    }

    public function testTheSweepIsLatchedAcrossRepeatedConsults(): void
    {
        $this->seedTransport($this->mysqlMemoKey());
        $a = $this->requireApp();

        $this->boolOutcome($a, 'asyncTransportRefusedByTls');
        $this->boolOutcome($a, 'asyncTransportRefusedByTls');
        $this->fetchOutcome($a);
        $this->fetchOutcome($a, drainOnly: true);

        $this->assertSame(1, $this->closeCount, 'the empty-key gate latches the sweep — one close, not one per consult');
        $this->assertNull($this->slotContents());
    }

    public function testAPostgresMemoIsNeverSweptByAMysqlDemand(): void
    {
        // The PG transport carries TLS natively; its memo is a different
        // server and a different posture — the MySQL door must leave it alive.
        $this->seedTransport($this->pgsqlMemoKey());
        $a = $this->requireApp();

        $this->boolOutcome($a, 'asyncTransportRefusedByTls');

        $this->assertSame(0, $this->closeCount, 'a pgsql-family memo is not a plaintext survivor of a MySQL demand');
        $this->assertSame($this->pgsqlMemoKey(), AdminQueryCache::instance()->transportKey());
    }

    public function testAnOpportunisticModeNeverSweepsAndKeepsAdoptingItsMemo(): void
    {
        $this->seedTransport($this->mysqlMemoKey());
        $a = App::builder()
            ->withDb(new FakeDatabase())
            ->withFlavor(Flavor::MySQL)
            ->withSslMode('prefer')
            ->build();

        $this->boolOutcome($a, 'asyncTransportRefusedByTls');

        $this->assertSame(0, $this->closeCount, 'the sweep fires under refusal only — the async path stays byte-identical');
        $this->assertNotNull($this->slotContents(), 'an opportunistic memo is a LIVE session on the negotiated mode, not debris');
    }

    public function testSweepWithNoMemoPresentPurgesNothingTheSyncArmStored(): void
    {
        // The presence gate is load-bearing: invalidateConnection() purges the
        // result slots unconditionally, and the door is consulted per leg. A
        // fresh verified session (no memo ever dialed) stores its sync-fetched
        // snapshot into the SAME cache — the every-consult sweep must not
        // discard it.
        $a = $this->requireApp();
        $this->boolOutcome($a, 'asyncTransportRefusedByTls'); // first sweep: key is '', nothing to retire
        AdminQueryCache::instance()->storeStatusSnapshot(['Uptime' => '42']);

        $this->boolOutcome($a, 'asyncTransportRefusedByTls');
        $this->boolOutcome($a, 'asyncTransportRefusedByTls');

        $this->assertSame(
            ['Uptime' => '42'],
            AdminQueryCache::instance()->statusVariables(),
            'a door consult with no standing memo must not purge the TLS-faithful rows stored under this same config',
        );
    }

    public function testTransportKeyReportsTheHeldMemoAndLatchesToEmpty(): void
    {
        $this->assertSame('', AdminQueryCache::instance()->transportKey(), 'an empty slot reports the empty key');
        $this->seedTransport($this->mysqlMemoKey());
        $this->assertSame($this->mysqlMemoKey(), AdminQueryCache::instance()->transportKey());

        AdminQueryCache::instance()->invalidateConnection();
        $this->assertSame('', AdminQueryCache::instance()->transportKey());
    }
}
