<?php

declare(strict_types=1);

namespace SugarCraft\Kv\Support;

/**
 * At-rest envelope codec for candy-kv values, keyed through the shared
 * sugar-core {@see \SugarCraft\Core\Util\SecretStore} (P4-8 encryption
 * residual, Board-2 ruling (a): "kv at-rest encryption via SecretStore").
 *
 * The secret itself NEVER lives in the store or in a file candy-kv writes:
 * it is resolved per process from the OS secret service (Linux
 * `secret-tool`, macOS `security`) and fed to this codec as bytes. Losing
 * the key is losing the values — the same law as any real at-rest crypto.
 *
 * Envelope shape (stored in the value column, always valid UTF-8 text):
 *
 *     'KVENC1:' . base64( nonce(12) || ciphertext || tag(16) )
 *
 * with AES-256-GCM. The version marker is part of the wire format, not a
 * constant to bump casually: {@see self::isEnvelope()} treats it as the
 * ONE unambiguous discriminator between sealed and legacy plaintext rows,
 * and {@see self::open()} authenticates the additional-data binding below,
 * so a renamed prefix or re-spelled base64 silently turns every stored
 * value back into "plaintext passthrough". The suite pins both halves of
 * that law (envelope-shape census + tamper detection).
 *
 * Integrity and locality: the GCM additional-authenticated-data (AAD) is
 * `dbName . "\0" . key`. A sealed envelope therefore only opens inside the
 * database and under the entry name it was sealed for — a copy/`UPDATE`
 * of the row to another database or key fails loud at open instead of
 * decrypting into a foreign slot. The trade is deliberate: sealed rows do
 * not transplant between databases by raw SQL (the migration verb re-seals
 * in place precisely because it rewrites through the codec, not around it).
 *
 * Value-domain law: seal() wraps the STORED form — raw text for a text row,
 * the base64 form for a binary row — and the envelope's first payload byte
 * carries which one it was. The row's binary COLUMN stays the caller's
 * flag (Database::set seals the value, never the flag), and the read side
 * cross-checks column against envelope flag, refusing any row whose column
 * disagrees with the flag its envelope carries. Detection is structurally
 * unambiguous: the envelope is `KVENC1:` + strict base64 (alphabet + '='
 * only, never ':' or NUL), and ordinary binary rows store strict base64
 * that can never accidentally contain the marker. Hence:
 *
 *  - plain binary rows pass through unsealed (their base64 payload is
 *    protected the same way text is once sealed — the envelope wraps the
 *    base64 form, and open() hands it back for the usual decode);
 *  - an exact match on `KVENC1:` + strict-base64 — the full envelope shape
 *    — is interpreted as a sealed row ONLY on a store configured encrypted:
 *    there the frame's auth tag decides, and a shape that fails
 *    authentication fails LOUD (missing key, tampered bytes) rather than
 *    substitute content. On a mode 'off' store the shape question is never
 *    asked — an envelope-shaped value is plaintext and reads back
 *    byte-identical, because a shape-only refusal there is a plantable
 *    read-DoS: any writer of raw value bytes could brick every read of the
 *    database forever (candy-kv-009).
 */
final class ValueCipher
{
    /** Wire-format version marker; see class docblock before changing. */
    public const PREFIX = 'KVENC1:';

    /** SecretStore service name the value key is looked up under. */
    public const SERVICE = 'candy-kv';

    /** Default SecretStore entry name for the value key. */
    public const DEFAULT_ENTRY = 'values';

    private const CIPHER = 'aes-256-gcm';

    private const NONCE_BYTES = 12;

    private const TAG_BYTES = 16;

    /** @var \Closure(): ?string */
    private \Closure $keyProvider;

    /** @var \Closure(string,string,string,string,string): ?array{0:string,1:string} */
    private \Closure $encryptor;

    /** @var \Closure(string,string,string,string,string): ?string */
    private \Closure $decryptor;

    private bool $usesDefaultCrypto;

    /**
     * @param \Closure(): ?string $keyProvider resolves the raw secret for THIS seal/open
     *                         attempt; null means "no key available" (plaintext continues
     *                         only where the caller has checked first — see Store).
     * @param ?\Closure(string $plaintext,string $key,string $nonce,string $aad):?array{0:string,1:string} $encryptor
     *                         openssl seam (tests supply a deterministic one)
     * @param ?\Closure(string $ciphertext,string $key,string $nonce,string $tag,string $aad):?string $decryptor
     *                         openssl seam (tests supply a deterministic one)
     */
    public function __construct(
        \Closure $keyProvider,
        ?\Closure $encryptor = null,
        ?\Closure $decryptor = null,
    ) {
        $this->keyProvider = $keyProvider;
        $this->usesDefaultCrypto = $encryptor === null || $decryptor === null;
        $this->encryptor = $encryptor ?? static function (string $plaintext, string $key, string $nonce, string $aad): ?array {
            $tag = '';
            $ciphertext = \openssl_encrypt(
                $plaintext,
                self::CIPHER,
                $key,
                \OPENSSL_RAW_DATA,
                $nonce,
                $tag,
                $aad,
                self::TAG_BYTES,
            );

            return $ciphertext === false || $tag === '' ? null : [$ciphertext, $tag];
        };
        $this->decryptor = $decryptor ?? static function (string $ciphertext, string $key, string $nonce, string $tag, string $aad): ?string {
            $plaintext = \openssl_decrypt(
                $ciphertext,
                self::CIPHER,
                $key,
                \OPENSSL_RAW_DATA,
                $nonce,
                $tag,
                $aad,
            );

            return $plaintext === false ? null : $plaintext;
        };
    }

    /**
     * Whether this process can seal at all: ext-openssl must be loaded.
     *
     * Checked at every seal, not cached: the decision point is the failure
     * point, so no staleness is possible by construction (and the extension
     * list cannot change in-process anyway).
     */
    public static function cryptoAvailable(): bool
    {
        return \extension_loaded('openssl');
    }

    /**
     * True when the stored text has the complete envelope shape: prefix +
     * non-empty strict base64, nothing else. Unanchored fragments, padding
     * placed wrong, or non-alphabet bytes all answer false — they are
     * plaintext by law and stay untouched.
     */
    public static function isEnvelope(string $value): bool
    {
        return \preg_match('/^' . \preg_quote(self::PREFIX, '/') . '[A-Za-z0-9+\/]+={0,2}$/', $value) === 1;
    }

    /**
     * Seal one stored-form value for ($database, $key); $binary is the row's
     * own binary flag, carried inside the envelope so open() can restore it.
     *
     * @throws \RuntimeException when ext-openssl is missing or the key provider
     *                           answers with no secret (the store never calls this
     *                           without both checks — a direct call failing here is
     *                           a wiring bug, so it must be loud).
     */
    public function seal(string $database, string $key, string $value, bool $binary): string
    {
        if ($this->usesDefaultCrypto && !self::cryptoAvailable()) {
            throw new \RuntimeException('candy-kv: encryption was requested but ext-openssl is not loaded in this PHP.');
        }

        $secret = ($this->keyProvider)();
        if ($secret === null || $secret === '') {
            throw new \RuntimeException('candy-kv: encryption was requested but no secret is available from SecretStore service \'' . self::SERVICE . '\'.');
        }

        $nonce = \random_bytes(self::NONCE_BYTES);
        $aad = $database . "\0" . $key;
        $payload = ($binary ? '1' : '0') . $value;

        $sealed = ($this->encryptor)($payload, $this->deriveKey($secret), $nonce, $aad);
        if ($sealed === null || \strlen($sealed[1]) !== self::TAG_BYTES) {
            throw new \RuntimeException('candy-kv: openssl encryption failed while sealing a value.');
        }

        return self::PREFIX . \base64_encode($nonce . $sealed[0] . $sealed[1]);
    }

    /**
     * Open one envelope row for ($database, $key); returns [restoredValue,
     * restoredBinaryFlag].
     *
     * Every failure mode — foreign AAD (the row moved), tampered bytes (the
     * tag no longer matches), truncated base64 (impossible for a row this
     * class wrote, real for hand-editing), missing key — raises a loud
     * message naming the key, so a silent-content substitution is
     * structurally impossible: an open either yields the true value or the
     * caller sees a refusal naming the entry.
     *
     * @return array{0: string, 1: bool}
     *
     * @throws \RuntimeException on any failure to authentically open the row.
     */
    public function open(string $database, string $key, string $envelope): array
    {
        if (!self::isEnvelope($envelope)) {
            // Defence in depth: callers route through isEnvelope(); a direct
            // call with a non-envelope must not silently "decrypt" it.
            throw new \RuntimeException(\sprintf(
                'candy-kv: value for key \'%s\' in database \'%s\' is not a %s envelope.',
                $key,
                $database,
                self::PREFIX,
            ));
        }

        $sealed = \base64_decode(\substr($envelope, \strlen(self::PREFIX)), true);
        if ($sealed === false || \strlen($sealed) <= self::NONCE_BYTES + self::TAG_BYTES) {
            throw new \RuntimeException(\sprintf(
                'candy-kv: value for key \'%s\' in database \'%s\' carries a corrupt %s envelope.',
                $key,
                $database,
                self::PREFIX,
            ));
        }

        if ($this->usesDefaultCrypto && !self::cryptoAvailable()) {
            throw new \RuntimeException(\sprintf(
                'candy-kv: value for key \'%s\' in database \'%s\' is sealed and ext-openssl is not loaded, so it cannot be opened.',
                $key,
                $database,
            ));
        }

        $secret = ($this->keyProvider)();
        if ($secret === null || $secret === '') {
            throw new \RuntimeException(\sprintf(
                'candy-kv: value for key \'%s\' in database \'%s\' is encrypted; the \'' . self::SERVICE . '\' secret is unavailable and it cannot be read as plaintext.',
                $key,
                $database,
            ));
        }

        $nonce = \substr($sealed, 0, self::NONCE_BYTES);
        $tag = \substr($sealed, -self::TAG_BYTES);
        $ciphertext = \substr($sealed, self::NONCE_BYTES, \strlen($sealed) - self::NONCE_BYTES - self::TAG_BYTES);
        $aad = $database . "\0" . $key;

        $payload = ($this->decryptor)($ciphertext, $this->deriveKey($secret), $nonce, $tag, $aad);
        if ($payload === null || $payload === '') {
            // GCM authentication failure: foreign AAD, tamper, or wrong key.
            // The three are deliberately indistinguishable (that is the
            // crypto, not our bug) — one loud message names the key.
            throw new \RuntimeException(\sprintf(
                'candy-kv: value for key \'%s\' in database \'%s\' failed authentication (wrong key, tampered bytes, or the row moved); refusing to emit content.',
                $key,
                $database,
            ));
        }

        $flag = \substr($payload, 0, 1);
        if ($flag !== '0' && $flag !== '1') {
            throw new \RuntimeException(\sprintf(
                'candy-kv: value for key \'%s\' in database \'%s\' opened with an unreadable binary flag.',
                $key,
                $database,
            ));
        }

        return [\substr($payload, 1), $flag === '1'];
    }

    /**
     * Key derivation: sha256 over the secret yields exactly the 32 bytes
     * AES-256 wants, regardless of the secret's length or character class
     * (secret services store arbitrary strings; the cipher demands 32).
     */
    private function deriveKey(string $secret): string
    {
        return \hash('sha256', $secret, true);
    }
}
