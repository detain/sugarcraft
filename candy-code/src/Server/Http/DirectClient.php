<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * "Did a program on this machine send this request itself?" — asked where
 * something is granted only because nobody else can reach the server.
 *
 * A loopback bind does not answer it: a reverse proxy or a tunnel running here
 * connects from 127.0.0.1 too, and many of them put their own `Host` on the
 * request, so {@see HostAndOriginGuard} sees a loopback name. What gives them
 * away is the header they add to say whom they speak for. A remote client
 * cannot take that off; one that adds it itself only loses the grant.
 *
 * One that adds nothing is given away by whose program it is: on Linux the
 * other end of the connection must belong to the user the server runs as
 * ({@see SocketOwner}), which that of a system service does not. Elsewhere it
 * is not seen, and nowhere is a relay of that same user (`ssh -L`): it was set
 * up by the owner, and whoever comes through still signs in.
 */
final class DirectClient
{
    /** The headers proxies, CDNs and tunnels name the original client or themselves in. */
    public const FORWARDING_HEADERS = [
        'Forwarded',
        'Via',
        'X-Forwarded-For',
        'X-Forwarded-Host',
        'X-Forwarded-Proto',
        'X-Forwarded-Port',
        'X-Forwarded-Server',
        'X-Original-Host',
        'X-Real-IP',
        'CF-Connecting-IP',
        'CF-Ray',
        'True-Client-IP',
        'Fly-Client-IP',
        'Fastly-Client-IP',
    ];

    private function __construct()
    {
    }

    /**
     * Whether $request came from a loopback address, names no proxy and was
     * not sent by another user's program; an unknown sender is not direct. It
     * reads the system's table of sockets, so ask once per connection.
     *
     * @param (\Closure(string): string)|null $sockets {@see SocketOwner::isOwn()}'s
     */
    public static function sent(ServerRequestInterface $request, ?\Closure $sockets = null): bool
    {
        $params = $request->getServerParams();
        $peer = self::address($params['REMOTE_ADDR'] ?? '');
        if ($peer === '' || !ClientAddress::inAny($peer, ClientAddressGuard::LOOPBACK)) {
            return false;
        }
        foreach (self::FORWARDING_HEADERS as $header) {
            if ($request->hasHeader($header)) {
                return false;
            }
        }

        return SocketOwner::isOwn(
            $peer,
            (int) ($params['REMOTE_PORT'] ?? 0),
            self::address($params['SERVER_ADDR'] ?? ''),
            (int) ($params['SERVER_PORT'] ?? 0),
            $sockets,
        ) !== false;
    }

    /** ReactPHP names an IPv6 end of a connection as in a URL, `[::1]`. */
    private static function address(mixed $param): string
    {
        return ClientAddress::normalise(\trim((string) $param, '[]'));
    }
}
