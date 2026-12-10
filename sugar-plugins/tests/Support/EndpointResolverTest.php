<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SugarCraft\Plugins\Support\EndpointResolver;
use PHPUnit\Framework\TestCase;

/**
 * The resolver is the shared half of both channel bundles' endpoint door:
 * every override is validated before it can reach a socket, and the copy on
 * any refusal is supplied by the CALLER (each bundle owns its own wording —
 * one translates through its lang catalog, the other quotes raw English).
 * These pins therefore assert the VERDICTS and the receipts handed to the
 * caller, never the prose.
 */
final class EndpointResolverTest extends TestCase
{
    private const DEFAULT_URL = 'https://default.example/v1';

    /** @return array{0: \Closure(string,string,string):string, 1: \ArrayObject<int,array{string,string,string}>} */
    private static function receiptSink(): array
    {
        $receipts = new \ArrayObject();
        $failure = static function (string $reason, string $override, string $scheme) use ($receipts): string {
            $receipts->append([$reason, $override, $scheme]);
            return 'probe:' . $reason;
        };
        return [$failure, $receipts];
    }

    public function testAnEmptyOverrideResolvesToThePlatformDefault(): void
    {
        [$failure] = self::receiptSink();
        self::assertSame(self::DEFAULT_URL, EndpointResolver::resolve('', false, self::DEFAULT_URL, $failure));
        self::assertSame(self::DEFAULT_URL, EndpointResolver::resolve('   ', false, self::DEFAULT_URL, $failure));
    }

    /** @param array{string, bool} $case */
    #[DataProvider('acceptedOverrides')]
    public function testSecureEndpointsAreReturnedVerbatim(string $override, bool $optIn): void
    {
        [$failure] = self::receiptSink();
        self::assertSame(
            $override,
            EndpointResolver::resolve($override, $optIn, self::DEFAULT_URL, $failure),
            'a valid override must ride the wire untouched',
        );
    }

    /** @return array<string, array{string, bool}> */
    public static function acceptedOverrides(): array
    {
        return [
            'https anywhere' => ['https://proxy.example.net/api', false],
            'wss anywhere' => ['wss://gateway.example.net/', false],
            'https loopback needs no opt-in' => ['https://127.0.0.1:8443/', false],
            'http loopback with opt-in' => ['http://localhost:8080/api', true],
            'ws loopback with opt-in' => ['ws://[::1]:9000', true],
            'ws 127.0.0.1 with opt-in' => ['ws://127.0.0.1:9000', true],
        ];
    }

    /** @param array{string, string, string} $case */
    #[DataProvider('refusedOverrides')]
    public function testRefusalsHandTheCallerAReceiptAndThrowItsMessage(
        string $override,
        string $expectedReason,
        string $expectedScheme,
    ): void {
        [$failure, $receipts] = self::receiptSink();
        try {
            EndpointResolver::resolve($override, false, self::DEFAULT_URL, $failure);
            self::fail('the override must not resolve: ' . $override);
        } catch (RuntimeException $e) {
            self::assertSame('probe:' . $expectedReason, $e->getMessage(), 'the caller owns the copy');
        }
        self::assertCount(1, $receipts);
        self::assertSame([$expectedReason, $override, $expectedScheme], $receipts->getArrayCopy()[0]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function refusedOverrides(): array
    {
        return [
            'no scheme at all' => ['not a url', 'not_absolute', ''],
            'scheme-less host:port' => ['localhost:8080', 'not_absolute', ''],
            'remote plain http' => ['http://evil.example/api', 'must_be_secure', 'http'],
            'remote ws' => ['ws://evil.example/gw', 'must_be_secure', 'ws'],
            'exotic scheme' => ['ftp://discord.example/', 'must_be_secure', 'ftp'],
            'loopback http without opt-in' => ['http://127.0.0.1:8080/api', 'loopback_opt_in', 'http'],
            'loopback ws without opt-in' => ['ws://[::1]:9000', 'loopback_opt_in', 'ws'],
        ];
    }

    public function testAnEmptyHostIsRefusedAsNotAbsolute(): void
    {
        [$failure, $receipts] = self::receiptSink();
        $this->expectException(RuntimeException::class);
        try {
            EndpointResolver::resolve('https://', false, self::DEFAULT_URL, $failure);
        } finally {
            self::assertSame([['not_absolute', 'https://', '']], $receipts->getArrayCopy());
        }
    }

    public function testTheResolverNeverMutatesTheOverride(): void
    {
        [$failure] = self::receiptSink();
        $override = '  https://proxy.example.net/api  ';
        self::assertSame(
            'https://proxy.example.net/api',
            EndpointResolver::resolve($override, false, self::DEFAULT_URL, $failure),
            'the trim is for parsing; the resolved value must be the trimmed override',
        );
    }

    /** @param array{string, bool} $case */
    #[DataProvider('loopbackHosts')]
    public function testLoopbackRecognition(string $host, bool $expected): void
    {
        self::assertSame($expected, EndpointResolver::isLoopback($host));
    }

    /** @return array<string, array{string, bool}> */
    public static function loopbackHosts(): array
    {
        return [
            'localhost' => ['localhost', true],
            'LOCALHOST case folds' => ['LOCALHOST', true],
            'bracketed ::1' => ['[::1]', true],
            'bare ::1' => ['::1', true],
            '127 host' => ['127.0.0.7', true],
            '127 with whitespace brackets' => [' [127.1.2.3] ', true],
            'remote host' => ['example.com', false],
            'lookalike digits' => ['1273456', false],
            'prefix lookalike' => ['127.example.com', false],
            'empty' => ['', false],
        ];
    }
}
