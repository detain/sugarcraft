<?php

declare(strict_types=1);

namespace SugarCraft\McpClient;

/**
 * Capability seam for transports that can answer the server's own
 * mid-call requests (C-MCP-3).
 *
 * Deliberately NOT part of {@see McpServer}: the contract stays what it
 * always was, and callers discover this capability the same way they
 * already discover `pumpStderr()` — a narrowed `instanceof` at the one
 * call site that wants it. That narrowing is precedent, not laziness: a
 * transport can only answer inside a read it actually performs — the stdio
 * arm shares a pipe with the server, the sse arm reads a persistent GET
 * stream, and since C-MCP-3.c the streamable-http arm can open that same
 * inbound GET on request. Transports without such a channel stay off this
 * list rather than advertising a capability that cannot deliver.
 *
 * @see \SugarCraft\Code\MCP\McpClient::callTool() the consuming call site
 * @see \SugarCraft\Code\MCP\McpClient::pumpStderr() the same pattern
 */
interface AnswersServerRequests
{
    /**
     * JSON-RPC: the method is not one this client answers. The desk-bearing
     * transports refuse with THIS code; the product desk (candy-code's
     * McpServerRequests) keeps a same-value literal for its own refusals —
     * one number, two homes, wire bytes unchanged (P3-7 S5).
     */
    public const METHOD_NOT_FOUND = -32601;

    /**
     * The one notification every desk consumes by name: the server's own
     * pacing. Owned here so the transport wrapper and the product desk bind
     * to the same literal (P3-7 S5).
     */
    public const PROGRESS_METHOD = 'notifications/progress';

    /**
     * The bounded `callTool` with an exchange-scoped answer desk: every
     * request or notification the server sends while this one call awaits
     * its response is routed through $serverRequests instead of the
     * transport's default answer, and the wall clock the answer desk spends
     * is paused out of the call's timeout budget.
     *
     * @param array<string,mixed> $args
     * @param (\Closure(): void)|null $onWait
     * @return array<mixed>
     */
    public function callToolAnsweringRequests(string $toolName, array $args, ?\Closure $onWait = null, ?ServerRequestDesk $serverRequests = null): array;
}
