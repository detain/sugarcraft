<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Support\OpcacheFlags;

/** @see OpcacheFlags */
final class OpcacheFlagsTest extends TestCase
{
    use RemovesTempDirHoldingLockSidecarsTrait;

    private string $home = '';

    private string|false $optOut = false;

    protected function setUp(): void
    {
        if (!\extension_loaded('Zend OPcache') || \PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('no opcache to configure on this host');
        }
        $this->home = sys_get_temp_dir() . '/candy_code_opcache_' . bin2hex(random_bytes(6));
        mkdir($this->home, 0o700);
        $this->optOut = getenv(OpcacheFlags::OPCACHE_OPT_OUT_ENV);
        putenv(OpcacheFlags::OPCACHE_OPT_OUT_ENV);
    }

    protected function tearDown(): void
    {
        if ($this->home !== '') {
            putenv(OpcacheFlags::OPCACHE_OPT_OUT_ENV . ($this->optOut === false ? '' : '=' . $this->optOut));
            self::removeTempTree($this->home);
        }
    }

    public function testAChildIsGivenAPrivateDirectoryForItsCompiledFiles(): void
    {
        $dir = $this->home . '/.candy-code/cache/opcache/' . \PHP_VERSION;

        $flags = OpcacheFlags::forChild($this->home);

        self::assertContains('opcache.enable_cli=1', $flags);
        self::assertContains('opcache.file_cache=' . $dir, $flags);
        self::assertContains('opcache.validate_timestamps=1', $flags, 'an updated file is compiled again');
        HostFs::assertModeBits(0o700, $dir);
        HostFs::assertModeBits(0o700, \dirname($dir));
        self::assertSame($flags, OpcacheFlags::forChild($this->home), 'and the same again once it exists');
    }

    public function testTheOptOutIsAFlag(): void
    {
        foreach (['1' => false, 'yes' => false, '0' => true, '' => true] as $value => $on) {
            putenv(OpcacheFlags::OPCACHE_OPT_OUT_ENV . '=' . $value);
            self::assertSame($on, OpcacheFlags::forChild($this->home) !== [], "set to '{$value}'");
        }
    }

    /** What is in there gets executed: nobody else may be able to put it there. */
    public function testADirectoryThatIsNotThisUsersAloneIsNotUsed(): void
    {
        HostFs::requireModeBits();
        HostFs::requirePosixIdentity();
        self::assertSame([], OpcacheFlags::forChild($this->home, posix_geteuid() + 1), 'owned by somebody else');
        self::assertNotSame([], OpcacheFlags::forChild($this->home));

        $outer = $this->home . '/.candy-code/cache/opcache';
        foreach ([$outer . '/' . \PHP_VERSION, $outer] as $dir) {
            chmod($dir, 0o770);
            self::assertSame([], OpcacheFlags::forChild($this->home), $dir);
            chmod($dir, 0o700);
        }

        rename($outer, $this->home . '/elsewhere');
        symlink($this->home . '/elsewhere', $outer);
        self::assertSame([], OpcacheFlags::forChild($this->home), 'a link to a directory');
    }

    public function testAHomeThatWouldBeReadAsIniSyntaxIsNotUsed(): void
    {
        self::assertSame([], OpcacheFlags::forChild($this->home . '/${PATH}'));
        self::assertSame([], OpcacheFlags::forChild($this->home . '/a"b'));
        self::assertSame(['.', '..'], scandir($this->home), 'nothing was created');
    }

    public function testTheRelaunchRepeatsTheWholeCommandLine(): void
    {
        $argv = ['bin/candy-code', '--root', '/a b', ''];
        $line = "php\0-d\0memory_limit=2G\0" . implode("\0", $argv) . "\0";

        self::assertSame(
            ['-d', 'candy_code.opcache_relaunch=1', '-d', 'x=1', '-d', 'memory_limit=2G', ...$argv],
            OpcacheFlags::relaunchArguments($line, $argv, ['-d', 'x=1']),
        );
        self::assertNull(OpcacheFlags::relaunchArguments($line, $argv, []), 'nothing to add');
        self::assertNull(OpcacheFlags::relaunchArguments('', $argv, ['-d', 'x=1']), 'a host without /proc');
        self::assertNull(OpcacheFlags::relaunchArguments($line, ['other', 'words'], ['-d', 'x=1']), 'not this script\'s command line');
        self::assertNull(OpcacheFlags::relaunchArguments("bin/candy-code\0", ['bin/candy-code'], ['-d', 'x=1']), 'no php binary in front');
    }

    /** On a real terminal: one relaunch, in the same process, that kept php's own options. */
    public function testATerminalLaunchStartsOverExactlyOnce(): void
    {
        if (!is_readable('/proc/self/cmdline') || !\function_exists('pcntl_exec') || !\function_exists('posix_isatty') || (string) \ini_get('opcache.file_cache') !== '') {
            self::markTestSkipped('this host cannot relaunch');
        }
        $starts = $this->starts([]);
        self::assertCount(2, $starts);
        self::assertSame($starts[0]['pid'], $starts[1]['pid']);
        self::assertSame(['', $this->home . '/.candy-code/cache/opcache/' . \PHP_VERSION], array_column($starts, 'cache'));
        self::assertSame(['321M', '321M'], array_column($starts, 'memory'));
        self::assertSame([['a b'], ['a b']], array_column($starts, 'arguments'));

        self::assertCount(1, $this->starts([OpcacheFlags::OPCACHE_OPT_OUT_ENV => '1']), 'opted out');
        chmod($this->home . '/.candy-code/cache/opcache', 0o755);
        self::assertCount(1, $this->starts([]), 'a directory that may not be used');
    }

    /**
     * Run a script on a terminal that notes each start of itself, then asks
     * for the relaunch.
     *
     * @param array<string, string> $env
     *
     * @return list<array{pid: int, cache: string, memory: string, arguments: list<string>}>
     */
    private function starts(array $env): array
    {
        $script = $this->home . '/launch.php';
        $log = $this->home . '/starts';
        @unlink($log);
        file_put_contents($script, '<?php require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'file_put_contents(' . var_export($log, true) . ', json_encode(["pid" => getmypid(), "cache" => ini_get("opcache.file_cache"), '
            . '"memory" => ini_get("memory_limit"), "arguments" => array_slice($argv, 1)]) . "\n", FILE_APPEND);'
            . '\\' . OpcacheFlags::class . '::relaunch();');
        $process = proc_open(
            [\PHP_BINARY, '-d', 'memory_limit=321M', $script, 'a b'],
            [0 => ['pty'], 1 => ['pty'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env + ['HOME' => $this->home] + getenv(),
        );
        self::assertIsResource($process);
        $errors = stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $errors);

        return array_map(static fn (string $line): array => json_decode($line, true, flags: \JSON_THROW_ON_ERROR), file($log, \FILE_IGNORE_NEW_LINES) ?: []);
    }
}
