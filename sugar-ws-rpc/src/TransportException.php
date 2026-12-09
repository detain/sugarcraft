<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc;

/**
 * Failure inside the WebSocket transport layer: dial, handshake, framing,
 * teardown, or a send attempted on a dead connection.
 *
 * The transport speaks this exception; the RPC layer never mints it from
 * application data — a bad JSON-RPC frame is an RpcError, not a transport
 * fault. HandshakeException extends it for the negotiation slice, so this
 * base class is deliberately non-final.
 */
class TransportException extends \RuntimeException
{
}
