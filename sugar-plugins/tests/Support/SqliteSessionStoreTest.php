<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Support\SqliteSessionStore;

/**
 * SM-UNIFY (Batch-H ruling 2026-12-11): the union ledger migration is the
 * whole point — both bundle-era shapes must come up to the union with
 * their live rows untouched, by COLUMN PRESENCE rather than by the stamp,
 * idempotently, stamping last. Each pin replays a real shipped DDL shape
 * from the bundle files it replaces (candy-discord schema 1, candy-msteams
 * schema 2) rather than a synthetic stand-in.
 */
final class SqliteSessionStoreTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            foreach ([$file, $file . '-wal', $file . '-shm'] as $piece) {
                if (\is_file($piece)) {
                    @\unlink($piece);
                }
            }
            @\rmdir(\dirname($file));
        }
        $this->files = [];
    }

    private function scratchPath(string $label): string
    {
        $dir = \sys_get_temp_dir() . '/sm-unify-store-' . \getmypid() . '-' . \uniqid($label, true);
        if (!\mkdir($dir, 0o700, true) && !\is_dir($dir)) {
            $this->fail('scratch directory not creatable');
        }

        return $dir . '/sessions.db';
    }

    /** @return \PDO */
    private function raw(\PDO|string $pdoOrPath): \PDO
    {
        if (\is_string($pdoOrPath)) {
            $pdo = new \PDO('sqlite:' . $pdoOrPath);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        } else {
            $pdo = $pdoOrPath;
        }

        return $pdo;
    }

    private function userVersion(string $path): int
    {
        return (int) $this->raw($path)->query('PRAGMA user_version')->fetchColumn();
    }

    /** @return list<string> */
    private function columns(string $path, string $table): array
    {
        return \array_column($this->raw($path)->query('PRAGMA table_info(' . $table . ')')->fetchAll(\PDO::FETCH_ASSOC), 'name');
    }

    /** @return list<string> */
    private function tables(string $path): array
    {
        $rows = $this->raw($path)->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(\PDO::FETCH_ASSOC);

        return \array_map(static fn (array $r): string => (string) $r['name'], $rows);
    }

    /**
     * A discord-era ledger: v1 stamp, seen_inbound WITH state and WITHOUT
     * confirmed_at, no teams_conversations table, live rows in all three.
     */
    private function seedDiscordEraFile(string $path): void
    {
        $db = $this->raw($path);
        $db->exec(<<<'SQL'
            CREATE TABLE bindings (
                key        TEXT PRIMARY KEY,
                session_id TEXT NOT NULL,
                last_seq   INTEGER NOT NULL DEFAULT 0,
                peer_id    TEXT,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )
            SQL);
        $db->exec('CREATE INDEX bindings_session ON bindings (session_id)');
        $db->exec(<<<'SQL'
            CREATE TABLE last_conversation (
                session_id TEXT PRIMARY KEY,
                key        TEXT NOT NULL,
                ref_json   TEXT NOT NULL,
                updated_at INTEGER NOT NULL
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE seen_inbound (
                platform  TEXT NOT NULL,
                inbound_id TEXT NOT NULL,
                seen_at   INTEGER NOT NULL,
                state     TEXT NOT NULL DEFAULT 'pending',
                PRIMARY KEY (platform, inbound_id)
            )
            SQL);
        $now = \time();
        $db->prepare('INSERT INTO bindings VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['discord:a:c1', 'sess-old', 500, 'peer-1', $now - 10, $now - 10]);
        $db->prepare('INSERT INTO last_conversation VALUES (?, ?, ?, ?)')
            ->execute(['sess-old', 'discord:a:c1', '{"id":"m1"}', $now - 10]);
        $db->prepare('INSERT INTO seen_inbound VALUES (?, ?, ?, ?)')
            ->execute(['discord', 'd-confirmed', $now - 5, 'confirmed']);
        $db->exec('PRAGMA user_version = 1');
        unset($db);
    }

    /**
     * The old msteams ladder's file: stamped v2 while shipping WITHOUT the
     * state column — the presence-not-version pin lives on this shape.
     */
    private function seedMsTeamsEraFile(string $path): void
    {
        $db = $this->raw($path);
        $db->exec(<<<'SQL'
            CREATE TABLE bindings (
                key        TEXT PRIMARY KEY,
                session_id TEXT NOT NULL,
                last_seq   INTEGER NOT NULL DEFAULT 0,
                peer_id    TEXT,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )
            SQL);
        $db->exec('CREATE INDEX bindings_session ON bindings (session_id)');
        $db->exec(<<<'SQL'
            CREATE TABLE last_conversation (
                session_id TEXT PRIMARY KEY,
                key        TEXT NOT NULL,
                ref_json   TEXT NOT NULL,
                updated_at INTEGER NOT NULL
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE teams_conversations (
                account         TEXT NOT NULL,
                conversation_id TEXT NOT NULL,
                ref_json        TEXT NOT NULL,
                updated_at      INTEGER NOT NULL,
                PRIMARY KEY (account, conversation_id)
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE seen_inbound (
                platform  TEXT NOT NULL,
                inbound_id TEXT NOT NULL,
                seen_at   INTEGER NOT NULL,
                confirmed_at INTEGER,
                PRIMARY KEY (platform, inbound_id)
            )
            SQL);
        $now = \time();
        $db->prepare('INSERT INTO bindings VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['msteams:a:c1', 'sess-mt', 42, null, $now - 9, $now - 9]);
        $db->prepare('INSERT INTO teams_conversations VALUES (?, ?, ?, ?)')
            ->execute(['a', 'conv-1', '{"serviceUrl":"https://example"}', $now - 9]);
        $db->prepare('INSERT INTO seen_inbound VALUES (?, ?, ?, ?)')
            ->execute(['msteams', 'mt-1', $now - 3, null]);
        $db->exec('PRAGMA user_version = 2');
        unset($db);
    }

    public function testAFreshStoreCarriesTheUnionShapeAndStampsItself(): void
    {
        $path = $this->scratchPath('fresh');
        $store = new SqliteSessionStore($path);

        self::assertSame(
            ['bindings', 'last_conversation', 'seen_inbound', 'teams_conversations'],
            $this->tables($path),
        );
        self::assertSame(
            ['platform', 'inbound_id', 'seen_at', 'state', 'confirmed_at'],
            $this->columns($path, 'seen_inbound'),
            'union DDL order on a fresh file — note a MIGRATED file appends its late columns, so nothing may read seen_inbound positionally (both bundles always name columns)',
        );
        self::assertSame(2, $this->userVersion($path));
        self::assertSame(SqliteSessionStore::SCHEMA_VERSION, $this->userVersion($path));
    }

    public function testADiscordEraFileGainsTheClaimColumnWithoutTouchingItsRows(): void
    {
        $path = $this->scratchPath('discord1');
        $this->seedDiscordEraFile($path);

        new SqliteSessionStore($path);

        // The additive ALTER: column landed, and the stored row reads with
        // confirmed_at NULL (discord never wrote it) while every original
        // value survives untouched.
        self::assertContains('confirmed_at', $this->columns($path, 'seen_inbound'));
        $row = $this->raw($path)->query("SELECT * FROM seen_inbound WHERE inbound_id = 'd-confirmed'")->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('discord', $row['platform']);
        self::assertSame('confirmed', $row['state'], 'the family column survived migration untouched');
        self::assertNull($row['confirmed_at'], 'a discord row never had a confirm time');
        self::assertContains('teams_conversations', $this->tables($path), 'the union DDL lands even for a discord file');

        // Bindings and reply-refs survived too.
        $binding = $this->raw($path)->query("SELECT * FROM bindings WHERE key = 'discord:a:c1'")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('sess-old', $binding['session_id']);
        self::assertSame('500', (string) $binding['last_seq']);
        self::assertSame('peer-1', $binding['peer_id']);
        $ref = $this->raw($path)->query("SELECT ref_json FROM last_conversation WHERE session_id = 'sess-old'")->fetchColumn();
        self::assertSame('{"id":"m1"}', (string) $ref);

        // And the stamp moved up to the union.
        self::assertSame(2, $this->userVersion($path));
    }

    public function testAnAlreadyStampedV2FileStillMigratesByPresenceNotVersion(): void
    {
        $path = $this->scratchPath('msteams2');
        $this->seedMsTeamsEraFile($path);
        self::assertSame(2, $this->userVersion($path), 'fixture starts AT the union stamp — a version-keyed ladder would skip it');

        new SqliteSessionStore($path);

        self::assertContains('state', $this->columns($path, 'seen_inbound'), 'migration keys on the column, never the stamp');
        $row = $this->raw($path)->query("SELECT * FROM seen_inbound WHERE inbound_id = 'mt-1'")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('pending', $row['state'], 'the constant default fills existing rows deterministically');
        self::assertNull($row['confirmed_at'], 'the family column survived untouched');
        $teams = $this->raw($path)->query("SELECT ref_json FROM teams_conversations WHERE conversation_id = 'conv-1'")->fetchColumn();
        self::assertSame('{"serviceUrl":"https://example"}', (string) $teams);
        self::assertSame(2, $this->userVersion($path), 'a file already at the union stamp is left alone');
    }

    public function testAPreVersionLegacyFileMigratesAndStampsLast(): void
    {
        $path = $this->scratchPath('legacy0');
        // The versionless shape: three tables, no state, no confirmed_at,
        // user_version 0.
        $db = $this->raw($path);
        $db->exec('CREATE TABLE bindings (key TEXT PRIMARY KEY, session_id TEXT NOT NULL, last_seq INTEGER NOT NULL DEFAULT 0, peer_id TEXT, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)');
        $db->exec('CREATE TABLE last_conversation (session_id TEXT PRIMARY KEY, key TEXT NOT NULL, ref_json TEXT NOT NULL, updated_at INTEGER NOT NULL)');
        $db->exec('CREATE TABLE seen_inbound (platform TEXT NOT NULL, inbound_id TEXT NOT NULL, seen_at INTEGER NOT NULL, PRIMARY KEY (platform, inbound_id))');
        $db->prepare('INSERT INTO seen_inbound VALUES (?, ?, ?)')->execute(['discord', 'legacy-1', \time()]);
        unset($db);

        new SqliteSessionStore($path);

        $cols = $this->columns($path, 'seen_inbound');
        self::assertContains('state', $cols);
        self::assertContains('confirmed_at', $cols);
        self::assertSame(2, $this->userVersion($path));
    }

    public function testReopeningTheSameFileTwiceIsANoOpWithRowsIntact(): void
    {
        $path = $this->scratchPath('idempotent');
        $this->seedDiscordEraFile($path);

        (new SqliteSessionStore($path))->bind('discord:a:c2', 'sess-new', 'peer-2');
        $afterFirst = $this->raw($path)->query('SELECT * FROM seen_inbound WHERE inbound_id = \'d-confirmed\'')->fetch(\PDO::FETCH_ASSOC);
        $tables = $this->tables($path);
        $cols = $this->columns($path, 'seen_inbound');

        new SqliteSessionStore($path);
        new SqliteSessionStore($path);

        self::assertSame($tables, $this->tables($path), 'a settled file gains nothing on re-open');
        self::assertSame($cols, $this->columns($path, 'seen_inbound'));
        self::assertSame($afterFirst, $this->raw($path)->query('SELECT * FROM seen_inbound WHERE inbound_id = \'d-confirmed\'')->fetch(\PDO::FETCH_ASSOC));
        self::assertSame(2, $this->userVersion($path));
    }

    public function testAFutureVersionIsRefusedLoudlyNamingTheRepair(): void
    {
        $path = $this->scratchPath('future');
        $db = $this->raw($path);
        $db->exec('CREATE TABLE bindings (key TEXT PRIMARY KEY, session_id TEXT NOT NULL, last_seq INTEGER NOT NULL DEFAULT 0, peer_id TEXT, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)');
        $db->exec('PRAGMA user_version = 99');
        unset($db);

        try {
            new SqliteSessionStore($path);
            self::fail('a future schema must be refused, never half-believed');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('schema version 99', $e->getMessage());
            self::assertStringContainsString('refusing to open it', $e->getMessage());
            self::assertStringContainsString('delete the file', $e->getMessage(), 'the refusal names the repair');
        }
    }

    public function testThePrivateWindowHookRunsAfterTheColumnsLandAndBeforeTheStamp(): void
    {
        $path = $this->scratchPath('hook');
        $this->seedMsTeamsEraFile($path); // stamped 2, missing state

        $sawState = null;
        $sawVersion = null;
        new SqliteSessionStore($path, static function (\PDO $db) use (&$sawState, &$sawVersion): void {
            $sawState = \in_array('state', \array_column($db->query('PRAGMA table_info(seen_inbound)')->fetchAll(\PDO::FETCH_ASSOC), 'name'), true);
            $sawVersion = (int) $db->query('PRAGMA user_version')->fetchColumn();
            $db->exec("INSERT INTO seen_inbound (platform, inbound_id, seen_at, state) VALUES ('msteams','hook-1',1,'swept')");
        });

        self::assertTrue($sawState, 'the hook sees the settled union shape');
        self::assertSame(2, $sawVersion);
        self::assertSame('swept', $this->raw($path)->query("SELECT state FROM seen_inbound WHERE inbound_id = 'hook-1'")->fetchColumn());
    }

    public function testTheLedgerIsBornPrivateUnderAWorldReadableUmask(): void
    {
        $prior = \umask(0o022);

        try {
            $path = $this->scratchPath('private');
            $store = new SqliteSessionStore($path);
            $store->bind('discord:a:c1', 'sess-1'); // forces a write: sidecars may appear

            foreach ([$path, $path . '-wal', $path . '-shm'] as $piece) {
                if (!\is_file($piece)) {
                    continue;
                }
                self::assertSame(0o600, \fileperms($piece) & 0o777, "{$piece} must be owner-only");
            }
        } finally {
            \umask($prior);
        }
    }

    public function testAPreExistingWorldReadableFileIsTightenedOnOpen(): void
    {
        $path = $this->scratchPath('leak');
        $store = new SqliteSessionStore($path);
        $store->bind('discord:a:c1', 'sess-1');
        unset($store);
        \chmod($path, 0o644); // simulate the pre-window leak

        new SqliteSessionStore($path);

        self::assertSame(0o600, \fileperms($path) & 0o777, 'a leak existing at open is chmod-ed closed, loudly or not at all');
    }

    public function testBindingSemanticsCarryTheM7CursorLaw(): void
    {
        $path = $this->scratchPath('binding');
        $store = new SqliteSessionStore($path);

        $store->bind('k1', 'sess-a', 'peer-first');
        $store->noteSeq('k1', 500);
        self::assertSame(500, $store->cursor('k1'));

        // Greatest-wins: an out-of-order (re)delivery never walks back.
        $store->noteSeq('k1', 400);
        self::assertSame(500, $store->cursor('k1'));

        // Same-session re-bind keeps the cursor; peer_id is first-wins for
        // the binding's lifetime (R-FM7-r1 MINOR-1).
        $store->bind('k1', 'sess-a', null);
        self::assertSame(500, $store->cursor('k1'));
        self::assertSame('peer-first', $store->pdo()
            ->query("SELECT peer_id FROM bindings WHERE key = 'k1'")->fetchColumn());

        // A SWITCHED session resets the cursor to 0 (M-7 deafness law).
        $store->bind('k1', 'sess-b');
        self::assertSame(0, $store->cursor('k1'));
        self::assertSame('sess-b', $store->sessionIdFor('k1'));

        self::assertSame(0, $store->cursor('never-seen'));
        self::assertNull($store->sessionIdFor('never-seen'));
    }

    public function testSessionCollapseCursorsAndListings(): void
    {
        $path = $this->scratchPath('collapse');
        $store = new SqliteSessionStore($path);

        $store->bind('k-a', 'sess-1');
        $store->bind('k-b', 'sess-1');
        $store->bind('k-c', 'sess-2');
        $store->noteSeqForSession('sess-1', 7);
        self::assertSame(7, $store->cursor('k-a'));
        self::assertSame(7, $store->cursor('k-b'));
        self::assertSame(0, $store->cursor('k-c'));
        $store->noteSeq('k-b', 9);
        self::assertSame(9, $store->cursorForSession('sess-1'), 'MAX across the collapsed bindings');
        self::assertSame(0, $store->cursorForSession('nobody'));

        self::assertSame(['k-a', 'k-b'], $store->bindingsOfSession('sess-1'));
        self::assertSame(
            [['key' => 'k-a', 'sessionId' => 'sess-1', 'lastSeq' => 7],
             ['key' => 'k-b', 'sessionId' => 'sess-1', 'lastSeq' => 9],
             ['key' => 'k-c', 'sessionId' => 'sess-2', 'lastSeq' => 0]],
            $store->allBindings(),
        );

        $store->forget('k-c');
        self::assertSame([], $store->bindingsOfSession('sess-2'));
    }

    public function testConversationRowsComeBackRawAndJanitorsSweepById(): void
    {
        $path = $this->scratchPath('conversation');
        $store = new SqliteSessionStore($path);

        $store->rememberConversation('sess-1', 'k1', ['id' => 'm1', 'n' => 2]);
        $row = $store->conversationRow('sess-1');
        self::assertIsArray($row);
        self::assertSame('k1', $row['key']);
        self::assertSame('{"id":"m1","n":2}', $row['ref_json'], 'the store hands the raw row back; decode policy is the bundle\'s');
        self::assertNull($store->conversationRow('nobody'));

        // Backdated rows fall to the day-0 janitors, the fresh ones stand.
        $store->pdo()->prepare('UPDATE bindings SET updated_at = :old WHERE key = :k')
            ->execute(['old' => \time() - 10 * 86_400, 'k' => 'k1']);
        $store->pdo()->prepare('UPDATE last_conversation SET updated_at = :old WHERE session_id = :s')
            ->execute(['old' => \time() - 10 * 86_400, 's' => 'sess-1']);
        $store->bind('k2', 'sess-2');
        $store->rememberConversation('sess-2', 'k2', ['id' => 'm2']);

        $store->pruneIdleBindings(7);
        self::assertSame([], $store->bindingsOfSession('sess-1'));
        self::assertNull($store->conversationRow('sess-1'));
        self::assertSame(['k2'], $store->bindingsOfSession('sess-2'), 'live rows never swept');

        $store->pdo()->prepare('INSERT INTO seen_inbound VALUES (?, ?, ?, ?, ?)')
            ->execute(['discord', 'old-seen', \time() - 10 * 86_400, 'confirmed', null]);
        $store->pdo()->prepare('INSERT INTO seen_inbound VALUES (?, ?, ?, ?, ?)')
            ->execute(['discord', 'fresh-seen', \time(), 'pending', null]);
        $store->pruneSeen(7);
        self::assertSame(
            ['fresh-seen'],
            \array_map(static fn (array $r): string => (string) $r['inbound_id'], $store->pdo()
                ->query('SELECT inbound_id FROM seen_inbound')->fetchAll(\PDO::FETCH_ASSOC)),
        );
    }
}
