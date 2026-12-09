<?php

declare(strict_types=1);

namespace SugarCraft\McpClient\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use PHPUnit\Framework\TestCase;
use SugarCraft\McpClient\AuthEntry;
use SugarCraft\McpClient\OAuthClientRegistration;

/**
 * P3-7 S6 MUST-FOLD (b): the OAuth refresh path has NO retry wrapper, and this
 * pins that the absence is safe rather than accidental — a refresh spend is
 * exactly-once per needing, a second look at renewed state spends nothing, and
 * a sibling process that already landed its pair makes our lock window spend
 * ZERO network calls (no double-spend of a rotating refresh token). The
 * register path cannot ride the refresh leg at all: the store class never
 * calls registerClient on itself, and the login flow calls it exactly once.
 *
 * A naive "retry refresh on failure" wrapper would double-POST a grant whose
 * refresh token is often single-use; these pins are what any future retry
 * design must survive before it may exist.
 */
final class OAuthRetrySideEffectTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mcp-oauth-retry-' . uniqid('', true);
        if (!mkdir($this->dir, 0700, true)) {
            throw new \RuntimeException('could not create the fixture directory');
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->dir);
    }

    public function testAnExpiredPairSpendsExactlyOneRefreshAndRepeatsSpendNothing(): void
    {
        $url = 'https://mcp.example.test/retry-once';
        $authPath = $this->dir . '/auth.json';
        $calls = [];
        $store = $this->retryStore($url, $authPath, $this->freshPair('tok-after-one'), $calls);

        $first = $store->validAuthFor($url);
        $this->assertNotNull($first);
        $this->assertSame('tok-after-one', $first->accessToken);

        // The renewed pair sits in the memo AND on disk; asking again (same
        // store, then a fresh store re-reading the file) must not POST again.
        $again = $store->validAuthFor($url);
        $this->assertSame('tok-after-one', $again?->accessToken);
        $this->assertCount(1, $calls);

        $secondStore = $this->retryStore($url, $authPath, $this->freshPair('must-not-be-called'), $calls);
        $this->assertSame('tok-after-one', $secondStore->validAuthFor($url)?->accessToken);
        $this->assertCount(1, $calls);

        // The one recorded call is the refresh grant itself — keyed by the
        // CACHED client, never a re-registration.
        $this->assertSame('POST', $calls[0]['request']->getMethod());
        $this->assertSame('/token', parse_url((string) $calls[0]['request']->getUri(), PHP_URL_PATH));
        parse_str((string) $calls[0]['request']->getBody(), $form);
        $this->assertSame('refresh_token', $form['grant_type'] ?? null);
        $this->assertSame('cached-client-sentinel', $form['client_id'] ?? null);
    }

    public function testASiblingThatAlreadyRenewedMakesOurLockWindowSpendNothing(): void
    {
        $url = 'https://mcp.example.test/retry-sibling';
        $authPath = $this->dir . '/auth-sibling.json';
        // The file carries a FRESH pair (a sibling's success) under the same key.
        $this->seedRow($authPath, $url, new AuthEntry(
            clientId: 'cached-client-sentinel',
            clientSecret: 'cached-secret',
            registrationAccessToken: '',
            accessToken: 'siblings-token',
            refreshToken: 'rotated-refresh',
            expiresAt: time() + 3600,
            scopes: [],
            tokenUrl: 'https://auth.example.test/token',
            registrationUrl: '',
            registrationClientUri: '',
            redirectUri: '',
        ));
        $calls = [];
        // An EMPTY mock queue: ANY network attempt throws OutOfBoundsException,
        // so "zero spend" is proven by absence of an error, not by trust.
        $store = $this->retryStore($url, $authPath, $this->freshPair('ours'), $calls, empty: true);

        $stale = new AuthEntry(
            clientId: 'cached-client-sentinel',
            clientSecret: 'cached-secret',
            registrationAccessToken: '',
            accessToken: 'our-old-token',
            refreshToken: 'our-old-refresh',
            expiresAt: 100,
            scopes: [],
            tokenUrl: 'https://auth.example.test/token',
            registrationUrl: '',
            registrationClientUri: '',
            redirectUri: '',
        );
        $refresh = new \ReflectionMethod(OAuthClientRegistration::class, 'refreshGuarded');
        $renewed = $refresh->invoke($store, $url, $stale, 'https://auth.example.test/token');

        $this->assertSame('siblings-token', $renewed->accessToken);
        $this->assertSame([], $calls);
        // The file bytes are untouched — a sibling-adopt does not rewrite.
        $raw = json_decode((string) file_get_contents($authPath), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('siblings-token', $raw[$url]['accessToken']);
    }

    public function testTheStoreClassNeverCallsRegisterOnItselfAndTheFlowRegistersExactlyOnce(): void
    {
        // Structural arm: the refresh path cannot re-register because the
        // store class contains no CALL to registerClient — only its own
        // declaration — and the login flow holds the single call site.
        $storeSource = (string) file_get_contents(__DIR__ . '/../src/OAuthClientRegistration.php');
        $flowSource = (string) file_get_contents(__DIR__ . '/../src/OAuthLoopbackFlow.php');

        $storeCalls = preg_match_all(
            '/(?<!function\s)(?:\$this\s*->|self::|static::)\s*registerClient\s*\(/',
            $storeSource
        );
        $this->assertSame(0, $storeCalls, 'the refresh path must never re-register a client');

        $flowCalls = preg_match_all('/->registerClient\s*\(/', $flowSource);
        $this->assertSame(1, $flowCalls, 'the login flow registers once, from one site');
    }

    /**
     * @param list<array{request: \Psr\Http\Message\RequestInterface}> $calls
     */
    private function retryStore(
        string $url,
        string $authPath,
        \Psr\Http\Message\ResponseInterface $pairResponse,
        array &$calls,
        bool $empty = false
    ): OAuthClientRegistration {
        if (!is_file($authPath)) {
            $this->seedRow($authPath, $url, new AuthEntry(
                clientId: 'cached-client-sentinel',
                clientSecret: 'cached-secret',
                registrationAccessToken: '',
                accessToken: 'expired-token-sentinel-' . substr($url, -6),
                refreshToken: 'rotatable-refresh',
                expiresAt: 100,
                scopes: [],
                tokenUrl: 'https://auth.example.test/token',
                registrationUrl: '',
                registrationClientUri: '',
                redirectUri: '',
            ));
        }
        $responses = $empty ? [] : [$pairResponse];
        $history = HandlerStack::create(new MockHandler($responses));
        $history->push(Middleware::history($calls));

        return new OAuthClientRegistration(
            new Client(['handler' => $history]),
            $authPath
        );
    }

    private function freshPair(string $accessToken): \Psr\Http\Message\ResponseInterface
    {
        return new \GuzzleHttp\Psr7\Response(
            200,
            ['Content-Type' => 'application/json'],
            json_encode([
                'access_token' => $accessToken,
                'refresh_token' => 'rotated-refresh',
                'expires_in' => 3600,
            ], JSON_THROW_ON_ERROR)
        );
    }

    private function seedRow(string $authPath, string $url, AuthEntry $entry): void
    {
        file_put_contents($authPath, json_encode([$url => $entry->toArray()], JSON_THROW_ON_ERROR));
    }
}
