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
 * A forwarder that adds nothing (`ssh -L`, a plain TCP relay) is not seen. It
 * was set up by someone with a login here, and its user still signs in.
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

    /** Whether $request came from a loopback address and names no proxy; an unknown sender is not direct. */
    public static function sent(ServerRequestInterface $request): bool
    {
        $peer = ClientAddress::normalise((string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''));
        if ($peer === '' || !ClientAddress::inAny($peer, ClientAddressGuard::LOOPBACK)) {
            return false;
        }
        foreach (self::FORWARDING_HEADERS as $header) {
            if ($request->hasHeader($header)) {
                return false;
            }
        }

        return true;
    }
}
