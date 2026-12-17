<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests\Git;

use PHPUnit\Framework\TestCase;
use SugarCraft\GitServer\AccessControl;
use SugarCraft\GitServer\Config;
use SugarCraft\GitServer\Git\PktLine;
use SugarCraft\GitServer\Git\StatelessRpc;
use SugarCraft\GitServer\HttpSmartProtocol\Server;
use SugarCraft\GitServer\Repo;

/**
 * The negotiation outcome is TYPED: a wedged child (timeout), a response
 * past the cap (overflow) and a child that died (exit) must never share a
 * wire verdict again — the old ?string return answered all three with 413
 * "Packfile too large", lying about slow or broken children.
 */
final class StatelessRpcOutcomeTest extends TestCase
{
    private string $tmpDir;
    private string $binDir;
    private ?string $savedPath = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = \sys_get_temp_dir() . '/srpc-outcome-' . \uniqid();
        \mkdir($this->binDir = $this->tmpDir . '/bin', 0700, true);
        \mkdir($this->tmpDir . '/repositories', 0755, true);
        $this->savedPath = (string) \getenv('PATH');
    }

    protected function tearDown(): void
    {
        AccessControl::instance()->setAllowAnonymousRead(false);
        if ($this->savedPath !== null) {
            \putenv('PATH=' . $this->savedPath);
        }
        $this->removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    public function testAWedgedChildIsTypedTimeoutNotOverflow(): void
    {
        $this->fakeGit('exec sleep 30');

        $result = StatelessRpc::negotiate('git-upload-pack', $this->tmpDir, "junk\n", 1 << 20, 0.4);

        self::assertSame(StatelessRpc::REASON_TIMEOUT, $result['reason'], 'a stalled child is a timeout, never a size verdict');
        self::assertSame('', $result['bytes']);
    }

    public function testAOversizedResponseIsTypedOverflowNotTimeout(): void
    {
        $this->fakeGit('head -c 4096 /dev/zero');

        $result = StatelessRpc::negotiate('git-upload-pack', $this->tmpDir, "junk\n", 64, 30.0);

        self::assertSame(StatelessRpc::REASON_OVERFLOW, $result['reason']);
        self::assertGreaterThan(64, \strlen($result['bytes']), 'the cap trips only after bytes were actually collected');
    }

    /**
     * S15 (finding 111): advertise() used to pass PHP_INT_MAX to its
     * drain — a pathological advertisement child streamed forever into the
     * parent's memory. The cap now exists and the refusal is NAMED,
     * mirroring negotiate()'s typed overflow arm (there a 413 by the
     * caller; here the info/refs route turns it into a 500 — an oversized
     * advertisement is the server's condition, not the client's payload).
     */
    public function testAdvertiseOverflowIsANamedRefusalNotAnUnboundedString(): void
    {
        $this->fakeGit('head -c 4096 /dev/zero');

        try {
            StatelessRpc::advertise('git-upload-pack', $this->tmpDir, 30.0, 64);
            self::fail('an over-cap advertisement must refuse, not accumulate');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('exceeded', $e->getMessage());
            self::assertStringContainsString('64', $e->getMessage());
        }
    }

    public function testAdvertiseStopsAtTheProductionCapConstant(): void
    {
        // The constant is a real ceiling, not PHP_INT_MAX dressed up.
        self::assertLessThan(1 << 30, StatelessRpc::ADVERTISE_MAX_RESPONSE_BYTES);
    }

    /**
     * S15 (finding 025): the reap ladder is service-weighted — a
     * receive-pack child mid-hook gets the longer TERM window before the
     * unconditional KILL. Structural pin (timing out a hook honestly in CI
     * would be a flake generator): negotiate()'s reapBounded call must
     * branch on the binary.
     */
    public function testTheReapLadderIsWeightedByService(): void
    {
        $src = (string) \file_get_contents(\dirname(__DIR__, 2) . '/src/Git/StatelessRpc.php');
        self::assertMatchesRegularExpression(
            '/self::reapBounded\(\$proc, \$pipes, \$binary === \'receive-pack\'/',
            $src,
            'negotiate() must hand receive-pack the weighted grace'
        );
        $rc = new \ReflectionClass(StatelessRpc::class);
        self::assertGreaterThan(
            (float) $rc->getConstant('TERM_GRACE_SECONDS'),
            (float) $rc->getConstant('RECEIVE_PACK_TERM_GRACE_SECONDS'),
            'the push grace must be the LONGER one'
        );
    }

    public function testADeadChildReportsExitWithItsStderrTail(): void
    {
        $this->fakeGit('echo boom from git >&2; exit 3');

        $result = StatelessRpc::negotiate('git-upload-pack', $this->tmpDir, "junk\n", 1 << 20, 10.0);

        self::assertSame(StatelessRpc::REASON_EXITED, $result['reason']);
        // PHP reports a dead child's exit code once; the reaper must latch
        // it at the first observation, not read -1 after proc_close.
        self::assertSame(3, $result['exitCode']);
        self::assertStringContainsString('boom from git', $result['stderrTail'], 'the child error must reach the operator, not the bit bucket');
    }

    /**
     * The service-header strip is a byte-slice: everything after the
     * header (and its flush) rides through at the same offset, raw. The
     * old decode-reshape threw on payloads past the per-packet cap and
     * then fed the child the UNSTRIPPED body — guaranteed protocol death
     * on exactly the real requests.
     */
    public function testStripServiceHeaderRelocatesTheRestOfTheWireByOffset(): void
    {
        // A tail that no pkt decoder would survive: 70 KiB of raw bytes,
        // NULs included, no valid packet prefixes.
        $tail = \str_repeat("\x00\x01\xfe\xff", 17500);
        self::assertGreaterThan(65520, \strlen($tail));
        $body = PktLine::encode("# service=git-upload-pack\n") . PktLine::FLUSH . $tail;

        $stripped = $this->strip($body, 'git-upload-pack');

        self::assertSame($tail, $stripped, 'strip must return the tail byte-identical, un-decoded');
    }

    public function testStripServiceHeaderLeavesForeignBodiesAlone(): void

    {
        foreach (["junk\n", '', "\x00not hex at all", PktLine::encode("# service=git-receive-pack\n") . 'x'] as $body) {
            // A receive-pack header under the upload-pack service is NOT
            // this caller's header — passing it through lets git itself
            // produce the in-band protocol error.
            self::assertSame($body, $this->strip($body, 'git-upload-pack'));
        }
    }

    /**
     * Wire half: the HTTP surface answers the two failure reasons with
     * two different statuses. 413 keeps its meaning (too large); a wedged
     * child now answers 504 instead of the old false 413.
     */
    public function testTheHttpSurfaceSeparates504FromThe413(): void
    {
        $this->fakeGit('exec sleep 30');
        \file_put_contents(
            $this->tmpDir . '/config.yaml',
            "name: \"Outcome\"\ngit: { max_timeout: 1, allow_anonymous_read: true }\n"
        );
        $config = Config::load($this->tmpDir . '/config.yaml');

        AccessControl::instance()->setAllowAnonymousRead(true);
        $server = new Server($config, \SugarCraft\GitServer\AccessControl::instance());
        $server->registerRepo(Repo::new('outcome.git', $this->tmpDir . '/repositories/outcome.git')->withPublic(true));

        $response = $server->handleRequest('POST', '/outcome.git/git-upload-pack', '', [], 'junk-body');

        self::assertSame(504, $response['status'], 'a stalled negotiation is a gateway timeout, not a size refusal');
        self::assertStringContainsString('timed out', $response['body']);
    }

    /**
     * A stalled advertisement child must raise, never leak truncated
     * bytes: the pre-fix null-check missed the typed timeout and would
     * hand the client a mid-frame partial as if it were complete.
     */
    public function testAdvertisementNeverReturnsTruncatedBytesOnTimeout(): void
    {
        $this->fakeGit("printf junk\nexec sleep 30");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('timed out');

        StatelessRpc::advertise('git-upload-pack', $this->tmpDir, 0.5);
    }

    // -------------------------------------------------------------------------
    // candy-git-server-002: the spawn-time containment floor. The old
    // doctrine said "the repo path is trusted server config, never client
    // input" but nothing enforced it — a '..'-laden path reaching either
    // spawn route got a git child against whatever it addressed (probe at
    // the base: advertise() served 254 advertisement bytes of an
    // outside-the-jail repo through `jail/../outside.git`). Every fixture
    // below must answer the NAMED refusal AND prove no child was ever
    // built: fakeGit logs its own invocation to $this->spawnLog, so a
    // green pin carries both the refusal and the empty log.
    // -------------------------------------------------------------------------

    /**
     * @return array<string, string> fixture label => request-derived path
     */
    private static function traversalFixtures(): array
    {
        $jail = \sys_get_temp_dir();

        return [
            'raw ..'            => $jail . '/gs02-jail/../gs02-outside.git',
            'percent ..'         => $jail . '/gs02-jail/%2e%2e/gs02-outside.git',
            'percent slash'      => $jail . '/gs02-jail/..%2fgs02-outside.git',
            'double-encoded'     => $jail . '/gs02-jail/%252e%252e/gs02-outside.git',
            'uppercase percent'  => $jail . '/gs02-jail/%2E%2E/gs02-outside.git',
        ];
    }

    public function testEveryTraversalEncodingIsRefusedByNameOnBothSpawnRoutes(): void
    {
        $this->fakeGit('echo SPAWNED >> ' . \escapeshellarg($this->spawnLog()) . '; exit 3');

        foreach (self::traversalFixtures() as $label => $path) {
            try {
                StatelessRpc::advertise('git-upload-pack', $path, 5.0);
                self::fail("{$label}: advertise() must refuse a traversal path, not spawn");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('stateless-rpc spawn refused', $e->getMessage(), $label . ': the refusal is named');
                self::assertStringContainsString('traversal', $e->getMessage(), $label . ': the refusal says what it refuses');
            }

            try {
                StatelessRpc::negotiate('git-upload-pack', $path, "junk\n", 1 << 20, 5.0);
                self::fail("{$label}: negotiate() must refuse a traversal path, not spawn");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('stateless-rpc spawn refused', $e->getMessage(), $label . ': the refusal is named');
            }
        }

        self::assertFileDoesNotExist($this->spawnLog(), 'the guard sits BEFORE proc_open: no child was ever constructed');
    }

    public function testAnAbsolutePathEscapingTheDeclaredJailIsRefusedWithoutAnyDotDot(): void
    {
        // The realpath door: the lexical floor cannot see this one — the
        // path is plain and absolute, it simply lives outside the jail.
        // A symlink out of the jail is refused by the same door (realpath
        // resolves it), which is what the jail assert is for.
        $this->fakeGit('echo SPAWNED >> ' . \escapeshellarg($this->spawnLog()) . '; exit 3');

        $outside = $this->tmpDir . '-outside.git';
        \mkdir($outside, 0755, true);

        try {
            StatelessRpc::advertise('git-upload-pack', $outside, 5.0, StatelessRpc::ADVERTISE_MAX_RESPONSE_BYTES, $this->tmpDir . '/repositories');
            self::fail('a path outside the declared jail must be refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('outside the configured jail', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->spawnLog(), 'the jail assert runs before the child is built');

        @\rmdir($outside);
    }

    public function testASymlinkEscapeFromTheJailIsRefusedByTheRealpathDoor(): void
    {
        $this->fakeGit('echo SPAWNED >> ' . \escapeshellarg($this->spawnLog()) . '; exit 3');

        $jail = $this->tmpDir . '/repositories';
        $outside = $this->tmpDir . '-target.git';
        \mkdir($outside, 0755, true);
        $link = $jail . '/linked.git';
        $this->assertTrue(@\symlink($outside, $link), 'symlink unavailable on this host');

        try {
            StatelessRpc::negotiate('git-upload-pack', $link, "junk\n", 1 << 20, 5.0, $jail);
            self::fail('a symlink resolving outside the jail must be refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('outside the configured jail', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->spawnLog());

        @\unlink($link);
        @\rmdir($outside);
    }

    public function testTheJailDoorStaysShutWhenTheConfiguredRootItselfDoesNotResolve(): void
    {
        // Fail-closed: a declared jail that does not realpath is the
        // server's condition, and the answer is a named refusal — never a
        // silent downgrade to the lexical floor.
        $this->fakeGit('echo SPAWNED >> ' . \escapeshellarg($this->spawnLog()) . '; exit 3');

        try {
            StatelessRpc::advertise('git-upload-pack', $this->tmpDir . '/repositories', 5.0, StatelessRpc::ADVERTISE_MAX_RESPONSE_BYTES, $this->tmpDir . '/no-such-jail');
            self::fail('an unresolvable declared jail must refuse, not pass');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('jail does not resolve', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->spawnLog());
    }

    public function testARepoInsideTheDeclaredJailStillSpawnsNormally(): void
    {
        // The other half of the mutation proof: neutering the containment
        // code must not be indistinguishable from neutering service — an
        // in-jail path keeps reaching the (fake) child.
        $this->fakeGit('echo SPAWNED >> ' . \escapeshellarg($this->spawnLog()) . '; exit 0');

        $inside = $this->tmpDir . '/repositories/ok.git';
        \mkdir($inside, 0755, true);

        StatelessRpc::advertise('git-upload-pack', $inside, 5.0, StatelessRpc::ADVERTISE_MAX_RESPONSE_BYTES, $this->tmpDir . '/repositories');

        self::assertFileExists($this->spawnLog(), 'the in-jail spawn route stays live');
    }

    public function testTheHttpSurfaceTurnsTheGuardRefusalIntoAFiftyNotAGitChild(): void
    {
        // Registry-poisoning shape: a registered Repo whose PATH carries a
        // traversal token (an attacker-influenced config or a poisoned
        // scan) must answer the wire with the server-side 500, and the
        // fake git must never run. This pins the Server wiring — the
        // jail root travels to every negotiate/advertise call.
        $this->fakeGit('echo SPAWNED >> ' . \escapeshellarg($this->spawnLog()) . '; exit 3');
        \file_put_contents(
            $this->tmpDir . '/poison.yaml',
            "name: \"Poison\"\ngit: { allow_anonymous_read: true }\n"
        );
        $config = Config::load($this->tmpDir . '/poison.yaml');

        AccessControl::instance()->setAllowAnonymousRead(true);
        try {
            $server = new Server($config, AccessControl::instance());
            $server->setRepoJailRoot($this->tmpDir . '/repositories');
            // A public repo so the access gate passes and the request
            // reaches the spawn floor.
            $server->registerRepo(Repo::new('poisoned.git', $this->tmpDir . '/repositories/../poisoned.git')->withPublic(true));

            $response = $server->handleRequest('POST', '/poisoned.git/git-upload-pack', '', [], 'junk-body');

            self::assertSame(500, $response['status'], 'the guard refusal is the server condition behind the generic 500, never a git child');
            self::assertFileDoesNotExist($this->spawnLog(), 'no negotiation child was built from the poisoned path');
        } finally {
            AccessControl::instance()->setAllowAnonymousRead(false);
        }
    }

    private function spawnLog(): string
    {
        return $this->tmpDir . '/spawned.log';
    }

    private function strip(string $body, string $service): string
    {
        return (new \ReflectionMethod(StatelessRpc::class, 'stripServiceHeader'))->invoke(null, $service, $body);
    }

    private function fakeGit(string $body): void
    {
        \file_put_contents($this->binDir . '/git', "#!/bin/sh\n{$body}\n");
        \chmod($this->binDir . '/git', 0755);
        \putenv('PATH=' . $this->binDir . ':' . (string) \getenv('PATH'));
    }

    private function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach ((array) \scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            \is_dir($path) ? $this->removeDirectory($path) : @\unlink($path);
        }
        @\rmdir($dir);
    }
}
