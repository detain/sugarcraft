<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Http;

/**
 * Which user's program holds the other end of a loopback connection, by the
 * kernel's own table of sockets (`/proc/net/tcp`, `/proc/net/tcp6`).
 *
 * It tells the owner's browser from a relay another user runs here (nginx,
 * haproxy, docker's proxy, a root `socat`), which the headers do not have to
 * say. A relay of the same user (`ssh -L`) looks like any program of theirs.
 *
 * Linux only. The table is read once per call, so ask once per connection.
 */
final class SocketOwner
{
    private function __construct()
    {
    }

    /**
     * Whether the peer's socket belongs to the user this process runs as; null
     * when that cannot be told: another system, or a table that cannot be read
     * or does not know the connection at all.
     *
     * @param (\Closure(string): string)|null $read the content of the table `tcp` or `tcp6`; the system's when null
     * @param int|null $self the uid to compare with; this process's when null
     */
    public static function isOwn(string $peer, int $peerPort, string $server, int $serverPort, ?\Closure $read = null, ?int $self = null): ?bool
    {
        $self ??= \function_exists('posix_geteuid') ? \posix_geteuid() : null;
        $peerIp = @\inet_pton($peer);
        $serverIp = @\inet_pton($server);
        if ($self === null || $peerIp === false || $serverIp === false || \strlen($peerIp) !== \strlen($serverIp)) {
            return null;
        }
        $read ??= static fn (string $table): string => \PHP_OS_FAMILY === 'Linux' ? (string) @\file_get_contents('/proc/net/' . $table) : '';

        $known = false;
        foreach (self::spellings($peerIp, $serverIp) as [$table, $peerEnd, $serverEnd]) {
            $sockets = $read($table);
            $peerEnd .= \sprintf(':%04X', $peerPort);
            $serverEnd .= \sprintf(':%04X', $serverPort);
            $at = \strpos($sockets, ' ' . $peerEnd . ' ' . $serverEnd . ' ');
            if ($at !== false) {
                // "sl: local remote state queues timer retransmits UID ..."
                $fields = \preg_split('/ +/', \substr($sockets, $at + 1, 256)) ?: [];

                return ($fields[6] ?? '') === (string) $self;
            }
            $known = $known || \str_contains($sockets, ' ' . $serverEnd . ' ' . $peerEnd . ' ');
        }

        // This server's end is there and the other one is not: whoever holds that is not on this system.
        return $known ? false : null;
    }

    /**
     * How the tables write the two addresses. A program may also reach an IPv4
     * address through an IPv6 socket.
     *
     * @return list<array{string, string, string}> table, peer, server
     */
    private static function spellings(string $peer, string $server): array
    {
        if (\strlen($peer) === 16) {
            return [['tcp6', self::hex($peer), self::hex($server)]];
        }
        $mapped = \str_repeat("\0", 10) . "\xff\xff";

        return [
            ['tcp', self::hex($peer), self::hex($server)],
            ['tcp6', self::hex($mapped . $peer), self::hex($mapped . $server)],
        ];
    }

    /** The kernel prints an address as 32-bit numbers in the machine's own byte order. */
    private static function hex(string $address): string
    {
        $little = \pack('S', 1) === "\x01\x00";

        return \strtoupper(\implode('', \array_map(
            static fn (string $word): string => \bin2hex($little ? \strrev($word) : $word),
            \str_split($address, 4),
        )));
    }
}
