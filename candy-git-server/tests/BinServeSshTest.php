<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests;

use SugarCraft\GitServer\User;
use SugarCraft\GitServer\UserStore;
use PHPUnit\Framework\TestCase;

/**
 * P4-6b section 1 (D15 finish): the shipped `serve --ssh` ForceCommand
 * dispatcher. Each pin spawns the real bin as a bounded child (argv-array
 * proc_open per house law, wrapped in `timeout -s KILL` so a regression that
 * hangs can only fail fast, never hang the suite) and drives it through the
 * documented sshd env contract — SSH_USER, SSH_ORIGINAL_COMMAND,
 * SSH_AUTH_INFO_0 — the same variables a ForceCommand'd child sees under
 * OpenSSH with `ExposeAuthInfo yes`.
 *
 * The pins cover the dispatcher's own decisions in order: flag discipline
 * before anything is read, the interactive-shell refusal (the TUI path is
 * unbuilt, and the dispatcher must never fall through to a raw shell), the
 * authentication gate, and finally repo routing — reached with an
 * authenticated account so the refusal is honest end-to-end wiring, not a
 * mocked call chain. The `/nope` repo never touches the git binary, so no
 * pin here needs GitBinary::require().
 */
final class BinServeSshTest extends TestCase
{
    private string $bin;

    private string $tmpDir;

    protected function setUp(): void
    {
        $bin = \realpath(__DIR__ . '/../bin/candy-git-server');
        $this->assertNotFalse($bin, 'the bin entrypoint must exist next to the lane');
        $this->bin = $bin;

        $this->tmpDir = \sys_get_temp_dir() . '/bin-serve-ssh-' . \uniqid('', true);
        \mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tmpDir);
    }

    /**
     * A key literal of the same shape the dispatcher will see in
     * SSH_AUTH_INFO_0: a genuine 51-byte wire blob (string('ssh-ed25519') +
     * string(32-byte pub), each length-prefixed — exactly 68 base64 chars),
     * which is what User::addAuthorizedKey demands. Deliberately a different
     * payload from SSHServerTest's fixture key — the two files must not
     * share helper material.
     */
    private function servedKey(): string
    {
        $blob = \base64_encode(\pack('N', 11) . 'ssh-ed25519' . \pack('N', 32) . \random_bytes(32));

        return 'ssh-ed25519 ' . $blob . ' bin-serve-ssh@host';
    }

    /** Config whose data path is the test tmp dir (dataPath = dirname(path)). */
    private function writeConfig(): string
    {
        $path = $this->tmpDir . '/config.yaml';
        \file_put_contents($path, "name: BinServeSshTest\n");

        return $path;
    }

    private function registerAlice(string $key): void
    {
        $store = UserStore::forDataPath($this->tmpDir);
        $this->assertTrue($store->add(User::new('alice')->withAdmin(true)->addAuthorizedKey($key)));
        $store->save();
    }

    /**
     * @return array{rc:int,out:string,err:string}
     */
    private function runBin(array $args, array $sshEnv): array
    {
        $env = \getenv();
        if ($env === false) {
            $env = [];
        }
        foreach ($sshEnv as $key => $value) {
            if ($value === null) {
                unset($env[$key]);
                continue;
            }
            $env[$key] = $value;
        }

        $pipes = [];
        $process = \proc_open(
            ['timeout', '-s', 'KILL', '15', \PHP_BINARY, $this->bin, ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        $this->assertIsResource($process, 'the bounded child must spawn');
        $out = \stream_get_contents($pipes[1]);
        $err = \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $rc = \proc_close($process);

        return ['rc' => $rc, 'out' => (string) $out, 'err' => (string) $err];
    }

    public function testUnknownFlagIsRefusedByName(): void
    {
        $result = $this->runBin(['serve', '--ssh', '--bogus'], []);
        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsString('--bogus', $result['err']);
        $this->assertSame('', $result['out'], 'a refused dispatch must print nothing on stdout');
    }

    public function testPositionalArgumentIsRefusedByName(): void
    {
        $result = $this->runBin(['serve', '--ssh', 'drift'], []);
        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsString('drift', $result['err']);
        $this->assertStringContainsString('positional', $result['err']);
    }

    public function testConfigFlagWithoutValueIsRefused(): void
    {
        $result = $this->runBin(['serve', '--ssh', '--config'], []);
        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsString('requires a value', $result['err']);
    }

    public function testInteractiveShellIsRefusedNotSpawned(): void
    {
        $config = $this->writeConfig();
        // No SSH_ORIGINAL_COMMAND at all: this is the interactive `ssh host`
        // shape. The dispatcher must refuse loudly and never hand out a shell.
        $result = $this->runBin(['serve', '--ssh', '--config', $config], [
            'SSH_USER' => 'alice',
            'SSH_ORIGINAL_COMMAND' => null,
        ]);
        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsString('does not serve interactive shells', $result['err']);
        $this->assertSame('', $result['out']);
    }

    public function testWrongPresentedKeyFailsAuthenticationBeforeRouting(): void
    {
        $config = $this->writeConfig();
        $this->registerAlice($this->servedKey());

        $result = $this->runBin(['serve', '--ssh', '--config', $config], [
            'SSH_USER' => 'alice',
            'SSH_ORIGINAL_COMMAND' => 'git-upload-pack /anything',
            'SSH_AUTH_INFO_0' => 'ssh-ed25519 AAAAwrongpayload000000000000000000000000 attacker@host',
        ]);
        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsString('Authentication failed', $result['err']);
    }

    public function testAuthenticatedDispatcherReachesRepoRouting(): void
    {
        $config = $this->writeConfig();
        $key = $this->servedKey();
        $this->registerAlice($key);

        // Auth passes on the presented key, then the (registered-and-disk
        // free) '/nope' path must be refused by name — proving the env →
        // SSHServer::handleConnection wiring end-to-end without needing a
        // live git binary or socket.
        $result = $this->runBin(['serve', '--ssh', '--config', $config], [
            'SSH_USER' => 'alice',
            'SSH_ORIGINAL_COMMAND' => 'git-upload-pack /nope',
            'SSH_AUTH_INFO_0' => $key,
        ]);
        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsString('nope', $result['err']);
        $this->assertStringContainsString('Repository not found', $result['err']);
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
