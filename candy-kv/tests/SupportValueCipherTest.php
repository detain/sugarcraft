<?php

declare(strict_types=1);

namespace SugarCraft\Kv\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Kv\Support\ValueCipher;

/**
 * Codec-level pins for the P4-8 at-rest encryption envelope.
 *
 * Two families live here:
 *
 *  1. REAL-crypto pins (this box has ext-openssl; AES-GCM round-trip,
 *     tamper-rejection and AAD binding are deterministic assertions, the
 *     random nonce never leaks into a byte-pin — only its length does);
 *  2. SEAM pins (capture/replace the openssl calls so the store wiring
 *     tests and this file can run the codec's contract identically on a
 *     box without ext-openssl, keeping the suite hermetic-by-design —
 *     the real-crypto arms skip loudly when the extension is absent).
 */
final class SupportValueCipherTest extends TestCase
{
    // ─── Envelope shape law ──────────────────────────────────────────────────

    public function testIsEnvelopeAcceptsOnlyTheCompleteWireShape(): void
    {
        $accepts = [
            'KVENC1:' . \base64_encode('x'),                       // legacy dual-read arm, minimal run
            'KVENC1:' . \base64_encode(\str_repeat('a', 40)),      // multi-quartet, no padding
            'KVENC1:' . \base64_encode('ab'),                      // one '=' pad
            'KVENC1:' . \base64_encode('abc'),                     // two '=' pads
            'KVENC2:' . \base64_encode('x'),                       // current frame shares the shape law
            'KVENC2:' . \base64_encode(\str_repeat('a', 40)),
            'KVENC2:' . \base64_encode('ab'),
            'KVENC2:' . \base64_encode('abc'),
        ];
        foreach ($accepts as $shape) {
            $this->assertTrue(ValueCipher::isEnvelope($shape), "shape {$shape} must be an envelope");
        }

        $refuses = [
            'KVENC1:',                                             // empty payload
            'KVENC1:====',                                         // padding-only payload
            'KVENC1:A=B=',                                         // '=' inside the alphabet run
            'KVENC1:has spaces and:colon',                         // non-alphabet bytes
            'pre KVENC1:' . \base64_encode('x'),                   // unanchored prefix
            'KVENC1:' . \base64_encode('x') . 'post',              // trailing junk
            'KVENC3:' . \base64_encode('x'),                       // wrong version marker
            'kvenc1:' . \base64_encode('x'),                       // case is part of the wire format
            'plain text value',
            '',
        ];
        foreach ($refuses as $shape) {
            $this->assertFalse(ValueCipher::isEnvelope($shape), "shape '{$shape}' must NOT be an envelope");
        }
    }

    public function testCryptoAvailableMatchesExtensionPresence(): void
    {
        $this->assertSame(\extension_loaded('openssl'), ValueCipher::cryptoAvailable());
    }

    public function testKdfAvailableMatchesSodiumPresence(): void
    {
        $this->assertSame(\extension_loaded('sodium'), ValueCipher::kdfAvailable());
    }

    // ─── Seam family: argument contract + determinism ────────────────────────

    public function testSealFeedsSaltDerivedKeyFlaggedPayloadAndScopedAadToTheEncryptor(): void
    {
        $captured = [];
        $cipher = new ValueCipher(
            static fn(): ?string => 'hunter2',
            static function (string $plaintext, string $key, string $nonce, string $aad) use (&$captured): ?array {
                $captured = ['plaintext' => $plaintext, 'key' => $key, 'nonce' => $nonce, 'aad' => $aad];

                return ['CT', 'TAG-TAG-TAG-TAGX'];
            },
            null,
            static fn(string $salt, string $secret): ?string => \hash('sha256', $salt . '|' . $secret, true),
        );

        $envelope = $cipher->seal('default', 'mykey', 'value', false);
        $this->assertStringStartsWith(ValueCipher::PREFIX2, $envelope, 'seals land in the current KVENC2 frame');

        $body = \base64_decode(\substr($envelope, \strlen(ValueCipher::PREFIX2)), true);
        $this->assertIsString($body);
        $salt = \substr($body, 0, 16);
        $this->assertSame(16, \strlen($salt), 'the frame header carries the 16-byte Argon2id salt');
        $this->assertSame(
            ValueCipher::PREFIX2 . \base64_encode($salt . $captured['nonce'] . 'CT' . 'TAG-TAG-TAG-TAGX'),
            $envelope,
            'the envelope is PREFIX2 + base64(salt || nonce || ciphertext || tag)',
        );
        // Key derivation: the KDF over salt+secret — never the raw sha256(secret) arm.
        $this->assertSame(\hash('sha256', $salt . '|hunter2', true), $captured['key']);
        $this->assertNotSame(\hash('sha256', 'hunter2', true), $captured['key'], 'the unsalted arm must not seal new rows');
        $this->assertSame(32, \strlen($captured['key']));
        // Payload carries the binary flag as its first byte so open() can restore it.
        $this->assertSame('0value', $captured['plaintext']);
        // AAD scopes the row to its database + key — the anti-transplant binding.
        $this->assertSame("default\0mykey", $captured['aad']);
        $this->assertSame(12, \strlen($captured['nonce']));
    }

    public function testSealMarksBinaryPayloadWithFlagOne(): void
    {
        $seen = null;
        $cipher = new ValueCipher(
            static fn(): ?string => 'k',
            static function (string $plaintext, string $key, string $nonce, string $aad) use (&$seen): ?array {
                $seen = $plaintext;

                return ['CT', 'TAG-TAG-TAG-TAGX'];
            },
        );
        $cipher->seal('db', 'k1', "ra\nw:\bytes", true);

        $this->assertSame("1ra\nw:\bytes", $seen, 'the stored-form bytes ride verbatim under the flag');
    }

    public function testSeamDrivenRoundTripRestoresValueAndFlag(): void
    {
        // A toy "cipher" (shift-by-one) so the envelope mechanics are pinned
        // WITHOUT depending on ext-openssl being present at test time.
        $encryptor = static fn(string $plaintext, string $key, string $nonce, string $aad): ?array
            => [\strrev($plaintext), '0011223344556677'];
        $decryptor = static function (string $ciphertext, string $key, string $nonce, string $tag, string $aad): ?string {
            if ($tag !== '0011223344556677') {
                return null;
            }

            return \strrev($ciphertext);
        };
        $cipher = new ValueCipher(
            static fn(): ?string => 'secret',
            $encryptor,
            $decryptor,
            static fn(string $salt, string $secret): ?string => \hash('sha256', $salt . $secret, true),
        );

        $envelope = $cipher->seal('default', 'alpha', "0x00\x00colon:", true);
        $this->assertTrue(ValueCipher::isEnvelope($envelope));

        [$value, $binary] = $cipher->open('default', 'alpha', $envelope);
        $this->assertSame("0x00\x00colon:", $value);
        $this->assertTrue($binary);
    }

    public function testSealRefusesLoudlyWhenTheKeyProviderAnswersNull(): void
    {
        $cipher = new ValueCipher(static fn(): ?string => null);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no secret is available');
        $cipher->seal('db', 'k', 'v', false);
    }

    public function testSealRefusesLoudlyWhenTheKeyProviderAnswersEmptyString(): void
    {
        $cipher = new ValueCipher(static fn(): ?string => '');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no secret is available');
        $cipher->seal('db', 'k', 'v', false);
    }

    public function testDecryptorRefusalBecomesLoudAuthenticationFailure(): void
    {
        $cipher = new ValueCipher(
            static fn(): ?string => 'k',
            static fn(string $plaintext, string $key, string $nonce, string $aad): ?array => ['CT', 'TAG-TAG-TAG-TAGX'],
            static fn(string $ciphertext, string $key, string $nonce, string $tag, string $aad): ?string => null,
            static fn(string $salt, string $secret): ?string => \str_repeat('K', 32),
        );
        $envelope = $cipher->seal('db', 'row', 'v', false);

        try {
            $cipher->open('db', 'row', $envelope);
            $this->fail('authentication failure must raise');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('failed authentication', $e->getMessage());
            $this->assertStringContainsString("'row'", $e->getMessage(), 'the refusal must name the key');
        }
    }

    // ─── Real-crypto family (skips loudly without ext-openssl) ───────────────

    public function testRealEnvelopeRoundTripsThroughOpenSsl(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('ext-openssl not loaded; seam pins above keep the codec contract covered.');
        }

        $cipher = new ValueCipher(static fn(): ?string => 'correct horse battery staple');
        $envelope = $cipher->seal('default', 'alpha', 'top-secret-value', false);

        $this->assertTrue(ValueCipher::isEnvelope($envelope));
        $this->assertNotSame('top-secret-value', $envelope);
        $this->assertStringNotContainsString('top-secret', $envelope, 'no plaintext substring may leak');

        [$value, $binary] = $cipher->open('default', 'alpha', $envelope);
        $this->assertSame('top-secret-value', $value);
        $this->assertFalse($binary);
    }

    public function testRealBinaryBytesWithNullsAndColonsRoundTrip(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('ext-openssl not loaded.');
        }

        $cipher = new ValueCipher(static fn(): ?string => 'sekret');
        $raw = \random_bytes(64) . "\0KVENC1:not-an-envelope:";
        $envelope = $cipher->seal('default', 'blob', $raw, true);

        [$value, $binary] = $cipher->open('default', 'blob', $envelope);
        $this->assertSame($raw, $value);
        $this->assertTrue($binary);
    }

    public function testEverySealUsesAFreshNonceSoIdenticalValuesDifferOnDisk(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('ext-openssl not loaded.');
        }

        $cipher = new ValueCipher(static fn(): ?string => 'sekret');
        $first = $cipher->seal('default', 'k', 'same', false);
        $second = $cipher->seal('default', 'k', 'same', false);

        $this->assertNotSame($first, $second, 'nonce reuse would make equality leaks possible');
        $firstSalt = \substr(\base64_decode(\substr($first, \strlen(ValueCipher::PREFIX2)), true), 0, 16);
        $secondSalt = \substr(\base64_decode(\substr($second, \strlen(ValueCipher::PREFIX2)), true), 0, 16);
        $this->assertNotSame($firstSalt, $secondSalt, 'a reused salt would collapse two seals onto one derived key');
        [$firstValue] = $cipher->open('default', 'k', $first);
        [$secondValue] = $cipher->open('default', 'k', $second);
        $this->assertSame('same', $firstValue);
        $this->assertSame('same', $secondValue);
    }

    public function testTamperedBytesFailAuthentication(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('ext-openssl not loaded.');
        }

        $cipher = new ValueCipher(static fn(): ?string => 'sekret');
        $envelope = $cipher->seal('default', 'k', 'attack at dawn', false);

        // Flip one ciphertext byte (inside the base64 payload, past the
        // 16-byte salt and 12-byte nonce frame header).
        $body = \base64_decode(\substr($envelope, \strlen(ValueCipher::PREFIX2)), true);
        $this->assertIsString($body);
        $body[28] = $body[28] === 'A' ? 'B' : 'A';
        $tampered = ValueCipher::PREFIX2 . \base64_encode($body);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('failed authentication');
        $cipher->open('default', 'k', $tampered);
    }

    public function testAadBindingRefusesForeignKeyAndForeignDatabase(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('ext-openssl not loaded.');
        }

        $cipher = new ValueCipher(static fn(): ?string => 'sekret');
        $envelope = $cipher->seal('billing', 'invoice.total', '100', false);

        foreach ([['billing', 'other.key'], ['accounts', 'invoice.total']] as [$db, $key]) {
            try {
                $cipher->open($db, $key, $envelope);
                $this->fail("a sealed row must not open under ({$db}, {$key})");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('failed authentication', $e->getMessage());
            }
        }
    }

    public function testWrongKeyFailsAuthentication(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('ext-openssl not loaded.');
        }

        $envelope = (new ValueCipher(static fn(): ?string => 'key-one'))->seal('default', 'k', 'v', false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('failed authentication');
        (new ValueCipher(static fn(): ?string => 'key-two'))->open('default', 'k', $envelope);
    }

    public function testMissingKeyOnOpenNamesTheEntryAndRefusesToEchoEnvelope(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('ext-openssl not loaded.');
        }

        $envelope = (new ValueCipher(static fn(): ?string => 'sekret'))->seal('default', 'k', 'v', false);
        $cipher = new ValueCipher(static fn(): ?string => null);

        try {
            $cipher->open('default', 'k', $envelope);
            $this->fail('missing key must raise at open');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('secret is unavailable', $e->getMessage());
            $this->assertStringContainsString("'k'", $e->getMessage());
            $this->assertStringNotContainsString(\substr($envelope, 0, 24), $e->getMessage(),
                'the refusal must not leak the envelope body itself');
        }
    }

    public function testDirectOpenOfNonEnvelopeFailsLoud(): void
    {
        $cipher = new ValueCipher(static fn(): ?string => 'k');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not a KVENC2: envelope');
        $cipher->open('default', 'k', 'just plaintext');
    }

    public function testTruncatedEnvelopeFailsCorruptLoudlyBeforeAnyCrypto(): void
    {
        $cipher = new ValueCipher(static fn(): ?string => 'k');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('corrupt KVENC1: envelope');
        $cipher->open('default', 'k', ValueCipher::PREFIX . \base64_encode(\str_repeat('n', 20)));
    }

    public function testTruncatedKvenc2EnvelopeFailsCorruptLoudlyBeforeAnyCrypto(): void
    {
        $cipher = new ValueCipher(static fn(): ?string => 'k');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('corrupt KVENC2: envelope');
        // 44 bytes is the tightest legal KVENC2 frame (salt+nonce+tag): the
        // payload byte has nowhere to live, so a frame that size is corrupt.
        $cipher->open('default', 'k', ValueCipher::PREFIX2 . \base64_encode(\str_repeat('n', 44)));
    }

    // ─── KDF family: Argon2id frame, dual-read arm, salt pins ────────────────

    public function testKdfArmIsDistinguishableFromTheRawHashCompatibilityArm(): void
    {
        $kdfCalls = [];
        $kdf = static function (string $salt, string $secret) use (&$kdfCalls): ?string {
            $kdfCalls[] = ['salt' => $salt, 'secret' => $secret];

            return \hash('sha256', $salt . $secret, true);
        };
        $encryptor = static fn(string $plaintext, string $key, string $nonce, string $aad): ?array => ['CT', 'TAG-TAG-TAG-TAGX'];

        $cipher = new ValueCipher(static fn(): ?string => 'passphrase', $encryptor, null, $kdf);
        $cipher->seal('db', 'k', 'v', false);
        $this->assertCount(1, $kdfCalls, 'every seal routes through the KDF arm');
        $this->assertSame(16, \strlen($kdfCalls[0]['salt']), 'the KDF receives the 16-byte frame salt');
        $this->assertSame('passphrase', $kdfCalls[0]['secret']);

        // A KVENC1: frame carries no salt, so it opens through the raw
        // compatibility arm WITHOUT touching the KDF seam: the arms are
        // distinguishable by the frame, not by the secret's length.
        $legacyKeySeen = null;
        $decryptor = static function (string $ciphertext, string $key, string $nonce, string $tag, string $aad) use (&$legacyKeySeen): ?string {
            $legacyKeySeen = $key;

            return '0v';
        };
        $reader = new ValueCipher(static fn(): ?string => 'passphrase', $encryptor, $decryptor, $kdf);
        $legacy = ValueCipher::PREFIX . \base64_encode(\str_repeat('n', 12) . 'CT' . 'TAG-TAG-TAG-TAGX');
        [$value, $binary] = $reader->open('db', 'k', $legacy);
        $this->assertSame('v', $value);
        $this->assertFalse($binary);
        $this->assertSame(\hash('sha256', 'passphrase', true), $legacyKeySeen, 'the legacy frame derives raw sha256(secret)');
        $this->assertCount(1, $kdfCalls, 'the compatibility arm must never consult the KDF');
    }

    public function testKdfRefusalBecomesLoudDerivationFailure(): void
    {
        $cipher = new ValueCipher(
            static fn(): ?string => 'k',
            static fn(string $plaintext, string $key, string $nonce, string $aad): ?array => ['CT', 'TAG-TAG-TAG-TAGX'],
            null,
            static fn(string $salt, string $secret): ?string => null,
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('key derivation failed');
        $cipher->seal('db', 'k', 'v', false);
    }

    public function testPinnedSaltFrameFailsAuthenticationSoSaltIsKeyMaterial(): void
    {
        if (!ValueCipher::cryptoAvailable() || !ValueCipher::kdfAvailable()) {
            $this->markTestSkipped('this pin exercises openssl + sodium directly.');
        }

        // Mutation differential for "drop the per-value salt": with a pinned
        // salt one passphrase derives one key everywhere and stores
        // collapse. The swap happens AFTER sealing — the frame must ask for
        // a different key and fail the tag, which is what a constant-salt
        // codec could not catch.
        $cipher = new ValueCipher(static fn(): ?string => 'shared-passphrase');
        $envelope = $cipher->seal('alpha', 'k', 'v', false);
        $body = \base64_decode(\substr($envelope, \strlen(ValueCipher::PREFIX2)), true);
        $pinned = ValueCipher::PREFIX2 . \base64_encode(\str_repeat("\x00", 16) . \substr($body, 16));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('failed authentication');
        $cipher->open('alpha', 'k', $pinned);
    }

    public function testTwoSealsOfOnePassphraseDeriveDifferentKeys(): void
    {
        if (!ValueCipher::cryptoAvailable() || !ValueCipher::kdfAvailable()) {
            $this->markTestSkipped('this pin exercises openssl + sodium directly.');
        }

        // The seat's mint pin: per-value salt means two frames of one
        // passphrase carry different salts — and therefore different keys.
        $cipher = new ValueCipher(static fn(): ?string => 'correct horse battery staple');
        $first = $cipher->seal('default', 'alpha', 'same value', false);
        $second = $cipher->seal('default', 'beta', 'same value', false);
        $firstSalt = \substr(\base64_decode(\substr($first, \strlen(ValueCipher::PREFIX2)), true), 0, 16);
        $secondSalt = \substr(\base64_decode(\substr($second, \strlen(ValueCipher::PREFIX2)), true), 0, 16);
        $this->assertNotSame($firstSalt, $secondSalt, 'per-seal salts must differ');
        $this->assertSame('same value', $cipher->open('default', 'alpha', $first)[0]);
        $this->assertSame('same value', $cipher->open('default', 'beta', $second)[0]);
    }

    public function testLegacyKvenc1EnvelopeStillOpensThroughTheCompatibilityArm(): void
    {
        if (!ValueCipher::cryptoAvailable()) {
            $this->markTestSkipped('ext-openssl not loaded.');
        }

        // Hand-build a row the PRE-STEP-55 codec wrote: raw sha256(secret)
        // key, no salt in the frame. The dual-read arm opens it byte-exactly
        // — the BC pin for existing sealed stores.
        $secret = 'machine-issued-32-byte-secret-0123';
        $nonce = \random_bytes(12);
        $tag = '';
        $ciphertext = \openssl_encrypt(
            '0classified',
            'aes-256-gcm',
            \hash('sha256', $secret, true),
            \OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            "default\0legacy",
            16,
        );
        $this->assertIsString($ciphertext);
        $envelope = ValueCipher::PREFIX . \base64_encode($nonce . $ciphertext . $tag);

        $cipher = new ValueCipher(static fn(): ?string => $secret);
        [$value, $binary] = $cipher->open('default', 'legacy', $envelope);
        $this->assertSame('classified', $value);
        $this->assertFalse($binary);

        // A fresh seal of the same (database, key) lands in KVENC2 — the
        // dual-read arm never re-writes through the legacy frame.
        $fresh = $cipher->seal('default', 'legacy', 'next', false);
        $this->assertStringStartsWith(ValueCipher::PREFIX2, $fresh);
    }
}
