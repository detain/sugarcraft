<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc;

/**
 * A call was attempted while a reconnecting client sits between connections.
 *
 * sugar-ws-rpc deliberately does NOT queue requests across a reconnect: a
 * queued call may already have executed on the old connection (JSON-RPC has
 * no at-most-once guarantee), so replaying it would risk double side effects.
 * Callers that want retry semantics retry themselves when this surfaces —
 * loudly, with full knowledge that the request was never sent.
 */
final class ReconnectInProgressException extends \RuntimeException
{
}
