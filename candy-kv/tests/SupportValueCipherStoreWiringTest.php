<?php

declare(strict_types=1);

namespace SugarCraft\Kv\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Kv\Store;
use SugarCraft\Kv\Support\ValueCipher;

/**
 * KV-CIPHER: pins the Store/Database wiring of the at-rest envelope codec.
 *
 * The codec itself (SupportValueCipherTest) owns the math; this file owns
 * the THREADING law: mode defaulting, fail-soft writes, the cipher-gated
 * envelope detection law at every reader (candy-kv-009), the
 * row-transplant flag check, and the idempotent in-place migration. Reads that inspect bytes-on-disk open a
 * raw \SQLite3 handle on purpose — going through Store would re-enter the
 * very code under test.
 */
final class SupportValueCipherStoreWiringTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!\extension_loaded('sqlite3')) {
            $this->markTestSkipped('sqlite3 extension is required for candy-kv stores.');
        }

        $this->dir = \sys_get_temp_dir() . '/candy-kv-cipher-wiring-' . \uniqid('', true);
        \mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        self::purgeWiringTree($this->dir);
    }

    public function testDefaultModeStoresValuesByteIdenticallyAsBefore(): void
    {
        $store = new Store($this->dir);
        self::assertSame('off', $store->encryptionMode());

        $store->set('plain', 'hello');

        self::assertSame('hello', $store->get('plain'));
        self::assertSame('hello', $this->forensicValue('default', 'plain'));
    }

    public function testUnknownEncryptionModeIsRefusedByName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('encryption');

        new Store($this->dir, 'default', 'sometimes');
    }

    public function testAutoModeSealsAtRestAndReadsTransparently(): void
    {
        $this->requireRealCrypto();
        $store = $this->encryptedStore();

        $store->set('greeting', 'hello world');
        $secretBytes = "raw\0bytes\xff";
        $store->set('payload', $secretBytes, true);

        foreach (['greeting', 'payload'] as $key) {
            $stored = $this->forensicValue('default', $key);
            self::assertIsString($stored);
            self::assertStringStartsWith(ValueCipher::PREFIX2, $stored, "row '{$key}' must be sealed at rest");
            self::assertStringNotContainsString('hello world', $stored);
            self::assertStringNotContainsString('raw', $stored);
        }

        self::assertSame('hello world', $store->get('greeting'));
        self::assertSame($secretBytes, $store->get('payload'));

        $byKey = [];
        foreach ($store->list('*', null, false, 'all') as $entry) {
            $byKey[$entry->key] = $entry->rawValue();
        }
        self::assertSame('hello world', $byKey['greeting']);
        self::assertSame($secretBytes, $byKey['payload']);
    }

    public function testSealedRowOnAnUnconfiguredStoreReadsBackAsRawEnvelopeBytes(): void
    {
        $this->requireRealCrypto();
        $store = $this->encryptedStore();
        $store->set('secret', 'classified-value');
        $envelope = $this->forensicValue('default', 'secret');
        unset($store);

        // candy-kv-009 flip-in-step: the envelope question is asked only
        // when a cipher is present. An unconfigured store echoes the
        // on-disk bytes verbatim — the old shape-only refusal is what made
        // the shape plantable by any writer of raw value bytes, and the
        // envelope is ciphertext: echoing it leaks no plaintext.
        $plain = new Store($this->dir);

        self::assertSame($envelope, $plain->get('secret'));
        self::assertTrue(ValueCipher::isEnvelope($envelope));

        // The walks that the old refusal aborted forever now complete.
        $keys = \iterator_to_array($plain->list('*', null, false, 'keys'));
        self::assertSame(['secret'], $keys);
        $all = [];
        foreach ($plain->list('*', null, false, 'all') as $entry) {
            $all[$entry->key] = $entry->rawValue();
        }
        self::assertSame(['secret' => $envelope], $all);
    }

    public function testEnvelopeShapedValuePlantedBySetReadsBackByteIdentical(): void
    {
        $store = new Store($this->dir);
        self::assertSame('off', $store->encryptionMode());

        // The plant: a text value shaped exactly like a sealed envelope.
        // On a cipherless store it is plaintext by law — every read door
        // must hand the bytes back untouched (candy-kv-009).
        $shape = ValueCipher::PREFIX . \base64_encode(\str_repeat('K', 45));
        $store->set('poison', $shape);

        self::assertSame($shape, $store->get('poison'));
        self::assertSame($shape, $this->forensicValue('default', 'poison'));
        self::assertSame($shape, $store->entry('poison')->rawValue());

        $all = [];
        foreach ($store->list('*', null, false, 'all') as $entry) {
            $all[$entry->key] = $entry->rawValue();
        }
        self::assertSame(['poison' => $shape], $all);

        // keys-only mode reads through openRow too (Database::list): under
        // the shape-only gate this enumeration died on its own row.
        self::assertSame(['poison'], \iterator_to_array($store->list('*', null, false, 'keys')));
        self::assertSame([$shape], \iterator_to_array($store->list('*', null, false, 'values')));
    }

    public function testBinaryFlagMismatchOnARowedEnvelopeIsRefused(): void
    {
        $this->requireRealCrypto();
        $store = $this->encryptedStore();
        $store->set('text-sealed', 'quietly sealed');

        // Forge a transplant: flip the ROW's binary column under an envelope
        // that carries flag 0. The envelope's own flag must win the argument.
        $db = new \SQLite3($this->dbPath('default'));
        $stmt = $db->prepare('UPDATE entries SET binary = 1 WHERE key = :key');
        $stmt->bindValue(':key', 'text-sealed', \SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $stmt->close();
        $db->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('binary flag');

        $store->get('text-sealed');
    }

    public function testEncryptDatabaseSeedsEverythingAndIsIdempotent(): void
    {
        $this->requireRealCrypto();

        $plain = new Store($this->dir);
        $plain->set('alpha', 'one');
        $plain->set('beta', 'two', false, 60);
        unset($plain);

        // Make 'beta' an EXPIRED plaintext row: migration must still reach it.
        $db = new \SQLite3($this->dbPath('default'));
        $stmt = $db->prepare('UPDATE entries SET expires_at = 1 WHERE key = :key');
        $stmt->bindValue(':key', 'beta', \SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $stmt->close();
        $db->close();

        $store = $this->encryptedStore();
        self::assertSame(['sealed' => 2, 'skipped' => 0], $store->encryptDatabase('default'));
        $sealedAlpha = $this->forensicValue('default', 'alpha');
        self::assertIsString($sealedAlpha);
        self::assertStringStartsWith(ValueCipher::PREFIX2, $sealedAlpha);

        // Re-running is a no-op over already-sealed bytes.
        self::assertSame(['sealed' => 0, 'skipped' => 2], $store->encryptDatabase('default'));

        self::assertSame('one', $store->get('alpha'));
        self::assertNull($store->entry('beta'), 'expired rows stay expired after sealing');
        self::assertStringStartsWith(ValueCipher::PREFIX2, (string) $this->rawColumn('value', 'beta'));
    }

    public function testEncryptDatabaseSkipsAlreadySealedRows(): void
    {
        $this->requireRealCrypto();

        $plain = new Store($this->dir);
        $plain->set('was-plain', 'seeded before the key existed');
        unset($plain);

        $store = $this->encryptedStore();
        $store->set('was-sealed', 'written after');

        self::assertSame(['sealed' => 1, 'skipped' => 1], $store->encryptDatabase('default'));
        self::assertSame('seeded before the key existed', $store->get('was-plain'));
        self::assertSame('written after', $store->get('was-sealed'));
    }

    public function testEncryptionCensusCountsStoredBytesRegardlessOfExpiry(): void
    {
        $this->requireRealCrypto();

        // A missing database censuses as empty rather than throwing.
        self::assertSame(['sealed' => 0, 'plaintext' => 0], $this->encryptedStore()->encryptionCensus('absent'));

        $plain = new Store($this->dir);
        $plain->set('live', 'value');
        $plain->set('gone', 'value', false, 60);
        unset($plain);
        $db = new \SQLite3($this->dbPath('default'));
        $db->exec('UPDATE entries SET expires_at = 1 WHERE key = \'gone\'');
        $db->close();

        $store = $this->encryptedStore();
        self::assertSame(['sealed' => 0, 'plaintext' => 2], $store->encryptionCensus('default'));

        $store->encryptDatabase('default');
        self::assertSame(['sealed' => 2, 'plaintext' => 0], $store->encryptionCensus('default'));
    }

    public function testAutoModeWithoutASecretKeepsPlaintextAndNeverThrows(): void
    {
        $store = new Store($this->dir, 'default', 'auto', null, static fn(string $entry): ?string => null);

        $store->set('stays-clear', 'plaintext continues, loudly announced once');

        self::assertSame('plaintext continues, loudly announced once', $store->get('stays-clear'));
        $stored = $this->forensicValue('default', 'stays-clear');
        self::assertIsString($stored);
        self::assertStringStartsNotWith(ValueCipher::PREFIX, $stored);
        self::assertStringStartsNotWith(ValueCipher::PREFIX2, $stored);
    }

    public function testCipherKeyEntryOverrideReachesTheResolver(): void
    {
        $this->requireRealCrypto();
        $seen = [];
        $store = new Store(
            $this->dir,
            'default',
            'auto',
            'alt-entry',
            static function (string $entry) use (&$seen): ?string {
                $seen[] = $entry;

                return 's3cret';
            },
        );

        $store->set('tagged', 'value under the alternate entry');

        self::assertSame('value under the alternate entry', $store->get('tagged'));
        self::assertNotEmpty($seen);
        self::assertSame('alt-entry', $seen[0]);
    }

    // ─── candy-kv-STEP-55: Argon2id frame, per-value salt, dual-read ────────

    public function testTwoStoresSharingAPassphraseSealWithDistinctFrameSalts(): void
    {
        $this->requireRealCrypto();
        if (!ValueCipher::kdfAvailable()) {
            $this->markTestSkipped('the Argon2id frame needs ext-sodium.');
        }

        // Per-value salt end-to-end: two stores sharing one passphrase seal
        // the same value under the same (database, key) and the on-disk
        // frames carry DIFFERENT salts — the Argon2id key behind each seal
        // is therefore its own, and no two writes on the box share a key
        // stream. (The salt rides the frame, so a hand-carried row still
        // opens: row locality is the AAD binding's job, not the salt's.)
        // Mutation: a constant or absent salt reddens the salt-inequality
        // pin — which is the seat's "salt removal collapses stores".
        $alphaDir = $this->dir . '/alpha';
        $betaDir = $this->dir . '/beta';
        \mkdir($alphaDir, 0o700, true);
        \mkdir($betaDir, 0o700, true);
        $alpha = new Store($alphaDir, 'default', 'auto', null, static fn(string $entry): ?string => 'shared-passphrase');
        $beta = new Store($betaDir, 'default', 'auto', null, static fn(string $entry): ?string => 'shared-passphrase');
        $alpha->set('token', 'same-value');
        $beta->set('token', 'same-value');

        $handle = new \SQLite3($alphaDir . '/default.db');
        $envelopeAlpha = (string) $handle->querySingle("SELECT value FROM entries WHERE key = 'token'");
        $handle->close();
        $handle = new \SQLite3($betaDir . '/default.db');
        $envelopeBeta = (string) $handle->querySingle("SELECT value FROM entries WHERE key = 'token'");
        $handle->close();
        self::assertTrue(ValueCipher::isEnvelope($envelopeAlpha));
        self::assertTrue(ValueCipher::isEnvelope($envelopeBeta));
        $saltAlpha = \substr(\base64_decode(\substr($envelopeAlpha, \strlen(ValueCipher::PREFIX2)), true), 0, 16);
        $saltBeta = \substr(\base64_decode(\substr($envelopeBeta, \strlen(ValueCipher::PREFIX2)), true), 0, 16);
        self::assertNotSame($saltAlpha, $saltBeta, 'two stores sharing a passphrase must not share the frame salt');

        // Both stores still open their own row transparently.
        self::assertSame('same-value', $alpha->get('token'));
        self::assertSame('same-value', $beta->get('token'));
    }

    public function testLegacyKvenc1SealedRowReadsThroughAnEncryptedStore(): void
    {
        $this->requireRealCrypto();

        // BC pin for existing sealed stores: a row written by the pre-STEP-55
        // codec (raw sha256(secret) key, KVENC1: frame) reads back through a
        // current Store with no migration. Built by hand so the pin does not
        // depend on the old sealing path still existing in the class.
        $secret = 's3cret';
        $nonce = \random_bytes(12);
        $tag = '';
        $ciphertext = \openssl_encrypt(
            '0classified-by-the-old-codec',
            'aes-256-gcm',
            \hash('sha256', $secret, true),
            \OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            "default\0legacy",
            16,
        );
        self::assertIsString($ciphertext);
        $envelope = ValueCipher::PREFIX . \base64_encode($nonce . $ciphertext . $tag);

        $plain = new Store($this->dir);
        $plain->set('legacy', 'placeholder');
        unset($plain);

        $handle = new \SQLite3($this->dbPath('default'));
        $stmt = $handle->prepare('UPDATE entries SET value = :e WHERE key = :k');
        $stmt->bindValue(':e', $envelope, \SQLITE3_TEXT);
        $stmt->bindValue(':k', 'legacy', \SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $stmt->close();
        $handle->close();

        self::assertSame('classified-by-the-old-codec', $this->encryptedStore()->get('legacy'));
    }

    public function testEncryptVerbUpgradesLegacyKvenc1RowsToTheArgon2idFrame(): void
    {
        $this->requireRealCrypto();

        // Forge one KVENC1: row beside a live KVENC2: row, then run the
        // loud migration verb: the legacy frame re-seals through both codec
        // arms, the current one skips, and a second run is a no-op.
        $store = $this->encryptedStore();
        $store->set('modern', 'written-now');

        $secret = 's3cret';
        $nonce = \random_bytes(12);
        $tag = '';
        $ciphertext = \openssl_encrypt(
            '0legacy-value',
            'aes-256-gcm',
            \hash('sha256', $secret, true),
            \OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            "default\0legacy",
            16,
        );
        self::assertIsString($ciphertext);
        $handle = new \SQLite3($this->dbPath('default'));
        $stmt = $handle->prepare('INSERT INTO entries (key, value, binary, created, modified) VALUES (:k, :v, 0, :t, :t)');
        $stmt->bindValue(':k', 'legacy', \SQLITE3_TEXT);
        $stmt->bindValue(':v', ValueCipher::PREFIX . \base64_encode($nonce . $ciphertext . $tag), \SQLITE3_TEXT);
        $stmt->bindValue(':t', '2026-12-21T00:00:00+00:00', \SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $stmt->close();
        $handle->close();

        $store = $this->encryptedStore();
        self::assertSame(['sealed' => 1, 'skipped' => 1], $store->encryptDatabase('default'));
        self::assertStringStartsWith(ValueCipher::PREFIX2, (string) $this->forensicValue('default', 'legacy'));
        self::assertSame('legacy-value', $store->get('legacy'));

        // Idempotent: the upgraded row now carries the current envelope.
        self::assertSame(['sealed' => 0, 'skipped' => 2], $store->encryptDatabase('default'));
    }

    // ------------------------------------------------------------------
    // helpers (unique names per the drift law)
    // ------------------------------------------------------------------

    private function encryptedStore(): Store
    {
        return new Store(
            $this->dir,
            'default',
            'auto',
            null,
            static fn(string $entry): ?string => 's3cret',
        );
    }

    private function dbPath(string $db): string
    {
        return $this->dir . '/' . $db . '.db';
    }

    /** Raw bytes-on-disk for one row, bypassing every layer under test. */
    private function forensicValue(string $db, string $key): ?string
    {
        return $this->rawColumn('value', $key, $db);
    }

    private function rawColumn(string $column, string $key, ?string $db = null): ?string
    {
        $db ??= 'default';
        if (!\is_file($this->dbPath($db))) {
            return null;
        }

        $handle = new \SQLite3($this->dbPath($db));
        $stmt = $handle->prepare("SELECT {$column} AS needle FROM entries WHERE key = :key");
        $stmt->bindValue(':key', $key, \SQLITE3_TEXT);
        $row = $stmt->execute()->fetchArray(\SQLITE3_ASSOC);
        $stmt->close();
        $handle->close();

        return $row === false ? null : (string) $row['needle'];
    }

    private function requireRealCrypto(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('this pin exercises ext-openssl directly.');
        }
    }

    private static function purgeWiringTree(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }

        foreach (\scandir($dir) ?: [] as $child) {
            if ($child === '.' || $child === '..') {
                continue;
            }
            $path = $dir . '/' . $child;
            \is_dir($path) ? self::purgeWiringTree($path) : @\unlink($path);
        }

        @\rmdir($dir);
    }
}
