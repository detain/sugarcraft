<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc;

/**
 * The HTTP upgrade response failed to establish a WebSocket session: a
 * non-101 status, a mismatched Sec-WebSocket-Accept, a required upgrade
 * header missing, or a subprotocol the client never offered.
 *
 * Carries the raw response head in the exception message where available so
 * operators can see what the server actually answered; the secret key never
 * rides along (Handshake::parseResponse() builds the prose).
 */
final class HandshakeException extends TransportException
{
}
