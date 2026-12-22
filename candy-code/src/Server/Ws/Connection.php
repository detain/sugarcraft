<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Ws;

use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\Stream\ReadableStreamInterface;
use React\Stream\WritableStreamInterface;
use SugarCraft\Code\Server\ErrorLog;

/**
 * One upgraded WebSocket: RFC 6455 framing over the duplex stream react/http
 * hands a 101 response (o0-spikes "upgrade pattern").
 *
 * The codec is `ratchet/rfc6455`'s {@see MessageBuffer}, so masking,
 * fragmentation, UTF-8 validation and close-code checks are not reimplemented
 * here. What this class adds is POLICY:
 * - the {@see \SugarCraft\Code\Server\ServerConfig::MAX_CLIENT_FRAME_BYTES}
 *   ceiling, closing 1009 past it;
 * - text only — a binary message closes 1003 (`candy-code.v1` is JSON);
 * - ping answered with pong, a client close echoed and the stream ended;
 * - a throwing handler closes 1011 rather than tearing down the server;
 * - exactly one {@see MessageHandler::onClose()} however the socket ends;
 * - BACKPRESSURE made visible (roadmap O-3b, Appendix O §6.9): when the
 *   socket's write buffer is full the stream react/http pipes into it is
 *   paused, a write reports it, and {@see isCongested()} stays true until
 *   the socket drains and {@see onDrain()}'s listeners run. The bytes already
 *   handed over are never lost; the per-connection {@see Outbox} uses this to
 *   stop handing over more.
 *
 * `permessage-deflate` stays off (Appendix O §6.1): latency, CPU, and the
 * compression-oracle risk of secrets beside attacker-influenced text.
 */
final class Connection implements Peer
{
    private readonly MessageBuffer $buffer;

    private bool $closed = false;

    /** The close code sent or received; 1006 until there is one. */
    private int $closeCode = Frame::CLOSE_ABNORMAL;

    /** Whether the last write found the socket's buffer full. */
    private bool $congested = false;

    /** @var list<\Closure(): void> */
    private array $drainListeners = [];

    /**
     * @param \Closure(self): void|null   $onGone        the server's bookkeeping, after the handler's onClose
     * @param string|null                 $cookieSession the cookie session that minted this socket's ticket, if any (ISS-009)
     * @param (\Closure(string): void)|null $log         the server's log sink: what a thrown handler cost (ISS-057), never the wire
     * @param list<string>|null           $scopes        the viewer grant's scope names (D-5); null for every non-viewer socket
     * @param string|null                 $tokenId       the minting viewer grant's public id (D-12 audit trail, D-9 bucket key); null otherwise
     * @param list<string>|null           $viewerSessions the sessions a pinned viewer grant covers (D-13); null means unpinned
     * @param bool                        $direct        whether the upgrade came straight from a program of the server's own user ({@see \SugarCraft\Code\Server\Http\DirectClient}); not said, it did not
     */
    public function __construct(
        private readonly string $id,
        private readonly string $principal,
        private readonly WritableStreamInterface $toClient,
        ReadableStreamInterface $fromClient,
        private readonly MessageHandler $handler,
        int $maxMessageBytes,
        private readonly ?\Closure $onGone = null,
        private readonly ?string $cookieSession = null,
        private readonly ?\Closure $log = null,
        // Viewer threading (X-DESIGN1 D-5, reviews-1103 G4-G): the AuthMiddleware
        // grant this socket authenticated with, carried through so the protocol
        // layer can scope calls and keep idempotency answers apart. All three are
        // null for every non-viewer principal — an owner socket's scopes list is
        // applied by the Dispatcher as the full owner set, so existing callers
        // churn for free.
        private readonly ?array $scopes = null,
        private readonly ?string $tokenId = null,
        private readonly ?array $viewerSessions = null,
        private readonly bool $direct = false,
    ) {
        $this->buffer = new MessageBuffer(
            new CloseFrameChecker(),
            $this->onMessage(...),
            $this->onControl(...),
            true,
            null,
            $maxMessageBytes,
            $maxMessageBytes,
            function (string $bytes): void {
                if (!$this->toClient->write($bytes)) {
                    $this->congested = true;
                }
            },
        );

        $fromClient->on('data', function (string $data): void {
            if (!$this->closed) {
                $this->buffer->onData($data);
            }
        });
        $fromClient->on('close', fn () => $this->gone());
        $toClient->on('close', fn () => $this->gone());
        $toClient->on('drain', function (): void {
            $this->congested = false;
            foreach ($this->drainListeners as $listener) {
                $listener();
            }
        });
    }

    /** Whether the socket's write buffer was full at the last write and has not drained since. */
    public function isCongested(): bool
    {
        return $this->congested;
    }

    /**
     * Run $listener each time a congested socket drains.
     *
     * @param \Closure(): void $listener
     */
    public function onDrain(\Closure $listener): void
    {
        $this->drainListeners[] = $listener;
    }

    public function id(): string
    {
        return $this->id;
    }

    /** How the upgrade authenticated: `cookie`, `ticket`, `bearer`, `subprotocol` or `viewer`. */
    public function principal(): string
    {
        return $this->principal;
    }

    /** The cookie session behind a ticket upgrade (ISS-009); null for token principals. */
    public function cookieSession(): ?string
    {
        return $this->cookieSession;
    }

    /**
     * The viewer grant's scope names threaded from admission (D-5); null on
     * every non-viewer socket — the Dispatcher reads null as the owner set.
     *
     * @return list<string>|null
     */
    public function scopes(): ?array
    {
        return $this->scopes;
    }

    /** The minting viewer grant's public id (D-12); null for every non-viewer socket. */
    public function tokenId(): ?string
    {
        return $this->tokenId;
    }

    /**
     * The sessions a pinned viewer grant covers (D-13); null means the grant
     * was minted unpinned and reaches every session its scopes allow.
     *
     * @return list<string>|null
     */
    public function viewerSessions(): ?array
    {
        return $this->viewerSessions;
    }

    /** Whether a client on this machine opened this socket itself, with no proxy in between. */
    public function isDirect(): bool
    {
        return $this->direct;
    }

    public function isOpen(): bool
    {
        return !$this->closed;
    }

    /** Send one text message; false once the connection is closing. */
    public function send(string $text): bool
    {
        if ($this->closed) {
            return false;
        }

        $this->buffer->sendMessage($text);

        return true;
    }

    /**
     * Close with $code (RFC 6455 §7.4) and end the stream. Idempotent.
     * The reason is capped to the 123 payload bytes a 2-byte code leaves in
     * a 125-byte control frame, cut with `mb_strcut()` rather than
     * `substr()`: a byte cut can split a multi-byte character (AuditHook idiom).
     */
    public function close(int $code = Frame::CLOSE_NORMAL, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }

        $this->closeCode = $code;
        $this->buffer->sendFrame($this->buffer->newCloseFrame($code, \mb_strcut($reason, 0, 123, 'UTF-8')));
        $this->toClient->end();
        $this->gone();
    }

    private function onMessage(MessageInterface $message): void
    {
        if ($message->isBinary()) {
            $this->close(Frame::CLOSE_BAD_DATA, 'text frames only');

            return;
        }

        try {
            $this->handler->onMessage($this, $message->getPayload());
        } catch (\Throwable $e) {
            // ISS-057: the close code is all the client learns; the cause
            // belongs in the server's log, where SERVER.md promised it.
            $this->logFailure($e);
            $this->close(Frame::CLOSE_SRV_ERR, 'internal error');
        }
    }

    private function logFailure(\Throwable $e): void
    {
        if ($this->log === null) {
            return;
        }
        ($this->log)(ErrorLog::line($e, \sprintf('socket %s', $this->id)));
    }

    /**
     * A control frame from the client, OR a close frame the codec built
     * itself for a protocol violation (oversize, bad mask, bad UTF-8) — both
     * arrive here, and both mean "echo the code and end".
     */
    private function onControl(FrameInterface $frame): void
    {
        switch ($frame->getOpcode()) {
            case Frame::OP_PING:
                if (!$this->closed) {
                    $this->buffer->sendFrame($this->buffer->newFrame($frame->getPayload(), true, Frame::OP_PONG));
                }
                break;
            case Frame::OP_CLOSE:
                $payload = $frame->getPayload();
                $code = \strlen($payload) >= 2 ? (int) \unpack('n', \substr($payload, 0, 2))[1] : Frame::CLOSE_NORMAL;
                $this->close(self::echoableCloseCode($code));
                break;
        }
    }

    /**
     * The close codes an endpoint may put on the wire (RFC 6455 §7.4.1,
     * plus the RFC 8424 pair).
     *
     * @var list<int>
     */
    private const SENDABLE_CLOSE_CODES = [
        Frame::CLOSE_NORMAL,
        Frame::CLOSE_GOING_AWAY,
        Frame::CLOSE_PROTOCOL,
        Frame::CLOSE_BAD_DATA,
        Frame::CLOSE_BAD_PAYLOAD,
        Frame::CLOSE_POLICY,
        Frame::CLOSE_TOO_BIG,
        Frame::CLOSE_MAND_EXT,
        Frame::CLOSE_SRV_ERR,
        1012,
        1013,
    ];

    /**
     * The close code we may answer a client's CLOSE frame with.
     *
     * The vendor's CloseFrameChecker already refuses the never-sendable
     * codes (1004-1006, 1015, anything outside 1000-4999) by substituting
     * its own server-built 1002/1007 frame before this sees one, but its
     * RECEIVED set is wider than the send set: §7.4.2 holds 3000-3999
     * reserved for future libraries, frameworks and applications, and the
     * old echo put one straight back on the wire. A peer choosing such a
     * code is still closing legitimately, so the answer is Normal Closure;
     * 1002 would accuse it of a protocol error the checker itself allowed.
     * This also absorbs the old 1005 special case — it is not in the set.
     */
    private static function echoableCloseCode(int $code): int
    {
        if ($code >= 4000 && $code <= 4999) {
            return $code;
        }

        return \in_array($code, self::SENDABLE_CLOSE_CODES, true) ? $code : Frame::CLOSE_NORMAL;
    }

    private function gone(): void
    {
        $first = !$this->closed;
        $this->closed = true;
        if (!$first) {
            return;
        }
        $this->drainListeners = [];

        try {
            $this->handler->onClose($this, $this->closeCode);
        } finally {
            if ($this->onGone !== null) {
                ($this->onGone)($this);
            }
        }
    }
}
