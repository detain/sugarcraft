<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Middleware;

use SugarCraft\SshServer\Lang;

/**
 * The keepalive interval — a value, not a middleware.
 *
 * (audit sugar-ssh-server-079) This class used to implement the
 * `Middleware` contract with a pure pass-through `handle()` while all
 * of its behaviour lived in a `setTransport()` side effect —
 * discoverable only by reading this docblock. It is now the value
 * holder behind the door that arms it: {@see \SugarCraft\SshServer\Server::withKeepalive()}
 * stores the interval on the server, and `serve()` registers the beat
 * through the transport's {@see \SugarCraft\SshServer\Transport\KeepaliveArming}
 * seam — where the pump actually idles. Passing one to `Server::use()`
 * is now a hard `TypeError`: behaviour that never rode the request
 * path no longer dresses as if it did.
 *
 * The beat itself: under InProcessTransport, every `$intervalSeconds` of
 * pump-loop idle a `\0` byte is written to the session's output channel —
 * the supervisor's stdout, i.e. the slave side of the sshd PTY — and
 * travels straight out to the remote. It never enters the
 * child's input: an idle NUL on a raw-mode TUI's keyboard stream is
 * corruption, not a heartbeat (audit sugar-ssh-server A4; the B2
 * scratch harness proved the old master write landed on the child's
 * stdin while a raw child echoed nothing back). No echo is needed:
 * terminals ignore NUL on output (ECMA-48), so the byte warms the path
 * for raw and line children alike. It is NOT an SSH_MSG_IGNORE packet:
 * the ForceCommand process never touches the SSH binary protocol. The
 * periodic traffic keeps NAT gateways and firewalls from timing out
 * idle SSH connections.
 *
 * Note: For HostSshdTransport there is no pump and no arming seam, so
 * `Server::serve()` throws rather than degrading silently (audit A4);
 * keepalive there belongs to sshd configuration
 * (ClientAliveInterval/ServerAliveInterval).
 *
 * Example:
 * ```php
 * Server::new()
 *     ->withKeepalive(30)  // Idle channel beat every 30 seconds
 *     ->use(new Spawn(...))
 *     ->serve();
 * ```
 */
final class Keepalive
{
    /**
     * @param int $intervalSeconds Seconds of pump idle between keepalive bytes (minimum 1)
     */
    public function __construct(
        private readonly int $intervalSeconds = 60,
    ) {
        if ($intervalSeconds < 1) {
            throw new \InvalidArgumentException(Lang::t('keepalive.invalid_interval'));
        }
    }

    /**
     * Get the keepalive interval in seconds.
     */
    public function interval(): int
    {
        return $this->intervalSeconds;
    }
}
