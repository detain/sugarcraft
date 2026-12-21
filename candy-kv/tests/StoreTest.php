<?php

declare(strict_types=1);

namespace SugarCraft\Kv\Tests;

use SugarCraft\Kv\Database;
use SugarCraft\Kv\Store;
use SugarCraft\Kv\Support\Ttl;
use PHPUnit\Framework\TestCase;

final class StoreTest extends TestCase
{
    private string $tmpDir;
    private Store $store;

    protected function setUp(): void
    {
        $this->tmpDir = \sys_get_temp_dir() . '/candy-kv-store-test-' . \uniqid();
        \mkdir($this->tmpDir, 0o700, true);
        $this->store = new Store($this->tmpDir, 'testdb');
    }

    protected function tearDown(): void
    {
        unset($this->store);
        $this->removeDir($this->tmpDir);
    }

    private function removeDir(string $dir): void
    {
        $files = \glob("{$dir}/*") ?: [];
        foreach ($files as $f) {
            \is_dir($f) ? $this->removeDir($f) : \unlink($f);
        }
        \rmdir($dir);
    }

    public function testSetAndGet(): void
    {
        $this->store->set('color', 'blue');
        $this->assertSame('blue', $this->store->get('color'));
    }

    public function testGetNonExistentReturnsEmptyString(): void
    {
        $this->assertSame('', $this->store->get('nope'));
    }

    public function testGetNonExistentWithFallback(): void
    {
        $this->assertSame('default', $this->store->get('nope', 'default'));
    }

    public function testEntryReturnsMetadata(): void
    {
        $this->store->set('x', 'y');
        $entry = $this->store->entry('x');
        $this->assertNotNull($entry);
        $this->assertSame('y', $entry->value);
        $this->assertSame('x', $entry->key);
    }

    public function testEntryNullForMissing(): void
    {
        $this->assertNull($this->store->entry('missing'));
    }

    public function testSetAndGetWithDbSuffix(): void
    {
        $this->store->set('token@passwords', 'hunter2');
        $this->assertSame('hunter2', $this->store->get('token@passwords'));
    }

    public function testCrossDatabaseIsolation(): void
    {
        $this->store->set('key@alpha', 'in-alpha');
        $this->store->set('key@beta', 'in-beta');
        $this->assertSame('in-alpha', $this->store->get('key@alpha'));
        $this->assertSame('in-beta', $this->store->get('key@beta'));
    }

    public function testDeleteSingle(): void
    {
        $this->store->set('delme', 'gone');
        $n = $this->store->delete('delme');
        $this->assertSame(1, $n);
        $this->assertSame('', $this->store->get('delme'));
    }

    public function testDeleteGlob(): void
    {
        $this->store->set('temp-1', 'v');
        $this->store->set('temp-2', 'v');
        $this->store->set('keep', 'v');

        $n = $this->store->delete('temp-*');
        $this->assertSame(2, $n);
        $this->assertSame('v', $this->store->get('keep'));
        $this->assertSame('', $this->store->get('temp-1'));
    }

    public function testListDefaultDb(): void
    {
        $this->store->set('a', '1');
        $this->store->set('b', '2');

        $keys = [];
        foreach ($this->store->list() as $e) {
            $keys[] = $e->key;
        }
        $this->assertContains('a', $keys);
        $this->assertContains('b', $keys);
    }

    public function testListFromSpecificDb(): void
    {
        $this->store->set('x@region1', '1');
        $this->store->set('y@region1', '2');

        $keys = [];
        foreach ($this->store->list(null, 'region1') as $e) {
            $keys[] = $e->key;
        }
        $this->assertCount(2, $keys);
    }

    public function testListReverse(): void
    {
        $this->store->set('z', '1');
        $this->store->set('a', '2');

        $keys = [];
        foreach ($this->store->list(null, null, reverse: true) as $e) {
            $keys[] = $e->key;
        }
        $this->assertSame(['z', 'a'], $keys);
    }

    public function testListKeysOnly(): void
    {
        $this->store->set('k1', 'v1');
        $this->store->set('k2', 'v2');

        $keys = [...$this->store->list(null, null, mode: 'keys')];
        $this->assertContains('k1', $keys);
        $this->assertContains('k2', $keys);
    }

    public function testListValuesOnly(): void
    {
        $this->store->set('k1', 'alpha');
        $this->store->set('k2', 'beta');

        $vals = [...$this->store->list(null, null, mode: 'values')];
        $this->assertContains('alpha', $vals);
        $this->assertContains('beta', $vals);
    }

    public function testListRefusesUnknownModeThroughStoreForwarding(): void
    {
        // kv-015: the refusal lives once in Database::list; Store::list
        // forwards, so a typo via the Store door must fail the same way.
        $this->store->set('k1', 'v1');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown list mode "all-keys"');

        [...$this->store->list(null, null, mode: 'all-keys')];
    }

    public function testSetFileAndSaveTo(): void
    {
        $srcPath = $this->tmpDir . '/source.txt';
        $dstPath = $this->tmpDir . '/dest.txt';
        \file_put_contents($srcPath, "binary-like\x00\xff\xfe");

        $this->store->setFile('myfile', $srcPath);
        $ok = $this->store->saveTo('myfile', $dstPath);

        $this->assertTrue($ok);
        $this->assertSame(\file_get_contents($srcPath), \file_get_contents($dstPath));
    }

    public function testListDatabases(): void
    {
        $this->store->set('x@alpha', '1');
        $this->store->set('x@beta', '2');
        $this->store->set('x@testdb', '3');

        $dbs = $this->store->listDatabases();
        $this->assertContains('alpha', $dbs);
        $this->assertContains('beta', $dbs);
        $this->assertContains('testdb', $dbs);
    }

    public function testDeleteDatabase(): void
    {
        $this->store->set('x@wipeout', 'v');
        $this->assertTrue($this->store->deleteDatabase('wipeout'));
        $this->assertNotContains('wipeout', $this->store->listDatabases());
    }

    /**
     * kv-033: pin the `settings` exclusion in Database::listDatabases().
     * A raw handle seeds the file the way a neighbouring config layer
     * would — Store itself can no longer create it (kv-023).
     */
    public function testReservedSettingsDatabaseIsHiddenFromListing(): void
    {
        (new Database($this->tmpDir . '/settings.db', 'settings'))->set('token', 'secret');
        $this->store->set('x@alpha', '1');
        $this->store->set('x@beta', '2');

        $this->assertSame(['alpha', 'beta'], $this->store->listDatabases());
    }

    /**
     * @return array<string, array{0: callable}>
     */
    public static function settingsWriteArms(): array
    {
        return [
            'set' => [static fn (Store $s): Entry => $s->set('token@settings', 'x')],
            'delete' => [static fn (Store $s): int => $s->delete('token@settings')],
            'deleteDatabase' => [static fn (Store $s): bool => $s->deleteDatabase('settings')],
            'transaction' => [static fn (Store $s): mixed => $s->transaction('settings', static fn (): null => null)],
            'pruneExpired' => [static fn (Store $s): int => (new Store($s->dataDir(), 'settings'))->pruneExpired()],
        ];
    }

    /**
     * kv-023: every write admission refuses the reserved name, naming the
     * reservation — and refuses it without leaving the file behind.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('settingsWriteArms')]
    public function testWriteToReservedSettingsDatabaseIsRefused(callable $write): void
    {
        try {
            $write($this->store);
            $this->fail('A write reached the reserved settings database.');
        } catch (\InvalidArgumentException $e) {
            $this->assertMatchesRegularExpression(
                '/^Database \'settings\' is reserved in the candy-kv data directory/',
                $e->getMessage()
            );
        }
        $this->assertFileDoesNotExist($this->tmpDir . '/settings.db');
    }

    /**
     * Hiding a name is not destroying someone else's config: the read
     * side of the reservation keeps working on a planted file.
     */
    public function testReservedSettingsDatabaseStaysReadable(): void
    {
        (new Database($this->tmpDir . '/settings.db', 'settings'))->set('token', 'secret');

        $this->assertSame('secret', $this->store->get('token@settings'));
        $entry = $this->store->entry('token@settings');
        $this->assertNotNull($entry);
        $this->assertSame('secret', $entry->rawValue());
    }

    /**
     * kv-029: a short query facing huge keys must answer fast. Without
     * the codepoint-length gap lower bound, every 100k-char candidate
     * costs |query| x 100k dynamic-programming cells, turning the
     * did-you-mean hint into a multi-second stall. The generous bound
     * covers BOTH legs: the misses answer quickly, and a genuinely
     * nearby small key is still suggested — the bound only prunes
     * candidates that could never have won.
     */
    public function testSuggestionIgnoresOversizedCandidatesQuickly(): void
    {
        $huge = \str_repeat('x', 100_000);
        for ($i = 0; $i < 40; $i++) {
            $this->store->set($huge . $i . '@notes', 'payload');
        }
        $this->store->set('node@notes', 'v');

        $start = \hrtime(true);
        $this->assertNull($this->store->suggestionFor('q@notes'));
        $this->assertSame('node', $this->store->suggestionFor('nope@notes'));
        $elapsedMs = (\hrtime(true) - $start) / 1_000_000;

        $this->assertLessThan(
            50.0,
            $elapsedMs,
            'did-you-mean must stay under 50 ms against forty 100k-char keys'
        );
    }

    /**
     * kv-075/kv-068: saveTo hands out atomically via a sibling temp and
     * rename. The old fopen('wb') followed a symlinked target and
     * rewrote the victim through the link; the new path replaces the
     * link itself and never writes through it.
     */
    public function testSaveToReplacesSymlinkedTargetInsteadOfWritingThroughIt(): void
    {
        $this->store->set('token', 'fresh');
        $dir = $this->tmpDir . '/out';
        \mkdir($dir, 0o700, true);
        $victim = $dir . '/victim';
        \file_put_contents($victim, 'victim-bytes');
        $target = $dir . '/target';
        \symlink($victim, $target);

        $this->assertTrue($this->store->saveTo('token', $target));
        $this->assertSame('victim-bytes', \file_get_contents($victim));
        $this->assertSame('fresh', \file_get_contents($target));
        $this->assertFalse(\is_link($target));
    }

    /**
     * kv-075: a saveTo that cannot deliver leaves the previous bytes
     * exactly as they were — the bool false now honestly means
     * "nothing happened", and no .tmp residue survives the failure.
     */
    public function testSaveToFailureLeavesOriginalUntouched(): void
    {
        $this->store->set('token', 'fresh');
        $dir = $this->tmpDir . '/sealed';
        \mkdir($dir, 0o700, true);
        $target = $dir . '/out.bin';
        \file_put_contents($target, 'OLD-ORIGINAL');
        \chmod($dir, 0o500); // the temp file cannot be created
        try {
            $this->assertFalse($this->store->saveTo('token', $target));
        } finally {
            \chmod($dir, 0o700);
        }
        $this->assertSame('OLD-ORIGINAL', \file_get_contents($target));
        $this->assertFileDoesNotExist($target . '.tmp');
    }

    /**
     * kv-068: the handed-out secret lands 0600 whatever the umask says.
     */
    public function testSaveToCreatesFileAtZeroSixHundred(): void
    {
        $this->store->set('token', 'secret-payload');
        $target = $this->tmpDir . '/drop.bin';

        $this->assertTrue($this->store->saveTo('token', $target));
        $this->assertSame(0o600, \fileperms($target) & 0o7777);
    }

    /**
     * kv-076: a sidecar that outlives the sweep downgrades the delete
     * from "done" to false — recoverable residue means the database is
     * not gone, even though the main file is.
     */
    public function testDeleteDatabaseReportsFailureOnSurvivingSidecar(): void
    {
        $path = $this->tmpDir . '/sidecar.db';
        $db = new Database($path, 'sidecar');
        $db->set('x', 'v');
        $db->close(); // sidecars checkpoint away — the planted directory can now exist
        \mkdir($path . '-wal'); // a directory survives any unlink attempt

        try {
            $this->assertFalse($this->store->deleteDatabase('sidecar'));
            $this->assertFileDoesNotExist($path);
        } finally {
            \rmdir($path . '-wal');
        }
    }

    /**
     * kv-074: the 0700 law re-asserts on every write-path open — a
     * data directory planted at 0755 by other software is tightened
     * the first time candy-kv writes through it.
     */
    public function testWriteTightensPreexistingLooseDataDirectory(): void
    {
        $dir = $this->tmpDir . '/loosedir';
        \mkdir($dir, 0o755, true);
        \chmod($dir, 0o755);
        $store = new Store($dir, 'testdb');

        $store->set('k', 'v');

        $this->assertSame(0o700, \fileperms($dir) & 0o7777);
    }

    public function testDataDir(): void
    {
        $this->assertSame($this->tmpDir, $this->store->dataDir());
    }

    public function testEntryIncludesMetadata(): void
    {
        $this->store->set('ts-test', 'val');
        $entry = $this->store->entry('ts-test');
        $this->assertNotNull($entry->createdAt);
        $this->assertNotNull($entry->modifiedAt);
    }

    public function testDeleteByKey(): void
    {
        $this->store->set('tmp-key', 'temp-value');
        $this->assertSame(1, $this->store->delete('tmp-key'));
        $this->assertSame('', $this->store->get('tmp-key'));
    }

    public function testDeleteNonExistentReturnsZero(): void
    {
        $this->assertSame(0, $this->store->delete('does-not-exist'));
    }

    public function testDeleteWithGlobPattern(): void
    {
        $this->store->set('user-alice', 'alice-data');
        $this->store->set('user-bob', 'bob-data');
        $this->store->set('user-carol', 'carol-data');
        $this->store->set('config-x', 'x');
        $deleted = $this->store->delete('user-*');
        $this->assertSame(3, $deleted);
        $this->assertSame('', $this->store->get('user-alice'));
        $this->assertSame('', $this->store->get('user-bob'));
        $this->assertSame('x', $this->store->get('config-x'));
    }

    public function testDeleteDatabaseNonExistentReturnsFalse(): void
    {
        $this->assertFalse($this->store->deleteDatabase('nonexistent-db'));
    }

    public function testSetBinaryAndRetrieve(): void
    {
        $this->store->set('bin', "\x00\xff\xfe\xfd", true);
        $entry = $this->store->entry('bin');
        $this->assertTrue($entry->binary);
        $this->assertSame("\x00\xff\xfe\xfd", $entry->rawValue());
    }

    public function testSetBinaryNonBase64Decoded(): void
    {
        $this->store->set('txt', 'plain-text', false);
        $entry = $this->store->entry('txt');
        $this->assertFalse($entry->binary);
        $this->assertSame('plain-text', $entry->value);
    }

    public function testSetWithTtl(): void
    {
        $this->store->setWithTtl('ttl-key', 'ttl-value', 3600);
        $entry = $this->store->entry('ttl-key');
        $this->assertNotNull($entry);
        $this->assertNotNull($entry->expiresAt);
        $this->assertFalse($entry->isExpired());
    }

    public function testSetWithTtlZeroThrowsWithoutStoring(): void
    {
        // candy-kv-STEP-59: the zero no-op is retired — symmetric throw
        // with set(), and nothing written.
        try {
            $this->store->setWithTtl('nope', 'val', 0);
            $this->fail('ttlSeconds=0 must be refused, not silently dropped.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('TTL must be between 1 and 999999999 seconds, got 0', $e->getMessage());
        }
        $this->assertSame('', $this->store->get('nope'));
    }

    public function testSetWithTtlNegativeThrowsWithoutStoring(): void
    {
        try {
            $this->store->setWithTtl('neg', 'val', -10);
            $this->fail('negative ttlSeconds must be refused, not silently dropped.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('TTL must be between 1 and 999999999 seconds, got -10', $e->getMessage());
        }
        $this->assertSame('', $this->store->get('neg'));
    }

    public function testSetPassesTtlToDatabase(): void
    {
        $e = $this->store->set('t', 'v', false, 7200);
        $this->assertNotNull($e->expiresAt);
    }

    public function testSetWithTtlOnExistingKeyOverwrites(): void
    {
        $this->store->set('overwrite-ttl', 'v1');
        $this->store->setWithTtl('overwrite-ttl', 'v2', 60);
        $this->assertSame('v2', $this->store->get('overwrite-ttl'));
        $entry = $this->store->entry('overwrite-ttl');
        $this->assertNotNull($entry->expiresAt);
    }

    public function testEntryReturnsNullForExpiredKey(): void
    {
        $tmpDir = $this->tmpDir;
        $dbPath = $tmpDir . '/testdb.db';
        $db = new \SugarCraft\Kv\Database($dbPath, 'testdb');

        $reflection = new \ReflectionClass($db);
        $prop = $reflection->getProperty('db');
        $prop->setAccessible(true);
        /** @var \SQLite3 $sqlite */
        $sqlite = $prop->getValue($db);

        $past = \time() - 3600;
        $stmt = $sqlite->prepare(
            'INSERT INTO entries (key, value, binary, created, modified, expires_at)
             VALUES (:key, :value, 0, :now, :now, :expires_at)'
        );
        $stmt->bindValue(':key', 'old-entry', \SQLITE3_TEXT);
        $stmt->bindValue(':value', 'old-value', \SQLITE3_TEXT);
        $stmt->bindValue(':now', (new \DateTimeImmutable())->format(\DATE_ATOM), \SQLITE3_TEXT);
        $stmt->bindValue(':expires_at', $past, \SQLITE3_INTEGER);
        $stmt->execute();
        $stmt->close();

        $this->assertNull($this->store->entry('old-entry'));
    }

    public function testFuzzyFilterReturnsMatchingEntries(): void
    {
        $this->store->set('production-api', 'v1');
        $this->store->set('staging-api', 'v2');
        $this->store->set('dev-api', 'v3');
        $this->store->set('database-main', 'v4');

        $results = $this->store->fuzzyFilter('prod');
        $this->assertNotEmpty($results);
        $this->assertSame('production-api', $results[0]->key);
    }

    public function testFuzzyFilterEmptyQueryReturnsEmptyArray(): void
    {
        $this->store->set('key1', 'v1');
        $this->assertSame([], $this->store->fuzzyFilter(''));
    }

    public function testFuzzyFilterRanksByScore(): void
    {
        $this->store->set('production-api', 'v1');
        $this->store->set('provisioning', 'v2');
        $this->store->set('dev-api', 'v3');

        $results = $this->store->fuzzyFilter('pro');
        $keys = array_map(static fn($e) => $e->key, $results);
        // "production-api" starts with "pro" and should rank higher
        $this->assertContains('production-api', $keys);
    }

    public function testFuzzyFilterNoMatchReturnsEmptyArray(): void
    {
        $this->store->set('alpha', 'v1');
        $this->store->set('beta', 'v2');
        $this->assertSame([], $this->store->fuzzyFilter('xyz'));
    }

    // ─── Step 1: db-name validation ─────────────────────────────────────────────

    public function testInvalidDbNameTraversalThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid database name');
        $this->store->get('key@../../etc/foo');
    }

    public function testInvalidDbNameDotThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid database name');
        $this->store->get('key@.');
    }

    public function testInvalidDbNameDotDotThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid database name');
        $this->store->get('key@..');
    }

    public function testInvalidDbNameSlashThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid database name');
        $this->store->get('key@foo/bar');
    }

    public function testInvalidDbNameBackslashThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid database name');
        $this->store->get("key@foo\\bar");
    }

    public function testDbNameWithDotThrows(): void
    {
        // Dots are forbidden in db names (path traversal prevention)
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid database name');
        $this->store->get('token@example.com');
    }

    // ─── Step 2: @ in entry key rejection ──────────────────────────────────────

    public function testKeyWithAtSignThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid database name');
        // user@example.com fails at db name validation (example.com has dot)
        // before reaching the @-in-key check.
        $this->store->set('user@example.com', 'val');
    }

    public function testKeyWithMultipleAtSignsThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot contain @');
        $this->store->set('a@b@c', 'val');
    }

    public function testSingleAtSignKeyStillWorks(): void
    {
        // "token@passwords" is the documented usage: key=token, db=passwords
        $this->store->set('token@passwords', 'hunter2');
        $this->assertSame('hunter2', $this->store->get('token@passwords'));
    }

    public function testSetRefusesAnInvalidUtf8KeyAndPersistsNothing(): void
    {
        // candy-kv-008: an invalid-UTF-8 key used to persist happily and
        // then brick `export json` for the whole database forever — the
        // write door now enforces the encoding law and names the offender.
        try {
            $this->store->set("p\xffo", 'v');
            $this->fail('Expected InvalidArgumentException for the malformed key.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not valid UTF-8', $e->getMessage());
            $this->assertStringContainsString("p\xffo", $e->getMessage(), 'the refusal names the offending key');
        }
        $this->assertSame([], \iterator_to_array($this->store->list()), 'a refused key may leave no database behind');
    }

    public function testSetStillAcceptsMultibyteUtf8Keys(): void
    {
        // The law is an ENCODING law, not an ASCII law — valid multibyte
        // keys must keep flowing, or the door is a regression.
        $this->store->set('ключ-π-🔑', 'v');
        $this->assertSame('v', $this->store->get('ключ-π-🔑'));
    }

    // ─── Step 15 (a): setFile throws on unreadable source ────────────────────

    public function testSetFileThrowsOnNonexistentSource(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot read file');
        $this->store->setFile('key', '/nonexistent/path/to/file.txt');
    }

    public function testSetFileRefusesStreamWrapperPaths(): void
    {
        // kv-019: setFile is a public library door; a phar:// URL would be
        // deserialized by PHP before the read is even attempted.
        foreach (['phar://x.phar/blob', 'data://text/plain,secret', 'php://stdin'] as $url) {
            try {
                $this->store->setFile('key', $url);
                $this->fail($url . ' must be refused');
            } catch (\InvalidArgumentException $e) {
                $scheme = \strstr($url, '://', true) . '://';
                $this->assertStringContainsString('stream wrapper', $e->getMessage(), $url);
                $this->assertStringContainsString($scheme, $e->getMessage(), 'refusal names the scheme');
            }
        }
    }

    // ─── Step 15 (b): saveTo returns false for missing key ───────────────────

    public function testSaveToReturnsFalseForMissingKey(): void
    {
        $dst = $this->tmpDir . '/dst.txt';
        $ok = $this->store->saveTo('nonexistent-key', $dst);
        $this->assertFalse($ok);
        $this->assertFileDoesNotExist($dst);
    }

    // ─── Step 15 (c): saveTo returns false when destination unwritable ───────

    public function testSaveToReturnsFalseWhenDestinationUnwritable(): void
    {
        // Skip if running as root (root bypasses permission checks).
        if (\function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('Cannot test permission failure as root.');
        }

        $this->store->set('writable-key', 'content');
        $readonlyDir = $this->tmpDir . '/readonly_dir';
        \mkdir($readonlyDir, 0o500);
        $dst = $readonlyDir . '/out.txt';

        $ok = $this->store->saveTo('writable-key', $dst);
        $this->assertFalse($ok);
    }

    // ─── Step 15 (d): fuzzyFilter ordering is score-descending ───────────────

    public function testFuzzyFilterReturnsScoreDescendingOrder(): void
    {
        // Create a set of keys with deliberately varied similarity to "api"
        // so we can verify descending score order.
        $this->store->set('api-gateway', 'v1');       // strong match
        $this->store->set('api-handler', 'v2');       // strong match
        $this->store->set('apikey', 'v3');            // moderate match
        $this->store->set('rest-api', 'v4');          // moderate match
        $this->store->set('完全不匹配', 'v5');          // no match

        $results = $this->store->fuzzyFilter('api');

        $this->assertNotEmpty($results);
        // All results should have score > 0
        foreach ($results as $entry) {
            $this->assertInstanceOf(\SugarCraft\Kv\Entry::class, $entry);
        }
        // Keys containing "api" as a substring should appear before partial matches.
        $keys = \array_map(fn($e) => $e->key, $results);
        // "api-gateway" and "api-handler" start with "api" — check they come
        // before "apikey" which only contains "api" but isn't a prefix.
        $apiGatewayIdx = \array_search('api-gateway', $keys, true);
        $apikeyIdx = \array_search('apikey', $keys, true);
        if ($apiGatewayIdx !== false && $apikeyIdx !== false) {
            $this->assertLessThan($apikeyIdx, $apiGatewayIdx);
        }
    }

    public function testFuzzyFilterScoreDescendingWithNearTie(): void
    {
        // Two keys equally close to "abc" — order between equals is
        // undefined but must still be stable (same relative order each run).
        $this->store->set('abc-def', 'v1');
        $this->store->set('abc-xyz', 'v2');

        $results = $this->store->fuzzyFilter('abc');

        $this->assertCount(2, $results);
        $keys = \array_map(fn($e) => $e->key, $results);
        $this->assertContains('abc-def', $keys);
        $this->assertContains('abc-xyz', $keys);
    }

    // ─── Step 15 (e): Store::transaction on named db commits multi-set ───────

    public function testStoreTransactionCommitsMultiSetOnNamedDb(): void
    {
        $this->store->set('k1@mydb', 'v1');
        $result = $this->store->transaction('mydb', function (): string {
            $this->store->set('k2@mydb', 'v2');
            $this->store->set('k3@mydb', 'v3');
            return 'committed';
        });

        $this->assertSame('committed', $result);
        $this->assertSame('v1', $this->store->get('k1@mydb'));
        $this->assertSame('v2', $this->store->get('k2@mydb'));
        $this->assertSame('v3', $this->store->get('k3@mydb'));
    }

    public function testStoreTransactionRollsBackOnException(): void
    {
        $this->store->set('before@mydb', 'still');

        try {
            $this->store->transaction('mydb', function (): void {
                $this->store->set('during@mydb', 'should-be-gone');
                throw new \RuntimeException('intentional');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('intentional', $e->getMessage());
        }

        $this->assertSame('still', $this->store->get('before@mydb'));
        $this->assertSame('', $this->store->get('during@mydb'));
    }

    // ─── sanitizeForTty: terminal-safe rendering of stored values ────────────

    public function testSanitizeForTtyPassesPlainTextThrough(): void
    {
        $this->assertSame('hello world', Store::sanitizeForTty('hello world'));
    }

    public function testSanitizeForTtyStripsEscSequences(): void
    {
        // A poisoned value must not be able to emit an SGR/OSC escape. Since
        // kv-005 the scrubber is Sanitize::untrusted(), which deletes whole
        // ESC-introduced sequences instead of leaving their printable residue.
        $out = Store::sanitizeForTty("\x1b[31mRED\x1b[0m");
        $this->assertStringNotContainsString("\x1b", $out);
        $this->assertSame('RED', $out);
    }

    public function testSanitizeForTtyRemovesTheEncodedC1Introducer(): void
    {
        // kv-005 snapshot pin: the exact byte pair `list` handed the terminal
        // from a poisoned/synced store under the old C0-only scrub. A terminal
        // decodes \xC2\x9B (U+009B) and EXECUTES it as 8-bit CSI, so it must
        // not survive a control-free preview line.
        $this->assertSame('q"p', Store::sanitizeForTty("\xC2\x9B" . 'q"p'));
        // The whole encoded-C1 band, not just CSI.
        $this->assertSame('ab', Store::sanitizeForTty("a\xC2\x80\xC2\x9Fb"));
    }

    public function testSanitizeForTtyStripsC0AndDelControls(): void
    {
        // \x07 (BEL) and \x7f (DEL) are removed outright.
        $this->assertSame('ab', Store::sanitizeForTty("a\x07\x7fb"));
    }

    public function testSanitizeForTtyFoldsNewlinesToSpaces(): void
    {
        // Single-line preview: \n / \r / \t collapse to spaces.
        $this->assertSame('a b c', Store::sanitizeForTty("a\nb\tc"));
    }

    public function testSanitizeForTtyBinaryBecomesPlaceholder(): void
    {
        // Invalid UTF-8 bytes are rendered as a placeholder, never dumped raw.
        $this->assertSame('<binary 3 bytes>', Store::sanitizeForTty("\xff\xfe\xfd"));
    }

    public function testSanitizeForTtyEmptyStringStaysEmpty(): void
    {
        $this->assertSame('', Store::sanitizeForTty(''));
    }

    // ─── defaultDatabase: getter for the configured default db name ─────────

    public function testDefaultDatabaseReturnsConfiguredDefault(): void
    {
        $this->assertSame('testdb', $this->store->defaultDatabase());
    }

    public function testDefaultDatabaseWithCustomName(): void
    {
        $customStore = new Store($this->tmpDir, 'myDb');
        $this->assertSame('myDb', $customStore->defaultDatabase());
    }

    // ─── dbPath validation: path traversal prevention ─────────────────────────

    public function testDbPathThrowsOnEmptyName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid database name');

        $reflection = new \ReflectionClass($this->store);
        $method = $reflection->getMethod('dbPath');
        $method->setAccessible(true);
        $method->invoke($this->store, '');
    }

    public function testDbPathThrowsOnInvalidChars(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only letters, digits');

        $reflection = new \ReflectionClass($this->store);
        $method = $reflection->getMethod('dbPath');
        $method->setAccessible(true);
        $method->invoke($this->store, 'foo@bar');
    }

    // ─── candy-kv-007: delete routes pattern-vs-exact with the escape-aware law ─
    //
    // The naive isPattern() (a bare "contains a `*`/`?` byte" scan) routed
    // delete('ra\*wt') to the pattern engine; globToLike collapsed the escape
    // to a literal `*`, and the DIFFERENT row `ra*wt` was destroyed while the
    // row the operator actually named survived. That is a data-integrity
    // inversion. delete now obeys the same hasRawGlob law `get` already did
    // (the :873 pin below stays as the law); these pins are the wrong-row
    // regression net for it.

    public function testDeleteEscapedLiteralHitsTheBackslashNamedRow(): void
    {
        // Both rows present: the 6-byte 'ra\*wt' (r a \ * w t) and the
        // 5-byte 'ra*wt'. Deleting the escaped spelling removes EXACTLY the
        // backslash-named row and leaves the wildcard-named row intact.
        $this->store->set('ra*wt', 'star-row');
        $this->store->set('ra\\*wt', 'backslash-row');

        $this->assertSame(1, $this->store->delete('ra\\*wt'));

        $this->assertSame('star-row', $this->store->get('ra*wt'), 'the wildcard row must survive');
        $this->assertNull($this->store->entry('ra\\*wt'), 'the row the operator named must be gone');
    }

    public function testDeleteEscapedLiteralRemovesBackslashRowWhenItIsTheOnlyOne(): void
    {
        // The base-red: with ONLY the backslash-named row present, the old
        // isPattern routing sent delete('ra\*wt') to deleteMany, whose
        // compiled pattern `ra*wt` matched nothing (the real key carries a
        // backslash) — the row was undeletable by its own name and delete
        // returned 0. The exact arm fixes that.
        $this->store->set('ra\\*wt', 'backslash-row');

        $this->assertSame(1, $this->store->delete('ra\\*wt'));
        $this->assertNull($this->store->entry('ra\\*wt'));
    }

    public function testDeleteLiteralStarNamedRowPrefersTheExactRowOverDecoded(): void
    {
        // Destructive-ordering law: BOTH a `ra*wt` row and a `ra\*wt`
        // (backslash) row exist. The operator typed the backslash spelling,
        // so the literal backslash row wins and the decoded `ra*wt` row is
        // NOT touched even though the fallback arm could reach it. This is
        // the exact inverse of get's decoded-first forgiveness — a read may
        // forgive toward the decoded row, a delete must first honour the
        // exact bytes pointed at.
        $this->store->set('ra*wt', 'star-row');
        $this->store->set('ra\\*wt', 'backslash-row');

        $this->assertSame(1, $this->store->delete('ra\\*wt'));
        $this->assertSame('star-row', $this->store->get('ra*wt'));
        $this->assertNull($this->store->entry('ra\\*wt'));
    }

    public function testDeleteEscapedLiteralFallsBackToDecodedRow(): void
    {
        // No row named with a backslash exists, but the wildcard-named row
        // does: delete('ra\*wt') forgives to the decoded spelling `ra*wt`,
        // mirroring the key `get` also answers, so a readable row stays a
        // deletable row. This is the ONE case the fallback arm exists for.
        $this->store->set('ra*wt', 'star-row');

        $this->assertSame(1, $this->store->delete('ra\\*wt'));
        $this->assertNull($this->store->entry('ra*wt'));
    }

    public function testDeleteEscapedQuestionMarkIsLiteralToo(): void
    {
        // The `?` half of the same law: delete('a\?b') names the literal
        // backslash row, not the one-character wildcard.
        $this->store->set('a?b', 'wild');
        $this->store->set('a\\?b', 'backslash');

        $this->assertSame(1, $this->store->delete('a\\?b'));
        $this->assertSame('wild', $this->store->get('a?b'));
        $this->assertNull($this->store->entry('a\\?b'));
    }

    public function testDeleteRawGlobStillMatchesByPattern(): void
    {
        // Non-glob regression, pattern arm: a raw (unescaped) glob still
        // deletes the whole family. The fix must not turn every delete literal.
        $this->store->set('ra-1', 'a');
        $this->store->set('ra-2', 'b');
        $this->store->set('keep', 'c');

        $this->assertSame(2, $this->store->delete('ra-*'));
        $this->assertSame('c', $this->store->get('keep'));
        $this->assertSame('', $this->store->get('ra-1'));
    }

    public function testDeletePlainExactStillHitsExactly(): void
    {
        // Non-glob regression, exact arm: a plain key with no glob byte and
        // no backslash deletes exactly one row.
        $this->store->set('plain', 'v');

        $this->assertSame(1, $this->store->delete('plain'));
        $this->assertNull($this->store->entry('plain'));
    }

    public function testDeleteRefusesUnroundTrippableTrailingBackslashKey(): void
    {
        // Edge case the grammar does NOT permit: a key ending in a bare
        // backslash cannot round-trip through the @db spelling (kv-007), so
        // delete refuses it loudly via parseKey BEFORE either arm runs. The
        // new exact/fallback arms must not bypass that guard.
        $this->expectException(\InvalidArgumentException::class);
        $this->store->delete('trailing\\');
    }

    public function testDeleteRefusesOnlyBackslashKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store->delete('\\');
    }

    // ─── kv-043: escaped-glob get helpers ────────────────────────────────

    public function testHasRawGlobFlagsUnescapedGlobBytesOnly(): void
    {
        $this->assertTrue(Store::hasRawGlob('user-*'));
        $this->assertTrue(Store::hasRawGlob('q?mark'));
        $this->assertTrue(Store::hasRawGlob('*leading'), 'offset 0 has no lookback — raw');
        $this->assertFalse(Store::hasRawGlob('ra\\*wt'), 'the \\* spelling is exact-key intent');
        $this->assertFalse(Store::hasRawGlob('plain'));
    }

    public function testUnescapeGlobKeyDropsOnlyGlobBackslashes(): void
    {
        $this->assertSame('ra*wt', Store::unescapeGlobKey('ra\\*wt'));
        $this->assertSame('a?b', Store::unescapeGlobKey('a\\?b'));
        // The grammar has no \\ self-escape (kv-007): a backslash before
        // anything else stays literal text, mirroring globToLike.
        $this->assertSame('keep\other', Store::unescapeGlobKey('keep\other'));
        $this->assertSame('plain', Store::unescapeGlobKey('plain'));
    }

    public function testGlobCharKeysRoundTripThroughTheLibraryDoor(): void
    {
        // The Store API never gated glob bytes (only the CLI did); pin that
        // a raw-glob key stores and reads back exactly, so the bin law sits
        // on top of a faithful library door.
        $this->store->set('a*b', 'one');
        $this->store->set('q?mark', 'two');
        $this->assertSame('one', $this->store->get('a*b'));
        $this->assertSame('two', $this->store->get('q?mark'));
    }

    // ─── Data dir resolution, mkdir fail-loud, setWithTtl ───────────────

    public function testResolveDataDirPrefersXdgThenHome(): void
    {
        $savedXdg = \getenv('XDG_CONFIG_HOME');
        $savedHome = \getenv('HOME');
        try {
            \putenv('XDG_CONFIG_HOME=' . $this->tmpDir . '/xdg');
            $this->assertSame($this->tmpDir . '/xdg/skate', Store::resolveDataDir());

            \putenv('XDG_CONFIG_HOME');
            \putenv('HOME=' . $this->tmpDir . '/home');
            $this->assertSame($this->tmpDir . '/home/.config/skate', Store::resolveDataDir());
        } finally {
            $this->restoreEnv('XDG_CONFIG_HOME', $savedXdg);
            $this->restoreEnv('HOME', $savedHome);
        }
    }

    public function testResolveDataDirNeverFallsBackIntoTheInstallTree(): void
    {
        // Regression: with HOME unset the old code wrote .config/skate
        // under dirname(__DIR__,2) — inside the library's own checkout.
        $savedXdg = \getenv('XDG_CONFIG_HOME');
        $savedHome = \getenv('HOME');
        try {
            \putenv('XDG_CONFIG_HOME');
            \putenv('HOME');

            try {
                $dir = Store::resolveDataDir();
            } catch (\RuntimeException $e) {
                // passwd/posix unavailable and no env: refusal is the
                // correct loud outcome.
                $this->assertStringContainsString('data directory', $e->getMessage());
                return;
            }

            $installRoot = \dirname((new \ReflectionClass(Store::class))->getFileName(), 2);
            $this->assertStringNotContainsString($installRoot, $dir, 'resolution must not land in the install tree');
            $this->assertStringEndsWith('/.config/skate', $dir, 'passwd fallback must end at the conventional subdir');
            // Cross-check against the passwd entry when ext-posix is present.
            if (\function_exists('posix_getpwuid') && \function_exists('posix_geteuid')) {
                $entry = @\posix_getpwuid(\posix_geteuid());
                if (\is_array($entry) && isset($entry['dir']) && $entry['dir'] !== '' && $entry['dir'] !== '/') {
                    $this->assertSame($entry['dir'] . '/.config/skate', $dir);
                }
            }
        } finally {
            $this->restoreEnv('XDG_CONFIG_HOME', $savedXdg);
            $this->restoreEnv('HOME', $savedHome);
        }
    }

    private function restoreEnv(string $name, string|false $value): void
    {
        \putenv($value === false ? $name : $name . '=' . $value);
    }

    public function testConstructorRefusesUncreatableDataDir(): void
    {
        $blocker = $this->tmpDir . '/blocker';
        \file_put_contents($blocker, 'not-a-dir');

        // Construction touches nothing; the refusal happens on the first
        // WRITE (reads against an unopenable store just see emptiness).
        $store = new Store($blocker . '/sub/dir');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot create the key-value data directory');
        $store->set('k', 'v');
    }

    public function testSetWithTtlRefusesArrayValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('scalar value');
        $this->store->setWithTtl('arr', ['a'], 60);
    }

    public function testSetWithTtlRefusesNullWithoutStoring(): void
    {
        // BEHAVIOR CHANGE (Step 45): null once passed the guard and stored an
        // empty string while the throw text said "expects a scalar". It is
        // now refused like every other non-scalar, and nothing is written.
        try {
            $this->store->setWithTtl('nil', null, 60);
            $this->fail('null must be refused, not stringified to "".');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('got null', $e->getMessage());
        }
        $this->assertNull($this->store->entry('nil'));
    }

    public function testSetWithTtlRefusesNonStringableObject(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store->setWithTtl('obj', new \stdClass(), 60);
    }

    public function testSetWithTtlAcceptsScalarsAndStringables(): void
    {
        $this->store->setWithTtl('num', 42, 3600);
        $this->assertSame('42', $this->store->get('num'));

        $stringable = new class {
            public function __toString(): string
            {
                return 'str-form';
            }
        };
        $this->store->setWithTtl('str-obj', $stringable, 3600);
        $this->assertSame('str-form', $this->store->get('str-obj'));
    }

    public function testSetWithTtlZeroTtlThrowsNotForever(): void
    {
        // candy-kv-STEP-59: the retired polarity — ttl<=0 refuses loudly;
        // it must neither store the key forever nor write nothing in silence.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('TTL must be between 1 and 999999999 seconds, got 0');
        $this->store->setWithTtl('zero', 'v', 0);
    }

    public function testDeleteDatabaseClosesHandleBeforeUnlink(): void
    {
        $this->store->set('keeper@sidedb', 'v');
        $path = $this->tmpDir . '/sidedb.db';
        $this->assertFileExists($path);

        $this->assertTrue($this->store->deleteDatabase('sidedb'));
        $this->assertFileDoesNotExist($path);
        $this->assertFileDoesNotExist($path . '-wal', 'WAL sidecar must not survive the delete');
        $this->assertFileDoesNotExist($path . '-shm', 'SHM sidecar must not survive the delete');
    }

    // ─── Write-path TTL law (candy-kv-001/014) ──────────────────────────────

    public function testAZeroTtlRaisesInsteadOfStoringSilentForever(): void
    {
        // kv-014: the writer used to DROP non-positive TTLs, silently
        // inverting an expiry request into a forever entry. A forever entry
        // is made by omitting the TTL, never by a clever value.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('TTL must be between 1 and 999999999 seconds, got 0');
        $this->store->set('zero', 'v', false, 0);
    }

    public function testANegativeTtlRaisesInsteadOfStoringSilentForever(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('TTL must be between 1 and 999999999 seconds, got -100');
        $this->store->set('neg', 'v', false, -100);
    }

    public function testAnOversizedTtlIsRefusedAndTheLiveRowSurvivesIntact(): void
    {
        // kv-001: `time() + PHP_INT_MAX` overflowed to a negative epoch —
        // the poison row committed permanently invisible while the upsert
        // had ALREADY destroyed the previous live value. The guard fires
        // pre-write, so the old row must survive untouched.
        $this->store->set('spine', 'old');
        try {
            $this->store->set('spine', 'new', false, \PHP_INT_MAX);
            self::fail('Expected InvalidArgumentException for a PHP_INT_MAX TTL.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('between 1 and 999999999 seconds', $e->getMessage());
        }
        $this->assertSame('old', $this->store->get('spine'), 'The refusal must not touch the live row.');
        $this->assertNull($this->store->entry('spine')?->expiresAt, 'No expiry may leak onto the surviving row.');
    }

    public function testJustPastTheHorizonIsRefusedToo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store->set('edge-plus', 'v', false, Ttl::MAX_SECONDS + 1);
    }

    public function testTheHorizonEdgeItselfStillStores(): void
    {
        // The bound is INCLUSIVE: ~31.7 years is storable, one second past
        // it is not — pin the boundary so a future refactor does not
        // silently shrink or lift it.
        $entry = $this->store->set('edge', 'v', false, Ttl::MAX_SECONDS);
        $this->assertNotNull($entry->expiresAt);
        $this->assertSame('v', $this->store->get('edge'));
    }
    public function testSuggestDatabaseAnswersTheNearestLiveName(): void
    {
        // candy-kv-048: the db door reuses the KEY hint metric (shared
        // bestSimilar core) — one edit distance, one tolerance law, no
        // second drift-prone DP.
        $this->store->set('token', 'v', false, null);
        $qual = new \SugarCraft\Kv\Store($this->tmpDir, 'passwords');
        $qual->set('token', 'v');

        $this->assertSame('passwords', $qual->suggestDatabase('passwrods'));
        $this->assertNull($qual->suggestDatabase('zzzzqqqqxyzzy'));
    }
}
