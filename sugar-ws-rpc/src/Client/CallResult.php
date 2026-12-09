<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Client;

/**
 * The outcome of one completed JSON-RPC call: the wire id the client
 * assigned to the request and the result payload the server answered with.
 *
 * Carrying the id out to the caller is deliberate. A client may have dozens
 * of calls in flight over one connection; a promise that resolves with only
 * a payload leaves the caller unable to say WHICH call it answers when the
 * payload itself is unstructured (a bare string, a list). The id is the
 * correlation key the client already burned from its never-reused sequence,
 * so callers can log, match, or join against it without parsing payloads.
 */
final class CallResult
{
    public function __construct(
        private readonly int|string $id,
        private readonly mixed $payload,
    ) {
    }

    /**
     * The JSON-RPC request id this answer belongs to. Ids are never reused
     * for the lifetime of an {@see RpcClient}, so this value is unique even
     * across reconnects.
     */
    public function id(): int|string
    {
        return $this->id;
    }

    /**
     * The result member the server sent, exactly as decoded.
     */
    public function payload(): mixed
    {
        return $this->payload;
    }
}
