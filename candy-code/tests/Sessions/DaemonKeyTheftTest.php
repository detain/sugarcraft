<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Sessions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionRunner;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Support\Daemonize;
use SugarCraft\Code\Support\ProcessContainment;

/**
 * The message key a background daemon is started with, under attack: another
 * process of the same user, such as a command an agent runs, opens every
 * descriptor of the launcher and the daemon through `/proc` and reads what it
 * can. With the key it could approve things in the user's name.
 */
final class DaemonKeyTheftTest extends TestCase
{
    use StoppableDaemonFixtureTrait;

    /**
     * The thief: `php -r <this> <marker> <report> <stop file>`. Until the stop
     * file exists it tries every descriptor of every process whose command
     * line has the marker, and reports each new outcome as a JSON line.
     */
    private const THIEF = <<<'PHP'
        [, $marker, $report, $stop] = $argv;
        // Not fopen(): it follows the link by name first, and `pipe:[1]` is no file.
        $libc = FFI::cdef('int open(const char *path, int flags, ...); long read(int fd, void *to, size_t n); int close(int fd);');
        $buffer = $libc->new('char[4096]');
        $seen = [];
        touch($report);
        do {
            $last = file_exists($stop);
            foreach (glob('/proc/[0-9]*', GLOB_NOSORT) as $dir) {
                if (basename($dir) === (string) getmypid() || !str_contains((string) @file_get_contents($dir . '/cmdline'), $marker)) {
                    continue;
                }
                foreach (@scandir($dir . '/fd') ?: [] as $fd) {
                    $link = ctype_digit($fd) ? (string) @readlink("$dir/fd/$fd") : '';
                    if ($link === '') {
                        continue;
                    }
                    // Read only, and not waiting (O_NONBLOCK) for something to read.
                    $end = $libc->open("$dir/fd/$fd", 0o4000);
                    $read = $end < 0 ? 0 : $libc->read($end, $buffer, 4096);
                    $row = json_encode(['pid' => (int) basename($dir), 'fd' => (int) $fd, 'link' => $link, 'opened' => $end >= 0,
                        'read' => $read > 0 ? FFI::string($buffer, $read) : ''], JSON_INVALID_UTF8_SUBSTITUTE);
                    if ($end >= 0) {
                        $libc->close($end);
                    }
                    if (!isset($seen[$row])) {
                        $seen[$row] = true;
                        file_put_contents($report, $row . "\n", FILE_APPEND);
                    }
                }
            }
        } while (!$last);
        PHP;

    private string $root = '';

    /** @var list<resource> */
    private array $children = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['proc_open', 'pcntl_fork', 'posix_setsid', 'stream_socket_server'] as $function) {
            if (!\function_exists($function)) {
                self::markTestSkipped("{$function}() unavailable");
            }
        }
        if (!is_dir('/proc/self/fd') || !\extension_loaded('ffi')) {
            self::markTestSkipped('the thief opens other processes\' descriptors through procfs, with ext-ffi');
        }
        // SHORT: the socket path inside it must fit 108 bytes.
        $this->root = sys_get_temp_dir() . '/kt' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o700);
        $this->setUpDaemonFixture();
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (\is_resource($child)) {
                proc_terminate($child, 9);
                proc_close($child);
            }
        }
        if ($this->fixtureHome !== '') {
            $this->tearDownDaemonFixture();
        }
        $this->removeTree($this->root);
        parent::tearDown();
    }

    /** The thief gets a key out of a pipe, which is why the daemon's does not go through one. */
    public function testNobodyElseReadsTheKeyWhileItWaitsForTheDaemon(): void
    {
        $key = bin2hex(random_bytes(32));

        [$stolen, $left] = $this->startUnderAttack(['pipe', 'r'], $key);
        self::assertContains($key . "\n", array_column($stolen, 'read'), 'the thief works');
        self::assertNotSame($key, $left);

        [$stolen, $left, $link] = $this->startUnderAttack(ProcessContainment::secretDescriptor(), $key);
        $tried = array_values(array_filter($stolen, static fn (array $row): bool => $row['link'] === $link));
        self::assertNotSame([], $tried, 'the thief went for the descriptor');
        foreach ($tried as $row) {
            self::assertFalse($row['opened'], 'the end the key waits in was opened from outside');
        }
        self::assertStringNotContainsString($key, implode('', array_column($stolen, 'read')));
        self::assertSame(AgentInbox::keyId((string) hex2bin($key)), $left, 'and the daemon has its key');
    }

    public function testARealDaemonKeepsItsKeyFromAThiefThatWaitedForIt(): void
    {
        $marker = '/' . basename($this->root) . '/';
        [$thief, $report] = $this->startThief($marker);

        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $started = $this->spawnSleepingDaemon($supervisor);
        $key = $supervisor->inboxKey($started['session']->id);
        self::assertNotNull($key, 'the daemon said that the key arrived');
        $rows = $this->stopThief($thief, $report);

        self::assertContains($started['ipc']['pid'], array_column($rows, 'pid'), 'the thief went for the daemon');
        self::assertStringNotContainsString(bin2hex($key), implode('', array_column($rows, 'read')));

        $supervisor->stopSession($started['session']->id);
    }

    /** The descriptor is gone once it was read, for the daemon and for every command it starts. */
    public function testTheDescriptorIsClosedOnceTheKeyIsRead(): void
    {
        [$rows, , $link, $after] = $this->startUnderAttack(ProcessContainment::secretDescriptor(), bin2hex(random_bytes(32)));

        self::assertContains($link, array_column($rows, 'link'));
        self::assertNotContains($link, $after);
    }

    /** A daemon that has not got the key cannot tell the user's word from anybody's, so nothing is signed for it. */
    public function testADaemonThatDoesNotNameTheKeyGetsNoMessagesFromTheUser(): void
    {
        foreach (['', BackgroundSessionRunner::KEY_PREFIX . AgentInbox::keyId(random_bytes(32)) . "\n"] as $line) {
            $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
            $session = null;
            $supervisor->spawnSessionAsync('no key', $this->agent(), 'wait', $this->fixtureHome)
                ->then(static function (BackgroundSession $started) use (&$session): void {
                    $session = $started;
                });
            // The accept queue is served in order, and PHP has not started in the launcher yet.
            $pending = (new \ReflectionProperty(BackgroundSupervisor::class, 'pendingSpawns'))->getValue($supervisor);
            $id = (string) array_key_first($pending);
            $daemon = stream_socket_client('unix://' . $pending[$id]['socketPath']);
            self::assertIsResource($daemon);
            fwrite($daemon, BackgroundSessionRunner::HANDSHAKE_PREFIX . BackgroundSessionRunner::HANDSHAKE_MAJOR
                . ':' . $id . ':' . getmypid() . ':' . $pending[$id]['token'] . "\n" . $line);
            $supervisor->advanceSpawns();
            fclose($daemon);

            self::assertInstanceOf(BackgroundSession::class, $session, 'the daemon itself is accepted');
            self::assertNull($supervisor->inboxKey($id));
            foreach (['socketPath', 'bufferPath', 'tokenPath', 'logPath'] as $file) {
                $this->fixtureFiles[] = $pending[$id][$file];
            }
        }
    }

    /**
     * Start the daemon's code with $descriptor as its fourth, attacked before
     * it has read the key and after.
     *
     * @param array<int, string> $descriptor
     * @return array{0: list<array{pid: int, fd: int, link: string, opened: bool, read: string}>, 1: string, 2: string, 3: list<string>}
     *         what the thief reports, the id of the key the daemon ended up with, what its fourth descriptor
     *         was, and what descriptors it had at the end
     */
    private function startUnderAttack(array $descriptor, string $key): array
    {
        $dir = $this->root . '/' . bin2hex(random_bytes(4));
        mkdir($dir, 0o700);
        // Without the forks. It waits before it reads, so the thief is sure to get its turn.
        $code = '$link = readlink("/proc/self/fd/3");
            while (!file_exists("' . $dir . '/go")) { usleep(1000); }
            register_shutdown_function(static function () use ($link): void {
                $has = array_filter(array_map(static fn ($fd) => @readlink("/proc/self/fd/" . $fd), scandir("/proc/self/fd")));
                file_put_contents("' . $dir . '/end", json_encode([' . AgentInbox::class . '::keyId(' . AgentInbox::class . '::launchKey()), $link, array_values($has)]));
            });'
            . str_replace(Daemonize::code(), '', (new BackgroundSupervisor(tempRoot: $this->root))->buildSessionDaemonCode(
                $dir . '/none/s',
                $dir . '/b',
                $dir . '/t',
                'id',
                'task',
                $dir,
                'p',
                'm',
                5,
                readsInboxKey: true,
            ));
        $child = proc_open([PHP_BINARY, '-r', $code], [['file', '/dev/null', 'r'], ['file', $dir . '/out', 'w'], ['file', $dir . '/out', 'w'], $descriptor], $pipes);
        self::assertIsResource($child);
        $this->children[] = $child;
        fwrite($pipes[3], $key . "\n");
        if ($descriptor[0] === 'socket') {
            fclose($pipes[3]);
        }

        [$thief, $report] = $this->startThief($dir . '/go');
        $rows = $this->stopThief($thief, $report);
        // Only now: a pipe nobody can write to any more is nothing a thief can open.
        if (\is_resource($pipes[3])) {
            fclose($pipes[3]);
        }
        touch($dir . '/go');
        proc_close($child);
        [$id, $link, $after] = json_decode((string) file_get_contents($dir . '/end'), true);

        return [$rows, $id, $link, $after];
    }

    /** @return array{0: resource, 1: string} */
    private function startThief(string $marker): array
    {
        $report = $this->root . '/thief-' . bin2hex(random_bytes(4));
        $thief = proc_open([PHP_BINARY, '-r', self::THIEF, '--', $marker, $report, $report . '.stop'], [['file', '/dev/null', 'r'], ['file', $report . '.out', 'w'], ['file', $report . '.out', 'w']], $pipes);
        self::assertIsResource($thief);
        $this->children[] = $thief;
        $deadline = microtime(true) + 20.0;
        while (!file_exists($report) && microtime(true) < $deadline) {
            usleep(2_000);
        }
        self::assertFileExists($report, 'the thief started');

        return [$thief, $report];
    }

    /**
     * Let the thief finish one more whole round, and take its report.
     *
     * @param resource $thief
     * @return list<array{pid: int, fd: int, link: string, opened: bool, read: string}>
     */
    private function stopThief(mixed $thief, string $report): array
    {
        touch($report . '.stop');
        proc_close($thief);
        self::assertSame('', (string) file_get_contents($report . '.out'));

        return array_map(static fn (string $line): array => json_decode($line, true), file($report, FILE_IGNORE_NEW_LINES) ?: []);
    }

    private function agent(): Agent
    {
        return new Agent(name: 'bg-agent', description: '', prompt: '', model: '', provider: '', tools: [], skillNames: [], hooks: [], isActive: true);
    }
}
