<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Lang;

/**
 * Host/IP SSRF deny-list coverage for ImageSource::fromUrl().
 *
 * #1325 hardened the scheme only; a same-scheme (or direct) http request to a
 * private / cloud-metadata IP was still reachable. These tests prove the
 * host/IP deny-list rejects such targets BEFORE any fetch, resolves ALL of a
 * host's addresses to defeat DNS-rebinding (via an injected resolver, so no
 * real network is touched), and honours the opt-in allow-list seam.
 *
 * @covers \SugarCraft\Image\ImageSource
 */
final class ImageSourceSsrfIpTest extends TestCase
{
    protected function tearDown(): void
    {
        // Never leak the test resolver into another test.
        ImageSource::overrideHostResolver(null);
        parent::tearDown();
    }

    // ---- literal-IP deny-list (network-free) ----------------------------

    public function testBlocksDirectRequestToMetadataIp(): void
    {
        try {
        ImageSource::fromUrl('http://169.254.169.254/latest/meta-data/');
            $this->fail('the metadata IP must be refused');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.url_host_blocked', ['host' => '169.254.169.254', 'ip' => '169.254.169.254']), $failure->getMessage());
        }
    }

    public function testBlocksDirectRequestToLoopback(): void
    {
        try {
        ImageSource::fromUrl('http://127.0.0.1:9/x');
            $this->fail('loopback must be refused');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.url_host_blocked', ['host' => '127.0.0.1', 'ip' => '127.0.0.1']), $failure->getMessage());
        }
    }

    public function testBlocksDirectRequestToRfc1918(): void
    {
        try {
        ImageSource::fromUrl('http://10.0.0.5/x');
            $this->fail('RFC-1918 must be refused');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.url_host_blocked', ['host' => '10.0.0.5', 'ip' => '10.0.0.5']), $failure->getMessage());
        }
    }

    public function testBlocksDirectRequestToLinkLocalRange(): void
    {
        // Any 169.254/16 address, not just the metadata IP.
        try {
            ImageSource::fromUrl('http://169.254.10.20/x');
            $this->fail('the whole link-local range must be refused');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.url_host_blocked', ['host' => '169.254.10.20', 'ip' => '169.254.10.20']), $failure->getMessage());
        }
    }

    public function testBlocksIpv6Loopback(): void
    {
        try {
        ImageSource::fromUrl('http://[::1]:9/x');
            $this->fail('IPv6 loopback must be refused');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.url_host_blocked', ['host' => '::1', 'ip' => '::1']), $failure->getMessage());
        }
    }

    // ---- embedded-address translators (finding 102) -----------------------

    /**
     * @return array<string, array{string, bool}>
     */
    public static function embeddedAddressMatrix(): array
    {
        // The 'nat64 public' and 'mapped public' verdicts follow the host's
        // filter_var reserved table, not src: PHP's SSRF hardening added
        // 64:ff9b::/96, and RFC 6890 calls ::ffff:0:0/96 (IPv4-mapped)
        // reserved, so on newer hosts the OUTER spelling is refused whatever
        // the embedded quad says, while older tables keep it public and the
        // row remains the genuine unwrap pin. Probe with the guard's exact
        // tail-filter call — the same final filter_var the src verdict ends
        // on once the public tail candidate clears — so the battery is honest
        // on either arm (NAT64: CI drift 2026-11-13, jobs
        // 81240709/83122655/81601034; mapped: run 43553284139, jobs
        // 132322073983/132323577227/132322397310 — '::ffff:8.8.8.8 (mapped
        // public) verdict drifted' true and 'over-blocked'). The unwrap legs
        // themselves are pinned host-independently by the two companion tests
        // below, which is what keeps a deleted NAT64- or mapped-candidate leg
        // visible even on hosts whose reserved table swallows the whole outer
        // /96 and would make each gate-level row pass vacuously.
        $nat64OuterReserved = filter_var(
            '64:ff9b::8.8.8.8',
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false;
        $mappedOuterReserved = filter_var(
            '::ffff:8.8.8.8',
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false;

        return [
            // NAT64 well-known 64:ff9b::/96 — a private v4 is refused.
            'nat64 loopback' => ['64:ff9b::7f00:1', true],
            'nat64 rfc1918' => ['64:ff9b::10.0.0.1', true],
            'nat64 metadata' => ['64:ff9b::169.254.169.254', true],
            'nat64 public' => ['64:ff9b::8.8.8.8', $nat64OuterReserved],
            // 6to4 2002::/16 — the embedded v4 lives right after 2002.
            '6to4 loopback' => ['2002:7f00:1::', true],
            '6to4 rfc1918' => ['2002:0a00:0001::', true],
            '6to4 link-local' => ['2002:a9fe:a9fe::', true],
            '6to4 public' => ['2002:0808:0808::', false],
            // Teredo 2001::/32 — BOTH spellings of the tail, and a REAL
            // server/customer mid-word (all-zero middles are the naive
            // text form only).
            'teredo naive loopback' => ['2001::7f00:1', true],
            'teredo rfc4364 loopback' => ['2001:0:1111:2222::a0fe:fffe', true],
            'teredo rfc4364 public' => ['2001::d7f6:f7f7', false],
            'teredo naive public' => ['2001::808:808', false],
            // The family the guard already knew about.
            'mapped loopback' => ['::ffff:127.0.0.1', true],
            'mapped public' => ['::ffff:8.8.8.8', $mappedOuterReserved],
            // Semantics the finding must NOT disturb.
            'unspecified' => ['::', true],
            'v6 loopback' => ['::1', true],
            'v6 link-local' => ['fe80::1', true],
            'v6 ula' => ['fc00::1', true],
            'v6 public google dns' => ['2001:4860:4860::8888', false],
            'v4 this-network' => ['0.0.0.0', true],
            'v4 metadata' => ['169.254.169.254', true],
            'v4 cgnat' => ['100.64.0.1', true],
            'v4 public' => ['93.184.216.34', false],
            '6to4 all-zero embed' => ['2002::', true],
            'nat64 all-zero embed' => ['64:ff9b::', true],
            'teredo all-zero embed' => ['2001::', true],
        ];
    }

    /**
     * @param array<string, array{string, bool}> $matrix
     */
    public static function assertEmbeddedAddressMatrix(array $matrix): void
    {
        $gate = new \ReflectionMethod(ImageSource::class, 'isPrivateOrReservedIp');
        $gate->setAccessible(true);

        foreach ($matrix as $label => [$ip, $blocked]) {
            self::assertSame(
                $blocked,
                (bool) $gate->invoke(null, $ip),
                "{$ip} ({$label}) verdict drifted",
            );
        }
    }

    public function testTheEmbeddedAddressBatteryIsOrderFreeAcrossEveryFamily(): void
    {
        // One gate call must reach the same verdict whether the private v4
        // arrives as a bare quad or smuggled through ::ffff:, NAT64, 6to4
        // or either Teredo spelling — and the unrelated v6 ranges keep
        // their pre-finding semantics untouched.
        self::assertEmbeddedAddressMatrix(self::embeddedAddressMatrix());
    }

    public function testNat64TailQuadIsUnwrappedRegardlessOfTheHostFilterTable(): void
    {
        // Host-independent companion to the probe-driven 'nat64 public' row:
        // the byte math of the unwrap leg is pure src (no filter_var tail
        // verdict involved), so pinning the candidate extraction directly
        // keeps a NAT64-candidate regression RED on every host — including
        // ones whose reserved table swallows the whole /96 and would make
        // each gate-level row pass vacuously (see embeddedAddressMatrix()).
        $packed = inet_pton('64:ff9b::8.8.8.8');
        $this->assertIsString($packed);

        $unwrap = new \ReflectionMethod(ImageSource::class, 'embeddedV4Candidates');
        $unwrap->setAccessible(true);

        $this->assertSame(['8.8.8.8'], $unwrap->invoke(null, $packed));
    }

    public function testMappedTailQuadIsUnwrappedRegardlessOfTheHostFilterTable(): void
    {
        // Mapped-family companion to the NAT64 pin above (2026-11-14, F17):
        // hosts whose reserved table refuses ::ffff:0:0/96 outright (RFC 6890
        // calls IPv4-mapped reserved — the same SSRF-hardening family as the
        // 64:ff9b::/96 leg) block EVERY mapped row at the outer spelling, so
        // the gate-level battery can no longer witness a deleted ::ffff
        // candidate leg there. The byte math pinned below is pure src (no
        // filter_var verdict involved), so a regression in the mapped
        // str_starts_with leg reddens HERE on every host — including the CI
        // arms where each outer-reserved matrix row is vacuous.
        $packed = inet_pton('::ffff:8.8.8.8');
        $this->assertIsString($packed);

        $unwrap = new \ReflectionMethod(ImageSource::class, 'embeddedV4Candidates');
        $unwrap->setAccessible(true);

        $this->assertSame(['8.8.8.8'], $unwrap->invoke(null, $packed));
    }

    public function testEmbeddedPrivateAddressesAreRefusedEndToEnd(): void
    {
        foreach (self::embeddedAddressMatrix() as [$ip, $blocked]) {
            if (!$blocked) {
                continue;
            }

            try {
                ImageSource::fromUrl("http://[{$ip}]:9/x");
                $this->fail("{$ip} must be refused by the guard");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('blocked private/reserved address', $e->getMessage());
            }
        }
    }

    public function testEmbeddedPublicAddressesStillReachTransport(): void
    {
        foreach (self::embeddedAddressMatrix() as [$ip, $blocked]) {
            if ($blocked) {
                continue;
            }

            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                continue; // v4 accepts are the pre-existing battery's job
            }

            try {
                ImageSource::fromUrl("http://[{$ip}]:9/x");
                $this->fail("{$ip} should not have completed");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringNotContainsString(
                    'blocked private/reserved address',
                    $e->getMessage(),
                    "{$ip} over-blocked",
                );
            } catch (\Throwable) {
                // Transport failure — the guard let it through, as intended.
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- allow-list bypass ----------------------------------------------

    public function testAllowListBypassesGuardForLoopback(): void
    {
        // Allow-listing loopback lets the request past the SSRF guard; it then
        // fails at the transport layer (nothing is listening on port 1) with a
        // DIFFERENT error — proving the guard was bypassed, not that it fired.
        try {
            ImageSource::fromUrl('http://127.0.0.1:1/x', allowedHosts: ['127.0.0.1']);
            $this->fail('Expected a transport failure once the guard is bypassed');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('blocked private/reserved', $e->getMessage());
            $this->assertStringContainsString('Failed to fetch image from URL', $e->getMessage());
        }
    }

    // ---- DNS-rebinding (injected resolver, network-free) ----------------

    public function testBlocksDnsRebindingToMetadataIp(): void
    {
        // A public-looking host that resolves to the metadata IP must be
        // rejected before any fetch — the DNS-rebinding case that a literal
        // scheme/host string check would miss.
        ImageSource::overrideHostResolver(
            static fn (string $h): array => $h === 'rebind.invalid' ? ['169.254.169.254'] : [],
        );

        try {
        ImageSource::fromUrl('http://rebind.invalid/latest/meta-data/');
            $this->fail('a rebinding host must be refused before any fetch');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.url_host_blocked', ['host' => 'rebind.invalid', 'ip' => '169.254.169.254']), $failure->getMessage());
        }
    }

    public function testBlocksWhenAnyResolvedAddressIsPrivate(): void
    {
        // Resolving ALL addresses matters: one public + one private must still
        // be rejected (an attacker can add a private A record).
        ImageSource::overrideHostResolver(
            static fn (string $h): array => $h === 'mixed.invalid' ? ['93.184.216.34', '10.0.0.1'] : [],
        );

        try {
        ImageSource::fromUrl('http://mixed.invalid/x');
            $this->fail('one private answer among public ones must be refused');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.url_host_blocked', ['host' => 'mixed.invalid', 'ip' => '10.0.0.1']), $failure->getMessage());
        }
    }

    public function testBlocksIpv4MappedIpv6MetadataAddress(): void
    {
        // ::ffff:169.254.169.254 must be unwrapped and rejected too.
        ImageSource::overrideHostResolver(
            static fn (string $h): array => ['::ffff:169.254.169.254'],
        );

        try {
        ImageSource::fromUrl('http://mapped.invalid/x');
            $this->fail('the mapped v6 metadata address must be unwrapped and refused');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.url_host_blocked', ['host' => 'mapped.invalid', 'ip' => '::ffff:169.254.169.254']), $failure->getMessage());
        }
    }

    public function testUnresolvableHostFailsClosed(): void
    {
        // A host that resolves to nothing is rejected rather than fetched — it
        // could rebind to an internal address between check and fetch.
        ImageSource::overrideHostResolver(static fn (string $h): array => []);

        try {
            ImageSource::fromUrl('http://nowhere.invalid/x');
            $this->fail('an unresolvable host must fail closed, never fetch');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.url_host_unresolved', ['host' => 'nowhere.invalid']), $failure->getMessage());
        }
    }

    public function testAllowListWinsOverPrivateResolution(): void
    {
        // The allow-list is an explicit trust decision: it bypasses the guard
        // even when the host resolves to a private address. The request then
        // fails at transport (the name does not really resolve) — not on the
        // SSRF guard.
        ImageSource::overrideHostResolver(static fn (string $h): array => ['127.0.0.1']);

        try {
            ImageSource::fromUrl('http://internal.invalid:1/x', allowedHosts: ['internal.invalid']);
            $this->fail('Expected a transport failure once the guard is bypassed');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('blocked private/reserved', $e->getMessage());
        }
    }

    public function testPublicHostResolutionIsNotBlocked(): void
    {
        // A host resolving only to public addresses passes the guard and then
        // fails at transport (the name does not really resolve) — confirming
        // the guard does not over-block legitimate public targets.
        ImageSource::overrideHostResolver(static fn (string $h): array => ['93.184.216.34']);

        try {
            ImageSource::fromUrl('http://public.invalid:1/x');
            $this->fail('Expected a transport failure past the guard');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('blocked private/reserved', $e->getMessage());
            $this->assertStringContainsString('Failed to fetch image from URL', $e->getMessage());
        }
    }
}
