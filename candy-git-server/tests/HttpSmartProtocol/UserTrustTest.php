<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests\HttpSmartProtocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\GitServer\Config;
use SugarCraft\GitServer\HttpSmartProtocol\Server;
use SugarCraft\GitServer\Repo;
use SugarCraft\GitServer\User;

/**
 * Regression coverage for the X-CandyGitServer-User impersonation fix: the
 * header is trusted only when the configured trust mode's check passes,
 * fail-closed by default.
 *
 * @covers \SugarCraft\GitServer\HttpSmartProtocol\Server
 */
final class UserTrustTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = \sys_get_temp_dir() . '/user-trust-test-' . \uniqid();
        \mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    private function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @\rmdir($item->getPathname());
            } else {
                @\unlink($item->getPathname());
            }
        }
        @\rmdir($dir);
    }

    /**
     * Build a Server from an inline http-config YAML fragment and register
     * an admin user 'alice' plus a private repo (so trusting the header
     * actually flips access).
     */
    private function makeServer(string $httpYaml): Server
    {
        $dir = $this->tmpDir . '/' . \uniqid('cfg', true);
        \mkdir($dir, 0755, true);
        \file_put_contents($dir . '/config.yaml', "http: { {$httpYaml} }\n");
        $config = Config::load($dir . '/config.yaml');

        $server = new Server($config);
        $server->registerUser(User::new('alice')->withAdmin(true));

        $repoPath = $dir . '/private.git';
        \mkdir($repoPath, 0755, true);
        \exec('git init --bare ' . \escapeshellarg($repoPath) . ' 2>/dev/null');
        $server->registerRepo(Repo::new('private.git', $repoPath)->withPrivate(true));

        return $server;
    }

    /** Invoke the private trust-decision method without a live socket. */
    private function resolveTrustedUser(Server $server, array $headers, ?string $peerIp): ?User
    {
        $m = new \ReflectionMethod($server, 'resolveTrustedUser');
        $m->setAccessible(true);
        /** @var User|null $result */
        $result = $m->invoke($server, $headers, $peerIp);
        return $result;
    }

    private function sign(string $username, string $secret): string
    {
        return Server::mintUserToken($username, \time() + 60, $secret);
    }

    // -------------------------------------------------------------------------
    // off (default) — the header is ignored entirely
    // -------------------------------------------------------------------------

    public function testOffModeIgnoresUserHeaderEvenWithValidUsername(): void
    {
        $server = $this->makeServer('user_trust_mode: "off"');

        $this->assertNull(
            $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], '10.0.0.1')
        );
    }

    public function testDefaultModeIsOffAndFailsClosed(): void
    {
        // No trust config at all → default 'off'.
        $server = $this->makeServer('public_url: "http://127.0.0.1"');

        $this->assertNull(
            $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], '127.0.0.1')
        );
    }

    public function testOffModeDeniesPrivateRepoThroughHandleRequest(): void
    {
        $server = $this->makeServer('user_trust_mode: "off"');

        $result = $server->handleRequest(
            'GET',
            '/private.git/info/refs',
            'service=git-upload-pack',
            ['X-CandyGitServer-User' => 'alice'],
            '',
            '10.0.0.1'
        );

        // C-13 (2026-11-03): an untrusted header resolves to ANONYMOUS, and
        // an anonymous request for a gated repo meets the 401 challenge —
        // the server never answers a bare 403 to a caller it hasn't met.
        $this->assertSame(401, $result['status']);
    }

    // -------------------------------------------------------------------------
    // proxy — honored only for an allowlisted peer IP
    // -------------------------------------------------------------------------

    public function testProxyModeHonorsAllowlistedPeerViaCidr(): void
    {
        $server = $this->makeServer('user_trust_mode: "proxy", trusted_proxies: ["10.0.0.0/8"]');

        $user = $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], '10.1.2.3');
        $this->assertNotNull($user);
        $this->assertSame('alice', $user->username);
    }

    public function testProxyModeHonorsExactIpMatch(): void
    {
        $server = $this->makeServer('user_trust_mode: "proxy", trusted_proxies: ["192.168.1.5"]');

        $user = $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], '192.168.1.5');
        $this->assertNotNull($user);
        $this->assertSame('alice', $user->username);
    }

    public function testProxyModeRejectsNonAllowlistedPeer(): void
    {
        $server = $this->makeServer('user_trust_mode: "proxy", trusted_proxies: ["10.0.0.0/8"]');

        $this->assertNull(
            $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], '172.16.0.1')
        );
    }

    public function testProxyModeCidrExcludesOutOfRangePeer(): void
    {
        // 11.0.0.1 is just outside 10.0.0.0/8.
        $server = $this->makeServer('user_trust_mode: "proxy", trusted_proxies: ["10.0.0.0/8"]');

        $this->assertNull(
            $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], '11.0.0.1')
        );
    }

    public function testProxyModeStripsPortFromPeerAddress(): void
    {
        $server = $this->makeServer('user_trust_mode: "proxy", trusted_proxies: ["10.0.0.0/8"]');

        $user = $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], '10.4.5.6:54321');
        $this->assertNotNull($user);
        $this->assertSame('alice', $user->username);
    }

    public function testProxyModeMatchesIpv6Cidr(): void
    {
        $server = $this->makeServer('user_trust_mode: "proxy", trusted_proxies: ["2001:db8::/32"]');

        $this->assertNotNull(
            $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], '2001:db8::1')
        );
        $this->assertNull(
            $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], '2001:db9::1')
        );
    }

    public function testProxyModeFailsClosedWithoutPeerIp(): void
    {
        $server = $this->makeServer('user_trust_mode: "proxy", trusted_proxies: ["10.0.0.0/8"]');

        $this->assertNull(
            $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], null)
        );
    }

    public function testProxyModeFailsClosedWhenAllowlistEmpty(): void
    {
        $server = $this->makeServer('user_trust_mode: "proxy"');

        $this->assertNull(
            $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], '10.0.0.1')
        );
    }

    public function testProxyModeAllowsPrivateRepoThroughHandleRequest(): void
    {
        $server = $this->makeServer('user_trust_mode: "proxy", trusted_proxies: ["10.0.0.0/8"]');

        $trusted = $server->handleRequest(
            'GET',
            '/private.git/info/refs',
            'service=git-upload-pack',
            ['X-CandyGitServer-User' => 'alice'],
            '',
            '10.9.9.9'
        );
        $this->assertNotSame(403, $trusted['status']);

        $untrusted = $server->handleRequest(
            'GET',
            '/private.git/info/refs',
            'service=git-upload-pack',
            ['X-CandyGitServer-User' => 'alice'],
            '',
            '172.16.0.1'
        );
        // Untrusted proxy + header ⇒ anonymous ⇒ challenged (401), not
        // policy-answered (403): see the C-13 note above.
        $this->assertSame(401, $untrusted['status']);
    }

    // -------------------------------------------------------------------------
    // token — honored only with a valid HMAC signature
    // -------------------------------------------------------------------------

    public function testTokenModeAcceptsValidSignature(): void
    {
        $server = $this->makeServer('user_trust_mode: "token", auth_secret: "s3cr3t"');

        $user = $this->resolveTrustedUser($server, [
            'X-CandyGitServer-User' => 'alice',
            'X-CandyGitServer-User-Sig' => $this->sign('alice', 's3cr3t'),
        ], null);

        $this->assertNotNull($user);
        $this->assertSame('alice', $user->username);
    }

    /**
     * S22 (finding 039): verify enforces the ceiling too — a signature
     * claiming more remaining life than http.token_max_ttl is refused
     * even while its expiry is still in the future. The immortal
     * pre-hardening shape (expiry 999999999999) is structurally revoked
     * under the DEFAULT ceiling, no secret rotation required.
     */
    public function testSignatureClaimingLifeBeyondTheCeilingIsRefused(): void
    {
        $server = $this->makeServer('user_trust_mode: "token", auth_secret: "s3cr3t", token_max_ttl: 60');

        $user = $this->resolveTrustedUser($server, [
            'X-CandyGitServer-User' => 'alice',
            'X-CandyGitServer-User-Sig' => Server::mintUserToken('alice', \time() + 3600, 's3cr3t'),
        ], null);
        $this->assertNull($user, 'a 3600s life under a 60s ceiling must not authenticate');

        $immortal = $this->resolveTrustedUser($server, [
            'X-CandyGitServer-User' => 'alice',
            'X-CandyGitServer-User-Sig' => Server::mintUserToken('alice', 999_999_999_999, 's3cr3t'),
        ], null);
        $this->assertNull($immortal, 'the immortal expiry shape is refused by the remaining-life test');
    }

    public function testSignatureWithinTheCeilingStillResolves(): void
    {
        $server = $this->makeServer('user_trust_mode: "token", auth_secret: "s3cr3t", token_max_ttl: 120');

        $user = $this->resolveTrustedUser($server, [
            'X-CandyGitServer-User' => 'alice',
            'X-CandyGitServer-User-Sig' => Server::mintUserToken('alice', \time() + 30, 's3cr3t'),
        ], null);

        $this->assertNotNull($user, 'a life inside the ceiling keeps working');
        $this->assertSame('alice', $user->username);
    }

    public function testExpiredTokenIsRefused(): void
    {
        $server = $this->makeServer('user_trust_mode: "token", auth_secret: "s3cr3t"');

        $user = $this->resolveTrustedUser($server, [
            'X-CandyGitServer-User' => 'alice',
            'X-CandyGitServer-User-Sig' => Server::mintUserToken('alice', \time() - 10, 's3cr3t'),
        ], null);

        $this->assertNull($user, 'a signature whose expiry has passed is worthless');
    }

    public function testOldFormatUsernameOnlySignatureIsRefused(): void
    {
        $server = $this->makeServer('user_trust_mode: "token", auth_secret: "s3cr3t"');

        // The retired credential format signed the username alone — an
        // immortal bearer secret. It must not authenticate any more, even
        // when computed with the correct secret.
        $user = $this->resolveTrustedUser($server, [
            'X-CandyGitServer-User' => 'alice',
            'X-CandyGitServer-User-Sig' => \hash_hmac('sha256', 'alice', 's3cr3t'),
        ], null);

        $this->assertNull($user, 'the pre-expiry token shape is structurally rejected');
    }

    public function testTokenModeRejectsForgedSignature(): void
    {
        $server = $this->makeServer('user_trust_mode: "token", auth_secret: "s3cr3t"');

        $this->assertNull($this->resolveTrustedUser($server, [
            'X-CandyGitServer-User' => 'alice',
            'X-CandyGitServer-User-Sig' => $this->sign('alice', 'wrong-secret'),
        ], null));
    }

    public function testTokenModeRejectsMissingSignature(): void
    {
        $server = $this->makeServer('user_trust_mode: "token", auth_secret: "s3cr3t"');

        $this->assertNull(
            $this->resolveTrustedUser($server, ['X-CandyGitServer-User' => 'alice'], null)
        );
    }

    public function testTokenModeFailsClosedWhenNoSecretConfigured(): void
    {
        $server = $this->makeServer('user_trust_mode: "token"');

        // Even a signature computed against an empty secret must not pass.
        $this->assertNull($this->resolveTrustedUser($server, [
            'X-CandyGitServer-User' => 'alice',
            'X-CandyGitServer-User-Sig' => $this->sign('alice', ''),
        ], null));
    }

    public function testTokenSignatureIsBoundToUsername(): void
    {
        // A signature valid for 'alice' must not authenticate 'mallory'.
        $server = $this->makeServer('user_trust_mode: "token", auth_secret: "s3cr3t"');

        $this->assertNull($this->resolveTrustedUser($server, [
            'X-CandyGitServer-User' => 'mallory',
            'X-CandyGitServer-User-Sig' => $this->sign('alice', 's3cr3t'),
        ], null));
    }
}
