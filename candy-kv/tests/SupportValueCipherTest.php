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
            'KVENC1:' . \base64_encode('x'),                       // minimal alphabet run
            'KVENC1:' . \base64_encode(\str_repeat('a', 40)),      // multi-quartet, no padding
            'KVENC1:' . \base64_encode('ab'),                      // one '=' pad
            'KVENC1:' . \base64_encode('abc'),                     // two '=' pads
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
            'KVENC2:' . \base64_encode('x'),                       // wrong version marker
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

    // ─── Seam family: argument contract + determinism ────────────────────────

    public function testSealFeedsDerivedKeyFlaggedPayloadAndScopedAadToTheEncryptor(): void
    {
        $captured = [];
        $cipher = new ValueCipher(
            static fn(): ?string => 'hunter2',
            static function (string $plaintext, string $key, string $nonce, string $aad) use (&$captured): ?array {
                $captured = ['plaintext' => $plaintext, 'key' => $key, 'nonce' => $nonce, 'aad' => $aad];

                return ['CT', 'TAG-TAG-TAG-TAGX'];
            },
        );

        $envelope = $cipher->seal('default', 'mykey', 'value', false);

        $this->assertSame(
            ValueCipher::PREFIX . \base64_encode($captured['nonce'] . 'CT' . 'TAG-TAG-TAG-TAGX'),
            $envelope,
            'the envelope is PREFIX + base64(nonce || ciphertext || tag) with the fresh nonce up front',
        );
        // Key derivation: sha256 of the secret, raw 32 bytes (the cipher's demand).
        $this->assertSame(\hash('sha256', 'hunter2', true), $captured['key']);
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
        $cipher = new ValueCipher(static fn(): ?string => 'secret', $encryptor, $decryptor);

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

        // Flip one ciphertext byte (inside the base64 payload, after the prefix).
        $body = \base64_decode(\substr($envelope, \strlen(ValueCipher::PREFIX)), true);
        $this->assertIsString($body);
        $body[13] = $body[13] === 'A' ? 'B' : 'A';
        $tampered = ValueCipher::PREFIX . \base64_encode($body);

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
        $this->expectExceptionMessage('is not a KVENC1: envelope');
        $cipher->open('default', 'k', 'just plaintext');
    }

    public function testTruncatedEnvelopeFailsCorruptLoudlyBeforeAnyCrypto(): void
    {
        $cipher = new ValueCipher(static fn(): ?string => 'k');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('corrupt KVENC1: envelope');
        $cipher->open('default', 'k', ValueCipher::PREFIX . \base64_encode(\str_repeat('n', 20)));
    }
}
