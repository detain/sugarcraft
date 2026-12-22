<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Server\Http\DirectClient;
use SugarCraft\Code\Server\Http\SocketOwner;

/**
 * Whose program is at the other end of a loopback connection, read from the
 * kernel's table of sockets. Uid 1000 runs the server on port 7420 (1CFC).
 */
final class SocketOwnerTest extends TestCase
{
    private const HEAD = "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n";

    /** The owner's browser on 40001 (9C41), nginx (uid 33) on 40002, a connection from another network namespace on 40003. */
    private const TCP = self::HEAD . <<<'TXT'
           0: 0100007F:1CFC 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1000        0 111 1 0000000000000000 100 0 0 10 0
           1: 0100007F:9C41 0100007F:1CFC 01 00000000:00000000 00:00000000 00000000  1000        0 112 1 0000000000000000 20 4 30 10 -1
           2: 0100007F:1CFC 0100007F:9C41 01 00000000:00000000 00:00000000 00000000  1000        0 113 1 0000000000000000 20 4 30 10 -1
           3: 0100007F:9C42 0100007F:1CFC 01 00000000:00000000 02:000A3F2B 00000000    33        0 114 1 0000000000000000 20 4 30 10 -1
           4: 0100007F:1CFC 0100007F:9C42 01 00000000:00000000 00:00000000 00000000  1000        0 115 1 0000000000000000 20 4 30 10 -1
           5: 0100007F:1CFC 0100007F:9C43 01 00000000:00000000 00:00000000 00000000  1000        0 116 1 0000000000000000 20 4 30 10 -1

        TXT;

    /** The browser on ::1, and docker's proxy (root) reaching 127.0.0.1 through an IPv6 socket. */
    private const TCP6 = self::HEAD . <<<'TXT'
           0: 00000000000000000000000001000000:9C44 00000000000000000000000001000000:1CFC 01 00000000:00000000 00:00000000 00000000  1000        0 121 1 0000000000000000 20 4 30 10 -1
           1: 0000000000000000FFFF00000100007F:9C45 0000000000000000FFFF00000100007F:1CFC 01 00000000:00000000 00:00000000 00000000     0        0 122 1 0000000000000000 20 4 30 10 -1

        TXT;

    public function testTheOwnerOfTheOtherEndDecides(): void
    {
        if (\pack('S', 1) !== "\x01\x00") {
            self::markTestSkipped('the tables here are written by a little-endian machine');
        }
        $own = static fn (string $address, int $port): ?bool => SocketOwner::isOwn($address, $port, $address, 7420, self::tables(...), 1000);

        self::assertTrue($own('127.0.0.1', 40001), 'the browser of the user who runs the server');
        self::assertFalse($own('127.0.0.1', 40002), 'nginx');
        self::assertFalse($own('127.0.0.1', 40003), 'only the server\'s own end is on this system');
        self::assertTrue($own('::1', 40004));
        self::assertFalse($own('127.0.0.1', 40005), 'a proxy of root\'s, on an IPv6 socket');
        self::assertNull($own('127.0.0.1', 40009), 'a table that does not know the connection says nothing');
        self::assertNull(SocketOwner::isOwn('127.0.0.1', 40001, '127.0.0.1', 7420, static fn (): string => '', 1000), 'no table');
        self::assertNull(SocketOwner::isOwn('', 40001, '127.0.0.1', 7420, self::tables(...), 1000));
    }

    public function testARequestThroughAnotherUsersProgramIsNotDirect(): void
    {
        if (!\function_exists('posix_geteuid') || \pack('S', 1) !== "\x01\x00") {
            self::markTestSkipped('needs a uid to compare with, on a little-endian machine');
        }
        $sent = static fn (int $port, ?\Closure $tables, string $address = '127.0.0.1'): bool => DirectClient::sent(new ServerRequest('GET', '/ws', serverParams: [
            'REMOTE_ADDR' => $address, 'REMOTE_PORT' => $port, 'SERVER_ADDR' => $address, 'SERVER_PORT' => 7420,
        ]), $tables);
        $asMe = static fn (string $table): string => \str_replace('  1000  ', '  ' . \posix_geteuid() . '  ', self::tables($table));
        $asOther = static fn (string $table): string => \str_replace('  1000  ', '  ' . (\posix_geteuid() + 1) . '  ', self::tables($table));

        self::assertTrue($sent(40001, $asMe));
        self::assertFalse($sent(40001, $asOther));
        self::assertTrue($sent(40004, $asMe, '[::1]'), 'as ReactPHP writes an IPv6 address');
        self::assertFalse($sent(40004, $asOther, '[::1]'));
        self::assertTrue($sent(40001, static fn (): string => ''), 'where nobody can tell, the address and the headers decide');
    }

    /** The real table, for a connection this test makes itself. */
    public function testTheSystemsOwnTableIsRead(): void
    {
        if (!\is_readable('/proc/net/tcp') || !\function_exists('posix_geteuid')) {
            self::markTestSkipped('needs /proc/net/tcp');
        }
        $server = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $client = \stream_socket_client('tcp://' . \stream_socket_get_name($server, false));
        self::assertIsResource($client);
        $port = static fn (string $name): int => (int) \substr($name, (int) \strrpos($name, ':') + 1);
        $ends = [$port((string) \stream_socket_get_name($client, false)), $port((string) \stream_socket_get_name($client, true))];

        self::assertTrue(SocketOwner::isOwn('127.0.0.1', $ends[0], '127.0.0.1', $ends[1]));
        self::assertFalse(SocketOwner::isOwn('127.0.0.1', $ends[0], '127.0.0.1', $ends[1], self: \posix_geteuid() + 1));
        \fclose($client);
        \fclose($server);
    }

    private static function tables(string $table): string
    {
        return $table === 'tcp' ? self::TCP : self::TCP6;
    }
}
