<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\MsTeams\Jwk;
use CandyCode\Bundles\MsTeams\MsTeams\JwtException;
use CandyCode\Bundles\MsTeams\MsTeamsChannel;
use CandyCode\Bundles\MsTeams\Support\Log;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;

/**
 * candy-msteams-006: the cold JWKS roster dial must never keep a webhook
 * request waiting on the network. These pins drive the roster provider
 * through its transport seam — nothing here dials a real host, and the
 * deferred fetch is only completed by running an owned loop, never by the
 * request path itself.
 */
final class RosterFetchTest extends TestCase
{
    /** kid published by {@see rosterBody()}. */
    private const KID = 'kid-s12';

    private static function rosterBody(string $kid = self::KID): string
    {
        $pair = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($pair, 'openssl must hand out an RSA fixture key');
        $details = openssl_pkey_get_details($pair);
        self::assertIsArray($details);

        return (string) json_encode(['keys' => [Jwk::fromPublicKey($details['key'], $kid)]]);
    }

    /**
     * Reach the channel's private roster provider with an owned loop and a
     * fake transport; a bare channel is enough — only the closure runs here.
     *
     * @param (callable(string): string)|null $transport
     */
    private static function provider(MsTeamsChannel $channel, string $url, StreamSelectLoop $loop, ?callable $transport): \Closure
    {
        $method = new \ReflectionMethod(MsTeamsChannel::class, 'rosterProvider');

        return $method->invoke($channel, $url, $loop, $transport);
    }

    /** @param list<string> $lines captured JSON log lines */
    private static function loggingChannel(array &$lines): MsTeamsChannel
    {
        $channel = new MsTeamsChannel();
        $property = new \ReflectionProperty(MsTeamsChannel::class, 'log');
        $property->setValue($channel, new Log(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        return $channel;
    }

    /** @return list<array<string,mixed>> decoded capture of {@see loggingChannel()} */
    private static function events(array $lines): array
    {
        return array_map(static fn (string $line): array => (array) json_decode($line, true), $lines);
    }

    public function testColdHttpRosterRefusesWithoutAwaitingTheNetwork(): void
    {
        $body = self::rosterBody();
        $calls = 0;
        $transport = static function (string $url) use ($body, &$calls): string {
            ++$calls;

            return $body;
        };
        $loop = new StreamSelectLoop();
        $roster = self::provider(new MsTeamsChannel(), 'https://keys.invalid/.well-known/keys', $loop, $transport);

        try {
            $roster();
            self::fail('a cold http roster must refuse instead of awaiting the network');
        } catch (JwtException $e) {
            self::assertSame('roster', $e->reason, 'the refusal rides the existing roster channel');
        }
        self::assertSame(0, $calls, 'the request path returned before the transport ran');

        $loop->run();
        self::assertSame(1, $calls, 'the deferred tick performed exactly one dial');

        $keys = $roster();
        self::assertSame([self::KID], array_keys($keys), 'the deferred fetch populated the roster');
        self::assertStringStartsWith('-----BEGIN', (string) $keys[self::KID]);

        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($keys, $roster());
        }
        self::assertSame(1, $calls, 'a warm roster never re-dials');
    }

    public function testABootWarmupLeavesTheFirstRequestServed(): void
    {
        $body = self::rosterBody();
        $calls = 0;
        $transport = static function (string $url) use ($body, &$calls): string {
            ++$calls;

            return $body;
        };
        $loop = new StreamSelectLoop();
        $roster = self::provider(new MsTeamsChannel(), 'https://keys.invalid/.well-known/keys', $loop, $transport);

        // The boot warm-up: its cold refusal is expected and only queues the dial.
        try {
            $roster();
        } catch (JwtException) {
        }
        $loop->run();

        $keys = $roster();
        self::assertSame([self::KID], array_keys($keys), 'the first request after boot finds the roster loaded');
        self::assertSame(1, $calls, 'one dial, made at boot, before any request');
    }

    public function testFailedBackgroundFetchStaysClosedAndAnnounces(): void
    {
        $lines = [];
        $transport = static fn (string $url): string => throw new \RuntimeException('dns exploded');
        $loop = new StreamSelectLoop();
        $roster = self::provider(self::loggingChannel($lines), 'https://keys.invalid/keys', $loop, $transport);

        try {
            $roster();
            self::fail('the cold request must refuse');
        } catch (JwtException $e) {
            self::assertSame('roster', $e->reason);
        }

        $loop->run();

        $names = array_column(self::events($lines), 'event');
        self::assertContains('channels.msteams.jwks_roster_fetch_failed', $names, 'the failed dial is loud in the log');
        self::assertStringContainsString('dns exploded', implode("\n", $lines));

        try {
            $roster();
            self::fail('a failed fetch must never populate the roster');
        } catch (JwtException $e) {
            self::assertSame('roster', $e->reason, 'fail-closed: still refusing after the failed dial');
        }
    }

    public function testOversizedRosterBodyIsRefused(): void
    {
        $lines = [];
        $transport = static fn (string $url): string => self::rosterBody() . str_repeat(' ', 1_100_000);
        $loop = new StreamSelectLoop();
        $roster = self::provider(self::loggingChannel($lines), 'https://keys.invalid/keys', $loop, $transport);

        try {
            $roster();
            self::fail('the cold request must refuse');
        } catch (JwtException $e) {
            self::assertSame('roster', $e->reason);
        }

        $loop->run();

        $names = array_column(self::events($lines), 'event');
        self::assertContains('channels.msteams.jwks_roster_fetch_failed', $names);
        self::assertStringContainsString('byte cap', implode("\n", $lines), 'the cap is the named cause');

        try {
            $roster();
            self::fail('an over-cap body must never populate the roster');
        } catch (JwtException $e) {
            self::assertSame('roster', $e->reason);
        }
    }

    public function testFileUrlMirrorReadsInlineWithoutTheLoop(): void
    {
        $keysFile = sys_get_temp_dir() . '/s12-keys-' . getmypid() . '-' . uniqid('', true) . '.json';
        file_put_contents($keysFile, self::rosterBody('kid-file'));

        try {
            $loop = new StreamSelectLoop();
            $roster = self::provider(new MsTeamsChannel(), 'file://' . $keysFile, $loop, null);

            $keys = $roster();
            self::assertSame(['kid-file'], array_keys($keys), 'a local mirror answers in-request, no stall possible');
            self::assertStringStartsWith('-----BEGIN', (string) $keys['kid-file']);
        } finally {
            @unlink($keysFile);
        }
    }
}
