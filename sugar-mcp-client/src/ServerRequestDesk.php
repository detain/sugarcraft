<?php

declare(strict_types=1);

namespace SugarCraft\McpClient;

/**
 * The neutral answer-desk contract the HTTP-family transports consume
 * (P3-7 S5).
 *
 * A server sharing our read channel may ask us things mid-call — `ping`,
 * `roots/list`, `elicitation/create`, progress notifications. What those
 * answers ARE is a product decision; the transport only ever needs the one
 * shape that is universal: a closure taking (method, params, isNotification)
 * and optionally returning a reply envelope. The product side built exactly
 * that mapping on its own desk class; this interface is the narrow seam the
 * moved transports speak to, so the library keeps knowing nothing about
 * roots, elicitation or the TUI while any desk — the host's, a test double,
 * or a future embedder's — can be handed to `callToolAnsweringRequests()`.
 *
 * The signature mirrors the transport `onServerMessage` seam byte-for-byte:
 * a desk is a handler with a name, not a new dispatch mechanism.
 *
 * @see AnswersServerRequests the capability the transports advertise
 * @see \SugarCraft\McpClient\StdioMcpServer the stdio transport's
 *      `onServerMessage` closure seam this contract was shaped against
 */
interface ServerRequestDesk
{
    /**
     * The closure shape the transport's server-message seam expects.
     *
     * @return \Closure(string, ?array<string,mixed>, bool): ?array
     */
    public function handler(): \Closure;
}
