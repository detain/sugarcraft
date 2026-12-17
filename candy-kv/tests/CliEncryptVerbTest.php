<?php

declare(strict_types=1);

namespace SugarCraft\Kv\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Kv\Store;
use SugarCraft\Kv\Support\ValueCipher;
use SugarCraft\Kv\Tests\Support\SpawnBounded;

/**
 * CLI surface of the loud opt-in migration verb (`encrypt`) and the
 * CANDY_KV_ENCRYPTION environment spelling (KV-CIPHER, P4-8 residual).
 *
 * The happy-path --yes rewrite is pinned in-process by
 * SupportValueCipherStoreWiringTest (Store::encryptDatabase); the spawned
 * CLI cannot be armed with a fake secret — SecretStore's test seam lives
 * in the parent process — so these pins cover the refusal surfaces, the
 * one-time availability announce, the ignore-and-report env law, and the
 * cipher-gated envelope read law (candy-kv-009: an unconfigured CLI echoes
 * the stored envelope bytes instead of refusing), all against a D-Bus
 * address that cannot resolve.
 */
final class CliEncryptVerbTest extends TestCase
{
    use SpawnBounded;

    private string $tmpDir;
    private string $xdg;

    protected function setUp(): void
    {
        if (!\extension_loaded('sqlite3')) {
            $this->markTestSkipped('ext-sqlite3 is required for the CLI verb pins.');
        }

        $this->tmpDir = \sys_get_temp_dir() . '/candy-kv-cli-encrypt-' . \uniqid('', true);
        \mkdir($this->tmpDir, 0o700, true);
        $this->xdg = $this->tmpDir . '/xdg';
        \mkdir($this->xdg, 0o700, true);
    }

    protected function tearDown(): void
    {
        self::wipeEncryptProbeTree($this->tmpDir);
    }

    private static function wipeEncryptProbeTree(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? \rmdir($item->getPathname()) : \unlink($item->getPathname());
        }
        \rmdir($dir);
    }

    public function testEncryptRefusesLoudlyWhenTheOsKeyStoreHasNoSecret(): void
    {
        $result = self::spawnKv(['encrypt'], $this->xdg, null, $this->forcedMissEnv());

        self::assertSame(1, $result['exit'], 'a store with no resolvable secret must not pretend to seal: ' . $result['stderr']);
        self::assertStringContainsString('No candy-kv encryption secret is available', $result['stderr']);
    }

    public function testEncryptParseRefusalsFoldIntoTheUsageExit(): void
    {
        $cases = [
            [['encrypt', '--db', 'notes', '--all'], 'not both.'],
            [['encrypt', '--dry-run', '--yes'], 'not both.'],
            [['encrypt', '--nope'], 'Unknown option'],
            [['encrypt', 'bare-key'], 'must name a database (key@db)'],
        ];

        foreach ($cases as [$args, $needle]) {
            // Parse refusals fire BEFORE the key gate, so the D-Bus override
            // never matters here; forcing the miss keeps the cases honest.
            $result = self::spawnKv($args, $this->xdg, null, $this->forcedMissEnv());
            self::assertSame(2, $result['exit'], \implode(' ', $args) . ' must fold into exit 2: ' . $result['stderr']);
            self::assertStringContainsString($needle, $result['stderr'], \implode(' ', $args));
        }
    }

    public function testUnavailableEncryptionAnnouncesExactlyOnceAndKeepsPlaintext(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('These pins exercise the seal attempt path, which needs ext-openssl present.');
        }

        $document = $this->tmpDir . '/seed.json';
        \file_put_contents($document, json_encode(['a1' => 'one', 'a2' => 'two'], JSON_THROW_ON_ERROR));

        $import = self::spawnKv(['import', 'json', $document], $this->xdg, null, $this->forcedMissEnv() + ['CANDY_KV_ENCRYPTION' => 'auto']);

        self::assertSame(0, $import['exit'], $import['stderr']);
        self::assertStringContainsString('Imported 2 entries.', $import['stdout']);
        self::assertSame(
            1,
            \substr_count($import['stderr'], 'encrypting values is unavailable'),
            'the seal-unavailable alarm must ring exactly once per process, not once per row: ' . $import['stderr'],
        );
        self::assertStringContainsString('continuing in plaintext.', $import['stderr']);

        // Fail-SOFT means the rows are readable as plain text afterwards.
        $get = self::spawnKv(['get', 'a1'], $this->xdg);
        self::assertSame(0, $get['exit'], $get['stderr']);
        self::assertSame('one', $get['stdout']);
    }

    public function testEnvSpellingThatIsNotAutoIsReportedOnceAndIgnored(): void
    {
        $plain = new Store($this->xdg . '/skate');
        $plain->set('k', 'v');

        $result = self::spawnKv(['get', 'k'], $this->xdg, null, ['CANDY_KV_ENCRYPTION' => 'purple']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('v', $result['stdout']);
        self::assertSame(1, \substr_count($result['stderr'], 'ignoring CANDY_KV_ENCRYPTION="purple"'));
        self::assertStringContainsString('expected "auto"', $result['stderr']);
    }

    public function testSealedRowsReadBackAsRawEnvelopeThroughAnUnconfiguredCli(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('Sealing the seed row needs real AES-256-GCM.');
        }

        $sealed = new Store($this->xdg . '/skate', 'default', 'auto', null, static fn (string $entry): ?string => 's3cret');
        $sealed->set('alpha', 'top-secret');
        unset($sealed);

        // The envelope bytes come off the file directly: reading through a
        // ciphered Store would hand back the plaintext instead.
        $db = new \SQLite3($this->xdg . '/skate/default.db');
        $stmt = $db->prepare('SELECT value FROM entries WHERE key = :key');
        $stmt->bindValue(':key', 'alpha', \SQLITE3_TEXT);
        $raw = $stmt->execute()->fetchArray(\SQLITE3_NUM);
        $stmt->close();
        $db->close();
        self::assertIsArray($raw);
        $envelope = (string) $raw[0];
        self::assertTrue(ValueCipher::isEnvelope($envelope), 'the ciphered store sealed the row at rest');

        // candy-kv-009 flip-in-step: the CLI without a configured cipher
        // never asks the envelope question — it hands back the stored
        // bytes. The old hard refusal bricked every read of a store whose
        // shape happened to match (or was poisoned to match); the echoed
        // envelope is ciphertext, so this leaks no plaintext.
        $result = self::spawnKv(['get', 'alpha'], $this->xdg);

        self::assertSame(0, $result['exit'], 'a cipherless read is a plaintext read, not a failure: ' . $result['stderr']);
        self::assertSame($envelope, $result['stdout']);
        self::assertStringNotContainsString('top-secret', $result['stdout'] . $result['stderr']);
    }

    public function testEncryptUnknownDatabaseMissSpeaksTheLocale(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('The encrypt db-miss door sits behind the openssl gate.');
        }

        // Seed a real database so the miss render has a nearest name to
        // suggest, and arm the key gate with a PATH-shimmed secret-tool:
        // the shim shadows the system binary for this child only, so the
        // lookup is deterministic without touching any real keyring.
        $plain = new Store($this->xdg . '/skate');
        $plain->set('k', 'v');
        $shim = $this->tmpDir . '/bin';
        \mkdir($shim, 0o700, true);
        \file_put_contents($shim . '/secret-tool', "#!/bin/sh\nprintf 's3cret-shim\\n'\n");
        \chmod($shim . '/secret-tool', 0o700);

        // candy-kv-006: the encrypt db-miss door used to fwrite hand-rolled
        // English inside the surface the README Language section sells as
        // translated (the prune twin is pinned in CliContractTest).
        // Mutation: restoring the raw fwrite reddens this arm — no
        // language-blind encrypt pin can see it.
        $result = self::spawnKv(['encrypt', '--db', 'defeult'], $this->xdg, null, [
            'LC_ALL' => 'cs',
            'LANG' => 'cs',
            'PATH' => $shim . ':' . ((string) \getenv('PATH')),
        ]);

        self::assertSame(1, $result['exit'], $result['stderr']);
        self::assertStringContainsString('Databáze nenalezena: defeult', $result['stderr']);
        self::assertStringContainsString("Mysleli jste databázi 'default'?", $result['stderr']);
        self::assertStringNotContainsString('does not exist', $result['stderr'], 'no untranslated English may leak into the translated surface');
    }

    /**
     * Environment in which SecretStore cannot reach any backend: an
     * unparseable session-bus address plus an owned HOME, so a real
     * developer keyring can never leak into these pins.
     *
     * @return array<string, string>
     */
    private function forcedMissEnv(): array
    {
        return [
            'DBUS_SESSION_BUS_ADDRESS' => '/no/such/bus',
            'DISPLAY' => '',
            'HOME' => $this->tmpDir,
            'LANG' => 'C',
            'LANGUAGE' => '',
            'LC_ALL' => 'C',
        ];
    }
}
