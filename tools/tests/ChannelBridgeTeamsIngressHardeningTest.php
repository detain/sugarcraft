<?php

declare(strict_types=1);

/**
 * tooling-STEP-04 witness for the Teams ingress hardening (tooling-003 +
 * tooling-006): the pre-auth body ceiling and the connector-send host
 * allowlist.
 *
 * HARNESS SHAPE. The tools-guards job runs this directory with a bare
 * phpunit PHAR — no composer vendor, so no react classes at runtime (same
 * constraint and same idiom as ChannelBridgeJwtFetchBoundTest: pure statics
 * carry the decisions, source-shape pins carry the wiring). The live HTTP
 * drive — oversized pre-auth body answered 413 before the handler, framed
 * middleware stream, attacker-host send refused with zero dials — runs in
 * the bridge's own selfcheck.php, which executes with candy-code's vendor.
 *
 * MUTATION CONTRACT this file is written to satisfy: neutering either guard
 * reddens an arm here — dropping the chain entry or the gate call fails the
 * wiring pins; flipping either comparison fails the tables.
 */

namespace SugarCraft\Tools\Tests;

use ChannelBridge\Teams\ConnectorApi;
use ChannelBridge\Teams\LimitBodySize;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Teams/ConnectorApi.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Teams/LimitBodySize.php';

final class ChannelBridgeTeamsIngressHardeningTest extends TestCase
{
    private const FOUR_MIB = 4_194_304;

    // ── tooling-003: the body-size decision core ───────────────────────

    /**
     * @return array<string, array{0: ?int, 1: bool}>
     */
    public static function declaredLengthProvider(): array
    {
        return [
            'chunked (no declared length) is not oversized' => [null, false],
            'zero-length body' => [0, false],
            'exactly at the ceiling is accepted' => [self::FOUR_MIB, false],
            'one byte past the ceiling is refused' => [self::FOUR_MIB + 1, true],
            'a gigabyte flood is refused' => [1_073_741_824, true],
        ];
    }

    /**
     * @dataProvider declaredLengthProvider
     */
    public function testOversizedDecisionIsStrictPastTheCeiling(?int $declared, bool $expected): void
    {
        self::assertSame($expected, LimitBodySize::oversized($declared, self::FOUR_MIB));
    }

    public function testLimitBodySizeRejectsANonPositiveCeiling(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new LimitBodySize(0);
    }

    // ── tooling-003: the ingress wiring ────────────────────────────────

    public function testWebhookChainGatesTheBodyAheadOfTheHandler(): void
    {
        $source = (string) \file_get_contents(__DIR__ . '/../../scripts/channel-bridge/src/Teams/TeamsAdapter.php');

        // The chain, in order: streaming marker (opts out of the ini-derived
        // default buffering), the 413 gate, the bounded buffer, then the
        // handler. A neutered guard drops or reorders one of these legs.
        self::assertMatchesRegularExpression(
            '/new HttpServer\(\s*'
            . 'new StreamingRequestMiddleware\(\),\s*'
            . 'new LimitBodySize\(self::MAX_BODY_BYTES\),\s*'
            . 'new RequestBodyBufferMiddleware\(self::MAX_BODY_BYTES\),\s*'
            . '\$handler,?\s*\)/',
            $source,
            'listen() must build HttpServer with the body gate and the bounded buffer ahead of the handler',
        );
        self::assertMatchesRegularExpression(
            '/private const MAX_BODY_BYTES = 4_194_304;/',
            $source,
            'the ceiling is the 4 MiB the strlen check always intended',
        );
        // Defense-in-depth law (the finding's own): the handler-side strlen
        // check survives the transport gate, and reads the same constant.
        self::assertStringContainsString(
            '\strlen($raw) > self::MAX_BODY_BYTES',
            $source,
            'the post-buffer strlen 413 arm must be kept as defense-in-depth',
        );
    }

    // ── tooling-006: the connector-send host allowlist ─────────────────

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function serviceUrlProvider(): array
    {
        return [
            'real Teams SMB host' => ['https://smb.botframework.com', true],
            'real Teams host with path' => ['https://smb.botframework.com/', true],
            'apex of the trusted domain' => ['https://botframework.com', true],
            'skype subdomain' => ['https://nordisch.skype.com', true],
            'uppercase host' => ['https://SMB.BOTFRAMEWORK.COM', true],
            'trusted host with port' => ['https://smb.botframework.com:8443', true],
            'plaintext is refused' => ['http://smb.botframework.com', false],
            'local emulator is refused' => ['http://localhost:3978', false],
            'attacker host is refused' => ['https://evil.example', false],
            'suffix look-alike is refused' => ['https://smb.botframework.com.evil.example', false],
            'prefix look-alike is refused' => ['https://evilbotframework.com', false],
            'bare substring is refused' => ['https://notbotframework.com', false],
            'userinfo look-alike is refused' => ['https://smb.botframework.com@evil.example', false],
            'path look-alike is refused' => ['https://evil.example/https://smb.botframework.com', false],
            'empty url is refused' => ['', false],
            'schemeless url is refused' => ['smb.botframework.com', false],
            'malformed url is refused' => ['https://[::1', false],
            'loopback https is refused' => ['https://127.0.0.1:3978', false],
        ];
    }

    /**
     * @dataProvider serviceUrlProvider
     */
    public function testConnectorSendAllowlistDecidesOnSchemeAndHost(string $url, bool $trusted): void
    {
        self::assertSame($trusted, ConnectorApi::isTrustedServiceUrl($url));
    }

    public function testSendActivityGatesBeforeTheTokenFetchAndNeverRewritesTheDial(): void
    {
        $source = (string) \file_get_contents(__DIR__ . '/../../scripts/channel-bridge/src/Teams/ConnectorApi.php');

        $gatePos = \strpos($source, 'self::isTrustedServiceUrl($serviceUrl)');
        $tokenPos = \strpos($source, '$this->tokens->token()');
        self::assertNotFalse($gatePos, 'sendActivity must consult the host allowlist');
        self::assertNotFalse($tokenPos, 'fixture: the token fetch must still exist');
        // The refusal must precede the credential: between the gate call and
        // the token fetch sits no dial, so an off-allowlist send costs zero
        // requests (and the bot bearer never leaves the process).
        self::assertLessThan($tokenPos, $gatePos, 'the allowlist gate must run before the token fetch');
        self::assertStringContainsString(
            'if (!self::isTrustedServiceUrl($serviceUrl)) {',
            $source,
            'the gate must be a refusal arm, not advisory',
        );
        self::assertStringContainsString(
            "return \\React\\Promise\\reject(new \\RuntimeException('connector send refused: untrusted serviceUrl host'));",
            $source,
            'the gate must answer with a rejected promise, not a throw past the promise contract',
        );
        // Allowlisted sends ride the byte-identical URL: the gate only
        // refuses, it never rewrites what post() is dialed at.
        self::assertStringContainsString(
            "\\rtrim(\$serviceUrl, '/') . '/v3/conversations/'",
            $source,
            'the dialed URL must still be built from the reference serviceUrl unchanged',
        );
    }
}
