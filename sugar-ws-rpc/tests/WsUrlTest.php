<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\WsUrl;

final class WsUrlTest extends TestCase
{
    public function testParsesPlainUrlWithDefaults(): void
    {
        $url = WsUrl::parse('ws://example.com/rpc');

        self::assertSame('ws', $url->scheme());
        self::assertSame('example.com', $url->host());
        self::assertSame(80, $url->port());
        self::assertSame('/rpc', $url->path());
        self::assertNull($url->query());
        self::assertFalse($url->isSecure());
    }

    public function testSecureUrlDefaultsToPort443(): void
    {
        $url = WsUrl::parse('wss://example.com/');

        self::assertSame(443, $url->port());
        self::assertTrue($url->isSecure());
        self::assertSame('/', $url->path());
    }

    public function testAuthorityOmitsTheDefaultPort(): void
    {
        self::assertSame('example.com', WsUrl::parse('ws://example.com/x')->authority());
        self::assertSame('example.com:8080', WsUrl::parse('ws://example.com:8080/x')->authority());
        self::assertSame('example.com:8443', WsUrl::parse('wss://example.com:8443/x')->authority());
        self::assertSame('example.com', WsUrl::parse('wss://example.com/x')->authority());
    }

    public function testHostAuthorityIsTheBracketsOnlyHostView(): void
    {
        self::assertSame('example.com', WsUrl::parse('ws://example.com/')->hostAuthority());
        self::assertSame('[::1]', WsUrl::parse('ws://[::1]:9000/x')->hostAuthority());
    }

    public function testResourceCarriesPathAndQuery(): void
    {
        $url = WsUrl::parse('wss://example.com:9443/ws?token=abc');

        self::assertSame('/ws?token=abc', $url->resource());
        self::assertSame('token=abc', $url->query());
    }

    public function testEmptyPathBecomesSlash(): void
    {
        self::assertSame('/', WsUrl::parse('ws://example.com')->path());
        self::assertSame('/', WsUrl::parse('ws://example.com/')->path());
    }

    public function testHostIsLowercased(): void
    {
        self::assertSame('example.com', WsUrl::parse('ws://EXAMPLE.com/')->host());
    }

    public function testOriginCombinesSchemeHostPort(): void
    {
        self::assertSame('ws://example.com', WsUrl::parse('ws://example.com/x')->origin());
        self::assertSame('wss://example.com:9000', WsUrl::parse('wss://example.com:9000/x')->origin());
    }

    public function testRoundTripsThroughUrl(): void
    {
        $original = 'wss://example.com:9000/ws?x=1';

        self::assertSame($original, WsUrl::parse($original)->url());
    }

    public function testEqualsComparesParsedForms(): void
    {
        self::assertTrue(WsUrl::parse('ws://example.com/a')->equals(WsUrl::parse('ws://example.com/a')));
        self::assertFalse(WsUrl::parse('ws://example.com/a')->equals(WsUrl::parse('ws://example.com/b')));
        self::assertFalse(WsUrl::parse('ws://example.com/a')->equals(WsUrl::parse('wss://example.com/a')));
    }

    public function testRefusesHttpScheme(): void
    {
        $this->expectParseException('scheme');

        WsUrl::parse('http://example.com/');
    }

    public function testRefusesUserinfo(): void
    {
        $this->expectParseException('header');

        WsUrl::parse('ws://user:pass@example.com/');
    }

    public function testStripsFragment(): void
    {
        $url = WsUrl::parse('ws://example.com/x#top');

        self::assertSame('/x', $url->path());
        self::assertStringNotContainsString('#', $url->url());
    }

    public function testRefusesNakedIpv6AndAcceptsBracketed(): void
    {
        try {
            WsUrl::parse('ws://::1:9000/ws');
            self::fail('expected a refusal for the unbracketed IPv6 form');
        } catch (InvalidArgumentException $failure) {
            self::assertStringContainsString('bracket', $failure->getMessage());
        }

        $url = WsUrl::parse('ws://[::1]:8090/ws');
        self::assertSame('::1', $url->host());
        self::assertSame(8090, $url->port());
    }

    public function testRefusesOutOfRangePorts(): void
    {
        try {
            WsUrl::parse('ws://example.com:0/');
            self::fail('expected port 0 to be refused');
        } catch (InvalidArgumentException) {
            $this->expectNotToPerformAssertions();
        }
    }

    public function testRefusesNonWsSchemesAndGarbage(): void
    {
        $refused = 0;
        foreach (['ftp://example.com/', 'not a url', 'ws://', ''] as $candidate) {
            try {
                WsUrl::parse($candidate);
                self::fail('expected ' . var_export($candidate, true) . ' to be refused');
            } catch (InvalidArgumentException $failure) {
                $refused++;
                self::assertNotSame('', $failure->getMessage(), 'every refusal names its reason');
            }
        }

        self::assertSame(4, $refused, 'every shape must be refused loudly');
    }

    private function expectParseException(string $needle): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($needle, '/') . '/i');
    }
}
