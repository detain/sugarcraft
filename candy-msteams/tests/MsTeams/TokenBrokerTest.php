<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\MsTeams\RestException;
use CandyCode\Bundles\MsTeams\MsTeams\TokenBroker;
use CandyCode\Bundles\MsTeams\Support\Log;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeTeamsApi;
use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\Loop;

/**
 * docs/SPEC.md §8.2: the client_credentials exchange against the configurable auth base,
 * exercised over a loopback fake — mint, cache, in-flight dedupe, forced
 * re-mint, loud refusal. Never a real token endpoint.
 */
final class TokenBrokerTest extends TestCase
{
    private LoopInterface $loop;

    private FakeTeamsApi $api;

    private string $base = '';

    protected function setUp(): void
    {
        $this->loop = Loop::get();
        $this->api = new FakeTeamsApi($this->loop);
        $this->base = 'http://127.0.0.1:' . $this->api->listen();
    }

    protected function tearDown(): void
    {
        $this->api->stop();
    }

    public function testTheExchangeMintsAndRidesTheV2Form(): void
    {
        $broker = new TokenBroker(['appId' => 'a-1', 'appPassword' => 'shh', 'tenantId' => 't-9'], Log::silent(), $this->base);
        $token = null;
        $broker->token()->then(static function (string $t) use (&$token): void {
            $token = $t;
        });
        self::runFor($this->loop, 400);

        self::assertSame('bot-tok-1', $token);
        $call = $this->api->lastCallFor('/oauth2/v2.0/token', 'POST');
        self::assertIsArray($call);
        self::assertStringContainsString('grant_type=client_credentials', $call['body']);
        self::assertStringContainsString('client_id=a-1', $call['body']);
        self::assertStringContainsString('scope=https%3A%2F%2Fapi.botframework.com%2F.default', $call['body']);
        self::assertSame('/t-9/oauth2/v2.0/token', $call['path'], 'without an authTenant the authority is the tenant');
        self::assertTrue($broker->hasFreshToken());
    }

    public function testANamedAuthorityReplacesTheTenantInTheTokenPath(): void
    {
        $broker = new TokenBroker(
            ['appId' => 'a-1', 'appPassword' => 'shh', 'tenantId' => 't-9', 'authTenant' => 'botframework.com'],
            Log::silent(),
            $this->base,
        );
        $token = null;
        $broker->token()->then(static function (string $t) use (&$token): void {
            $token = $t;
        });
        self::runFor($this->loop, 400);

        self::assertSame('bot-tok-1', $token);
        $call = $this->api->lastCallFor('/oauth2/v2.0/token', 'POST');
        self::assertIsArray($call);
        self::assertSame('/botframework.com/oauth2/v2.0/token', $call['path'], 'a multi-tenant bot mints against the shared authority');
    }

    public function testTheSecondCallReusesTheCacheWithoutADial(): void
    {
        $broker = new TokenBroker(['appId' => 'a', 'appPassword' => 'p', 'tenantId' => 't'], Log::silent(), $this->base);
        $broker->token();
        $broker->token();
        self::runFor($this->loop, 400);

        self::assertSame(1, $this->api->tokensMinted);
    }

    public function testConcurrentCallsShareOneExchange(): void
    {
        $broker = new TokenBroker(['appId' => 'a', 'appPassword' => 'p', 'tenantId' => 't'], Log::silent(), $this->base);
        $first = $broker->token();
        $second = $broker->token();
        self::assertSame($first, $second, 'in-flight dedupe must hand out the same promise');
        self::runFor($this->loop, 400);
        self::assertSame(1, $this->api->tokensMinted);
    }

    public function testInvalidationForcesAFreshExchange(): void
    {
        $broker = new TokenBroker(['appId' => 'a', 'appPassword' => 'p', 'tenantId' => 't'], Log::silent(), $this->base);
        $broker->token();
        self::runFor($this->loop, 400);
        $broker->invalidate();
        self::assertFalse($broker->hasFreshToken());
        $broker->token();
        self::runFor($this->loop, 400);

        self::assertSame(2, $this->api->tokensMinted);
    }

    public function testARefusedExchangeRejectsWithoutEchoingTheSecret(): void
    {
        $broker = new TokenBroker(['appId' => 'a', 'appPassword' => 'super-secret-pw', 'tenantId' => 't'], Log::silent(), $this->base);
        $this->api->failNextWith = 401;
        $error = null;
        $broker->token()->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });
        self::runFor($this->loop, 400);

        self::assertInstanceOf(RestException::class, $error);
        self::assertStringNotContainsString('super-secret-pw', $error->getMessage());
        self::assertFalse($broker->hasFreshToken());
    }

    public function testAFailedExchangeOpensTheBackoffWindowWithOneTransportHit(): void
    {
        $now = 1_000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $broker = new TokenBroker(['appId' => 'a', 'appPassword' => 'super-secret-pw', 'tenantId' => 't'], Log::silent(), $this->base, $clock);
        $this->api->failNextWith = 401;

        $first = null;
        $broker->token()->then(null, static function (\Throwable $e) use (&$first): void {
            $first = $e;
        });
        self::runFor($this->loop, 400);
        self::assertInstanceOf(RestException::class, $first);
        self::assertSame(1, $this->tokenDials(), 'the failing exchange dialled once');

        $second = null;
        $broker->token()->then(null, static function (\Throwable $e) use (&$second): void {
            $second = $e;
        });
        self::assertNotNull($second, 'the window refuses synchronously, no pending round-trip');
        self::runFor($this->loop, 100);

        self::assertInstanceOf(RestException::class, $second);
        self::assertSame(1, $this->tokenDials(), 'inside the window the retry never dials');
        self::assertStringContainsString('in backoff', $second->getMessage());
        self::assertStringContainsString('retry after 60s', $second->getMessage(), 'a synthesized retry-after names the remaining window');
        self::assertStringNotContainsString('super-secret-pw', $second->getMessage());
        self::assertFalse($broker->hasFreshToken());
    }

    public function testTheBackoffWindowExpiresAndTheNextCallReAttempts(): void
    {
        $now = 1_000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $broker = new TokenBroker(['appId' => 'a', 'appPassword' => 'p', 'tenantId' => 't'], Log::silent(), $this->base, $clock);
        $this->api->failNextWith = 401;
        $broker->token()->then(null, static function (): void {
        });
        self::runFor($this->loop, 400);
        self::assertSame(1, $this->tokenDials());

        $now += TokenBroker::FAILURE_BACKOFF_SECONDS - 1;
        $inside = null;
        $broker->token()->then(null, static function (\Throwable $e) use (&$inside): void {
            $inside = $e;
        });
        self::assertNotNull($inside);
        self::assertSame(1, $this->tokenDials(), 'still inside the window — still no dial');

        $now += 2; // past the 60 s boundary
        $token = null;
        $broker->token()->then(static function (string $t) use (&$token): void {
            $token = $t;
        });
        self::runFor($this->loop, 400);

        self::assertSame('bot-tok-1', $token, 'the window expiring re-attempts the exchange');
        self::assertSame(2, $this->tokenDials());
        self::assertTrue($broker->hasFreshToken());

        $now += 1;
        $again = null;
        $broker->token()->then(static function (string $t) use (&$again): void {
            $again = $t;
        });
        self::assertSame('bot-tok-1', $again, 'a successful mint clears the failure window');
        self::assertSame(2, $this->tokenDials());
    }

    public function testInvalidationClearsTheBackoffWindow(): void
    {
        $now = 1_000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $broker = new TokenBroker(['appId' => 'a', 'appPassword' => 'p', 'tenantId' => 't'], Log::silent(), $this->base, $clock);
        $this->api->failNextWith = 401;
        $broker->token()->then(null, static function (): void {
        });
        self::runFor($this->loop, 400);

        $broker->invalidate();
        $token = null;
        $broker->token()->then(static function (string $t) use (&$token): void {
            $token = $t;
        });
        self::runFor($this->loop, 400);

        self::assertSame('bot-tok-1', $token, 'invalidate() is a demand to dial again immediately');
        self::assertSame(2, $this->tokenDials());
    }

    /** @return int POSTs the fake saw on the token endpoint, success or refusal */
    private function tokenDials(): int
    {
        return \count(\array_filter(
            $this->api->calls,
            static fn (array $call): bool => $call['method'] === 'POST' && \str_contains($call['path'], '/oauth2/v2.0/token'),
        ));
    }

    private static function runFor(LoopInterface $loop, int $ms): void
    {
        $timer = $loop->addTimer($ms / 1000.0, static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
        $loop->cancelTimer($timer);
    }
}
