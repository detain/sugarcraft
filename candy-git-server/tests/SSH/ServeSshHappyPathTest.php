<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests\SSH;

use PHPUnit\Framework\TestCase;
use SugarCraft\GitServer\{AccessControl, Config, Git\PktLine, Repo, SSH\SSHServer, User};
use SugarCraft\GitServer\Tests\Support\GitBinary;

/**
 * GS-009: the serve --SSH happy path as a WIRE exchange.
 *
 * The SSH dispatcher's refusals are all pinned elsewhere (BinServeSshTest
 * owns the bin-level flag/auth/repo-not-found legs; SSHServerTest owns the
 * auth-lever arms and one anonymous end-to-end fetch). What no leg ran was
 * the success a real client actually sees: an AUTHENTICATED (key-matched)
 * user issuing git-upload-pack against a repo they are entitled to, with
 * the advertisement, the ACK/NAK negotiation and a real packfile landing on
 * the session stream. Deleting the whole routing tail of
 * SSHServer::handleConnection — repo lookup, UploadPack construction, the
 * serve($stream, $stream) hand-off — kept every existing file green,
 * because each of those pins stops at an rc or at the anonymous lever.
 *
 * This file drives the REAL dispatch end to end (no shortcut around
 * handleConnection): the session's identity rides the presented key, the
 * repo resolves through the dispatcher's own registry lookup, and the bytes
 * are git's own answer, read back off the duplex stream. The two paired
 * refusal arms are the teeth: the same request with the WRONG key and the
 * same request with NO key both die before the wire — so the served bytes
 * are provably carried by authentication plus the dispatcher's routing, not
 * by the anonymous lever (which stays down for the whole file) or by the
 * repo merely existing on disk.
 *
 * Fixture law inherited from SSHServerTest: connection streams are FILES,
 * never php://memory — the delegated stdio pump drives its event loop
 * through stream_select, which cannot represent memory handles.
 */
final class ServeSshHappyPathTest extends TestCase
{
    private string $tmpDir;

    private Config $config;

    protected function setUp(): void
    {
        $this->tmpDir = \sys_get_temp_dir() . '/ssh-happy-' . \uniqid('', true);
        \mkdir($this->tmpDir . '/repositories', 0755, true);

        $yaml = $this->tmpDir . '/config.yaml';
        \file_put_contents($yaml, "name: ServeSshHappyPathTest\n");
        $this->config = Config::load($yaml);
    }

    protected function tearDown(): void
    {
        // The anonymous lever must never ride out of this file: every arm
        // here runs with it DOWN (that is what makes the key the credential).
        AccessControl::instance()->setAllowAnonymousRead(false);
        $this->removeDirectory($this->tmpDir);
    }

    /**
     * A genuine ssh-ed25519 authorized-key line (string('ssh-ed25519') +
     * string(32-byte pub) = the 51-byte blob User::addAuthorizedKey
     * demands). Freshly minted per fixture: deliberately NOT the literal
     * any sibling SSH file uses, so the files cannot share helper material.
     */
    private function mintedKey(string $comment): string
    {
        $blob = \base64_encode(\pack('N', 11) . 'ssh-ed25519' . \pack('N', 32) . \random_bytes(32));

        return 'ssh-ed25519 ' . $blob . ' ' . $comment;
    }

    /**
     * Seed a bare repo carrying one real commit, registered PRIVATE — the
     * shape that only an entitled authenticated user can fetch.
     */
    private function seedPrivateBare(string $name): string
    {
        GitBinary::require();
        $rc = 0;
        $work = $this->tmpDir . '/' . $name . '-work';
        \mkdir($work, 0755, true);
        \exec('git init -q -b main ' . \escapeshellarg($work), $o, $rc);
        self::assertSame(0, $rc, 'fixture: work init failed');
        \file_put_contents($work . '/a.txt', "hello-ssh-happy\n");
        \exec('git -C ' . \escapeshellarg($work) . ' add a.txt && git -C ' . \escapeshellarg($work) . ' -c user.email=t@t -c user.name=t commit -q -m seed', $o, $rc);
        self::assertSame(0, $rc, 'fixture: seed commit failed');

        $bare = $this->tmpDir . '/repositories/' . $name;
        \exec('git init -q --bare ' . \escapeshellarg($bare), $o, $rc);
        self::assertSame(0, $rc, 'fixture: bare init failed');
        \exec('git -C ' . \escapeshellarg($work) . ' push -q ' . \escapeshellarg($bare) . ' main', $o, $rc);
        self::assertSame(0, $rc, 'fixture: seed push failed');

        return $bare;
    }

    private function headSha(string $bare): string
    {
        $sha = \trim((string) \shell_exec('git -C ' . \escapeshellarg($bare) . ' rev-parse refs/heads/main 2>/dev/null'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $sha, 'fixture seed commit failed — not a real sha');

        return $sha;
    }

    /** The negotiation an actual `git fetch` of one tip sends. */
    private function fetchRequest(string $sha): string
    {
        return PktLine::encode("want {$sha}\n") . PktLine::FLUSH . PktLine::encode("done\n");
    }

    /** @return array{0: resource, 1: string} duplex FILE stream seeded with $request */
    private function seededStream(string $tag, string $request): array
    {
        $file = $this->tmpDir . '/' . $tag . '.duplex';
        \file_put_contents($file, $request);
        $stream = \fopen($file, 'r+b');
        self::assertIsResource($stream, 'the duplex fixture must open');

        return [$stream, $file];
    }

    public function testAnAuthenticatedUploadPackFetchServesAdvertisementAndPackOnTheWire(): void
    {
        // Honest environment gate: the dependency is the git binary (the
        // fetch drives the real upload-pack child); ext-ssh2 never
        // participates in this transport (099).
        GitBinary::require();

        $server = new SSHServer($this->config);
        $key = $this->mintedKey('ssh-happy@host');
        $server->registerUser(User::new('alice')->withAdmin(true)->addAuthorizedKey($key));

        $bare = $this->seedPrivateBare('happy.git');
        // Registered PRIVATE: the only thing that can carry this read is the
        // key-authenticated identity plus the dispatcher's routing — the
        // public lever is down for the whole file.
        $server->registerRepo(Repo::new('happy.git', $bare));

        $sha = $this->headSha($bare);
        $request = $this->fetchRequest($sha);
        [$stream, $file] = $this->seededStream('happy', $request);

        $result = $server->handleConnection($stream, 'alice', 'git-upload-pack /happy.git', $key);
        \fclose($stream);

        $this->assertSame(0, $result, 'the authenticated fetch must run to completion');
        $this->assertSame('alice', $server->authenticatedUser()?->username, 'the session rode the presented key');

        $wire = (string) \file_get_contents($file);
        $answer = \substr($wire, \strlen($request));

        // The SSH route runs the plain (non --stateless-rpc) upload-pack:
        // no service-header frame — the advertisement opens straight on its
        // first pkt-line. Measured against git 2.43: a 4-hex length header,
        // then the advertised tip, then NAK, then the pack.
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{4}/',
            $answer,
            'the answer opens on a pkt-line length header — the advertisement is framed'
        );
        $this->assertStringContainsString($sha, $answer, 'git advertised the fetched tip back');
        $this->assertStringContainsString('refs/heads/main', $answer, 'by name');
        $this->assertMatchesRegularExpression('/(ACK|NAK)/', $answer, 'the negotiation answered the want');
        $this->assertMatchesRegularExpression(
            '/PACK\x00\x00\x00[\x02\x03]/',
            $answer,
            'a real packfile followed the negotiation — the happy path serves objects, not just refs'
        );
    }

    public function testTheSameRequestWithAWrongKeyDiesBeforeTheWire(): void
    {
        GitBinary::require();

        $server = new SSHServer($this->config);
        $server->registerUser(User::new('alice')->withAdmin(true)->addAuthorizedKey($this->mintedKey('ssh-happy@host')));

        $bare = $this->seedPrivateBare('wrongkey.git');
        $server->registerRepo(Repo::new('wrongkey.git', $bare));

        $request = $this->fetchRequest($this->headSha($bare));
        [$stream, $file] = $this->seededStream('wrongkey', $request);

        $result = $server->handleConnection($stream, 'alice', 'git-upload-pack /wrongkey.git', $this->mintedKey('attacker@host'));
        \fclose($stream);

        $this->assertSame(1, $result, 'a key that does not match the account refuses the session');
        $this->assertNull($server->authenticatedUser(), 'the refused peer never becomes an identity');
        $this->assertSame(
            $request,
            (string) \file_get_contents($file),
            'the refusal answers no bytes — nothing reached the wire'
        );
    }

    public function testTheSameRequestWithNoKeyAndTheLeverDownDiesBeforeTheWire(): void
    {
        GitBinary::require();

        // A FRESH server: authenticatedUser is per-session state, and the
        // wrong-key arm above proves its own refusal left it null — this arm
        // pins the anonymous shape (no key at all) against the same private
        // repo, so the served bytes in the happy arm cannot be re-read as
        // "public-on-disk would have answered anyway".
        $server = new SSHServer($this->config);
        $server->registerUser(User::new('alice')->withAdmin(true)->addAuthorizedKey($this->mintedKey('ssh-happy@host')));

        $bare = $this->seedPrivateBare('nokey.git');
        $server->registerRepo(Repo::new('nokey.git', $bare));

        $request = $this->fetchRequest($this->headSha($bare));
        [$stream, $file] = $this->seededStream('nokey', $request);

        $result = $server->handleConnection($stream, 'alice', 'git-upload-pack /nokey.git', null);
        \fclose($stream);

        $this->assertSame(1, $result, 'a username without key bytes is not a credential');
        $this->assertSame(
            $request,
            (string) \file_get_contents($file),
            'the lever-down anonymous request answers nothing — the happy arm\'s bytes came from auth, not from a public posture'
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @\rmdir($item->getPathname());
                continue;
            }
            @\unlink($item->getPathname());
        }
        @\rmdir($dir);
    }
}
