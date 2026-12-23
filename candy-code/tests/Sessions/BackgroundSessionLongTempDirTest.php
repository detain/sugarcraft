<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Sessions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Background\BackgroundStopOutcome;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Support\UnixSocketPath;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\HostProc;

/**
 * Background sessions, really started, where the temporary directory has a long
 * path, as it always has on macOS. CI runs this there too, so nothing here
 * needs `/proc`.
 */
final class BackgroundSessionLongTempDirTest extends TestCase
{
    use HomeSandboxTrait;

    private string $base;

    private string|false $command = false;

    /** @var list<int> */
    private array $daemons = [];

    protected function setUp(): void
    {
        if (HostProc::windows() || !\function_exists('pcntl_fork') || !\function_exists('posix_setsid')) {
            self::markTestSkipped('needs ext-pcntl and ext-posix');
        }
        $this->base = '/tmp/blt' . bin2hex(random_bytes(3));
        mkdir($this->base, 0o700);
        $this->useHomeSandbox($this->base . '/home');
        UnixSocketPath::pinShortRootForTesting($this->base);
        $this->command = getenv('CANDY_CODE_BACKEND_CMD');
    }

    protected function tearDown(): void
    {
        if (!isset($this->base)) {
            return;
        }
        foreach ($this->daemons as $pid) {
            // Each is the leader of its own session, and was started here.
            if (posix_getpgid($pid) !== false && !$this->gone($pid, 0.0)) {
                posix_kill($pid, 15);
                $this->gone($pid, 5.0);
            }
        }
        UnixSocketPath::pinShortRootForTesting(null);
        putenv('CANDY_CODE_BACKEND_CMD' . ($this->command === false ? '' : '=' . $this->command));
        $this->restoreHomeSandbox();
        self::remove($this->base);
    }

    /** @return iterable<string, array{int, int}> the bytes of the temporary directory, and those a socket's path may have */
    public static function temporaryDirectories(): iterable
    {
        yield 'as on macOS' => [48, 103];
        yield 'a long one' => [100, 103];
        yield 'a long one, with the limit of this system' => [100, UnixSocketPath::limit()];
    }

    #[DataProvider('temporaryDirectories')]
    public function testSessionsAreStartedFoundAgainAndStoppedOverTheirSockets(int $bytes, int $limit): void
    {
        $root = $this->temporaryDirectory($bytes);
        $first = new BackgroundSupervisor(tempRoot: $root, socketPathLimit: $limit);
        $ids = [$this->start($first), $this->start($first)];
        $sockets = [];
        foreach ($ids as $id) {
            $sockets[$id] = self::ipc($first, $id)['socketPath'];
            self::assertLessThanOrEqual($limit, \strlen($sockets[$id]));
            self::assertFileExists($sockets[$id], 'the daemon listens where it is looked for');
            self::assertSame($bytes === 48, str_starts_with($sockets[$id], $root . '/'), 'the usual directory of macOS has room for a short name');
        }
        self::assertCount(2, array_unique($sockets));

        self::assertSame(BackgroundStopOutcome::StoppedViaIpc, $first->stopSession($ids[0]));
        self::assertFileDoesNotExist($sockets[$ids[0]]);

        $record = $this->orphan($root, $ids[1]);
        self::assertSame($ids[1] . '.sock', basename($record['socketPath']), 'an earlier candy-code can read the record');
        $second = new BackgroundSupervisor(tempRoot: $root, socketPathLimit: $limit);
        self::assertSame([$ids[1]], array_keys($second->reconnect($this->base)));
        self::assertSame(BackgroundStopOutcome::StoppedViaIpc, $second->stopSession($ids[1]));
        self::assertFileDoesNotExist($sockets[$ids[1]]);
    }

    /** Regression: the next launch deleted the record of a session whose socket fits only without the link, and it ran on unseen. */
    public function testASessionBelowALongLinkToAShortDirectoryIsFoundAgainAndStopped(): void
    {
        mkdir($this->base . '/s', 0o700);
        $link = $this->base . '/' . str_repeat('l', 60 - \strlen($this->base) - 1);
        symlink($this->base . '/s', $link);
        $first = new BackgroundSupervisor(tempRoot: $link);
        $id = $this->start($first);
        $socket = self::ipc($first, $id)['socketPath'];
        self::assertSame($this->base . '/s', \dirname($socket, 2));
        self::assertSame($id . '.sock', basename($socket));
        $this->orphan($link, $id);

        $second = new BackgroundSupervisor(tempRoot: $link);
        self::assertSame([$id], array_keys($second->reconnect($this->base)));
        self::assertFileExists($link . '/candy_code_bg_' . posix_getuid() . '_index/' . $id . '.json');
        self::assertSame(BackgroundStopOutcome::StoppedViaIpc, $second->stopSession($id));
        self::assertFileDoesNotExist($socket);
    }

    public function testARecordThatNamesAnotherSocketIsRefused(): void
    {
        $root = $this->temporaryDirectory(60);
        $first = new BackgroundSupervisor(tempRoot: $root);
        $id = $this->start($first);
        $this->orphan($root, $id, static fn (array $record): array => ['socket' => \dirname($record['socketPath']) . '/other.sock'] + $record);

        self::assertSame([], (new BackgroundSupervisor(tempRoot: $root))->reconnect($this->base));
    }

    private function temporaryDirectory(int $bytes): string
    {
        $root = $this->base . '/' . str_repeat('t', $bytes - \strlen($this->base) - 1);
        self::assertSame($bytes, \strlen($root));
        mkdir($root, 0o700);

        return $root;
    }

    /** Start a session that only sleeps, and wait for its command: by then its daemon listens. */
    private function start(BackgroundSupervisor $supervisor): string
    {
        $started = $this->base . '/started' . \count($this->daemons);
        putenv('CANDY_CODE_BACKEND_CMD=cat >/dev/null; echo yes > ' . escapeshellarg($started) . '; exec sleep 30');
        $session = $supervisor->spawnSession(
            name: 'sleeper',
            agent: new Agent(name: 'coder', description: '', prompt: '', model: '', provider: '', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'sleep',
            workingDirectory: $this->base,
            timeoutSeconds: 60,
        );
        $ipc = self::ipc($supervisor, $session->id);
        $this->daemons[] = $ipc['pid'];
        self::assertTrue(self::within(20.0, static fn (): bool => is_file($started) && file_exists($ipc['socketPath'])), 'it did not start: ' . @file_get_contents($ipc['bufferPath']));

        return $session->id;
    }

    /**
     * Make the launch that owns the record of $id one that has ended.
     *
     * @param ?\Closure(array<string, mixed>): array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function orphan(string $root, string $id, ?\Closure $change = null): array
    {
        $launch = proc_open(['true'], [], $pipes);
        $ended = proc_get_status($launch)['pid'];
        proc_close($launch);
        $file = $root . '/candy_code_bg_' . posix_getuid() . '_index/' . $id . '.json';
        $record = json_decode((string) file_get_contents($file), true);
        $record['owner'] = ['pid' => $ended, 'startTime' => 1];
        $record = $change === null ? $record : $change($record);
        file_put_contents($file, json_encode($record));

        return $record;
    }

    /** @return array{socketPath: string, bufferPath: string, pid: int, tokenPath?: string} */
    private static function ipc(BackgroundSupervisor $supervisor, string $id): array
    {
        return (new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc'))->getValue($supervisor)[$id];
    }

    private function gone(int $pid, float $seconds): bool
    {
        return self::within($seconds, static fn (): bool => !posix_kill($pid, 0));
    }

    /** @param \Closure(): bool $holds */
    private static function within(float $seconds, \Closure $holds): bool
    {
        return \SugarCraft\Core\Util\Proc\BoundedShutdown::waitBounded(static function () use ($holds): bool {
            clearstatcache();

            return $holds();
        }, $seconds);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }
            @rmdir($path);

            return;
        }
        @unlink($path);
    }
}
