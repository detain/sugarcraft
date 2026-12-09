<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Transport;

/**
 * The negotiated result of a successful opening handshake: which subprotocol
 * (if any) the server selected, and the raw response headers it sent.
 */
final class HandshakeOutcome
{
    /**
     * @param  array<string, string>  $headers  response headers, lower-cased names
     */
    public function __construct(
        public readonly ?string $chosenSubprotocol,
        public readonly array $headers = [],
    ) {
    }
}
