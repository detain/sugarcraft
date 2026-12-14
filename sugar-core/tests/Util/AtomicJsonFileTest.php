<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Util;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Tests\Support\HostFs;
use SugarCraft\Core\Util\AtomicJsonFile;

final class AtomicJsonFileTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . \DIRECTORY_SEPARATOR
            . 'sugar-core-atomicjson-' . bin2hex(random_bytes(8));
        if (mkdir($this->tmpDir, 0700, true) === false && is_dir($this->tmpDir) === false) {
            $this->fail("Could not create temp dir: {$this->tmpDir}");
        }
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->tmpDir);
    }

    private function rmrf(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->rmrf($path . \DIRECTORY_SEPARATOR . $entry);
        }
        @rmdir($path);
    }

    public function testWriteThenReadRoundTrip(): void
    {
        $path = $this->tmpDir . '/state.json';
        $store = AtomicJsonFile::new($path);

        $data = ['scores' => [10, 20, 30], 'name' => 'ada', 'nested' => ['on' => true]];
        $store->write($data);

        $this->assertSame($data, $store->read());
    }

    public function testReadMissingFileReturnsEmptyArray(): void
    {
        $store = AtomicJsonFile::new($this->tmpDir . '/does-not-exist.json');

        $this->assertSame([], $store->read());
    }

    public function testWriteCreatesMissingParentDirectory(): void
    {
        $path = $this->tmpDir . '/nested/deeper/state.json';
        $store = AtomicJsonFile::new($path);

        $this->assertDirectoryDoesNotExist(\dirname($path));

        $store->write(['ok' => true]);

        $this->assertDirectoryExists(\dirname($path));
        $this->assertSame(['ok' => true], $store->read());
    }

    public function testWriteLeavesNoTempFilesBehind(): void
    {
        $path = $this->tmpDir . '/state.json';
        $store = AtomicJsonFile::new($path);

        $store->write(['a' => 1]);

        $entries = array_values(array_diff(scandir($this->tmpDir) ?: [], ['.', '..']));

        // After a successful atomic write the directory must contain the
        // target plus the permanent lock sidecar — and nothing else. Temp
        // inodes (`.state.json.tmp.*`) must never survive; the sidecar
        // (`.state.json.lock`) deliberately does, because deleting a lock
        // races waiters blocked on the inode being unlinked.
        $this->assertSame(['.state.json.lock', 'state.json'], $entries);
    }

    public function testReadNonArrayTopLevelThrows(): void
    {
        $path = $this->tmpDir . '/scalar.json';
        file_put_contents($path, '42');
        $store = AtomicJsonFile::new($path);

        $this->expectException(\RuntimeException::class);

        $store->read();
    }

    public function testReadMalformedJsonThrows(): void
    {
        $path = $this->tmpDir . '/broken.json';
        file_put_contents($path, '{not: valid');
        $store = AtomicJsonFile::new($path);

        $this->expectException(\JsonException::class);

        $store->read();
    }

    public function testOverwriteReplacesContents(): void
    {
        $path = $this->tmpDir . '/state.json';
        $store = AtomicJsonFile::new($path);

        $store->write(['version' => 1, 'stale' => 'old']);
        $store->write(['version' => 2]);

        // The second write must fully replace, not merge, the first.
        $this->assertSame(['version' => 2], $store->read());
    }

    public function testWriteUsesPrettyPrintAndUnescapedSlashes(): void
    {
        $path = $this->tmpDir . '/state.json';
        $store = AtomicJsonFile::new($path);

        $store->write(['url' => 'https://example.com/a/b']);
        $raw = (string) file_get_contents($path);

        // Human-diffable: pretty-printed (newlines) and slashes not escaped.
        $this->assertStringContainsString("\n", $raw);
        $this->assertStringContainsString('https://example.com/a/b', $raw);
        $this->assertStringNotContainsString('\\/', $raw);
    }

    public function testPathAccessor(): void
    {
        $path = $this->tmpDir . '/state.json';
        $this->assertSame($path, AtomicJsonFile::new($path)->path());
    }

    public function testExistsAccessor(): void
    {
        $path = $this->tmpDir . '/state.json';
        $store = AtomicJsonFile::new($path);

        $this->assertFalse($store->exists());

        $store->write(['x' => 1]);

        $this->assertTrue($store->exists());
    }

    public function testBaseDirConfinementAllowsPathInside(): void
    {
        $path = $this->tmpDir . '/inside.json';
        $store = AtomicJsonFile::new($path, $this->tmpDir);

        $store->write(['ok' => true]);

        $this->assertSame(['ok' => true], $store->read());
    }

    public function testBaseDirConfinementAllowsNestedExistingSubdir(): void
    {
        $sub = $this->tmpDir . '/sub';
        mkdir($sub, 0700, true);

        $store = AtomicJsonFile::new($sub . '/state.json', $this->tmpDir);
        $store->write(['ok' => true]);

        $this->assertSame(['ok' => true], $store->read());
    }

    public function testBaseDirConfinementRejectsDotDotEscape(): void
    {
        $base = $this->tmpDir . '/base';
        mkdir($base, 0700, true);

        $this->expectException(\RuntimeException::class);

        // base/../secret.json resolves to $this->tmpDir/secret.json — outside base.
        AtomicJsonFile::new($base . '/../secret.json', $base);
    }

    public function testBaseDirConfinementRejectsSymlinkedTargetEscape(): void
    {
        if (!\function_exists('symlink')) {
            $this->markTestSkipped('symlink() unavailable on this platform');
        }

        $base = $this->tmpDir . '/base';
        $outside = $this->tmpDir . '/outside';
        mkdir($base, 0700, true);
        mkdir($outside, 0700, true);

        $secret = $outside . '/secret.json';
        file_put_contents($secret, '{"leak": true}');

        $link = $base . '/link.json';
        if (!@symlink($secret, $link)) {
            $this->markTestSkipped('symlink() not permitted on this platform');
        }

        $this->expectException(\RuntimeException::class);

        // Parent (base) is confined, but the final component is a symlink
        // pointing outside the base — must be rejected.
        AtomicJsonFile::new($link, $base);
    }

    public function testBaseDirConfinementAllowsSymlinkedTargetInside(): void
    {
        if (!\function_exists('symlink')) {
            $this->markTestSkipped('symlink() unavailable on this platform');
        }

        $base = $this->tmpDir . '/base';
        mkdir($base, 0700, true);

        $realTarget = $base . '/real.json';
        file_put_contents($realTarget, '{"ok": true}');

        $link = $base . '/link.json';
        if (!@symlink($realTarget, $link)) {
            $this->markTestSkipped('symlink() not permitted on this platform');
        }

        // A symlink whose target stays inside the base is accepted.
        $store = AtomicJsonFile::new($link, $base);
        $this->assertSame(['ok' => true], $store->read());
    }

    public function testBaseDirConfinementRejectsMissingBaseDir(): void
    {
        $this->expectException(\RuntimeException::class);

        AtomicJsonFile::new($this->tmpDir . '/x.json', $this->tmpDir . '/no-such-base');
    }

    // ---- withPermissions ---------------------------------------------------

    public function testWithPermissionsPublishesRequestedModeRegardlessOfUmask(): void
    {
        HostFs::requireModeBits();
        $path = $this->tmpDir . '/token.json';

        $previous = umask(0000);
        try {
            AtomicJsonFile::new($path)->withPermissions(0600)->write(['token' => 'secret']);
        } finally {
            umask($previous);
        }

        // Under a permissive umask fopen('wb') would birth 0666; the explicit
        // mode wins because the temp inode is chmod'ed before it is published.
        $this->assertSame(0600, fileperms($path) & 0777);
    }

    public function testDefaultPermissionsLeaveTheUmaskInCharge(): void
    {
        HostFs::requireModeBits();
        // Byte-for-byte the pre-existing contract for every consumer that never
        // calls withPermissions(): the published bits are whatever the umask
        // allows, nothing more, nothing less.
        $permissive = $this->tmpDir . '/permissive.json';
        $private = $this->tmpDir . '/private.json';

        $previous = umask(0000);
        try {
            AtomicJsonFile::new($permissive)->write(['x' => 1]);
            $this->assertSame(0666, fileperms($permissive) & 0777);
        } finally {
            umask($previous);
        }

        $previous = umask(0077);
        try {
            AtomicJsonFile::new($private)->write(['x' => 1]);
            $this->assertSame(0600, fileperms($private) & 0777);
        } finally {
            umask($previous);
        }
    }

    public function testWithPermissionsTightensAPreviouslyLooseTarget(): void
    {
        HostFs::requireModeBits();
        $path = $this->tmpDir . '/loose.json';
        file_put_contents($path, '{"stale":true}');
        chmod($path, 0666);
        $this->assertSame(0666, fileperms($path) & 0777);

        AtomicJsonFile::new($path)->withPermissions(0600)->write(['token' => 'x']);

        // rename() publishes the TEMP's inode, so the old 0666 inode is unlinked
        // outright — tightening needs no chmod-after-publish (which would leave a
        // readable window on the bytes we are trying to protect).
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->assertSame(['token' => 'x'], AtomicJsonFile::new($path)->read());
    }

    public function testWithPermissionsDerivesATraversableDirectoryMode(): void
    {
        HostFs::requireModeBits();
        $dir = $this->tmpDir . '/shared';

        // A hostile-to-group umask is the discriminating shape: mkdir()'s mode is
        // umask-filtered, so 0750 only survives here because write() re-asserts
        // the derived directory mode on the directory it just created.
        $previous = umask(0077);
        try {
            AtomicJsonFile::new($dir . '/state.json')->withPermissions(0640)->write(['x' => 1]);
        } finally {
            umask($previous);
        }

        $this->assertSame(0750, fileperms($dir) & 0777);
        $this->assertSame(0640, fileperms($dir . '/state.json') & 0777);
    }

    public function testDefaultDirectoryModeStaysPrivateWhenNoModeIsRequested(): void
    {
        HostFs::requireModeBits();
        $dir = $this->tmpDir . '/private-default';

        $previous = umask(0000);
        try {
            AtomicJsonFile::new($dir . '/state.json')->write(['x' => 1]);
        } finally {
            umask($previous);
        }

        // 0700 even under a null umask — the class's own legacy floor, unchanged.
        $this->assertSame(0700, fileperms($dir) & 0777);
    }

    public function testWithPermissionsNeverRePermissionsAnExistingDirectory(): void
    {
        HostFs::requireModeBits();
        $dir = $this->tmpDir . '/owned';
        mkdir($dir, 0700, true);

        AtomicJsonFile::new($dir . '/state.json')->withPermissions(0644)->write(['x' => 1]);

        $this->assertSame(0700, fileperms($dir) & 0777);
        $this->assertSame(0644, fileperms($dir . '/state.json') & 0777);
    }

    public function testWithPermissionsIsImmutableAndKeepsTheConfinedPath(): void
    {
        $base = $this->tmpDir . '/base';
        mkdir($base, 0700, true);

        $store = AtomicJsonFile::new($base . '/../base/state.json', $base);
        $private = $store->withPermissions(0600);

        $this->assertNotSame($store, $private);
        $this->assertNull($store->permissions());
        $this->assertSame(0600, $private->permissions());
        // Confinement resolved at new() survives the derive.
        $this->assertSame($store->path(), $private->path());
        // Compared through the SAME normalization confine() applies: it
        // re-anchors onto realpath()'d parent, and on macOS
        // sys_get_temp_dir() spells the base through the /var symlink
        // (/var/folders/...) while realpath collapses it to
        // /private/var/folders/.... realpath() is the identity on Linux, so
        // this pins the identical string equality there; the pin that the
        // `..` detour collapses onto base/state.json stays exact — an
        // uncollapsed or differently-anchored path() reddens it on any host.
        $realBase = realpath($base);
        $this->assertIsString($realBase, 'realpath() could not resolve ' . $base);
        $this->assertSame($realBase . HostFs::native('/state.json'), $private->path());
    }

    public function testWithPermissionsRejectsValuesThatAreNotPermissionBits(): void
    {
        $store = AtomicJsonFile::new($this->tmpDir . '/state.json');

        foreach ([01000, 01777, 04000, -1, 512] as $nonsense) {
            try {
                $store->withPermissions($nonsense);
                $this->fail('mode ' . \decoct($nonsense) . ' must be rejected');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('permission bits', $e->getMessage());
            }
        }

        // The ceiling itself is fine — a caller asking for 0777 gets 0777.
        $this->assertSame(0777, $store->withPermissions(0777)->permissions());
    }

    /**
     * The atomicity law behind {@see AtomicJsonFile::withPermissions()}: the mode
     * is settled on the temp inode and never bolted on after the publish.
     *
     * Every mode assertion above pins the RESULT; none can see the ORDER, and a
     * refactor that moved the chmod after rename() would keep all of them green
     * while re-opening exactly the world-readable window the method exists to
     * close. So the order is pinned structurally, fail-closed.
     */
    public function testPermissionsAreSettledBeforeThePublishRenameAndNeverAfter(): void
    {
        $src = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Util/AtomicJsonFile.php');

        $write = self::methodBody($src, 'private function publish');
        $settler = self::methodBody($src, 'private function applyPermissions');

        $rename = strpos($write, 'rename($tmp, $this->path)');
        $settle = strpos($write, '$this->applyPermissions($tmp)');
        $payload = strpos($write, 'fwrite($handle, $payload)');

        $this->assertIsInt($rename, 'publish() no longer publishes with rename($tmp, $this->path)');
        $this->assertIsInt($settle, 'publish() no longer settles permissions via applyPermissions($tmp)');
        $this->assertIsInt($payload);

        $this->assertLessThan($rename, $settle, 'permissions must be settled BEFORE the publish rename');
        $this->assertLessThan($payload, $settle, 'no payload byte may land before the mode is set');

        $this->assertStringContainsString('chmod($tmp, $this->fileMode)', $settler);
        // The banned shape: re-permissioning the PUBLISHED path (a chmod after
        // rename means the file was readable as someone else's for a moment).
        $this->assertStringNotContainsString('chmod($this->path', $src);
    }

    /**
     * crush_libs.md sugar-core C2 (durability half): the rename is a mutation
     * of the DIRECTORY entry, so durability needs two syncs in two orders —
     * the payload fsynced BEFORE the publish (else the name can land ahead of
     * its bytes) and the directory fsynced AFTER it (else the committed rename
     * itself can roll back under power loss). Neither order is observable in
     * any functional test short of pulling the plug, so the placement is
     * pinned structurally, like the permissions order above — and both syncs
     * must stay fail-SOFT (a platform that refuses dir fsync keeps its write).
     */
    public function testThePublishIsFlushedOnBothSidesInOrder(): void
    {
        $src = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Util/AtomicJsonFile.php');

        $write = self::methodBody($src, 'private function publish');
        $rename = strpos($write, 'rename($tmp, $this->path)');
        $payloadSync = strpos($write, 'fsync($handle)');
        $dirSync = strpos($write, '$this->syncDirectory($dir)');

        $this->assertIsInt($rename);
        $this->assertIsInt($payloadSync, 'publish() no longer fsyncs the payload temp before publishing');
        $this->assertIsInt($dirSync, 'publish() no longer fsyncs the directory after the publish rename');

        $this->assertLessThan($rename, $payloadSync, 'payload bytes must reach storage before the rename publishes them');
        $this->assertLessThan($dirSync, $rename, 'the directory sync must follow the rename whose entry it flushes');

        $syncer = self::methodBody($src, 'private function syncDirectory');
        $this->assertStringContainsString('@fopen($dir', $syncer, 'opening a directory must stay fail-soft');
        $this->assertStringContainsString('@fsync(', $syncer, 'the directory fsync itself must stay fail-soft');
    }

    /**
     * Slice one method's source out of a file by its signature line, up to the
     * first brace at method indentation (PSR-12 puts every nested block deeper).
     */
    private static function methodBody(string $src, string $signature): string
    {
        $start = strpos($src, $signature);
        if ($start === false) {
            self::fail("AtomicJsonFile no longer declares {$signature}() — update this pin, do not delete it.");
        }

        $end = strpos($src, "\n    }\n", $start);
        if ($end === false) {
            self::fail("Could not find the end of {$signature}().");
        }

        return substr($src, $start, $end - $start);
    }

    public function testMutateSeesCurrentStateAndPublishesResult(): void
    {
        $dir = sys_get_temp_dir() . '/ajf-mutate-' . bin2hex(random_bytes(4));
        $store = AtomicJsonFile::new($dir . '/s.json');
        try {
            $first = $store->mutate(static fn (array $c): array => $c + ['n' => 1]);
            self::assertSame(['n' => 1], $first);
            $second = $store->mutate(static fn (array $c): array => ['n' => $c['n'] + 1]);
            self::assertSame(['n' => 2], $second);
            self::assertSame(['n' => 2], $store->read());
        } finally {
            self::rm($dir);
        }
    }

    public function testMutateReturningNullLeavesFileUntouched(): void
    {
        $dir = sys_get_temp_dir() . '/ajf-mutate-' . bin2hex(random_bytes(4));
        $store = AtomicJsonFile::new($dir . '/s.json');
        try {
            self::assertNull($store->mutate(static fn (array $c): ?array => null));
            self::assertFalse($store->exists());
            $store->write(['a' => 1]);
            self::assertNull($store->mutate(static fn (array $c): ?array => null));
            self::assertSame(['a' => 1], $store->read());
        } finally {
            self::rm($dir);
        }
    }

    public function testMutateThrowsOnCorruptFileWithoutNormaliser(): void
    {
        $dir = sys_get_temp_dir() . '/ajf-mutate-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/s.json', '{not json');
        try {
            $this->expectException(\JsonException::class);
            AtomicJsonFile::new($dir . '/s.json')->mutate(static fn (array $c): array => $c);
        } finally {
            self::rm($dir);
        }
    }

    public function testMutateNormaliserCoercesGarbage(): void
    {
        $dir = sys_get_temp_dir() . '/ajf-mutate-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/s.json', '{not json');
        try {
            $seen = null;
            $out = AtomicJsonFile::new($dir . '/s.json')->mutate(
                static fn (array $c): array => ['ok' => true],
                static function (mixed $raw) use (&$seen): array {
                    $seen = $raw;
                    return is_array($raw) ? $raw : [];
                },
            );
            self::assertNull($seen);
            self::assertSame(['ok' => true], $out);
        } finally {
            self::rm($dir);
        }
    }

    public function testMutateHoldsTheLockAcrossReadAndWrite(): void
    {
        $dir = sys_get_temp_dir() . '/ajf-mutate-' . bin2hex(random_bytes(4));
        $store = AtomicJsonFile::new($dir . '/s.json');
        try {
            $store->write(['n' => 0]);
            $contended = null;
            $store->mutate(function (array $c) use ($dir, &$contended): array {
                $h = fopen($dir . '/.s.json.lock', 'cb');
                $contended = !flock($h, LOCK_EX | LOCK_NB);
                fclose($h);
                return $c;
            });
            self::assertTrue($contended, 'a second descriptor must not get the lock inside the closure');
            // and the lock is gone afterwards
            $h = fopen($dir . '/.s.json.lock', 'cb');
            self::assertTrue(flock($h, LOCK_EX | LOCK_NB));
            fclose($h);
        } finally {
            self::rm($dir);
        }
    }

    public function testMutateReleasesLockWhenClosureThrows(): void
    {
        $dir = sys_get_temp_dir() . '/ajf-mutate-' . bin2hex(random_bytes(4));
        $store = AtomicJsonFile::new($dir . '/s.json');
        try {
            try {
                $store->mutate(static function (array $c): array {
                    throw new \LogicException('boom');
                });
                self::fail('expected throw');
            } catch (\LogicException) {
            }
            $h = fopen($dir . '/.s.json.lock', 'cb');
            self::assertTrue(flock($h, LOCK_EX | LOCK_NB));
            fclose($h);
        } finally {
            self::rm($dir);
        }
    }

    public function testMutateHonoursPermissions(): void
    {
        HostFs::requireModeBits();
        $dir = sys_get_temp_dir() . '/ajf-mutate-' . bin2hex(random_bytes(4));
        $store = AtomicJsonFile::new($dir . '/s.json')->withPermissions(0600);
        try {
            $store->mutate(static fn (array $c): array => ['k' => 'v']);
            self::assertSame(0600, fileperms($dir . '/s.json') & 0777);
        } finally {
            self::rm($dir);
        }
    }

    /**
     * sc-38: a CO-OPERATING writer that never exits its critical section
     * must cost the next writer a bounded wait and a named error — not a
     * freeze of the whole program. (A crashed holder is not this case: the
     * kernel releases its flock when the fd dies, and the poll loop sails
     * straight through. The deadline exists for the live-but-stuck peer.)
     *
     * The hostile is a real PHP child holding LOCK_EX on the sidecar for
     * 9s; the writer's 5s deadline must fire inside its own window and
     * leave the published file byte-untouched.
     */
    public function testWriteLockDeadlineRejectsAWedgedCoOperator(): void
    {
        $path = $this->tmpDir . '/wedged.json';
        $store = AtomicJsonFile::new($path);
        $store->write(['before' => 1]);

        $lockPath = \dirname($path) . '/.' . \basename($path) . '.lock';
        $holder = \proc_open(
            [\PHP_BINARY, '-r', '$h = fopen($argv[1], "cb"); flock($h, LOCK_EX); usleep(9000000);', $lockPath],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($holder);

        try {
            // Handshake on STATE, not elapsed time: poll until the sidecar
            // is genuinely contended (the holder is inside its section).
            $handshake = \microtime(true) + 5.0;
            $contended = false;
            while (\microtime(true) < $handshake) {
                $probe = @fopen($lockPath, 'cb');
                if ($probe === false) {
                    \usleep(20000);
                    continue;
                }
                $wouldBlock = false;
                if (!@flock($probe, \LOCK_EX | \LOCK_NB, $wouldBlock)) {
                    \fclose($probe);
                    $contended = (bool) $wouldBlock; // flock's by-ref flag is int 1, not bool true
                    break;
                }
                \flock($probe, \LOCK_UN);
                \fclose($probe);
                \usleep(20000);
            }
            $this->assertTrue($contended, 'the wedged co-operator never took the sidecar lock');

            $start = \microtime(true);
            $thrown = null;
            try {
                $store->write(['after' => 2]);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $elapsed = \microtime(true) - $start;

            $this->assertNotNull($thrown, 'a wedged co-operator must not freeze the writer forever');
            $this->assertStringContainsString('timed out', $thrown->getMessage());
            $this->assertGreaterThanOrEqual(4.9, $elapsed);
            $this->assertLessThan(7.5, $elapsed);
            $this->assertSame(['before' => 1], $store->read(), 'the refused write must never publish');
        } finally {
            \proc_terminate($holder);
            foreach ($pipes as $pipe) {
                if (\is_resource($pipe)) {
                    \fclose($pipe);
                }
            }
            \proc_close($holder);
        }
    }

    private static function rm(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }
}
