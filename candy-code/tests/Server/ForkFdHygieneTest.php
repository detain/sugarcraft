<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Server\Listener;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\HostProc;
use SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;

/**
 * o0-spikes (c), as a regression test: a forked child that keeps the server's
 * listener holds the port after the server closes it and accepts into a
 * backlog nobody reads; one that runs
 * {@see ForkedChild::closeInheritedServerFds()} first does neither.
 *
 * Both arms run, so the test proves it can see the hazard: the control child
 * (no close) must make the re-bind fail and the late connect succeed, or the
 * fixed arm's green would mean nothing.
 */
final class ForkFdHygieneTest extends TestCase
{
    use ReapsForkedChildrenTrait;

    /** How long a child holds whatever it inherited before it leaves. */
    private const CHILD_HOLD_SECONDS = 3;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\extension_loaded('ffi') || !\is_dir('/proc/self/fd')) {
            self::markTestSkipped('needs pcntl, ffi and /proc');
        }
    }

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
    }

    public function testAChildThatClosesTheRegisteredListenerReleasesThePort(): void
    {
        [$port, $held] = $this->closeServerWhileAChildHoldsIt(closeInChild: true);

        self::assertFalse($held['rebindFailed'], 'the port could not be re-bound: ' . $held['rebindError']);
        self::assertFalse($held['lateConnectAccepted'], 'a client of the closed server was accepted into a dead backlog');
        self::assertGreaterThan(0, $port);
    }

    public function testAChildThatKeepsTheListenerHoldsThePort(): void
    {
        [, $held] = $this->closeServerWhileAChildHoldsIt(closeInChild: false);

        self::assertTrue($held['rebindFailed'], 'the control child did not hold the port — this test cannot see the hazard');
        self::assertTrue($held['lateConnectAccepted'], 'the control child did not keep accepting — this test cannot see the hazard');
    }

    public function testTheChildClosesOnlyRegisteredDescriptorsAndEmptiesTheRegistry(): void
    {
        $pair = \stream_socket_pair(HostProc::SOCKET_PAIR_DOMAIN, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        $listener = Listener::bind('tcp://127.0.0.1:0', Loop::get());

        try {
            $pid = $this->forkTracked();
            if ($pid === 0) {
                $closed = ForkedChild::closeInheritedServerFds();
                // The unregistered socketpair end must still work; report both
                // facts on it and leave without running any shutdown.
                @\fwrite($pair[1], \sprintf('%d:%d', $closed, ForkedChild::registeredServerStreams()));
                ForkedChild::exitNow();
            }

            \stream_set_timeout($pair[0], 5);
            $report = (string) \fread($pair[0], 64);
            \pcntl_waitpid($pid, $status);
            $this->forgetForkedChild($pid);

            self::assertSame('1:0', $report, 'one listener closed, registry emptied, the unregistered pipe untouched');
            self::assertGreaterThanOrEqual(1, ForkedChild::registeredServerStreams(), 'the parent keeps its registry');
        } finally {
            $listener->close();
            \fclose($pair[0]);
            \fclose($pair[1]);
        }
    }

    public function testANeverServingProcessHasNothingToClose(): void
    {
        $before = ForkedChild::registeredServerStreams();
        $listener = Listener::bind('tcp://127.0.0.1:0', Loop::get());
        self::assertSame($before + 1, ForkedChild::registeredServerStreams());
        $listener->close();

        self::assertSame($before, ForkedChild::registeredServerStreams(), 'closing forgets');
    }

    /**
     * Order matters: the close must run before anything else the child does,
     * so nothing it spawns or forks first inherits the sockets; and OPcache
     * must be off before anything is loaded, since storing a class takes a
     * lock the parent waits for. Pinned on the source because the window it
     * guards is a moment inside a forked child.
     */
    public function testAForkedChildLetsGoOfWhatItSharesBeforeAnythingElse(): void
    {
        self::assertMatchesRegularExpression('/^\s*\$pid = \\\\pcntl_fork\(\);\s*if \(\$pid === 0\) \{\s*self::enter\(\);/', self::body('forkProcess'));
        self::assertMatchesRegularExpression('/^\s*@\\\\ini_set\(\'opcache\.enable\', \'0\'\);\s*self::closeInheritedServerFds\(\);/', self::body('enter'));
    }

    /** The statements of a method of {@see ForkedChild}. */
    private static function body(string $method): string
    {
        $method = new \ReflectionMethod(ForkedChild::class, $method);
        $lines = \array_slice((array) \file((string) $method->getFileName()), (int) $method->getStartLine() + 1, (int) $method->getEndLine() - (int) $method->getStartLine() - 2);

        return \implode('', $lines);
    }

    /**
     * The TUI holds PHP's cycle collector off while it lays out a long
     * transcript, and whatever it forks meanwhile inherits that for life.
     */
    public function testAChildCollectsCyclesAlthoughItsParentPausedThat(): void
    {
        $pair = \stream_socket_pair(HostProc::SOCKET_PAIR_DOMAIN, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        self::assertTrue(\gc_enabled());

        \gc_disable();
        try {
            $pid = $this->forkTracked();
            if ($pid === 0) {
                $inherited = \gc_enabled();
                ForkedChild::enter();
                @\fwrite($pair[1], \sprintf('%d:%d', $inherited, \gc_enabled()));
                ForkedChild::exitNow();
            }
        } finally {
            \gc_enable();
        }
        \stream_set_timeout($pair[0], 5);
        $report = (string) \fread($pair[0], 64);
        \pcntl_waitpid($pid, $status);
        $this->forgetForkedChild($pid);
        \fclose($pair[0]);
        \fclose($pair[1]);

        self::assertSame('0:1', $report);
    }

    /** So that the next fork somebody adds gets it as well. */
    public function testEveryForkGoesThroughTheOnePlace(): void
    {
        $exempt = [
            'Background/BackgroundSessionRunner.php' => 'its worker keeps the OPcache and the daemon, the only other one on it, lets go of it',
            'Support/Daemonize.php' => 'detaches before there is a server or a screen, and the daemon is no child that somebody kills: it keeps its OPcache',
            'Support/ForkedChild.php' => 'the one place',
        ];
        $src = \dirname(__DIR__, 2) . '/src/';
        $raw = [];
        $entered = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) \file_get_contents($file->getPathname());
            // Statements only; prose names the call too.
            if (\preg_match('/^(?!\s*(?:\*|\/\/)).*(?:=|return)[^\'"\n]*pcntl_fork\(\)/m', $source) === 1) {
                $raw[] = \str_replace($src, '', $file->getPathname());
            }
            // That one forks for itself, and its child calls back.
            if (\str_contains($source, 'ForkedTask::run(')) {
                self::assertMatchesRegularExpression('/ForkedTask::run\(\s*static function \([^{]*\{\s*ForkedChild::enter\(\);/', $source, $file->getPathname());
                ++$entered;
            }
        }
        \sort($raw);

        self::assertSame(\array_keys($exempt), $raw);
        self::assertSame(1, $entered);
    }

    /**
     * Storing takes a lock the parent waits for without a limit, and a child
     * can be stopped or killed at any moment of it. In a PHP of its own,
     * which has OPcache on whatever this one has; its JIT is off, since PHP
     * prints a warning for it beside a coverage driver.
     */
    public function testAForkedChildStoresNothingInTheOpcacheItShares(): void
    {
        if (!\extension_loaded('Zend OPcache')) {
            self::markTestSkipped('needs OPcache');
        }
        $dir = \sys_get_temp_dir() . '/cc_fork_opcache_' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0o700);
        foreach (['raw', 'ours', 'task'] as $name) {
            \file_put_contents("{$dir}/{$name}.php", '<?php return 1;');
            \touch("{$dir}/{$name}.php", \time() - 3600); // a fresh file is not cached
        }
        \file_put_contents($dir . '/main.php', '<?php
            require ' . \var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';
            $dir = __DIR__;
            if (($pid = pcntl_fork()) === 0) { include "$dir/raw.php"; posix_kill(getmypid(), 9); }
            pcntl_waitpid($pid, $status);
            if (($pid = SugarCraft\Code\Support\ForkedChild::forkProcess()) === 0) { include "$dir/ours.php"; posix_kill(getmypid(), 9); }
            pcntl_waitpid($pid, $status);
            $loop = new React\EventLoop\StreamSelectLoop();
            SugarCraft\Async\ForkedTask::run(static function () use ($dir): void { include "$dir/task.php"; }, static function (): void {}, $loop);
            $loop->run();
            foreach (["raw", "ours", "task"] as $name) { echo $name, opcache_is_script_cached("$dir/$name.php") ? " shared\n" : " alone\n"; }
            echo "parent ", ini_get("opcache.enable"), "\n";
        ');
        \exec(HostProc::sh('timeout -s KILL 30 ' . \escapeshellarg(\PHP_BINARY) . ' -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.file_cache_only=0 -d opcache.restrict_api= -d opcache.jit_buffer_size=0 ' . \escapeshellarg($dir . '/main.php') . ' 2>&1'), $lines);
        ProtocolFixture::removeTree($dir);

        self::assertSame(['raw shared', 'ours alone', 'task alone', 'parent 1'], $lines);
    }

    /**
     * Bind a listener, fork a child that holds it (closing it first when
     * $closeInChild), close it in the parent, then try to re-bind the port
     * and connect to it while the child is still alive.
     *
     * @return array{0: int, 1: array{rebindFailed: bool, rebindError: string, lateConnectAccepted: bool}}
     */
    private function closeServerWhileAChildHoldsIt(bool $closeInChild): array
    {
        $listener = Listener::bind('tcp://127.0.0.1:0', Loop::get());
        $port = (int) $listener->port();
        $ready = \stream_socket_pair(HostProc::SOCKET_PAIR_DOMAIN, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($ready);

        $pid = $this->forkTracked();
        if ($pid === 0) {
            if ($closeInChild) {
                ForkedChild::closeInheritedServerFds();
            }
            @\fwrite($ready[1], 'r');
            \sleep(self::CHILD_HOLD_SECONDS);
            ForkedChild::exitNow();
        }

        \stream_set_timeout($ready[0], 5);
        \fread($ready[0], 1);
        $listener->close();

        $rebind = @\stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
        $result = ['rebindFailed' => $rebind === false, 'rebindError' => (string) $errstr, 'lateConnectAccepted' => false];
        if ($rebind !== false) {
            \fclose($rebind);
        } else {
            $client = @\stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1.0);
            $result['lateConnectAccepted'] = $client !== false;
            if ($client !== false) {
                \fclose($client);
            }
        }

        if ($rebind !== false) {
            // Nothing holds the port: a connect must be refused, not parked.
            $client = @\stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1.0);
            $result['lateConnectAccepted'] = $client !== false;
            if ($client !== false) {
                \fclose($client);
            }
        }

        \posix_kill($pid, \SIGKILL);
        \pcntl_waitpid($pid, $status);
        $this->forgetForkedChild($pid);
        \fclose($ready[0]);
        \fclose($ready[1]);

        return [$port, $result];
    }
}
