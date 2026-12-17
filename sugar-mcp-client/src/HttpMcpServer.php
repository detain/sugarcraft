<?php

declare(strict_types=1);

namespace SugarCraft\McpClient;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Client half of the MCP **Streamable HTTP** transport: one endpoint URL, every
 * client message a POST, the reply either a JSON body or a `text/event-stream`
 * whose `data:` frames carry it.
 *
 * Audit MCP-2: this class used to send bare stateless POSTs, and no Streamable
 * HTTP server would complete a handshake with it — no `Accept` header (406 Not
 * Acceptable), no `Mcp-Session-Id` echo (400 "No valid session ID"), no
 * `notifications/initialized`, an SSE reply json_decoded into "invalid
 * response", and `[]` on the wire where the schema wants `{}`.
 *
 * FORK SAFETY (audit AG-1). candy-code starts servers in the TUI parent and
 * calls them from forked turn/sub-agent processes. The object a child inherits
 * carries the parent's id counter AND the parent's Guzzle client, whose curl
 * handle keeps the parent's keep-alive socket: three children posting at once
 * wrote to that one socket and each read a sibling's reply (measured). So a
 * process other than the one that started the session (a) mints pid-tagged
 * request ids ({@see RequestIdSequence}) — the reply matcher compares ids as
 * strings — and (b) sends every request on a FRESH connection that is closed
 * afterwards, never the inherited socket. The `Mcp-Session-Id` stays shared:
 * one session carrying many concurrent requests with distinct ids is legal
 * Streamable HTTP. Only the owner ends the session in {@see stop()}.
 *
 * ANSWER DESK (C-MCP-3.c). A server may ride its `text/event-stream` POST
 * reply with its own traffic before the answer — `ping`, `roots/list`,
 * `elicitation/create`, `notifications/progress`. With a desk installed the
 * requests are answered by a fresh POST of the JSON-RPC response (the
 * session header rides {@see wireHeaders()}, so the answer reaches the same
 * session) and progress notifications reach the per-call sink; this class
 * implements {@see AnswersServerRequests}. Without one, the walk is exactly
 * what it always was: those frames are passed over.
 *
 * INBOUND GET CHANNEL (C-MCP-3.c, opt-in `stream: true`). After the
 * handshake, {@see openStream()} asks the same endpoint for a persistent
 * `text/event-stream` GET — the spec's server-to-client channel — over the
 * deadline-bounded raw-socket reader the legacy SSE transport moved into
 * {@see SseLineParser::openEventStream()}. It is drained at every exchange
 * start and on {@see pumpStream()}'s idle pump, so pings between calls are
 * answered; the socket is the OPENER's: a forked process never reads or
 * closes it (C-MCP-6.a retain law, same as the sse arm). A server that
 * refuses the GET (405 is the spec's own answer for "no SSE on GET") costs
 * the channel, never the session: the buffered POST path is the default and
 * stays the product. The channel opens once per start; unlike `sse` this
 * transport never reconnects it, because every call is already a complete
 * exchange on its own.
 */
final class HttpMcpServer implements McpServer, McpResourceProvider, McpPromptProvider, AnswersServerRequests
{
    use WalksProviderPages;
    use DispatchesProviderRequests;

    /** The version this client advertises in `initialize` (unchanged by MCP-2). */
    public const PROTOCOL_VERSION = '2024-11-05';

    /**
     * Both media types, always: a Streamable HTTP server MUST answer a POST
     * that does not accept both with 406, and may pick either for its reply.
     */
    public const ACCEPT = 'application/json, text/event-stream';

    /**
     * The `MCP-Protocol-Version` request header is a 2025-06-18 addition; a
     * session negotiated at an older revision does not send it (an older
     * server never reads it, and a newer one assumes 2025-03-26 without it).
     */
    private const PROTOCOL_VERSION_HEADER_SINCE = '2025-06-18';

    /**
     * Headers the transport owns. An operator-configured header of one of
     * these names (case-insensitive) is DROPPED, not merged: a config
     * `Accept: application/json` is exactly the 406 MCP-2 measured, and a
     * hand-set session id or protocol version would pin a session the server
     * hands out per launch.
     */
    private const TRANSPORT_OWNED_HEADERS = ['accept', 'content-type', 'mcp-session-id', 'mcp-protocol-version'];

    /**
     * Bound for the best-effort session DELETE ({@see endSession()}): teardown must
     * not hold an exiting process for the client's full request timeout.
     */
    private const DELETE_TIMEOUT_SECONDS = 5.0;

    /**
     * ISS-042: the per-`tools/call` ceiling, in seconds, when the entry names
     * no `toolTimeout` — deliberately {@see StdioMcpServer::DEFAULT_TOOL_TIMEOUT_SECONDS}'s
     * SAME 120, so the two bounded transports stop answering the same question
     * with two different numbers. WHAT IT REPLACED: nothing — every HTTP
     * request rode the shared Guzzle client's fixed 30 s TOTAL timeout, which
     * was simultaneously too short (a slow real tool call died at 30 s while
     * its stdio twin got 120 s) and un-configurable (the entry's `toolTimeout`
     * was read for `stdio` entries only). Only a positive finite number
     * overrides it, same policy as `startTimeout`: a hand-edited config must
     * not be able to turn a bound off by accident.
     */
    public const DEFAULT_TOOL_TIMEOUT_SECONDS = StdioMcpServer::DEFAULT_TOOL_TIMEOUT_SECONDS;

    /**
     * ISS-042: how long a TCP+TLS connection may take before the request is
     * abandoned. Named separately from {@see DEFAULT_TOOL_TIMEOUT_SECONDS}
     * because a dead host must cost seconds, not the whole call budget — the
     * 120 s belongs to the server's WORK, not to finding the server.
     */
    private const CONNECT_TIMEOUT_SECONDS = 10.0;

    /**
     * Budget for delivering `notifications/cancelled` after a call was
     * abandoned at the ceiling. The mirror of the stdio library's own
     * 2-second cancel leg ({@see \SugarCraft\McpClient\StdioMcpServer});
     * a server that never reads it must not add its own timeout to ours.
     */
    private const CANCEL_NOTICE_TIMEOUT_SECONDS = 2.0;

    /**
     * sugar-mcp-client-001 (STEP-38): the ceiling on ONE buffered response
     * body, in bytes. The 2xx legs were the last unbounded buffers in this
     * transport family: the error leg already reads at most 4096 bytes, the
     * stdio leg already refuses frames past
     * {@see StdioMcpServer::MAX_FRAME_BYTES}'s 64 MiB, and this restatement
     * of that same figure (the library restates rather than imports, so the
     * ceiling never silently widens or narrows when a sibling changes) makes
     * the two HTTP walls agree with the stdio wall. The cap is armed twice:
     * on the wire, where the Guzzle `progress` option aborts the curl
     * transfer the moment the body passes it (a response never reaches this
     * process's memory whole), and at the read, where
     * {@see self::readCappedBody()} refuses whatever a caller-supplied
     * handler already buffered — the refusal is the same named one either
     * way, so a consumer branches on one voice.
     */
    private const MAX_RESPONSE_BYTES = 67108864; // 64 * 1024 * 1024

    /** @var array<McpTool> */
    private array $tools = [];

    /**
     * The tool list {@see $schemaIndex} was built from, kept whole so the
     * rebuild test is array identity: {@see McpTool} is final readonly, so a
     * definition can only change by reassigning {@see $tools} — and a fresh
     * start() builds fresh instances, which never compare identical. While
     * nothing was reassigned the two properties share one array, and the
     * check is an O(1) pointer compare.
     */
    private array $schemaIndexSource = [];

    /**
     * name => inputSchema, first occurrence of a name wins (the exact answer
     * the replaced linear scan returned). Rebuilt by {@see inputSchemaOf()}
     * on the next lookup after {@see $tools} is reassigned.
     *
     * @var array<string,array<array-key,mixed>>
     */
    private array $schemaIndex = [];

    private bool $initialized = false;

    /**
     * JSON-RPC request ids — never reused within a session, and unique across
     * forked processes (integers for the owner, pid-tagged strings otherwise).
     */
    private readonly RequestIdSequence $ids;

    /** Session id the server assigned in its `initialize` reply, if any. */
    private ?string $sessionId = null;

    /** `protocolVersion` the server answered `initialize` with. */
    private ?string $negotiatedVersion = null;

    /**
     * The spawn-time answer desk (C-MCP-3.c): routes server-initiated traffic
     * seen on a reply stream or the GET channel BETWEEN calls.
     */
    private readonly ?\Closure $defaultHandler;

    /** The desk bound to the CURRENT call while {@see
     *     callToolAnsweringRequests()} runs; null between calls. */
    private ?\Closure $activeHandler = null;

    /** @var SseLineParser|null the opt-in inbound GET stream, open while set */
    private ?SseLineParser $streamParser = null;

    /** Handles this process inherited across a fork and must never fclose.
     *  @var list<resource> */
    private array $retainedStreams = [];

    /**
     * @param \Closure|null $pidProvider @internal test seam returning the
     *        current pid (default getmypid()), so the forked-process id and
     *        connection behaviour can be pinned without forking
     * @param bool $eventStream C-MCP-3.c: the entry's `stream` key. Opens the
     *        inbound GET channel after a successful handshake; the buffered
     *        POST path is identical either way.
     * @param \Closure|null $onServerMessage C-MCP-3.c: the spawn-time answer
     *        desk, same shape as the stdio and sse arms'
     *        ({@see ServerRequestDesk::handler()}).
     * @param \Closure|null $connector @internal test seam replacing only the
     *        GET channel's socket connect (@see SseLineParser::openEventStream)
     */
    public function __construct(
        public readonly string $name,
        private string $url,
        private array $headers,
        private Client $httpClient,
        private readonly ?\Closure $bearerResolver = null,
        ?\Closure $pidProvider = null,
        // ISS-042: the per-`tools/call` ceiling. Resolved by
        // {@see \SugarCraft\Code\MCP\McpClient::buildServer()} exactly like the
        // stdio arm's, from the entry's `toolTimeout`; the base Guzzle client's
        // own fixed 30 s is OVERRIDDEN per request, never mutated.
        private readonly float $toolTimeoutSeconds = self::DEFAULT_TOOL_TIMEOUT_SECONDS,
        private readonly bool $eventStream = false,
        ?\Closure $onServerMessage = null,
        private readonly ?\Closure $connector = null,
        /**
         * The capabilities this client advertises at `initialize`; null
         * answers with {@see defaultClientCapabilities()} — the product's
         * desk shape byte-for-byte (P3-7 S5 seam: the library must not know
         * what roots or elicitation MEAN, only that a desk can be
         * advertised beside the handler seam above).
         *
         * @var array<string,mixed>|null
         */
        private readonly ?array $clientCapabilities = null,
    ) {
        $this->ids = new RequestIdSequence($pidProvider);
        $this->defaultHandler = $onServerMessage;
    }

    public function start(): void
    {
        // Idempotent: a started server must not re-issue the HTTP handshake.
        if ($this->initialized) {
            return;
        }

        // The process that opens the session owns it (ids, connection reuse,
        // and the DELETE that ends it).
        $this->ids->claim();

        try {
            $this->handshake();

            // params omitted rather than sent as `[]` (a JSON array, which the
            // SDK servers reject) — omission is what the reference TS client
            // sends. No session-expiry recovery here: the session is seconds old.
            // The reply is gated and its cursor pages followed in
            // {@see collectToolPages()} (ISS-093(b)).
            $this->tools = $this->collectToolPages($this->exchange('tools/list', null));
        } catch (HttpMcpAuthRequiredException $e) {
            // ISS-042: the session leg that refused may already hold a
            // session id (a bearer rejected AFTER initialize, at tools/list)
            // — end it exactly as the generic path below does, then let the
            // typed refusal OUT, where {@see McpClient::startServer()} routes
            // it to the launch notice instead of the silent skip.
            $this->endSession();

            throw $e;
        } catch (\Exception $e) {
            // A failure AFTER the server issued a session id (the
            // notifications/initialized leg, the tools/list gate) leaves that
            // session open on the server unless it is ended here: nothing
            // else ever will, since stop() finds no session to end once it is
            // forgotten locally. Ended the way stop() ends one — best-effort.
            $this->endSession();

            // THE CAUSE TRAVELS WITH THE WRAPPER (v4-F20 sweep: same shape as
            // SseMcpServer's start arm), message byte-unchanged for the pins.
            throw new \RuntimeException("Failed to start MCP server {$this->name}: {$e->getMessage()}", 0, $e);
        }

        // Mark initialized only after the full handshake succeeds, so a failed
        // start can be retried rather than wedging the server half-open.
        $this->initialized = true;

        // C-MCP-3.c: the opt-in inbound GET. Opened only over the owner's
        // fresh session; a refusal (405 — the spec's own "no SSE on GET" —
        // a dead host, a torn head) costs the channel and never the session,
        // because the buffered POST path it supplements IS this transport.
        if ($this->eventStream) {
            try {
                $this->openStream();
            } catch (\Throwable) {
                $this->streamParser = null;
            }
        }
    }

    /**
     * Page ceiling for the `tools/list` cursor walk (ISS-093(b)).
     *
     * A wall for pathological servers, not a working budget: 32 pages times a
     * typical page of a hundred tools is three thousand entries, far past any
     * real server. The guard that actually catches a broken server is the
     * repeated-cursor refusal below — this one catches the adversarial shape
     * of a server inventing a fresh cursor forever, which would otherwise
     * spin the handshake (and, since start() holds no deadline by the timeout ban
     * design, spin it until the transport's own exchange budget says stop).
     */
    private const MAX_TOOL_PAGES = 32;

    /**
     * End the session. A server that issued an `Mcp-Session-Id` is told so
     * with an HTTP DELETE carrying it (the spec's explicit termination);
     * that is best-effort — a 405 (server does not allow client-side
     * termination), a network error or a dead host must not fail a shutdown.
     * A server that issued no session id has nothing to tear down and gets
     * no request at all.
     */
    public function stop(): void
    {
        // C-MCP-3.c: the inbound GET first — its socket belongs to the
        // session the DELETE below ends, and only this process's own open
        // is ever closed here (the fork law on closeStream()).
        $this->closeStream();
        $this->endSession();
        $this->initialized = false;
    }

    /**
     * Send the session DELETE (see {@see stop()}) when this process owns a
     * session, then forget the session locally either way. Best-effort: a
     * refusal, a network error or a dead host is swallowed, so neither a
     * shutdown nor a failed {@see start()}'s own diagnosis is replaced by it.
     */
    private function endSession(): void
    {
        // A forked process shares the owner's session: ending it here would cut
        // the session out from under the parent and every sibling. Forget it
        // locally instead.
        if ($this->sessionId !== null && $this->ids->isOwner()) {
            try {
                $this->httpClient->delete($this->url, [
                    'headers' => $this->wireHeaders(),
                    // MCP-4 (audit re-run F-1): the bearer rides this request
                    // too — a redirected DELETE must not carry it off-origin.
                    'allow_redirects' => false,
                    'http_errors' => false,
                    'timeout' => self::DELETE_TIMEOUT_SECONDS,
                ]);
            } catch (\Exception) {
                // Best-effort by contract — see the docblock.
            }
        }

        $this->sessionId = null;
        $this->negotiatedVersion = null;
    }

    /**
     * For an HTTP server, "up" IS {@see $initialized} — the handshake
     * completed and the tool list was cached, and {@see stop()} has not ended
     * the session since. There is no process to lose and no persistent
     * connection to drop; each call is its own request, so this answers "did
     * this launch ever talk to it", not "is it answering right now" (that
     * question would cost a wire exchange, which a readout must not).
     */
    public function isUp(): bool
    {
        return $this->initialized;
    }

    /**
     * Route one decoded non-reply JSON-RPC message read off a reply stream or
     * the inbound GET (C-MCP-3.c). Server REQUESTS are answered by a POST of
     * the JSON-RPC response back on the session ({@see wireHeaders()} carries
     * its id); server NOTIFICATIONS ride the desk. Delivery only: a failed
     * answer is dropped — it must never poison the reply walk that is still
     * waiting on this exchange.
     *
     * @param array<mixed>|list<mixed> $decoded
     */
    private function onInboundFrames(array $decoded): void
    {
        $handler = $this->activeHandler ?? $this->defaultHandler;

        foreach (array_is_list($decoded) ? $decoded : [$decoded] as $frame) {
            if (!\is_array($frame) || !isset($frame['method']) || !\is_string($frame['method'])) {
                continue; // replies and junk are not inbound traffic to route
            }
            $params = \is_array($frame['params'] ?? null) ? $frame['params'] : null;
            $isNotification = !\array_key_exists('id', $frame);

            if ($isNotification) {
                // P3-7 S5: the roster a server says has changed is not a
                // roster any more. Drop the cache BEFORE the handler runs —
                // a desk that throws must not leave a stale truth behind.
                // listTools() has no lazy re-walk (launch-frozen roster is the
                // standing design): the dropped cache means the stale bytes
                // can no longer answer a schema lookup, and a deliberate
                // re-start repopulates. resources/prompts never
                // cache: the READ ON DEMAND law on McpResourceProvider
                // already round-trips them, so there is nothing to invalidate.
                if ($frame['method'] === 'notifications/tools/list_changed') {
                    $this->tools = [];
                    $this->schemaIndexSource = [];
                }

                try {
                    $handler?->__invoke($frame['method'], $params, true);
                } catch (\Throwable) {
                    // a dropped notification is bounded damage; the walk stays live
                }
                continue;
            }

            try {
                $answer = $handler?->__invoke($frame['method'], $params, false)
                    ?? ['error' => ['code' => AnswersServerRequests::METHOD_NOT_FOUND, 'message' => 'Method not found']];
                $this->send(['jsonrpc' => '2.0', 'id' => $frame['id']] + $answer, [
                    // The answer's delivery is best-effort, bounded like the
                    // cancel notice it mirrors; the call's own ceiling stays
                    // on the call, not stretched to cover a side POST.
                    'timeout' => self::CANCEL_NOTICE_TIMEOUT_SECONDS,
                    'connect_timeout' => self::CANCEL_NOTICE_TIMEOUT_SECONDS,
                ]);
            } catch (\Throwable) {
                // delivery only
            }
        }
    }

    /**
     * The opt-in inbound GET channel (C-MCP-3.c). Opened by the process that
     * started the session, after the handshake, so the GET carries the live
     * `Mcp-Session-Id`. Every wire header rides except the two the POST
     * shape owns alone: `Accept` is the reader's own
     * ({@see SseLineParser::STREAM_ACCEPT}) and a GET has no body, so
     * `Content-Type` must not claim one.
     */
    private function openStream(): void
    {
        $headers = [];
        foreach ($this->wireHeaders() as $name => $value) {
            $lower = strtolower((string) $name);
            if ($lower !== 'accept' && $lower !== 'content-type') {
                $headers[$name] = $value;
            }
        }

        $this->streamParser = SseLineParser::openEventStream(
            $this->url,
            $this->name,
            $headers,
            $this->connector,
        );
    }

    /**
     * Bounded drain of the inbound GET: answer whatever the server pushed
     * since the last read, then go. Never reconnects (this transport's calls
     * are self-contained POSTs — see the class note); a stream that ends or
     * breaks closes the channel and the session runs on, buffered. The fork
     * law: only the opener reads, and only the opener closes.
     */
    public function pumpStream(): void
    {
        $parser = $this->streamParser;
        if ($parser === null || !$this->ids->isOwner()) {
            return;
        }

        $parser->beginWait(0.001, 'the idle stream pump');
        try {
            while (true) {
                $event = $parser->nextEvent();
                if ($event === null) {
                    $this->closeStream();

                    return;
                }
                if ($event['event'] !== '' && $event['event'] !== 'message') {
                    continue;
                }
                $decoded = json_decode($event['data'], true);
                if (\is_array($decoded)) {
                    $this->onInboundFrames($decoded);
                }
            }
        } catch (SseStreamDeadlineException) {
            // quiet window over — best-effort by design
        } catch (\Throwable) {
            $this->closeStream();
        } finally {
            $parser->endWait();
        }
    }

    /**
     * Release the inbound GET. The socket is fclosed only by the process that
     * opened it; a forked process RETAINS the inherited handle for its own
     * life so no destructor ever cuts the parent's connection (C-MCP-6.a,
     * the sse transport's rule applied to this arm).
     */
    private function closeStream(): void
    {
        $socket = $this->streamParser?->detachSocket();
        $this->streamParser = null;

        if (!\is_resource($socket)) {
            return;
        }
        if ($this->ids->isOwner()) {
            @fclose($socket);
        } else {
            $this->retainedStreams[] = $socket;
        }
    }

    /**
     * The lifecycle's first two legs: `initialize`, then — only once the
     * server has ANSWERED it with a result — `notifications/initialized`.
     * Re-run verbatim when a session expires, so it starts from no session.
     */
    private function handshake(): void
    {
        // The inbound GET belongs to the session it was opened for; a
        // re-handshake (expiry recovery) closes the old channel with the old
        // session, and only a fresh start() re-opens it (C-MCP-3.c — the
        // answer POSTs must never carry a session id the server has
        // forgotten).
        $this->closeStream();
        $this->sessionId = null;
        $this->negotiatedVersion = null;

        $reply = $this->exchange('initialize', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            // capabilities is a JSON object in the schema; PHP's `[]` would
            // reach the wire as an array, which the SDK servers refuse.
            // C-MCP-3.c: the desk advertisement — roots + elicitation, the
            // two requests this class can now answer mid-exchange; shared
            // verbatim with the sse arm (one shape, one builder).
            'capabilities' => $this->clientCapabilities ?? self::defaultClientCapabilities(),
            'clientInfo' => ['name' => 'candy-code', 'version' => '1.0.0'],
        ]);

        if ($reply === null) {
            throw new \RuntimeException('initialize returned an invalid response');
        }

        // An error reply is the server refusing the session, not a start: it
        // will not serve tools to a session it never initialized. Its own
        // code and message are the most useful diagnostic there is.
        if (isset($reply['error'])) {
            throw new \RuntimeException('initialize refused' . self::describeError($reply['error']));
        }

        if (!isset($reply['result']) || !is_array($reply['result'])) {
            throw new \RuntimeException('initialize returned no result');
        }

        $version = $reply['result']['protocolVersion'] ?? null;
        $this->negotiatedVersion = is_string($version) && $version !== '' ? $version : null;

        // The spec's notification name, a POST with no id. A compliant server
        // answers 202 Accepted with no body; any other 2xx is tolerated, a
        // non-2xx is the server refusing the session.
        $response = $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $this->assertSuccess($response);
    }

    /**
     * A request on an ESTABLISHED session, with the spec's expiry recovery:
     * a 404 to a request that carried an `Mcp-Session-Id` means the server
     * has forgotten that session, and the client MUST start a new one. That
     * is done once — re-handshake, resend — and a second failure surfaces.
     * Resending is safe because a 404 means the server never processed it.
     *
     * @param array<string, mixed>|null $params
     * @param array<string, mixed> $options per-request Guzzle options (ISS-042:
     *        the `tools/call` ceiling rides this; every other leg keeps the
     *        shared client's own bound)
     * @return array<mixed>|null
     */
    private function jsonRpcRequest(string $method, ?array $params, array $options = []): ?array
    {
        $carriedSession = $this->sessionId !== null;
        [$id, $response] = $this->dispatch($method, $params, $options);

        if ($carriedSession && $response->getStatusCode() === 404) {
            $this->closeBody($response);
            try {
                $this->handshake();
            } catch (\Exception $e) {
                throw new \RuntimeException("MCP session expired and re-initialize failed: {$e->getMessage()}", 0, $e);
            }
            [$id, $response] = $this->dispatch($method, $params, $options);
        }

        return $this->replyFor($response, $id);
    }

    /**
     * One request/reply round trip with no session-expiry recovery.
     *
     * @param array<string, mixed>|null $params
     * @return array<mixed>|null
     */
    private function exchange(string $method, ?array $params): ?array
    {
        [$id, $response] = $this->dispatch($method, $params);

        return $this->replyFor($response, $id);
    }

    /**
     * The raw protocol leg {@see McpServer} names (P3-7 S5: this transport
     * now implements the library contract in its own right, so the legs are
     * public here instead of staying hidden behind callTool()).
     *
     * `$deadline` is the interface's ABSOLUTE monotonic instant; it is
     * converted to a per-request Guzzle timeout — the duration form this
     * transport already threads through {@see self::jsonRpcRequest()}'s
     * options. An instant already spent refuses the leg without dialing;
     * a null deadline rides the shared client's own bound, exactly like
     * the tool legs do.
     *
     * @param array<string,mixed>|null $params
     */
    public function request(string $method, ?array $params = null, ?float $deadline = null): ?McpMessage
    {
        $options = $this->deadlineOptions($deadline);
        if ($options === false) {
            return null;
        }

        try {
            $decoded = $this->jsonRpcRequest($method, $params, $options);
        } catch (\Exception) {
            // The exchange itself did not complete — the interface's null
            // channel. A server ERROR reply is not this path: it arrives as
            // a parsed error-bearing message below, diagnosis intact.
            return null;
        }

        return $decoded === null ? null : McpMessage::parse((string) json_encode($decoded));
    }

    /**
     * One-way leg per {@see McpServer::notify()}: the same 202-tolerant
     * shape as the `notifications/initialized` handshake post, delivery
     * reported as a bool.
     *
     * @param array<string,mixed>|null $params
     */
    public function notify(string $method, ?array $params = null, ?float $deadline = null): bool
    {
        $options = $this->deadlineOptions($deadline);
        if ($options === false) {
            return false;
        }

        $payload = ['jsonrpc' => '2.0', 'method' => $method];
        if ($params !== null) {
            $payload['params'] = $params;
        }

        try {
            $this->assertSuccess($this->send($payload, $options));

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Deadline → per-request options for this transport family: [] keeps
     * the client default, `['timeout' => remaining]` tightens the leg, and
     * FALSE is the honest spelling of "the budget was already gone before
     * we dialed" (and of a non-finite instant, which can only mean lost).
     *
     * @return array<string,mixed>|false
     */
    private function deadlineOptions(?float $deadline): array|false
    {
        if ($deadline === null) {
            return [];
        }

        self::refuseImplausibleDeadline($deadline);
        if (!is_finite($deadline)) {
            return false;
        }

        $remaining = $deadline - hrtime(true) / 1_000_000_000.0;

        return $remaining > 0.0 ? ['timeout' => $remaining] : false;
    }

    /**
     * The stdio transport's loud refusal, mirrored so a wall-clock float
     * passed as a monotonic instant fails fast here too — see
     * {@see StdioMcpServer::refuseImplausibleDeadline()}.
     */
    private static function refuseImplausibleDeadline(?float $deadline): void
    {
        if ($deadline !== null && is_finite($deadline) && $deadline > 1.0e9) {
            throw new \InvalidArgumentException(sprintf(
                'MCP deadline %.6F is not a monotonic instant (hrtime clocks stay under 1e9 seconds ~ 31 years of uptime); this looks like wall-clock seconds. Compute it with StdioMcpServer::deadlineAfter(the seconds to wait), or pass null for no bound.',
                $deadline,
            ));
        }
    }


    /**
     * POST one JSON-RPC request. The `initialize` reply's `Mcp-Session-Id` is
     * captured here, before the body is read, so every later request echoes it.
     *
     * ISS-042: when a bounded request's clock runs out, Guzzle raises from
     * INSIDE `send()` and the id minted below is the only record of what was
     * in flight — so the abandonment is caught HERE, where the id still is,
     * and the spec's `notifications/cancelled` is delivered before the
     * failure propagates. Without this leg the server keeps burning a model
     * call or a build for a client that has already walked away.
     *
     * @param array<string, mixed>|null $params
     * @param array<string, mixed> $options
     * @return array{0: int|string, 1: ResponseInterface}
     */
    private function dispatch(string $method, ?array $params, array $options = []): array
    {
        // C-MCP-3.c: the exchange-start drain. Whatever the server pushed
        // onto the inbound GET since the last pump gets answered here, even
        // in a process that never idle-pumps; best-effort, bounded, and
        // never a reason for this POST to fail.
        $this->pumpStream();

        $id = $this->nextRequestId();
        $payload = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];
        if ($params !== null) {
            $payload['params'] = $params;
        }

        try {
            $response = $this->send($payload, $options);
        } catch (TransferException $e) {
            // Every transport failure is an abandonment: the request left this
            // process and no answer came back. A connect refused or a read
            // timeout both leave a server that MAY still be holding work (the
            // timeout especially), which is exactly when the spec's cancel
            // notification earns its keep; the notice is best-effort, so
            // sending it at a dead host costs its 2 s and nothing more.
            // ConnectException::getHandlerContext() exposes the curl handler
            // context; its `timeout` member is set exactly when the easy
            // handle reported a deadline (8.x semantics).
            $timedOut = ($e->getHandlerContext()['timeout'] ?? false) !== false;
            $this->sendCancelled($id, $timedOut
                ? 'the client abandoned the request at its configured timeout'
                : 'the client could not complete the request');

            throw new \RuntimeException(sprintf(
                'MCP call to %s was abandoned: %s (%s)',
                $method,
                $timedOut
                    ? sprintf('no reply within %s seconds', rtrim(rtrim(number_format($this->toolTimeoutSeconds, 3, '.', ''), '0'), '.'))
                    : 'the request never reached the server',
                $e->getMessage(),
            ), 0, $e);
        }

        if ($method === 'initialize') {
            $sessionId = trim($response->getHeaderLine('Mcp-Session-Id'));
            $this->sessionId = $sessionId !== '' ? $sessionId : null;
        }

        return [$id, $response];
    }

    /**
     * The spec's cancellation notification for request $id (ISS-042). A
     * NOTIFICATION — no id, no reply awaited — and best-effort twice over:
     * its own delivery gets a short bound, and a failure here is discarded,
     * because the call already failed and this message must not replace its
     * diagnosis. Mirrors the stdio library's 2-second cancel leg.
     *
     * @param \Throwable|string $reason
     */
    private function sendCancelled(int|string $id, \Throwable|string $reason): void
    {
        $message = $reason instanceof \Throwable ? $reason->getMessage() : $reason;

        try {
            $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => [
                'requestId' => $id,
                'reason' => $message,
            ]], [
                'timeout' => self::CANCEL_NOTICE_TIMEOUT_SECONDS,
                'connect_timeout' => self::CANCEL_NOTICE_TIMEOUT_SECONDS,
            ]);
        } catch (\Throwable) {
            // Best-effort by contract — see the docblock.
        }
    }

    /**
     * The next JSON-RPC request id. The ONE place ids are minted: an integer
     * in the process that started the session, `<pid>-<nonce>-<n>` in any
     * other (see the FORK SAFETY note on the class).
     */
    private function nextRequestId(): int|string
    {
        return $this->ids->next();
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options per-request Guzzle overrides, merged
     *        OVER the shared client's defaults (ISS-042 — the base client keeps
     *        its 30 s; the bounded call leg raises it to the entry's
     *        `toolTimeout` and gives every leg the short connect bound)
     */
    private function send(array $payload, array $options = []): ResponseInterface
    {
        return $this->httpClient->post($this->url, $this->connectionOptions() + [
            'json' => $payload,
            'headers' => $this->wireHeaders(),
            // MCP-4 (audit re-run F-1): never follow a redirect. Every POST here
            // carries the bearer and the whole JSON-RPC body; Guzzle's default
            // policy would re-send both to whatever host the Location header
            // names (up to ten cross-host hops, re-POSTing on 307/308). The
            // refusal is assertSuccess()'s, mirroring the GET gate this transport
            // family already had for the event stream.
            'allow_redirects' => false,
            // Statuses are this class's to interpret: a 404 on a session-bearing
            // request is the expiry signal, not a generic failure.
            'http_errors' => false,
            // ISS-042: the connection phase gets its own short bound so a dead
            // host costs seconds, not the call budget. A per-request option
            // overrides the client default in Guzzle, so the caller's
            // `timeout` above still governs the whole request.
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
            // sugar-mcp-client-001 (STEP-38): the wire-side response cap. The
            // buffered curl handler receives the body into memory as the
            // transfer runs; this callback fires alongside it and aborts the
            // moment the download passes MAX_RESPONSE_BYTES, so a hostile body
            // never reaches this process's memory whole. Guzzle stores the
            // throwable the callback raised and rethrows it VERBATIM at
            // finish() (its own comment: "As it was thrown, for callers that
            // catch it by its type"), so the named refusal below surfaces at
            // the send() call site with its message intact — and it is a
            // RuntimeException, not a TransferException, so dispatch()'s
            // abandonment catch never re-wraps it. This arms the curl/stream
            // handlers; readCappedBody() below is the handler-agnostic twin.
            'progress' => $this->responseCapCallback(),
            // NOT 'stream' => true: Guzzle serves streamed bodies through PHP's
            // http wrapper, whose dechunking filter blocks a read until its
            // buffer fills or the socket closes — MEASURED against
            // server-everything, every SSE reply then waited out Node's 5s
            // keep-alive. The buffered curl path returns when the reply ends,
            // and the spec has the server close an SSE reply stream once the
            // response is sent (both reference SDKs do).
        ] + $options);
    }

    /**
     * The {@see self::send()} `progress` callback: throws the named refusal
     * once the curl transfer has taken in more than
     * {@see self::MAX_RESPONSE_BYTES} body bytes. Bound as a method (not an
     * inline closure) so the read-side {@see self::readCappedBody()} and the
     * wire-side abort share ONE refusal voice through
     * {@see self::refuseOversizedResponse()}.
     */
    private function responseCapCallback(): \Closure
    {
        return static function (int $downloadSize, int $downloaded, int $uploadSize, int $uploaded): void {
            if ($downloaded > self::MAX_RESPONSE_BYTES) {
                self::refuseOversizedResponse();
            }
        };
    }

    /**
     * The single voice both response-cap legs raise. Phrased in the
     * transport's own refusal idiom — the named-server, "refusing to buffer"
     * shape the event-stream flood gate ({@see SseLineParser::readStreamChunk()})
     * and stdio's frame cap already use — so a consumer branches on one
     * message whether the cap fired on the wire or at the read.
     */
    private static function refuseOversizedResponse(): void
    {
        throw new \RuntimeException(
            'the response body carried more than ' . self::MAX_RESPONSE_BYTES
            . ' bytes — refusing to buffer an unbounded response',
        );
    }

    /**
     * The handler-agnostic read of a buffered 2xx body, capped at
     * {@see self::MAX_RESPONSE_BYTES}. The curl `progress` abort above cannot
     * be relied on alone: the constructor accepts any Guzzle handler, and a
     * caller-supplied one (MockHandler in the suite, a custom transport in a
     * product) hands back a body that is already whole in memory. So the read
     * itself counts bytes in 8192-byte slices — the same slice the SSE reply
     * reader uses — and refuses past the ceiling rather than calling
     * `getContents()` on an unbounded buffer. The body is closed on every
     * exit, refusal included.
     */
    private function readCappedBody(StreamInterface $body): string
    {
        $bytes = '';

        try {
            while (!$body->eof()) {
                $chunk = $body->read(8192);
                if ($chunk === '') {
                    break; // a stream that stops answering without reaching eof: nothing left to read
                }
                $bytes .= $chunk;
                if (strlen($bytes) > self::MAX_RESPONSE_BYTES) {
                    self::refuseOversizedResponse();
                }
            }
        } finally {
            $body->close();
        }

        return $bytes;
    }

    /**
     * The `tools/call` leg's options (ISS-042): the entry's ceiling, resolved
     * once in the constructor. Kept behind a method so the one bounded call
     * site reads as the ONLY consumer.
     *
     * @return array<string, mixed>
     */
    private function toolOptions(): array
    {
        return ['timeout' => $this->toolTimeoutSeconds];
    }

    /**
     * {@see DispatchesProviderRequests::providerRequest()} — the seam the
     * shared provider surface calls. Every movable call site used to read
     * `$this->jsonRpcRequest($method, $params, $this->toolOptions())` verbatim;
     * this is that line, so the wire behavior is unchanged.
     */
    protected function providerRequest(string $method, ?array $params): ?array
    {
        return $this->jsonRpcRequest($method, $params, $this->toolOptions());
    }

    /**
     * The request headers for THIS request — the configured statics,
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
        if ($this->bearerResolver === null || $this->hasStaticAuthorization()) {
            return $this->headers;
        }

        $entry = ($this->bearerResolver)($this->url);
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

    /**
     * @param array<string,mixed> $arguments
     * @return array<mixed> the raw `result` of the reply
     */
    public function prompt(string $name, array $arguments = []): array
    {
        // The empty-arguments object law already enforced for `tools/call`:
        // SDK servers reject `"arguments": []`, and only the empty PHP array
        // reaches json_encode as an array — a populated map encodes as an
        // object on its own.
        return $this->requireProviderResult(
            'prompts/get',
            $this->jsonRpcRequest(
                'prompts/get',
                ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass() : $arguments],
                $this->toolOptions(),
            ),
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
     * Everything that goes on the wire: the configured statics plus any
     * stored bearer ({@see requestHeaders()}), minus the transport-owned
     * names, plus the transport's own values for them.
     *
     * @return array<string, string>
     */
    private function wireHeaders(): array
    {
        $headers = [];
        foreach ($this->requestHeaders() as $name => $value) {
            if (!in_array(strtolower((string) $name), self::TRANSPORT_OWNED_HEADERS, true)) {
                $headers[$name] = $value;
            }
        }

        $headers['Accept'] = self::ACCEPT;
        $headers['Content-Type'] = 'application/json';

        if ($this->sessionId !== null) {
            $headers['Mcp-Session-Id'] = $this->sessionId;
        }

        if ($this->negotiatedVersion !== null
            && strcmp($this->negotiatedVersion, self::PROTOCOL_VERSION_HEADER_SINCE) >= 0) {
            $headers['MCP-Protocol-Version'] = $this->negotiatedVersion;
        }

        return $headers;
    }

    /**
     * The JSON-RPC response to request $id, from either reply shape the spec
     * allows: an `application/json` body or a `text/event-stream`.
     *
     * A single JSON object is taken as THE reply (one request, one response);
     * a JSON array is a batch and the entry carrying $id is picked. Null when
     * the body is not JSON-RPC at all.
     *
     * sugar-mcp-client-001 (STEP-38): the JSON leg reads through
     * {@see self::readCappedBody()} instead of `getContents()` — the whole
     * body is no longer pulled into one string off an unbounded buffer; the
     * 2xx leg was the last wide-open reader in this transport (the error leg
     * already capped at 4096 bytes, and the asymmetry the register names).
     *
     * @return array<mixed>|null
     */
    private function replyFor(ResponseInterface $response, int|string $id): ?array
    {
        $this->assertSuccess($response);

        if (self::isEventStream($response)) {
            return $this->replyFromEventStream($response->getBody(), $id);
        }

        $data = json_decode($this->readCappedBody($response->getBody()), true);
        if (!is_array($data) || $data === []) {
            return null;
        }

        return array_is_list($data) ? SseLineParser::matchReply($data, $id) : $data;
    }

    /**
     * Read SSE events until the one carrying the response to $id (the body is
     * already buffered — see {@see send()} — so this is a parse, not a wait).
     *
     * The framing and matching rules are the shared {@see SseLineParser}'s.
     *
     * @return array<mixed>
     */
    private function replyFromEventStream(StreamInterface $body, int|string $id): array
    {
        // MCP-4: the framing, the line/field state machine and the reply
        // matcher moved VERBATIM into {@see SseLineParser} so the legacy SSE
        // transport parses with the same code. The reader closure is the old
        // loop's read expression — buffered body, 8192-byte slices, `''` at
        // eof — and this class keeps the two decisions that are its own: the
        // body is closed on every exit, and a stream that ended without the
        // reply is the failure this method names.
        //
        // C-MCP-3.c: with an answer desk installed (either this call's or the
        // spawn-time one) the server-initiated frames this walk skips are
        // ROUTED, not passed over — requests POST their answers back on the
        // session, progress rides the sink. Without one, the walk is the
        // original: pass-over, buffered, unchanged default path.
        try {
            $parser = new SseLineParser(static function () use ($body): string {
                return $body->eof() ? '' : $body->read(8192);
            }, $this->name);
            $reply = $parser->replyTo($id, $this->hasDesk() ? $this->onInboundFrames(...) : null);
        } finally {
            $body->close();
        }

        if ($reply === null) {
            throw new \RuntimeException("event stream ended without a response to request {$id}");
        }

        return $reply;
    }

    private static function isEventStream(ResponseInterface $response): bool
    {
        $mediaType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));

        return $mediaType === 'text/event-stream';
    }

    /**
     * Fail on a non-2xx status, naming the server's own words: a JSON-RPC
     * `error.message` when the body carries one (Streamable HTTP servers send
     * their 400/404/406 refusals that way), else a short body excerpt.
     */
    private function assertSuccess(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return;
        }

        $body = (string) $response->getBody()->read(4096);
        $this->closeBody($response);

        // MCP-4 (audit re-run F-1): a 3xx is not a diagnosis to relay — it is
        // an egress attempt. send() refused to follow it (allow_redirects), so
        // the hop surfaces here and is refused BY NAME, mirroring the
        // event-stream GET gate in SseMcpServer::assertStreamHead().
        if ($status >= 300 && $status < 400) {
            throw new \RuntimeException(trim("HTTP {$status} {$response->getReasonPhrase()}")
                . ': the JSON-RPC POST was redirected, and this transport does not follow redirects'
                . ' (a redirect could carry the bearer and the request body off the configured origin)');
        }

        $decoded = json_decode($body, true);
        $detail = is_array($decoded) && isset($decoded['error'])
            ? self::describeError($decoded['error'])
            : ($body === '' ? '' : ': ' . mb_strimwidth(trim($body), 0, 200, '…'));

        // ISS-042: 401/403 are not an ordinary transport failure — they are
        // the server ASKING FOR CREDENTIALS, and the remediation is a command
        // the operator already has (`candy-code mcp auth login`). Throwing the
        // typed refusal here, at the one place the status is known, lets
        // start()'s catch rethrow it past the silent-skip guard while every
        // other status keeps the old generic message byte-for-byte.
        if ($status === 401 || $status === 403) {
            throw new HttpMcpAuthRequiredException($this->name, $status);
        }

        throw new \RuntimeException(trim("HTTP {$status} {$response->getReasonPhrase()}") . $detail);
    }

    private function closeBody(ResponseInterface $response): void
    {
        try {
            $response->getBody()->close();
        } catch (\Throwable) {
            // Closing a body that is already gone is not a failure.
        }
    }

}
