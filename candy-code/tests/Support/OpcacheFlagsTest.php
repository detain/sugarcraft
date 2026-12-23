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
        $dir = $this->home . '/.candy-code/cache/opcache/' . OpcacheFlags::directoryName();

        $flags = OpcacheFlags::forChild($this->home);

        self::assertContains('opcache.enable_cli=1', $flags);
        self::assertContains('opcache.file_cache=' . $dir, $flags);
        self::assertContains('opcache.validate_timestamps=1', $flags, 'an updated file is compiled again');
        HostFs::assertModeBits(0o700, $dir);
        HostFs::assertModeBits(0o700, \dirname($dir));
        self::assertSame($flags, OpcacheFlags::forChild($this->home), 'and the same again once it exists');
    }

    /**
     * The compiler answers `extension_loaded()` and `function_exists()` once
     * and for all, so the files compiled with one set of extensions are wrong
     * with another.
     */
    public function testTheDirectoryIsNamedAfterWhatTheCompiledCodeDependsOn(): void
    {
        $name = OpcacheFlags::directoryName(['curl' => '8.3.1', 'swoole' => '5.1']);

        self::assertMatchesRegularExpression('/^' . preg_quote(\PHP_VERSION, '/') . '-[0-9a-f]{16}$/D', $name);
        self::assertSame($name, OpcacheFlags::directoryName(['swoole' => '5.1', 'curl' => '8.3.1']), 'the order says nothing');
        self::assertNotSame($name, OpcacheFlags::directoryName(['swoole' => '5.1']), 'an extension removed');
        self::assertNotSame($name, OpcacheFlags::directoryName(['curl' => '8.3.1', 'swoole' => '5.2']), 'an extension updated');

        $installed = \dirname((string) (new \ReflectionClass(\Composer\InstalledVersions::class))->getFileName()) . '/installed.php';
        $here = $this->nameInAProcess([]);
        self::assertSame($here, $this->nameInAProcess([]));
        self::assertNotSame($here, $this->nameInAProcess(['-d', 'disable_functions=exec']), 'a system setting');
        $reference = 'Composer\\InstalledVersions::reload(["reference" => "abc"] + require ' . var_export($installed, true) . ');';
        self::assertNotSame($here, $this->nameInAProcess([], $reference), 'another build installed');
    }

    /** The case that sent the wrong answer: an extension that is gone, asked by code compiled while it was there. */
    public function testCodeCompiledBeforePhpsConfigurationChangedIsNotRunAfterwards(): void
    {
        $script = $this->home . '/ask.php';
        file_put_contents($script, "<?php echo \\function_exists('exec') ? 'yes' : 'no';");
        touch($script, time() - 3600);

        foreach ([['yes', []], ['no', ['-d', 'disable_functions=exec']], ['yes', []]] as [$answer, $options]) {
            $name = $this->nameInAProcess($options);
            $flags = str_replace(OpcacheFlags::directoryName(), $name, OpcacheFlags::forChild($this->home));
            @mkdir($this->home . '/.candy-code/cache/opcache/' . $name, 0o700);
            self::assertSame($answer, $this->printed([...$flags, ...$options, $script]));
        }
    }

    /** Dormant on the command line until opcache is on there: it runs the web application's code. */
    public function testAWebServersPreloadDoesNotRun(): void
    {
        mkdir($this->home . '/ini');
        file_put_contents($this->home . '/ini/web.ini', 'opcache.preload=' . $this->home . "/gone.php\nopcache.enable_file_override=1\n"
            . "opcache.revalidate_freq=3600\nopcache.jit=tracing\nopcache.jit_buffer_size=8M\n");
        $env = ['PHP_INI_SCAN_DIR' => (string) getenv('PHP_INI_SCAN_DIR') . \PATH_SEPARATOR . $this->home . '/ini'];
        $settings = 'foreach (["preload", "enable_file_override", "revalidate_freq", "jit_buffer_size"] as $name) echo (int) ini_get("opcache." . $name), " ";';

        self::assertSame('0 0 0 0 ', $this->printed([...OpcacheFlags::forChild($this->home), '-r', $settings], $env));
    }

    /** What such a process compiles to is not what a child without those options would. */
    public function testAProcessStartedWithAnExtensionOfItsOwnGivesItsChildrenNoCache(): void
    {
        foreach ([
            "php\0bin/candy-code\0-d\0extension=curl\0" => false,
            "php\0-d\0memory_limit=2G\0-dopcache.preload=\0-d\0candy_code.opcache_relaunch=1\0bin/candy-code\0" => false,
            "php\0-d\0memory_limit=2G\0-r\0-n\0" => false,
            '' => false,
            "php\0-d\0extension=curl\0bin/candy-code\0" => true,
            "php\0-ddisable_functions=exec\0bin/candy-code\0" => true,
            "php\0-n\0bin/candy-code\0" => true,
        ] as $commandLine => $differently) {
            self::assertSame($differently, OpcacheFlags::startedDifferently($commandLine), str_replace("\0", ' ', $commandLine));
        }
    }

    public function testDirectoriesAnUpdateLeftBehindAreDeletedUnlessTheyAreInUse(): void
    {
        $outer = $this->home . '/.candy-code/cache/opcache';
        OpcacheFlags::forChild($this->home);
        $week = time() - 8 * 86400;
        $make = static function (string $name, ?int $used) use ($outer): string {
            mkdir($outer . '/' . $name . '/sub', 0o700, true);
            touch($outer . '/' . $name . '/sub/file.bin');
            if ($used !== null) {
                touch($outer . '/' . $name . '/in-use', $used);
            }

            return $outer . '/' . $name;
        };
        $left = $make('8.2.1-' . str_repeat('a', 16), $week);
        $halfDeleted = $make('8.2.1-' . str_repeat('b', 16) . '.old', $week);
        $running = $make('8.2.1-' . str_repeat('c', 16), $week);
        $recent = $make('8.2.1-' . str_repeat('d', 16), time() - 86400);
        $unmarked = $make('8.2.1-' . str_repeat('e', 16), null);
        $foreign = $make('notes', $week);
        symlink($foreign, $left . '/link');

        // A process that was started with $running's options, and says so.
        $code = 'require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . '; \\' . OpcacheFlags::class . '::hold(); echo "held\n"; fgets(STDIN);';
        $process = proc_open([\PHP_BINARY, '-d', 'opcache.file_cache=' . $running, '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("held\n", fgets($pipes[1]));

        OpcacheFlags::forChild($this->home);
        self::assertDirectoryExists($left, 'once a day is enough');

        $marker = $outer . '/' . OpcacheFlags::directoryName() . '/in-use';
        touch($marker, time() - 2 * 86400);
        OpcacheFlags::forChild($this->home);
        foreach ([$left, $left . '.old', $halfDeleted] as $gone) {
            self::assertDirectoryDoesNotExist($gone);
        }
        foreach ([$running, $recent, $unmarked, $foreign] as $kept) {
            self::assertFileExists($kept . '/sub/file.bin');
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[2]);
        proc_close($process);
        touch($marker, time() - 2 * 86400);
        OpcacheFlags::forChild($this->home);
        self::assertDirectoryDoesNotExist($running, 'its process has ended');
    }

    /** @param list<string> $options */
    private function nameInAProcess(array $options, string $before = ''): string
    {
        return $this->printed([...$options, '-r', 'require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';' . $before
            . 'echo \\' . OpcacheFlags::class . '::directoryName();']);
    }

    /**
     * What a php process started with $arguments prints.
     *
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    private function printed(array $arguments, array $env = []): string
    {
        $process = proc_open([\PHP_BINARY, ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env + getenv());
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $out . $errors);

        return (string) $out;
    }

    /** A forked child turns its own cache off, not that of a php it starts. */
    public function testAProcessThatTurnedItsOwnCacheOffStillConfiguresItsChildren(): void
    {
        $flags = 'require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'echo implode(" ", \\' . OpcacheFlags::class . '::forChild(' . var_export($this->home, true) . '));';
        $on = ['-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-r'];

        $given = $this->printed([...$on, $flags]);
        self::assertStringContainsString('opcache.file_cache=', $given);
        self::assertSame($given, $this->printed([...$on, 'ini_set("opcache.enable", "0");' . $flags]));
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
        foreach ([$outer . '/' . OpcacheFlags::directoryName(), $outer] as $dir) {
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
        self::assertSame(['', $this->home . '/.candy-code/cache/opcache/' . OpcacheFlags::directoryName()], array_column($starts, 'cache'));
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
