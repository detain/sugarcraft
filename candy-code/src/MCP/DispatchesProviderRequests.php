<?php

declare(strict_types=1);

namespace SugarCraft\Code\MCP;

use SugarCraft\McpClient\ArgumentShape;

/**
 * The transport-agnostic surface shared by the two HTTP-family MCP servers
 * (HttpMcpServer's streamable-HTTP POST and SseMcpServer's SSE endpoint).
 *
 * The providers (tools, resources, prompts) all speak the same JSON-RPC
 * request/response shapes; only the delivery differs. Classes using this
 * trait supply that delivery through providerRequest() — HttpMcpServer
 * routes it through request() with the configured tool ceiling, and
 * SseMcpServer through its session-recovering exchange() machine. The
 * tool-roster walk keeps calling each class's own private exchange()
 * verbatim (HttpMcpServer's initialize refresh never wants the ceiling).
 *
 * Transport-specific machinery (start/stop, stream open/close, wire
 * headers, handshake, assertSuccess, sendCancelled, notifications) stays
 * per-class by design; the two servers genuinely differ there.
 */
trait DispatchesProviderRequests
{
    /**
     * One provider-facing JSON-RPC round trip; implementations may return
     * null when the transport answered without a body of record.
     *
     * @param array<string,mixed>|null $params
     * @return array<mixed>|null
     */
    abstract protected function providerRequest(string $method, ?array $params): ?array;

    /** The endpoint this server was configured with (ISS-042: the auth
     *  notice must print the URL `mcp auth login` keys the store on). */
    public function endpoint(): string
    {
        return $this->url;
    }

    /**
     * @return array<McpTool>
     */
    public function listTools(): array
    {
        return $this->tools;
    }

    /**
     * @return array<mixed>
     */
    public function callTool(string $toolName, array $args): array
    {
        try {
            $data = $this->providerRequest('tools/call', [
                'name' => $toolName,
                'arguments' => $args === [] ? new \stdClass() : ArgumentShape::conform($args, $this->inputSchemaOf($toolName)),
            ]);

            if ($data === null) {
                return ['error' => 'Invalid response'];
            }

            if (array_key_exists('error', $data)) {
                $error = $data['error'];

                return ['error' => is_string($error) ? $error : 'JSON-RPC error' . self::describeError($error)];
            }

            return $data['result'] ?? ['error' => 'Tool call failed'];
        } catch (\Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * @param (\Closure(array<string,mixed>): void)|null $onWait progress-notification sink — receives the raw params map
     */
    public function callToolAnsweringRequests(
        string $toolName,
        array $args,
        ?\Closure $onWait = null,
        ?McpServerRequests $serverRequests = null,
    ): array {
        $inner = $serverRequests?->handler();
        $previous = $this->activeHandler;
        $this->activeHandler = static function (string $method, ?array $params, bool $isNotification) use ($inner, $onWait): ?array {
            if ($isNotification && $onWait !== null && $method === McpServerRequests::PROGRESS_METHOD) {
                $onWait($params ?? []);
            }

            return $inner?->__invoke($method, $params, $isNotification);
        };

        try {
            return $this->callTool($toolName, $args);
        } finally {
            $this->activeHandler = $previous;
        }
    }

    /** Whether any desk exists to route inbound server traffic to (C-MCP-3.c). */
    private function hasDesk(): bool
    {
        return $this->activeHandler !== null || $this->defaultHandler !== null;
    }

    /**
     *
     * @return array<array-key,mixed>
     */
    private function inputSchemaOf(string $toolName): array
    {
        if ($this->schemaIndexSource !== $this->tools) {
            $indexed = [];
            foreach ($this->tools as $tool) {
                if (!array_key_exists($tool->name, $indexed)) {
                    $indexed[$tool->name] = $tool->inputSchema;
                }
            }

            $this->schemaIndex = $indexed;
            $this->schemaIndexSource = $this->tools;
        }

        return $this->schemaIndex[$toolName] ?? [];
    }

    /**
     * MCP-1 wire half. Same gates as the tools/list walk, same per-call
     * ceiling as callTool (`toolOptions()` — E646 keeps the bound per-request,
     * never blanket), on the session-recovering `request()` leg because these
     * calls arrive long after the handshake, when the session may have
     * expired.
     *
     * @return list<array<mixed>> raw `resources` rows — see RAW BYTES LAW on
     *         {@see McpResourceProvider}
     */
    public function listResources(): array
    {
        return $this->collectProviderPages('resources/list', 'resources');
    }

    /**
     * @return array<mixed>
     */
    public function readResource(string $uri): array
    {
        return $this->requireProviderResult('resources/read', $this->providerRequest('resources/read', ['uri' => $uri]));
    }

    /**
     * MCP-2 wire half: the prompts roster rides the identical walk and gates
     * as the resources roster — the capability is the same paginated shape
     * under different member names.
     *
     * @return list<array<mixed>> raw `prompts` rows
     */
    public function listPrompts(): array
    {
        return $this->collectProviderPages('prompts/list', 'prompts');
    }

    /**
     * @param array<string,mixed> $arguments
     * @return array<mixed>
     */
    public function prompt(string $name, array $arguments = []): array
    {
        return $this->requireProviderResult(
            'prompts/get',
            $this->providerRequest('prompts/get', ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass() : $arguments]),
        );
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::prompt()} instead. REMOVED-IN: 2.0.0.
     */
    public function getPrompt(string $name, array $arguments = []): array { return $this->prompt($name, $arguments); }

    /**
     * Walk a paginated provider list to its end. MCP-4 (audit re-run F-2):
     * the loop and the envelope gate are the ONE shared
     * {@see WalksProviderPages} implementation; this class contributes only
     * its wire call and its exact refusal bytes (same wording family as
     * HttpMcpServer's).
     *
     * @return list<array<mixed>>
     */
    private function collectProviderPages(string $method, string $key): array
    {
        return $this->walkProviderPages(
            $key,
            self::MAX_TOOL_PAGES,
            function (?array $params) use ($method): array {
                return $this->requireProviderResult($method, $this->providerRequest($method, $params));
            },
            fn (string $cursor, int $page): string => $method . ' repeated cursor ' . $cursor . ' at page ' . $page
                . ' — refusing to walk a pagination loop',
            fn (): string => $method . ' still had a nextCursor after '
                . self::MAX_TOOL_PAGES . ' pages — refusing to return a truncated roster',
        );
    }

    /**
     * The one gate every `tools/list` page passes, at any page number.
     *
     * A non-JSON / non-object body (e.g. an HTTP 5xx error page) means the
     * leg failed — surface it as a start failure. An ERROR reply (session- or
     * capability-gated servers answer -32601 here) or a reply with no result
     * is not "up, 0 tools" — that shape looks connected, exposes nothing, and
     * throws the server's own diagnosis away. sugar-mcp-client's
     * StdioMcpServer::start() refuses it the same way.
     *
     * @param array<mixed>|null $data
     * @return array<McpTool>
     */
    private function requireToolsListPage(?array $data, int $page): array
    {
        $suffix = $page === 1 ? '' : ' (page ' . $page . ')';

        if ($data === null) {
            throw new \RuntimeException('tools/list returned an invalid response' . $suffix);
        }

        if (isset($data['error'])) {
            throw new \RuntimeException('tools/list refused' . self::describeError($data['error']) . $suffix);
        }

        if (!array_key_exists('result', $data)) {
            throw new \RuntimeException('tools/list returned no result' . $suffix);
        }

        return $this->parseTools($data);
    }

    /**
     * Gate a `tools/list` reply and FOLLOW ITS CURSOR until the roster is whole.
     *
     * (ISS-093(b)) The spec says `tools/list` MAY paginate; servers that do
     * answer with `result.nextCursor`, and a client that ignores it caches the
     * FIRST page as the entire truth — tools silently missing from every
     * later dispatch, with the panel cheerfully counting what it never saw.
     * Each follow-up page goes through the SAME gate as the first: an error
     * reply mid-walk is as fatal as one at the front, because a partial
     * roster cached as a whole one is the defect this method exists to close.
     * A cursor that repeats is a server lying about its pagination — refusing
     * it turns a would-be loop into a start failure with the cursor in the
     * sentence. Page 1's messages stay byte-identical to the pre-ISS-093(b)
     * gate every existing pin asserts; later pages append their page number.
     *
     * @param array<mixed>|null $data the first page, as {@see exchange()} answered
     * @return array<McpTool>
     */
    private function collectToolPages(?array $data): array
    {
        $tools = $this->requireToolsListPage($data, 1);
        $seenCursors = [];

        for ($page = 2; $page <= self::MAX_TOOL_PAGES; $page++) {
            $cursor = $data['result']['nextCursor'] ?? null;

            if (!is_string($cursor) || $cursor === '') {
                return $tools;
            }

            if (isset($seenCursors[$cursor])) {
                throw new \RuntimeException(
                    'tools/list repeated cursor ' . $cursor . ' at page ' . $page
                    . ' — refusing to walk a pagination loop',
                );
            }
            $seenCursors[$cursor] = true;

            $data = $this->exchange('tools/list', ['cursor' => $cursor]);
            $tools = array_merge($tools, $this->requireToolsListPage($data, $page));
        }

        // MAX pages spent and the last reply still handed out a cursor: a
        // roster KNOWN to be cut short must not masquerade as a whole one —
        // missing tools are invisible downstream, exactly the failure this
        // walk exists to prevent. Fail the start the way an error reply does.
        throw new \RuntimeException('tools/list still had a nextCursor after '
            . self::MAX_TOOL_PAGES . ' pages — refusing to cache a truncated roster');
    }

    /**
     * Turn a `tools/list` reply into {@see McpTool}s, SKIPPING the entries the
     * remote got wrong instead of failing the server over them.
     *
     * ⚠️ `is_array($def)` ALONE WAS NOT ENOUGH HERE EITHER, AND THIS HALF STAYED
     * OPEN A ROUND LONGER THAN ITS TWIN. {@see \SugarCraft\McpClient\StdioMcpServer::parseTools()} was
     * given a type filter for the measured `{"tools":[{"name":5}]}` kill; this
     * method was character-identical to the version that had the gap, and the
     * gap is WORSE over HTTP than over stdio in one specific way: {@see start()}
     * wraps its whole handshake in `catch (\Exception)`, and a `TypeError` is an
     * `\Error`, so it walked straight past the one guard this class has.
     * MEASURED at this tree (PHP 8.3.6, Linux 6.8), a two-server `.mcp.json` with
     * a MockHandler-backed client, bad server first:
     *
     *     startServers() ESCAPED: TypeError ... Argument #1 ($name) must be of
     *     type string, int given
     *     -> tools visible: 0, the well-formed second server never started
     *
     * The filter itself lives on {@see McpTool::tryFromArray()} rather than being
     * copied from the stdio class, so the mirror of `fromArray()`'s subscripts
     * exists once. See that method for the reasoning and the `isset()` note.
     *
     * @param array<mixed> $response
     * @return array<McpTool>
     */
    private function parseTools(array $response): array
    {
        $tools = [];
        $toolDefs = $response['result']['tools'] ?? [];

        // THE CONTAINER, not the entries. `?? []` only covers `tools` being
        // ABSENT or null; a peer that sends `{"result":{"tools":"nope"}}` gets
        // past it with a string, and `foreach` over a string is a PHP warning
        // (measured, PHP 8.3.6) plus zero iterations. Same family as the
        // `is_array($def)` skip below, one level up.
        if (!is_array($toolDefs)) {
            $toolDefs = [];
        }

        foreach ($toolDefs as $def) {
            if (!is_array($def)) {
                continue;
            }

            $tool = McpTool::tryFromArray($def, $this->name);
            if ($tool !== null) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    /**
     * Per-request transport options. In a process other than the session's
     * owner the inherited curl handle still holds the OWNER's keep-alive
     * socket; reusing it lets two processes interleave on one TCP stream and
     * read each other's replies. A fresh connection, closed after use, keeps
     * each process on its own socket. (A MockHandler ignores these.)
     *
     * @return array<string, mixed>
     */
    private function connectionOptions(): array
    {
        // Without ext-curl Guzzle falls back to PHP's stream wrapper, which
        // opens a new connection per request anyway — nothing to inherit.
        if ($this->ids->isOwner() || !\defined('CURLOPT_FRESH_CONNECT')) {
            return [];
        }

        return ['curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true]];
    }

    /**
     * `" (code): message"` for a JSON-RPC error member, whatever its shape.
     *
     * Encoded with JSON_PARTIAL_OUTPUT_ON_ERROR: a decoded error may carry INF
     * (a `1e999` on the wire), and plain json_encode() would answer false —
     * a blank diagnosis for exactly the reply that most needs one.
     */
    private static function describeError(mixed $error): string
    {
        if (!is_array($error)) {
            return ': ' . (is_string($error) ? $error : (string) json_encode($error, JSON_PARTIAL_OUTPUT_ON_ERROR));
        }

        $code = $error['code'] ?? null;
        $message = $error['message'] ?? null;

        return sprintf(
            '%s: %s',
            is_int($code) || is_string($code) ? " ({$code})" : '',
            is_string($message) && $message !== '' ? $message : (string) json_encode($error, JSON_PARTIAL_OUTPUT_ON_ERROR),
        );
    }

    /**
     * E695: the request headers for THIS request — the configured statics,
     * plus the stored OAuth bearer token when one exists for this server URL.
     *
     * WHY PER-REQUEST and not snapshotted at construction: {@see
     * OAuthClientRegistration::validAuthFor()} consults {@see
     * OAuthClientRegistration::validAuth()}, which REFRESHES a token inside
     * its expiry buffer and persists the rotation through the store's existing
     * save path. A launch-time snapshot would freeze the first token and send
     * an expired bearer for the rest of the session — the exact inert-store
     * defect this change closes. The steady-state cost is a memoized in-memory
     * lookup ({@see OAuthClientRegistration::loadAuth()}); network traffic
     * happens only on an actual refresh.
     *
     * PRECEDENCE: an `Authorization` header the operator put in `.mcp.json`
     * (already env-resolved by {@see McpClient::resolveEnv()}) WINS over the
     * store — explicit per-launch configuration beats ambient stored state,
     * and the store is not consulted at all in that case (no refresh, no
     * surprise rotation while an operator is deliberately hand-rolling the
     * header). The name is matched case-insensitively because HTTP field
     * names are case-insensitive and the config array is operator-typed.
     *
     * LEAK HYGIENE: the token is placed ONLY into the Guzzle request options
     * — the wire. No message, log, or exception path here interpolates it.
     *
     * @return array<string, string>
     */
    private function requestHeaders(): array
    {
        if ($this->authStore === null || $this->hasStaticAuthorization()) {
            return $this->headers;
        }

        $entry = $this->authStore->oauth()->validAuthFor($this->url);
        if ($entry === null || $entry->accessToken === '') {
            return $this->headers;
        }

        $headers = $this->headers;
        $headers['Authorization'] = 'Bearer ' . $entry->accessToken;
        return $headers;
    }

    /**
     * True when the static config headers already carry an Authorization field.
     */
    private function hasStaticAuthorization(): bool
    {
        foreach (array_keys($this->headers) as $headerName) {
            if (strcasecmp((string) $headerName, 'Authorization') === 0) {
                return true;
            }
        }

        return false;
    }
}
