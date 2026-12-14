<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools\Script;

use SugarCraft\Code\Support\ProcessContainment;

/**
 * The transport under Code Mode's tool bridge: one connected stream that
 * carries the NDJSON frames between the parent runner and its script child.
 *
 * ## Two shapes
 *
 * POSIX: a unix socketpair. The child's end is handed over as descriptor 3
 * and {@see ScriptPrelude} opens `php://fd/3`.
 *
 * Windows: PHP has no AF_UNIX socketpair, and a child receives no descriptor
 * past 0-2. So the parent listens on 127.0.0.1 (never a wider address) on an
 * ephemeral port, the child dials that port, and two secrets gate the
 * connection:
 *
 *  - a one-time token, written to the child's STDIN rather than put in its
 *    argv or environment, where another process of the same user can read it.
 *    The child must send it as the first line of its connection;
 *  - the listener closes as soon as one connection has presented it.
 *
 * A connection without the token is closed and the wait goes on, up to
 * {@see ACCEPT_BUDGET_SECONDS}, so a stranger on the loopback cannot take the
 * bridge. The loopback shape cannot be reached from inside a network-unsharing
 * jail, so {@see ScriptRunner} refuses jailed runs on it by name.
 *
 * {@see preferLoopback()} lets the POSIX suite exercise the Windows shape too.
 */
final class ScriptBridgeSocket
{
    /** The whole wait for the child to dial in and present its token. */
    public const ACCEPT_BUDGET_SECONDS = 10.0;

    private const ACCEPT_SLICE_SECONDS = 0.2;

    private const TOKEN_BYTES = 32;

    private static ?bool $loopbackPreference = null;

    /** @var resource|null */
    private $server = null;

    /** @var resource|null */
    private $childEnd = null;

    /** @var resource|null */
    private $parentEnd = null;

    private bool $loopback = false;

    private string $endpoint = '';

    private string $token = '';

    private function __construct()
    {
    }

    /**
     * Force the loopback shape on (true), the socketpair (false), or the host's
     * default (null). A test seam: production never calls it.
     */
    public static function preferLoopback(?bool $on): void
    {
        self::$loopbackPreference = $on;
    }

    /** Whether {@see open()} would take the loopback shape on this host right now. */
    public static function usesLoopback(): bool
    {
        return self::$loopbackPreference ?? \DIRECTORY_SEPARATOR === '\\';
    }

    /**
     * Open the transport, or null when this host cannot make one (no socketpair
     * on POSIX, no loopback listener anywhere).
     */
    public static function open(): ?self
    {
        $transport = new self();
        $transport->loopback = self::usesLoopback();

        if (!$transport->loopback) {
            $pair = @\stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
            if ($pair === false) {
                return null;
            }
            [$transport->parentEnd, $transport->childEnd] = $pair;
            // The parent's own end must not ride into any descendant: a held
            // write end is the exact shape that keeps the reader from ever
            // seeing EOF (the lesson ProcessContainment's closeOnExec tells).
            ProcessContainment::closeOnExec($transport->parentEnd);

            return $transport;
        }

        $server = @\stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            return null;
        }
        $name = \stream_socket_get_name($server, false);
        if (!\is_string($name) || $name === '') {
            \fclose($server);

            return null;
        }
        $transport->server = $server;
        $transport->endpoint = $name;
        $transport->token = \bin2hex(\random_bytes(self::TOKEN_BYTES));

        return $transport;
    }

    public function isLoopback(): bool
    {
        return $this->loopback;
    }

    /** The child's end, for descriptor 3 on POSIX; null where no descriptor is handed over. */
    public function childDescriptor(): mixed
    {
        return $this->loopback ? null : $this->childEnd;
    }

    /** The `127.0.0.1:port` the child dials; empty on the socketpair shape. */
    public function endpoint(): string
    {
        return $this->loopback ? $this->endpoint : '';
    }

    /**
     * Hand the transport to a freshly spawned child and return the parent's
     * stream, or null when the child never dialed in with its token.
     *
     * The child's STDIN is consumed here: on the loopback shape it carries the
     * token and is closed after it; on POSIX it is closed unused. Either way the
     * parent's copy of the child's socket end is dropped, or no bridge read
     * would ever see EOF.
     *
     * @param resource|null $stdin the child's stdin pipe
     */
    public function attach(mixed $process, mixed $stdin): mixed
    {
        if ($this->loopback && \is_resource($stdin)) {
            @\fwrite($stdin, $this->token . "\n");
        }
        if (\is_resource($stdin)) {
            \fclose($stdin);
        }
        $this->releaseChild();

        if (!$this->loopback) {
            return $this->parentEnd;
        }

        return $this->acceptChild($process);
    }

    /** Drop the parent's copy of the child's socket end, if it is still open. */
    public function releaseChild(): void
    {
        if (\is_resource($this->childEnd)) {
            \fclose($this->childEnd);
        }
        $this->childEnd = null;
    }

    /** Release everything the transport still holds; safe on every path, and idempotent. */
    public function close(): void
    {
        $this->releaseChild();
        $this->closeServer();
    }

    /**
     * The first connection whose first line is the token, or null once the
     * budget runs out or the child has exited without dialing in. A queued
     * connection is taken even after the child exits: a fast child may dial
     * and finish before the first accept.
     *
     * @return resource|null
     */
    private function acceptChild(mixed $process): mixed
    {
        if ($this->server === null) {
            return null;
        }

        $deadline = \microtime(true) + self::ACCEPT_BUDGET_SECONDS;
        while (\microtime(true) < $deadline) {
            $connection = @\stream_socket_accept($this->server, self::ACCEPT_SLICE_SECONDS);
            if ($connection === false) {
                if (\is_resource($process) && !(\proc_get_status($process)['running'] ?? false)) {
                    break;
                }

                continue;
            }

            \stream_set_timeout($connection, 2);
            $line = @\fgets($connection, 256);
            if (\is_string($line) && \hash_equals($this->token, \rtrim($line, "\r\n"))) {
                // The acknowledgement is what makes the handshake safe: the
                // child sends nothing else until it reads it. Without it, a
                // first call frame that arrived with the token would sit in
                // this stream's user-space read buffer, where stream_select
                // cannot see it, and the run would hang until its clock ended.
                if (@\fwrite($connection, "ok\n") === false) {
                    \fclose($connection);
                    continue;
                }
                $this->closeServer();

                return $connection;
            }
            \fclose($connection);
        }

        $this->closeServer();

        return null;
    }

    private function closeServer(): void
    {
        if (\is_resource($this->server)) {
            \fclose($this->server);
        }
        $this->server = null;
    }
}
