<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Transport;

/**
 * The event contract every sugar-ws-rpc transport fulfils.
 *
 * Text-oriented by design: the RPC layer only ever speaks UTF-8 JSON, so
 * inbound binary data is treated as a protocol violation (close 1003) rather
 * than surfaced. send() returns false under backpressure — the frame was NOT
 * written, and the caller (RpcClient's outbox) owns it until onDrain fires.
 * A transport that THROWS on send has either lost the connection
 * (ConnectionClosedException) or lost the write alone (TransportException:
 * only the addressed call fails, the session may stay up).
 * onClose fires exactly once per transport, clean or not. Tests use
 * InMemoryTransport; production uses WebSocketTransport.
 */
interface TransportInterface
{
    /** Begin establishing the session. Resolves null once OPEN. Repeat calls return the same promise. */
    public function connect(): \React\Promise\PromiseInterface;

    /**
     * Send a text message. Returns false when the socket is congested (the
     * frame was not accepted and the caller keeps it). Throws
     * ConnectionClosedException when the connection is not open, and
     * TransportException when the write itself fails on an open socket —
     * that is a per-call failure, not a teardown signal.
     */
    public function send(string $text): bool;

    /** Initiate a close handshake; code must be in the sendable set (see Frame::echoableCloseCode). */
    public function close(int $code = Frame::CLOSE_NORMAL, string $reason = ''): void;

    public function isOpen(): bool;

    /** The negotiated subprotocol (one of the offered list), or null. Available after connect resolves. */
    public function localSubprotocol(): ?string;

    /** Register a listener fired when the session reaches OPEN. */
    public function onOpen(callable $listener): void;

    /** Register a listener fired per inbound text message: fn(string $text): void. */
    public function onData(callable $listener): void;

    /** Register a listener fired exactly once at teardown: fn(int $code, string $reason, bool $wasClean): void. */
    public function onClose(callable $listener): void;

    /** Register a listener fired when a congested transport accepts more data. */
    public function onDrain(callable $listener): void;
}
