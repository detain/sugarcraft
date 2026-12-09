<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Transport;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\WsRpc\ConnectionClosedException;
use SugarCraft\WsRpc\HandshakeException;
use SugarCraft\WsRpc\TransportException;
use SugarCraft\WsRpc\WsUrl;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * The production {@see TransportInterface}: speaks RFC 6455 over a real
 * socket, driven by a react/event-loop.
 *
 * Connection strategy, by phase:
 *  - the TCP/TLS dial is synchronous and bounded by
 *    {@see TransportConfig::connectTimeout()} (documented compromise; all
 *    later I/O is loop-driven — the fleet runs single-purpose CLI/TUI
 *    processes where a bounded dial beats an unbounded state machine);
 *  - the opening handshake and every frame ride the loop afterwards, so a
 *    slow or hostile peer can never stall anything but the dial itself;
 *  - TLS to {@see WsUrl::isSecure()} endpoints verifies peer and peer name
 *    by default; {@see TransportConfig::withTlsVerify(false)} disables it
 *    for test endpoints only.
 *
 * Read policy: the {@see FrameDecoder} enforces the §5 validity rules;
 * violations send the mandated close code and surface as onClose. Text-only:
 * a server BINARY frame closes with 1003. A periodic PING (opt-in via
 * {@see TransportConfig::withPingInterval()}) expects a PONG within
 * {@see TransportConfig::pongTimeout()} — a missed pong is an abnormal close.
 */
final class WebSocketTransport implements TransportInterface
{
    /** Bytes per fread call on the loop-driven read path. */
    private const READ_CHUNK_BYTES = 65536;

    /** Seconds to wait for the peer's CLOSE echo before we hang up alone. */
    private const CLOSE_GRACE_SECONDS = 5.0;

    /** Fallback dial/handshake bound when the config carries none. */
    private const DEFAULT_TIMEOUT_SECONDS = 10.0;

    private const STATE_CONNECTING = 'connecting';
    private const STATE_HANDSHAKE = 'handshake';
    private const STATE_OPEN = 'open';
    private const STATE_CLOSING = 'closing';
    private const STATE_CLOSED = 'closed';

    private string $state = self::STATE_CONNECTING;

    /** @var resource|null */
    private $stream = null;

    private ?Deferred $connectDeferred = null;

    private ?FrameDecoder $decoder = null;

    private string $headerBuffer = '';

    /** @var list<string>  pending raw bytes awaiting a writable socket */
    private array $writeQueue = [];

    private int $writeQueueBytes = 0;

    private bool $congested = false;

    private ?TimerInterface $timeoutTimer = null;

    private ?TimerInterface $keepaliveTimer = null;

    private ?TimerInterface $pongTimer = null;

    private ?TimerInterface $closeGraceTimer = null;

    /** The close code we asked the peer to echo (wasClean judgement aid). */
    private ?int $closeSentCode = null;

    /** @var list<callable(): void> */
    private array $openListeners = [];

    /** @var list<callable(string): void> */
    private array $dataListeners = [];

    /** @var list<callable(int, string, bool): void> */
    private array $closeListeners = [];

    /** @var list<callable(): void> */
    private array $drainListeners = [];

    private bool $closeEmitted = false;

    private ?string $chosenSubprotocol = null;

    private function __construct(
        private readonly WsUrl $url,
        private readonly TransportConfig $config,
        private readonly LoopInterface $loop,
        private readonly string $key,
    ) {
    }

    /**
     * Build a transport for the URL; the dial happens in {@see connect()}.
     */
    public static function open(WsUrl $url, ?TransportConfig $config = null, ?LoopInterface $loop = null): self
    {
        return new self(
            $url,
            $config ?? TransportConfig::new(),
            $loop ?? Loop::get(),
            Handshake::clientKey(),
        );
    }

    /**
     * Test seam: attach to an already connected stream (e.g. one end of
     * {@see stream_socket_pair()}) and run the real handshake + framing over
     * it — no TCP involved. $key lets a scripted peer compute the accept.
     *
     * @param  resource  $stream
     */
    public static function forStream(
        $stream,
        WsUrl $url,
        ?TransportConfig $config = null,
        ?LoopInterface $loop = null,
        ?string $key = null,
    ): self {
        $transport = new self(
            $url,
            $config ?? TransportConfig::new(),
            $loop ?? Loop::get(),
            $key ?? Handshake::clientKey(),
        );

        $transport->connectDeferred = new Deferred();
        $transport->startDeadline();
        $transport->adoptStream($stream);

        return $transport;
    }

    /**
     * Dial (if needed) and run the opening handshake; resolves null when the
     * connection is usable. Rejects with {@see TransportException} (dial),
     * {@see HandshakeException} (refusal/timeout) or
     * {@see ConnectionClosedException} (already closed).
     */
    public function connect(): PromiseInterface
    {
        if ($this->state === self::STATE_OPEN) {
            return resolve(null);
        }

        if ($this->state === self::STATE_HANDSHAKE) {
            $pending = $this->connectDeferred;
            if ($pending === null) {
                return reject(new \LogicException('Handshake in flight without a pending connect — unreachable'));
            }

            return $pending->promise();
        }

        if ($this->state !== self::STATE_CONNECTING) {
            return reject(new ConnectionClosedException('connect() on a ' . $this->state . ' transport'));
        }

        $this->connectDeferred = new Deferred();
        $this->startDeadline();

        $dialed = $this->dial();
        if ($dialed instanceof PromiseInterface) {
            return $dialed; // dial() rejected through the deferred.
        }

        $this->stream = $dialed;
        $this->adoptStream($dialed);

        return $this->connectDeferred->promise();
    }

    /**
     * Send a TEXT frame. Returns true when the bytes were fully accepted;
     * false means the socket was backed up and the frame was REFUSED (not
     * queued) — the caller's outbox owns it until {@see onDrain()}. Throws
     * ConnectionClosedException when the connection is not open, and
     * TransportException when a direct write fails on an OPEN socket: that
     * one send failed, the connection itself is not declared dead.
     */
    public function send(string $text): bool
    {
        if ($this->state !== self::STATE_OPEN) {
            throw new ConnectionClosedException(
                'Cannot send on a ' . $this->state . ' connection',
                $this->state === self::STATE_CLOSED ? Frame::CLOSE_ABNORMAL : Frame::CLOSE_GOING_AWAY,
            );
        }

        return $this->write(Frame::text($text));
    }

    /**
     * Send a CLOSE frame (echo-mapped to a sendable code) and start the
     * grace window; the peer's echo or the deadline ends the stream.
     */
    public function close(int $code = Frame::CLOSE_NORMAL, string $reason = ''): void
    {
        if ($this->state === self::STATE_CLOSED) {
            return;
        }

        if ($this->state === self::STATE_CONNECTING || $this->state === self::STATE_HANDSHAKE) {
            // Before the upgrade completes there is no WebSocket to close:
            // drop the stream and fail the pending connect instead.
            $this->abortConnect(new ConnectionClosedException(
                'Connection closed before the handshake completed',
                $code,
                $reason,
                true,
            ));
            $this->state = self::STATE_CLOSED;
            $this->emitClose($code, $reason, true);

            return;
        }

        $this->state = self::STATE_CLOSING;
        $this->closeSentCode = $code;
        $this->queueControl(Frame::close(Frame::echoableCloseCode($code), $reason));

        $this->closeGraceTimer = $this->loop->addTimer(self::CLOSE_GRACE_SECONDS, function (): void {
            $this->teardown();
        });
    }

    public function isOpen(): bool
    {
        return $this->state === self::STATE_OPEN;
    }

    public function localSubprotocol(): ?string
    {
        return $this->chosenSubprotocol;
    }

    public function onOpen(callable $listener): void
    {
        $this->openListeners[] = \Closure::fromCallable($listener);
    }

    public function onData(callable $listener): void
    {
        $this->dataListeners[] = \Closure::fromCallable($listener);
    }

    public function onClose(callable $listener): void
    {
        $this->closeListeners[] = \Closure::fromCallable($listener);
    }

    public function onDrain(callable $listener): void
    {
        $this->drainListeners[] = \Closure::fromCallable($listener);
    }

    /**
     * @return  resource|PromiseInterface  the stream, or the rejected promise
     *                                      from a failed dial
     */
    private function dial()
    {
        $timeout = $this->config->connectTimeout() ?? self::DEFAULT_TIMEOUT_SECONDS;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => $this->config->tlsVerify(),
                'verify_peer_name' => $this->config->tlsVerify(),
                'peer_name' => $this->url->host(),
                'SNI_enabled' => true,
            ],
        ]);

        $transport = ($this->url->isSecure() ? 'ssl://' : 'tcp://') . $this->url->hostAuthority();
        $stream = @stream_socket_client(
            $transport,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($stream === false) {
            $exception = new TransportException(
                'Could not dial ' . $this->url->origin() . ': ' . ($errstr !== '' ? $errstr : $transport)
                . ($errno !== 0 ? ' (errno ' . $errno . ')' : ''),
                $errno,
            );
            $this->cancelDeadline();

            $deferred = $this->connectDeferred;
            $this->connectDeferred = null;
            $this->state = self::STATE_CLOSED;

            if ($deferred === null) {
                return reject($exception);
            }

            $deferred->reject($exception);

            return $deferred->promise();
        }

        return $stream;
    }

    /**
     * Move a live stream into the handshake phase: announce the upgrade,
     * start loop-driven reads and writes.
     *
     * @param  resource  $stream
     */
    private function adoptStream($stream): void
    {
        stream_set_blocking($stream, false);
        $this->stream = $stream;
        $this->state = self::STATE_HANDSHAKE;

        $this->queueWrite(
            Handshake::request(
                $this->key,
                $this->url,
                $this->config->subprotocols(),
                $this->config->headers(),
            ),
        );

        $this->loop->addReadStream($stream, function ($readable): void {
            $this->onReadable($readable);
        });

        $this->flushWrites();
    }

    /**
     * Loop-driven socket-read: headers until the blank line, frames after.
     *
     * @param  resource  $stream
     */
    private function onReadable($stream): void
    {
        $chunk = @fread($stream, self::READ_CHUNK_BYTES);

        if ($chunk === '' || $chunk === false) {
            if (feof($stream)) {
                $this->peerGone();
            }

            return;
        }

        if ($this->state === self::STATE_HANDSHAKE) {
            $this->absorbHead($chunk);

            return;
        }

        if ($this->state === self::STATE_OPEN || $this->state === self::STATE_CLOSING) {
            $this->decoder?->push($chunk);
        }
    }

    private function absorbHead(string $chunk): void
    {
        $this->headerBuffer .= $chunk;

        if (strlen($this->headerBuffer) > Handshake::MAX_HEADER_BYTES) {
            $this->abortHandshake(new HandshakeException(
                'Handshake refused: server header block exceeded ' . Handshake::MAX_HEADER_BYTES . ' bytes'
            ));

            return;
        }

        $end = strpos($this->headerBuffer, "\r\n\r\n");
        if ($end === false) {
            return;
        }

        $head = substr($this->headerBuffer, 0, $end);
        $remainder = substr($this->headerBuffer, $end + 4);
        $this->headerBuffer = '';

        try {
            $outcome = Handshake::parseResponse($head, $this->key, $this->config->subprotocols());
        } catch (HandshakeException $failure) {
            $this->abortHandshake($failure);
            return;
        }

        $this->chosenSubprotocol = $outcome->chosenSubprotocol;
        $this->state = self::STATE_OPEN;
        $this->cancelDeadline();

        $this->decoder = new FrameDecoder(
            onText: function (string $text): void {
                foreach ($this->dataListeners as $listener) {
                    $listener($text);
                }
            },
            onPing: function (string $payload): void {
                $this->queueControl(Frame::pong($payload));
            },
            onPong: function (string $payload): void {
                if ($this->pongTimer !== null) {
                    $this->loop->cancelTimer($this->pongTimer);
                    $this->pongTimer = null;
                }
            },
            onClose: function (int $code, string $reason): void {
                $this->onPeerClose($code, $reason);
            },
            onProtocolError: function (string $why, int $closeCode): void {
                $this->onProtocolViolation($why, $closeCode);
            },
            maxMessageBytes: $this->config->maxMessageBytes(),
        );

        $deferred = $this->connectDeferred;
        $this->connectDeferred = null;

        foreach ($this->openListeners as $listener) {
            $listener();
        }

        $deferred?->resolve(null);

        $this->startKeepalive();

        if ($remainder !== '') {
            $this->decoder->push($remainder);
        }
    }

    /**
     * The peer answered something other than 101 or refused our terms: the
     * socket is dead to us; reject the pending connect and never call onOpen.
     */
    private function abortHandshake(HandshakeException $failure): void
    {
        $this->cancelDeadline();

        $deferred = $this->connectDeferred;
        $this->connectDeferred = null;

        $this->teardown();

        $deferred?->reject($failure);
    }

    /**
     * The dial/handshake deadline fired.
     */
    private function startDeadline(): void
    {
        $seconds = $this->config->connectTimeout() ?? self::DEFAULT_TIMEOUT_SECONDS;

        $this->timeoutTimer = $this->loop->addTimer($seconds, function () use ($seconds): void {
            $this->timeoutTimer = null;

            $failure = new HandshakeException(
                'Connection to ' . $this->url->origin() . ' timed out after ' . $seconds . 's',
            );

            $deferred = $this->connectDeferred;
            $this->connectDeferred = null;
            $this->teardown();
            $deferred?->reject($failure);
        });
    }

    private function cancelDeadline(): void
    {
        if ($this->timeoutTimer !== null) {
            $this->loop->cancelTimer($this->timeoutTimer);
            $this->timeoutTimer = null;
        }
    }

    /**
     * Periodic PING per config; every ping arms (or re-arms) the pong
     * deadline; a PONG cancels it. A missed pong is an abnormal close — a
     * silent peer is not a connection worth keeping.
     */
    private function startKeepalive(): void
    {
        $interval = $this->config->pingInterval();

        if ($interval === null) {
            return;
        }

        $this->keepaliveTimer = $this->loop->addPeriodicTimer($interval, function (): void {
            $this->queueControl(Frame::ping('keepalive'));

            if ($this->pongTimer !== null) {
                $this->loop->cancelTimer($this->pongTimer);
            }

            $this->pongTimer = $this->loop->addTimer($this->config->pongTimeout(), function (): void {
                $this->pongTimer = null;
                $this->teardown(Frame::CLOSE_ABNORMAL, 'Peer missed its keepalive pong', false);
            });
        });
    }

    /**
     * A valid CLOSE frame arrived from the peer: echo it (mapped to a
     * sendable code), report, end.
     */
    private function onPeerClose(int $code, string $reason): void
    {
        $wasClean = $code === Frame::CLOSE_NORMAL
            || $code === Frame::CLOSE_GOING_AWAY
            || $code === $this->closeSentCode;

        $this->queueControl(Frame::close(Frame::echoableCloseCode($code), $reason));
        $this->teardown($code, $reason, $wasClean);
    }

    /**
     * A framing violation: tell the peer why, then end uncleanly.
     */
    private function onProtocolViolation(string $why, int $closeCode): void
    {
        $this->queueControl(Frame::close(Frame::echoableCloseCode($closeCode), $why));
        $this->teardown(Frame::echoableCloseCode($closeCode), $why, false);
    }

    /**
     * EOF between OPEN states without a close handshake: abnormal 1006, the
     * only code the RFC reserves for exactly this (no status from peer).
     */
    private function peerGone(): void
    {
        $this->teardown(Frame::CLOSE_ABNORMAL, '', false);
    }

    /**
     * Append raw bytes to the write queue; {@see flushWrites()} drains it
     * once the loop reports the socket writable — this method never pumps.
     */
    private function queueWrite(string $bytes): void
    {
        $this->writeQueue[] = $bytes;
        $this->writeQueueBytes += strlen($bytes);
    }

    /**
     * Write bytes now when the socket is idle. TRUE means the transport has
     * FULLY accepted them (possibly into its internal drain queue, which it
     * flushes itself — the caller must never resend). FALSE means the bytes
     * were REFUSED (already congested, or the stream handle is gone): the
     * caller keeps ownership. This is the backpressure contract the RpcClient
     * outbox relies on for retry-once semantics. A stream that REFUSES the
     * bytes (fwrite false) is a write failure, NOT a connection death: it
     * throws so only the addressed call fails — declaring the peer gone here
     * would abort every unrelated in-flight read over one bad write.
     */
    private function write(string $bytes): bool
    {
        if ($this->stream === null) {
            return false;
        }

        if ($this->congested || $this->writeQueue !== []) {
            return false;
        }

        $written = @fwrite($this->stream, $bytes);

        if ($written === false) {
            // Read side may still be alive — the caller fails just this
            // frame. A genuinely broken connection surfaces through the read
            // side (EOF -> peerGone) exactly as before.
            throw new TransportException('WebSocket write failed: the stream refused the bytes; the connection itself is still open.');
        }

        if ($written < strlen($bytes)) {
            $this->queueWrite(substr($bytes, $written));
            $this->beginCongestion();
        }

        return true;
    }

    /**
     * Control-path writes (CLOSE frames, auto-PONGs, keepalive PINGs) must
     * never be refused: they queue behind whatever the transport already
     * owns and the drain watcher carries them out.
     */
    private function queueControl(string $bytes): void
    {
        $this->queueWrite($bytes);

        if (!$this->congested) {
            $this->flushWrites();
        }
    }

    /**
     * Drain the queue while the socket accepts; park until writable when it
     * stops mid-queue. Queue bytes are transport-OWNED (handshake and control
     * frames, and tails of already-accepted writes) — they have no per-request
     * owner to single out, so a refused queue write is treated as genuine
     * connection loss (peerGone), unlike {@see write()}'s per-frame throw.
     */
    private function flushWrites(): void
    {
        if ($this->stream === null) {
            return;
        }

        while ($this->writeQueue !== []) {
            $bytes = $this->writeQueue[0];
            $written = @fwrite($this->stream, $bytes);

            if ($written === false) {
                $this->peerGone();
                return;
            }

            if ($written < strlen($bytes)) {
                $this->writeQueue[0] = substr($bytes, $written);
                $this->beginCongestion();
                return;
            }

            array_shift($this->writeQueue);
            $this->writeQueueBytes -= $written;
        }

        if ($this->congested) {
            $this->congested = false;

            if ($this->stream !== null) {
                $this->loop->removeWriteStream($this->stream);
            }

            foreach ($this->drainListeners as $listener) {
                $listener();
            }
        }
    }

    private function beginCongestion(): void
    {
        if ($this->congested) {
            return;
        }

        $this->congested = true;

        if ($this->stream !== null) {
            $this->loop->addWriteStream($this->stream, function (): void {
                $this->flushWrites();
            });
        }
    }

    /**
     * Tear the connection down exactly once: cancel every watcher, close the
     * stream, report the terminal state.
     */
    private function teardown(
        int $code = Frame::CLOSE_ABNORMAL,
        string $reason = '',
        bool $wasClean = false,
    ): void {
        if ($this->state === self::STATE_CLOSED && $this->closeEmitted) {
            return;
        }

        $this->state = self::STATE_CLOSED;
        $this->cancelDeadline();

        if ($this->keepaliveTimer !== null) {
            $this->loop->cancelTimer($this->keepaliveTimer);
            $this->keepaliveTimer = null;
        }

        if ($this->pongTimer !== null) {
            $this->loop->cancelTimer($this->pongTimer);
            $this->pongTimer = null;
        }

        if ($this->closeGraceTimer !== null) {
            $this->loop->cancelTimer($this->closeGraceTimer);
            $this->closeGraceTimer = null;
        }

        if ($this->stream !== null) {
            $this->loop->removeReadStream($this->stream);

            if ($this->congested) {
                $this->loop->removeWriteStream($this->stream);
            }

            @fclose($this->stream);
            $this->stream = null;
        }

        $this->writeQueue = [];
        $this->writeQueueBytes = 0;

        $deferred = $this->connectDeferred;
        $this->connectDeferred = null;

        if ($deferred !== null) {
            $deferred->reject(new ConnectionClosedException(
                'Connection closed while ' . ($code === Frame::CLOSE_ABNORMAL ? 'handshaking' : 'connecting'),
                $code,
                $reason,
                $wasClean,
            ));
        }

        $this->emitClose($code, $reason, $wasClean);
    }

    /**
     * Fire the onClose listeners exactly once for this transport's life.
     */
    private function emitClose(int $code, string $reason, bool $wasClean): void
    {
        if ($this->closeEmitted) {
            return;
        }

        $this->closeEmitted = true;

        foreach ($this->closeListeners as $listener) {
            $listener($code, $reason, $wasClean);
        }
    }

    /**
     * Reject the pending connect() and hard-close without any wire traffic.
     */
    private function abortConnect(\Throwable $failure): void
    {
        $this->cancelDeadline();

        $deferred = $this->connectDeferred;
        $this->connectDeferred = null;

        if ($this->stream !== null) {
            $this->loop->removeReadStream($this->stream);

            if ($this->congested) {
                $this->loop->removeWriteStream($this->stream);
            }

            @fclose($this->stream);
            $this->stream = null;
        }

        $this->writeQueue = [];
        $this->writeQueueBytes = 0;

        $deferred?->reject($failure);
    }
}
