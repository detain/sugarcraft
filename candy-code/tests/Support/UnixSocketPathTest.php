<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Server\StateDir;
use SugarCraft\Code\Support\UnixSocketPath;

final class UnixSocketPathTest extends TestCase
{
    private const SESSION_SOCKET = '/candy_code_bg_501_0123456789abcdef/sess_20261223002612_2f430114.sock';

    private string $root;

    private string $short;

    protected function setUp(): void
    {
        if (HostProc::windows() || !\function_exists('posix_geteuid')) {
            self::markTestSkipped('needs Unix sockets and ext-posix');
        }
        // Not under TMPDIR: the test is about paths that are short enough.
        $this->root = '/tmp/usp' . bin2hex(random_bytes(3));
        mkdir($this->root, 0o700);
        $this->short = $this->root . '/candy-code-' . posix_geteuid();
        UnixSocketPath::pinShortRootForTesting($this->root);
    }

    protected function tearDown(): void
    {
        UnixSocketPath::pinShortRootForTesting(null);
        if (isset($this->root)) {
            self::remove($this->root);
        }
    }

    /** @return iterable<string, array{int, int, bool}> the bytes of the temporary directory, the limit, and whether the socket stays in its directory */
    public static function temporaryDirectories(): iterable
    {
        foreach (['Linux' => 107, 'Darwin' => 103] as $os => $limit) {
            yield "a short one, {$os}" => [4, $limit, true];
            yield "that of macOS, {$os}" => [48, $limit, true];
            yield "a long one, {$os}" => [100, $limit, false];
        }
    }

    #[DataProvider('temporaryDirectories')]
    public function testASessionsSocketHasAPathTheSystemTakes(int $bytes, int $limit, bool $stays): void
    {
        $wanted = '/' . str_repeat('t', $bytes - 1) . self::SESSION_SOCKET;
        $path = UnixSocketPath::for($wanted, $limit);

        self::assertLessThanOrEqual($limit, \strlen($path));
        self::assertSame($stays ? \dirname($wanted) : $this->short, \dirname($path));
        self::assertSame($path, UnixSocketPath::for($wanted, $limit), 'whoever looks for it finds it');
        self::assertNotSame($path, UnixSocketPath::for(str_replace('114.sock', '115.sock', $wanted), $limit), 'each session has its own');
        self::assertTrue(UnixSocketPath::isFor($path, $wanted));
        self::assertFalse(UnixSocketPath::isFor('/etc/' . basename($path), $wanted));
        self::assertFileDoesNotExist($this->short, 'asking makes nothing');
        self::assertSame($bytes === 4, $path === $wanted, 'a path that fits stays as it is');
    }

    public function testTheLimitIsThatOfTheSystem(): void
    {
        self::assertSame([107, 103, 103], [UnixSocketPath::limit('Linux'), UnixSocketPath::limit('Darwin'), UnixSocketPath::limit('BSD')]);
        $longest = $this->root . '/' . str_repeat('s', UnixSocketPath::limit() - \strlen($this->root) - 1);

        self::assertNull(UnixSocketPath::cut($longest));
        fclose(self::listen($longest));
        self::assertFileExists($longest);
        fclose(@self::listen($longest . 'xyz.sock', unlink: $longest));
        self::assertFileDoesNotExist($longest . 'xyz.sock', 'PHP cuts it');
        self::assertFileExists((string) UnixSocketPath::cut($longest . 'xyz.sock'));
    }

    public function testTheShortDirectoryIsTheUsersOwnOrRefused(): void
    {
        $path = UnixSocketPath::for('/' . str_repeat('t', 120) . '/s');
        self::assertFalse(UnixSocketPath::isTrusted($path), 'it is not there yet');
        self::assertSame($path, UnixSocketPath::prepare($path));
        self::assertSame(0o700, fileperms($this->short) & 0o777);
        self::assertTrue(UnixSocketPath::isTrusted($path));

        chmod($this->short, 0o755);
        self::assertRefused($path);
        rmdir($this->short);
        mkdir($this->root . '/elsewhere', 0o700);
        symlink($this->root . '/elsewhere', $this->short);
        self::assertRefused($path);
    }

    public function testWithoutAnyShortEnoughPathItIsRefused(): void
    {
        $this->expectExceptionMessage('no path for a socket is short enough here');
        UnixSocketPath::for('/' . str_repeat('t', 40) . '/s', 30);
    }

    /** Another user could own what is there, and nobody could tell. */
    public function testWithoutExtPosixThereIsNoShortDirectory(): void
    {
        $long = '/' . str_repeat('t', 120) . '/s';
        $own = UnixSocketPath::for($long);
        UnixSocketPath::prepare($own);
        fclose(self::listen($own));
        touch($own, 1);
        UnixSocketPath::pinShortRootForTesting($this->root, uidKnown: false);

        self::assertNull(UnixSocketPath::shortDir());
        self::assertSame($this->root . '/s', UnixSocketPath::for($this->root . '/s'), 'one that fits needs none');
        foreach ([$own, $this->root . '/candy-code-user/0123456789ab.sock'] as $path) {
            self::assertFalse(UnixSocketPath::isTrusted($path));
            self::assertFalse(UnixSocketPath::isFor($path, $long));
        }
        self::assertSame(0, UnixSocketPath::sweep());
        self::assertFileExists($own);
        $refusal = '';
        try {
            UnixSocketPath::for($long);
        } catch (\RuntimeException $e) {
            $refusal = $e->getMessage();
        }
        self::assertStringContainsString('set TMPDIR', $refusal);
        self::assertStringContainsString('install the PHP extension posix', $refusal);
    }

    public function testADirectoryHasTheSameSocketByEachOfItsNames(): void
    {
        $deep = $this->root . '/' . str_repeat('d', 90 - \strlen($this->root));
        mkdir($deep . '/state', 0o700, true);
        symlink($deep, $this->root . '/link');
        $here = (string) getcwd();
        chdir($this->root);
        try {
            $names = array_map(UnixSocketPath::for(...), [$deep . '/state/control.sock', $this->root . '/link/state/control.sock', 'link/state/control.sock']);
        } finally {
            chdir($here);
        }

        self::assertSame([$names[0]], array_values(array_unique($names)));
        self::assertSame($this->short, \dirname($names[0]));
        self::assertTrue(UnixSocketPath::isFor($names[0], $this->root . '/link/state/control.sock'));
        self::assertSame($this->root . '/link/s', UnixSocketPath::for($this->root . '/link/s'), 'one that fits stays as it is');
    }

    /** Regression: the next launch did not know the path of its session's socket, and deleted the record. */
    public function testWhatIsShortOnlyWithoutItsLinkIsKnownAgain(): void
    {
        $link = $this->root . '/' . str_repeat('l', 100 - \strlen($this->root));
        symlink($this->root, $link);
        $path = UnixSocketPath::for($link . '/control.sock');

        self::assertSame($this->root . '/control.sock', $path);
        self::assertTrue(UnixSocketPath::isFor($path, $link . '/control.sock'));
        self::assertFalse(UnixSocketPath::isFor($this->root . '/other.sock', $link . '/control.sock'));
    }

    /** An earlier `serve` listens at the path as it was given to it, when that fits. */
    public function testAServerOfAnEarlierVersionIsFoundThroughAShortLink(): void
    {
        $deep = $this->root . '/' . str_repeat('d', 100 - \strlen($this->root));
        mkdir($deep . '/state', 0o700, true);
        symlink($deep, $this->root . '/link');
        $state = StateDir::open($this->root . '/link/state');
        self::assertSame($this->short, \dirname($state->controlSocketPath()));

        self::assertSame([$this->root . '/link/state/control.sock'], $state->controlSocketPaths());
        UnixSocketPath::hold();
        self::assertSame([$state->controlSocketPath(), $this->root . '/link/state/control.sock'], $state->controlSocketPaths());
    }

    public function testTheShortDirectoryIsHeldOnlyWhenItIsOurOwn(): void
    {
        self::assertSame($this->short, UnixSocketPath::hold());
        self::assertSame(0o700, fileperms($this->short) & 0o777);
        chmod($this->short, 0o755);
        self::assertSame($this->short, UnixSocketPath::hold());
        clearstatcache();
        self::assertSame(0o700, fileperms($this->short) & 0o777, 'a loose mode is put right');

        rmdir($this->short);
        mkdir($this->root . '/elsewhere');
        chmod($this->root . '/elsewhere', 0o755);
        symlink($this->root . '/elsewhere', $this->short);
        self::assertNull(UnixSocketPath::hold());
        clearstatcache();
        self::assertSame(0o755, fileperms($this->root . '/elsewhere') & 0o777, 'a link is not followed');
        self::assertTrue(is_link($this->short));
        self::assertRefused($this->short . '/0123456789ab.sock');

        UnixSocketPath::pinShortRootForTesting(null);
        self::assertSame('/tmp/candy-code-' . posix_geteuid(), UnixSocketPath::shortDir());
    }

    public function testARefusedConnectionIsKnownWithoutExtSockets(): void
    {
        self::assertSame([111, 61, 61], array_map(UnixSocketPath::connectionRefused(...), ['Linux', 'Darwin', 'BSD']));
        fclose(self::listen($this->root . '/s'));

        self::assertFalse(@stream_socket_client('unix://' . $this->root . '/s', $errno, $error, 1.0));
        self::assertSame($errno, UnixSocketPath::connectionRefused());
    }

    public function testTheSweepTakesOnlyOldSocketsNobodyListensOn(): void
    {
        mkdir($this->short, 0o700);
        $names = array_map(fn (string $c): string => $this->short . '/' . str_repeat($c, 12) . '.sock', ['a', 'b', 'c']);
        $live = self::listen($names[0]);
        fclose(self::listen($names[1]));
        fclose(self::listen($names[2]));
        touch($names[0], time() - 2 * UnixSocketPath::STALE_SECONDS);
        touch($names[1], time() - 2 * UnixSocketPath::STALE_SECONDS);
        file_put_contents($this->short . '/notes', 'kept');
        touch($this->short . '/notes', 1);

        self::assertSame(1, UnixSocketPath::sweep());
        self::assertSame([true, false, true, true], array_map(file_exists(...), [...$names, $this->short . '/notes']));
        fclose($live);
    }

    /** `serve url` finds a server of before the update, whose socket has the name that PHP left. */
    public function testTheControlSocketOfALongStateDirectoryIsFound(): void
    {
        $state = StateDir::open($this->root . '/' . str_repeat('d', 100 - \strlen($this->root) - 1));
        self::assertSame(100, \strlen($state->path));
        self::assertLessThanOrEqual(UnixSocketPath::limit(), \strlen($state->controlSocketPath()));
        self::assertSame([substr($state->path . '/control.sock', 0, UnixSocketPath::limit())], $state->controlSocketPaths(), 'not one in a directory that is not there');
        UnixSocketPath::prepare($state->controlSocketPath());
        self::assertSame($state->controlSocketPath(), $state->controlSocketPaths()[0]);

        $usual = StateDir::open($this->root . '/state');
        self::assertSame([$usual->path . '/control.sock'], $usual->controlSocketPaths());
    }

    private static function assertRefused(string $path): void
    {
        self::assertFalse(UnixSocketPath::isTrusted($path));
        try {
            UnixSocketPath::prepare($path);
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('set TMPDIR', $e->getMessage());

            return;
        }
        self::fail('it was taken');
    }

    /** @return resource */
    private static function listen(string $path, ?string $unlink = null)
    {
        if ($unlink !== null) {
            unlink($unlink);
        }
        $server = stream_socket_server('unix://' . $path, $errno, $error);
        self::assertIsResource($server, (string) $error);

        return $server;
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }
            rmdir($path);

            return;
        }
        unlink($path);
    }
}
