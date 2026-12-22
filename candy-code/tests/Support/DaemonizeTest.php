<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Support\Daemonize;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Support\PrivateDir;
use SugarCraft\Code\Support\ProcessTree;

/**
 * `Support\Daemonize` (roadmap O-4a): ONE daemonize sequence in the two shapes
 * its callers need — the `php -r` source the `/bg` supervisor spawns, and the
 * in-process detach `serve --detach` runs — plus the pid + start-time process
 * identity, and `Support\PrivateDir`, the owner-private directory rule the
 * supervisor and the server state directory share.
 */
final class DaemonizeTest extends TestCase
{
    use ReapsForkedChildrenTrait;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/daemonize-' . \bin2hex(\random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
        foreach ((array) \glob($this->dir . '/*') as $file) {
            @\unlink((string) $file);
        }
        @\chmod($this->dir, 0o700);
        @\rmdir($this->dir);
    }

    public function testTheSupervisorEmbedsTheSharedSequenceVerbatim(): void
    {
        $code = Daemonize::code();

        self::assertStringContainsString('umask(0o077);', $code);
        self::assertSame(2, \substr_count($code, 'pcntl_fork()'), 'both forks are load-bearing');
        self::assertStringContainsString('posix_setsid() >= 0 || posix_setpgid(0, 0);', $code);
        self::assertLessThan(\strpos($code, 'posix_setsid'), (int) \strpos($code, 'pcntl_fork'), 'setsid sits between the forks');

        $daemon = (new BackgroundSupervisor())->buildSessionDaemonCode('/s', '/b', '/t', 'id', 'task', '/w', 'p', 'm', 5);
        self::assertStringStartsWith($code, $daemon, 'the /bg launcher runs the one sequence, not a copy');
        self::assertStringContainsString('BackgroundSessionRunner::main', $daemon);
    }

    public function testTheGeneratedSequenceIsValidPhp(): void
    {
        $tokens = \token_get_all('<?php ' . Daemonize::code());

        self::assertNotEmpty($tokens);
        self::assertSame(0, \preg_match('/\bexitNow\b/', Daemonize::code()), 'the launcher has no autoloader yet; it may only exit()');
    }

    public function testStartTimeIsTheProcessIdentityTheSupervisorUses(): void
    {
        $pid = (int) \getmypid();
        $start = Daemonize::startTime($pid);
        if ($start === null) {
            self::markTestSkipped('procfs cannot report a start time here');
        }

        self::assertSame($start, BackgroundSupervisor::procStartTime($pid));
        self::assertTrue(Daemonize::isSameProcess($pid, $start));
        self::assertTrue(Daemonize::isSameProcess($pid, null));
        self::assertFalse(Daemonize::isSameProcess($pid, $start + 1), 'a different start time is a different process');
        self::assertFalse(Daemonize::isSameProcess(0, null));
        self::assertNull(Daemonize::startTime(0));
    }

    /**
     * Without a start time the pid alone decides: procfs or signal 0 on
     * POSIX, Kernel32 on Windows, where neither exists and every server
     * record, parent watchdog and IPC owner used to read as gone.
     */
    public function testThisProcessIsLiveAndAnExitedChildIsGoneWithoutAStartTime(): void
    {
        self::assertTrue(Daemonize::isSameProcess((int) \getmypid(), null), 'this very process reads as gone');

        $child = \proc_open([\PHP_BINARY, '-r', 'exit(0);'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        $pid = (int) \proc_get_status($child)['pid'];
        \fclose($pipes[0]);
        \stream_get_contents($pipes[1]);
        $stderr = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        \proc_close($child);

        self::assertSame('', $stderr);
        self::assertFalse(Daemonize::isSameProcess($pid, null), 'a child that exited and was reaped still reads as live');
    }

    public function testAZombieAndAReapedChildAreGone(): void
    {
        if (!\function_exists('pcntl_fork') || Daemonize::startTime((int) \getmypid()) === null) {
            self::markTestSkipped('needs pcntl and procfs');
        }

        $pid = $this->forkTracked();
        if ($pid === 0) {
            ForkedChild::exitNow(0);
        }
        self::assertGreaterThan(0, $pid);

        // Exited but not yet waited: a zombie, which has done all it will do.
        $deadline = \microtime(true) + 5.0;
        while ((\SugarCraft\Code\Support\ProcessTree::stat($pid)['state'] ?? 'Z') !== 'Z' && \microtime(true) < $deadline) {
            \usleep(10_000);
        }
        self::assertFalse(Daemonize::isSameProcess($pid, null), 'a zombie counts as gone');

        $this->reapTrackedForkedChildren();
        self::assertFalse(Daemonize::isSameProcess($pid, null));
        self::assertNull(Daemonize::startTime($pid));
    }

    /**
     * A daemon that reports while the process it was forked from still lives is
     * still in the tree of whoever started it, and a kill of that tree ends it.
     * Both launchers are slow here: the first one stays until the test is done,
     * the second until the daemon has reported, or for half a second.
     */
    public function testTheLaunchedDaemonReportsOnlyOnceItHasLeftTheTreeOfItsStarter(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_setsid') || !ProcessTree::available()) {
            self::markTestSkipped('needs pcntl, posix and procfs');
        }

        PrivateDir::ensure($this->dir, 'test');
        $release = \var_export($this->dir . '/release', true);
        $middle = \var_export($this->dir . '/middle', true);
        $report = \var_export($this->dir . '/report', true);
        $parts = \explode('if ($pid > 0) { exit(0); }', Daemonize::code());
        self::assertCount(3, $parts, 'the two parents leave in the shape this test slows down');
        $code = $parts[0]
            . 'if ($pid > 0) { for ($n = 0; $n < 3000 && !is_file(' . $release . '); $n++) { usleep(10000); } exit(0); }'
            . $parts[1]
            . 'if ($pid > 0) { file_put_contents(' . $middle . ', (string) getmypid()); for ($n = 0; $n < 50 && !is_file(' . $report . '); $n++) { usleep(10000); } exit(0); }'
            . $parts[2]
            . '$line = json_encode(["pid" => getmypid(), "ppid" => posix_getppid()]);'
            . 'file_put_contents(' . $report . ' . ".part", $line); rename(' . $report . ' . ".part", ' . $report . ');'
            . 'for ($n = 0; $n < 3000 && !is_file(' . $release . '); $n++) { usleep(10000); }';

        $launcher = \proc_open([\PHP_BINARY, '-r', $code], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($launcher);
        try {
            $facts = $this->awaitReport($this->dir . '/report');
            $tree = ProcessTree::descendants((int) \getmypid());
            self::assertContains((int) \proc_get_status($launcher)['pid'], $tree, 'fixture: the first launcher still runs');
        } finally {
            \touch($this->dir . '/release');
            $stderr = (string) \stream_get_contents($pipes[2]);
            \fclose($pipes[2]);
            \proc_close($launcher);
        }

        self::assertSame('', $stderr);
        self::assertNotSame((int) \file_get_contents($this->dir . '/middle'), $facts['ppid'], 'the daemon reported below the process it was forked from');
        self::assertNotContains($facts['pid'], $tree, 'the daemon reported while it was in the tree of its starter');
    }

    /** The same for {@see Daemonize::detach()}, whose daemon is found by its ready file. */
    public function testTheDetachedDaemonStartsOnlyOnceTheIntermediateIsGone(): void
    {
        if (Daemonize::unavailableReason() !== null) {
            self::markTestSkipped('needs pcntl, posix and ffi: ' . Daemonize::unavailableReason());
        }

        PrivateDir::ensure($this->dir, 'test');
        $child = $this->forkTracked();
        if ($child === 0) {
            Daemonize::detach($this->dir . '/daemon.log', function (): int {
                \file_put_contents($this->dir . '/report.part', \json_encode(['pid' => \getmypid(), 'ppid' => \posix_getppid()]));
                \rename($this->dir . '/report.part', $this->dir . '/report');
                ForkedChild::exitNow(0);
            }, function (): void {
                \file_put_contents($this->dir . '/middle', (string) \getmypid());
                for ($n = 0; $n < 50 && !\is_file($this->dir . '/report'); $n++) {
                    \usleep(10_000);
                }
            });
            ForkedChild::exitNow(0);
        }
        self::assertGreaterThan(0, $child);

        $facts = $this->awaitReport($this->dir . '/report');
        self::assertNotSame((int) \file_get_contents($this->dir . '/middle'), $facts['ppid'], 'the daemon ran below the intermediate process');
    }

    /** @return array{pid: int, ppid: int} */
    private function awaitReport(string $path): array
    {
        $deadline = \microtime(true) + 20.0;
        while (!\is_file($path) && \microtime(true) < $deadline) {
            \usleep(5_000);
            \clearstatcache(true, $path);
        }
        self::assertFileExists($path, 'the daemon never reported: ' . @\file_get_contents($this->dir . '/daemon.log'));

        return \json_decode((string) \file_get_contents($path), true);
    }

    public function testDetachLeavesADaemonInItsOwnSessionWithItsStdioMoved(): void
    {
        if (Daemonize::unavailableReason() !== null || !\is_dir('/proc/self/fd')) {
            self::markTestSkipped('needs pcntl, posix, ffi and procfs: ' . (Daemonize::unavailableReason() ?? 'no /proc'));
        }

        PrivateDir::ensure($this->dir, 'test');
        $log = $this->dir . '/daemon.log';
        $ourSession = \posix_getsid(0);

        // The detach runs in a forked child so the daemon is a copy of a
        // process that leaves through exitNow(), not of PHPUnit itself.
        $child = $this->forkTracked();
        if ($child === 0) {
            Daemonize::detach($log, static function (): int {
                $stat = \SugarCraft\Code\Support\ProcessTree::stat((int) \getmypid());
                echo \json_encode([
                    'pid' => \getmypid(),
                    'ppid' => $stat['ppid'] ?? null,
                    'sid' => \posix_getsid(0),
                    'stdin' => @\readlink('/proc/self/fd/0'),
                    'umask' => \umask(),
                ]) . "\n";
                \fwrite(\STDERR, "to-stderr\n");
                ForkedChild::exitNow(0);
            });
            ForkedChild::exitNow(0);
        }
        self::assertGreaterThan(0, $child);
        // The child returned from detach() once the intermediate was reaped.
        \pcntl_waitpid($child, $status);
        $this->forgetForkedChild($child);

        $facts = null;
        $deadline = \microtime(true) + 10.0;
        while (\microtime(true) < $deadline) {
            $text = (string) @\file_get_contents($log);
            if (\str_contains($text, 'to-stderr')) {
                $facts = \json_decode(\strtok($text, "\n"), true);
                break;
            }
            \usleep(20_000);
        }

        self::assertIsArray($facts, 'the daemon never wrote to its log: ' . (string) @\file_get_contents($log));
        self::assertNotSame($child, $facts['pid']);
        self::assertNotSame($child, $facts['ppid'], 'the daemon was reparented, not left a child of its spawner');
        self::assertNotSame($ourSession, $facts['sid'], 'setsid() did not take');
        self::assertNotSame($facts['pid'], $facts['sid'], 'the daemon leads its session: the second fork did not happen');
        self::assertSame('/dev/null', $facts['stdin']);
        self::assertSame(Daemonize::UMASK, $facts['umask']);
        HostFs::assertModeBits(0o600, $log, 'the log is created owner-only');
    }

    public function testPrivateDirCreatesExactlyOwnerPrivateAndRefusesAnythingElse(): void
    {
        self::assertSame($this->dir, PrivateDir::ensure($this->dir, 'test'));
        HostFs::assertModeBits(0o700, $this->dir);
        self::assertTrue(PrivateDir::isPrivate($this->dir));

        HostFs::requireModeBits();
        \chmod($this->dir, 0o750);
        self::assertFalse(PrivateDir::isPrivate($this->dir));
        self::assertStringContainsString('chmod 700', (string) PrivateDir::refusal($this->dir, 'test'));
        \chmod($this->dir, 0o700);

        $link = $this->dir . '/link';
        HostFs::symlinkOrSkip($this->dir, $link);
        self::assertStringContainsString('symbolic link', (string) PrivateDir::refusal($link, 'test'));

        $file = $this->dir . '/file';
        \touch($file);
        self::assertStringContainsString('not a directory', (string) PrivateDir::refusal($file, 'test'));

        if (\function_exists('posix_geteuid')) {
            self::assertStringContainsString('owned by uid', (string) PrivateDir::refusal($this->dir, 'test', \posix_geteuid() + 1));
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('test directory');
        PrivateDir::ensure($link, 'test');
    }
}
