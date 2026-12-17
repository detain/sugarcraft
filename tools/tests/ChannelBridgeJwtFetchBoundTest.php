<?php

declare(strict_types=1);

/**
 * tooling-STEP-03 witness for JwtValidator (tooling-002 + tooling-038): the
 * key-set fetch is a cost the daemon pays on the attacker's clock, so four
 * legs are pinned here —
 *
 *   1. a kid the key set does not carry gets a short-TTL NEGATIVE entry: a
 *      burst of N validate() calls for the same forged kid performs ≤1
 *      outbound fetch (counter double, no real network);
 *   2. in-flight fetches COALESCE: a re-entrant miss inside the transport
 *      attaches to the pending call instead of stacking a second one;
 *   3. the production read is BOUNDED: fetchKeys() asks the stream context
 *      for FETCH_TIMEOUT_SECONDS, which is sub-second (the loop carrying
 *      this webhook also carries the Discord heartbeat and the serve WS);
 *   4. an EMPTY appId THROWS at construction: the old `$appId !== ''`
 *      short-circuit in claimsOk accepted any bot's token for a caller that
 *      reached the class with '' — the trap is removed, the pin is negative.
 *
 * The bridge source file is required directly — the tools/tests harness runs
 * without candy-code's vendor, and JwtValidator depends on nothing but
 * ext-openssl and Closure. Same shape as ChannelBridgeConnectorReplyTest.
 */

namespace SugarCraft\Tools\Tests;

use ChannelBridge\Teams\JwtValidator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Teams/JwtValidator.php';

final class ChannelBridgeJwtFetchBoundTest extends TestCase
{
    private const APP_ID = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    private \OpenSSLAsymmetricKey $privateKey;

    private string $publicPem;

    protected function setUp(): void
    {
        $this->privateKey = \openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        \openssl_pkey_export($this->privateKey, $privatePem);
        $details = \openssl_pkey_get_details($this->privateKey);
        $b64url = static fn (string $b): string => \rtrim(\strtr(\base64_encode($b), '+/', '-_'), '=');
        $pem = JwtValidator::rsaJwkToPem(['kty' => 'RSA', 'n' => $b64url($details['rsa']['n']), 'e' => $b64url($details['rsa']['e'])]);
        if ($pem === null) {
            throw new \RuntimeException('fixture JWK did not convert to PEM');
        }
        $this->publicPem = $pem;
    }

    /**
     * A well-formed RS256 token for $kid with valid claims; the signature is
     * real so the validator always reaches pemFor() — the verdict then rides
     * the key lookup, which is exactly what these legs bound.
     *
     * @param array<string,mixed> $claims
     */
    private function sign(string $kid, array $claims = []): string
    {
        $b64 = static fn (string $b): string => \rtrim(\strtr(\base64_encode($b), '+/', '-_'), '=');
        $now = \time();
        $claims += [
            'iss' => 'https://api.botframework.com',
            'aud' => self::APP_ID,
            'exp' => $now + 600,
            'nbf' => $now - 5,
        ];
        $signed = $b64(\json_encode(['alg' => 'RS256', 'kid' => $kid])) . '.' . $b64(\json_encode($claims));
        \openssl_sign($signed, $signature, $this->privateKey, \OPENSSL_ALGO_SHA256);

        return $signed . '.' . $b64($signature);
    }

    /**
     * The known-kid happy path through the new cache shape: a kid IN the set
     * still verifies, and the positive entry is cached for the hour — the
     * negative marker must not have swallowed the hit leg.
     */
    public function testKnownKidStillVerifiesAndCachesPositively(): void
    {
        $calls = 0;
        $transport = function () use (&$calls): array {
            $calls++;

            return ['k1' => $this->publicPem];
        };
        $validator = new JwtValidator(self::APP_ID, $transport);
        $token = $this->sign('k1');

        self::assertIsArray($validator->validate($token));
        self::assertSame(1, $calls);
        self::assertIsArray($validator->validate($token), 'the hour-TTL positive entry serves the second call');
        self::assertSame(1, $calls, 'a known kid must never refetch inside its TTL');
    }

    /**
     * Leg 1: N validate() calls for one forged kid perform ≤1 outbound
     * fetch. Before this step the miss stored nothing, so every request in
     * the burst paid a synchronous HTTPS round trip.
     */
    public function testForgedKidBurstPerformsOneFetch(): void
    {
        $calls = 0;
        $transport = function () use (&$calls): array {
            $calls++;

            return ['k1' => $this->publicPem];
        };
        $validator = new JwtValidator(self::APP_ID, $transport);
        $forged = $this->sign('evil-kid');

        for ($i = 0; $i < 20; $i++) {
            self::assertNull($validator->validate($forged), 'forged kid ' . $i . ' is refused');
        }
        self::assertSame(1, $calls, 'a burst of the same unknown kid must cost exactly one key-set fetch');

        // The negative entry must not poison the kid space wholesale: a
        // genuinely known kid on the same validator still verifies (its own
        // lookup rides the same in-flight guard, not the negative marker).
        $secondCalls = 0;
        $transport2 = function () use (&$secondCalls): array {
            $secondCalls++;

            return ['k1' => $this->publicPem];
        };
        $fresh = new JwtValidator(self::APP_ID, $transport2);
        self::assertNull($fresh->validate($forged));
        self::assertSame(1, $secondCalls);
        self::assertIsArray($fresh->validate($this->sign('k1')), 'a known kid after a negative miss still fetches and verifies');
        self::assertSame(2, $secondCalls, 'the known kid refetches once — the negative entry is per-kid, not global');
    }

    /**
     * Leg 1b: the negative entry is short-TTL, and its expiry re-allows
     * exactly one refetch — a real rotation self-heals instead of freezing
     * the kid out forever. The TTL is aged down through reflection rather
     * than slept: the suite must not spend 30 wall seconds to prove a
     * cache-expiry law.
     */
    public function testNegativeEntryExpiresAndReFetchesExactlyOnce(): void
    {
        $calls = 0;
        $transport = function () use (&$calls): array {
            $calls++;

            return ['k1' => $this->publicPem];
        };
        $validator = new JwtValidator(self::APP_ID, $transport);
        $forged = $this->sign('rotated-away');
        self::assertNull($validator->validate($forged));
        self::assertSame(1, $calls);

        $cache = new \ReflectionProperty(JwtValidator::class, 'kidCache');
        $cache->setAccessible(true);
        $entries = $cache->getValue($validator);
        self::assertArrayHasKey('rotated-away', $entries, 'the miss was remembered');
        self::assertSame('', $entries['rotated-away']['pem'], 'the negative marker is the empty pem');
        $entries['rotated-away']['expires'] = \time() - 1;
        $cache->setValue($validator, $entries);

        self::assertNull($validator->validate($forged), 'an expired negative entry still refuses — the refetch says the kid is absent');
        self::assertSame(2, $calls, 'the expiry allowed exactly one refetch');
        self::assertNull($validator->validate($forged));
        self::assertSame(2, $calls, 'the refetched miss is re-negativised, not re-fetched per request');
    }

    /**
     * Leg 2: coalescing. The transport double re-enters validate() with a
     * second unknown kid while the first fetch is outstanding; the inner
     * miss must attach to the pending call (shared "not known" verdict)
     * instead of stacking a second KEYS_URL round trip.
     */
    public function testConcurrentMissesCoalesceIntoOneOutstandingFetch(): void
    {
        $calls = 0;
        $inner = null;
        $validator = null;
        $transport = function () use (&$calls, &$inner, &$validator): array {
            $calls++;
            if ($calls === 1) {
                // The re-entrant "concurrent" miss: a second request lands
                // while this fetch is outstanding. In the synchronous PHP
                // shape the only way two fetches are ever in flight at once
                // is re-entrancy through the key source, so the double drives
                // exactly that.
                $inner = $validator->validate($this->sign('kid-b'));
            }

            return [];
        };
        $validator = new JwtValidator(self::APP_ID, $transport);

        self::assertNull($validator->validate($this->sign('kid-a')), 'kid-a is refused: the pending fetch carries no key for it');
        self::assertSame(1, $calls, 'the coalescing gate is load-bearing: dropping it makes this 2');
        self::assertNull($inner, 'the attached waiter gets the safe shared verdict: not known');
    }

    /**
     * Leg 3: the production read is bounded. fetchKeys() runs the real
     * network so it cannot be exercised here; the pin is that the stream
     * context asks for the sub-second constant — the mutation of restoring
     * `'timeout' => 10` reddens both arms.
     */
    public function testProductionFetchTimeoutIsSubSecond(): void
    {
        self::assertLessThan(1.0, JwtValidator::FETCH_TIMEOUT_SECONDS, 'the discovery read must never hold the daemon loop for a second or more');

        $source = (string) \file_get_contents(__DIR__ . '/../../scripts/channel-bridge/src/Teams/JwtValidator.php');
        self::assertMatchesRegularExpression(
            '/\'timeout\'\s*=>\s*self::FETCH_TIMEOUT_SECONDS/',
            $source,
            'fetchKeys() must build its stream context from the bounded constant, not a literal',
        );
    }

    /**
     * Leg 4 (tooling-038): the constructor refuses an empty appId. The old
     * shape accepted '' and claimsOk skipped the aud comparison entirely —
     * any bot's token passed. Both production spellings already guarantee
     * non-empty (bridge.php `continue`s the account first; selfcheck passes
     * fixtures), so this is trap-removal pinned negatively.
     */
    public function testEmptyAppIdConstructionThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new JwtValidator('', static fn (): array => []);
    }

    public function testNonEmptyAppIdIsAccepted(): void
    {
        $validator = new JwtValidator(self::APP_ID, static fn (): array => []);

        self::assertInstanceOf(JwtValidator::class, $validator);
    }

    /**
     * The aud comparison is unconditional now: a foreign audience is refused
     * whether or not anything else lines up (the claims half of the
     * tooling-038 removal — the `$appId !== ''` arm is gone from claimsOk).
     */
    public function testForeignAudienceIsRefundedToNull(): void
    {
        $transport = function (): array {
            return ['k1' => $this->publicPem];
        };
        $validator = new JwtValidator(self::APP_ID, $transport);

        self::assertNull($validator->validate($this->sign('k1', ['aud' => 'other-bot-app-id'])));
        self::assertIsArray($validator->validate($this->sign('k1')), 'control: same token, our audience, passes');
    }
}
