<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Client;

/**
 * Monotonic request-id counter owned by one {@see RpcClient}.
 *
 * The counter NEVER resets — not when the transport closes, not across
 * reconnects. Ids are only unique per connection under JSON-RPC, but a client
 * that reuses id 1 after a reconnect would accept a straggler reply from the
 * dead connection as the answer to the new connection's first call; a lifetime
 * monotonic id makes that aliasing structurally impossible. (The house
 * precedent is sugar-mcp-client's RequestIdSequence, which reaches the same
 * conclusion from the fork-reuse angle.)
 */
final class RequestIdSequence
{
    private int $counter = 0;

    public function next(): int
    {
        return ++$this->counter;
    }
}
