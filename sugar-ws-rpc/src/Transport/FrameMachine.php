<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Transport;

use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame as RatchetFrame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\Stream\DuplexStreamInterface;

/**
 * The RFC 6455 frame machine over an ALREADY-HANDSHAKED duplex stream.
 *
 * The package's production transport dials its own socket and enforces the
 * strict §5 validity rules (text-only, mandated close codes). A client that
 * handshakes somewhere else — through a proxy-aware connect path, for
 * instance — ends up holding a live stream the dialer cannot adopt. This
 * machine speaks the same framing on a stream handed to it, and it is
 * deliberately PERMISSIVE where the dialer is strict:
 *
 *  - close codes 1000-1014 arrive accepted, minus the 1004/1005/1006 range
 *    the spec reserves (a server closing 1012 "try again later" is a real
 *    decision, not a framing error — the checker upstream shipped before
 *    those codes existed);
 *  - a PING is answered with a PONG echoing its payload; a CLOSE is echoed
 *    (1005 standing in for 1000) and the socket is ended;
 *  - every listener is epoch-guarded: a socket a reconnect already replaced
 *    cannot wake the consumer with late events (the machine keeps no epoch of
 *    its own — the caller's `isCurrent` closure decides), and replies only
 *    travel while `isWritingAllowed` holds.
 *
 * The consumer glue — what a completed text message means, what a dropped
 * connection costs — stays with the caller: everything the machine discovers
 * arrives as one of the injected callbacks.
 */
final class FrameMachine
{
    /** Matches the server-side frame budget the candy-code host passes today. */
    public const DEFAULT_MAX_FRAME_BYTES = 4_194_304;

    private readonly MessageBuffer $buffer;

    /**
     * @param \Closure(): bool                $isCurrent         Whether this wiring still owns the consumer (epoch guard)
     * @param \Closure(): bool                $isWritingAllowed  Whether replies may still reach the peer
     * @param \Closure(string): void          $onPayload         One completed text message
     * @param \Closure(\Throwable): void      $onBadFrame        A chunk the frame parser refused
     * @param \Closure(): void                $onStreamClosed    The socket closed under the current wiring
     * @param \Closure(\Throwable): void      $onStreamFailed    The socket failed under the current wiring
     * @param \Closure(int, string): void     $onServerClose     The peer sent CLOSE (code, reason)
     * @param ?\Closure(MessageInterface): void $onMessage       Raw completion hook; defaults to forwarding the payload
     */
    public function __construct(
        private readonly DuplexStreamInterface $stream,
        private readonly \Closure $isCurrent,
        private readonly \Closure $isWritingAllowed,
        private readonly \Closure $onPayload,
        private readonly \Closure $onBadFrame,
        private readonly \Closure $onStreamClosed,
        private readonly \Closure $onStreamFailed,
        private readonly \Closure $onServerClose,
        int $maxFrameBytes = self::DEFAULT_MAX_FRAME_BYTES,
        string $initialBytes = '',
        ?\Closure $onMessage = null,
    ) {
        $handler = $onMessage ?? function (MessageInterface $message): void {
            ($this->onPayload)($message->getPayload());
        };

        $this->buffer = new MessageBuffer(
            self::permissiveCloseChecker(),
            $handler,
            fn (FrameInterface $frame) => $this->control($frame),
            false,
            null,
            $maxFrameBytes,
            $maxFrameBytes,
            function (string $bytes): void {
                if (($this->isWritingAllowed)()) {
                    $this->stream->write($bytes);
                }
            },
        );

        $this->stream->on('data', function (string $data): void {
            if (!($this->isCurrent)()) {
                return;
            }
            if (($this->isWritingAllowed)()) {
                try {
                    $this->buffer->onData($data);
                } catch (\Throwable $e) {
                    ($this->onBadFrame)($e);
                }
            }
        });
        $this->stream->on('close', function (): void {
            if (($this->isCurrent)()) {
                ($this->onStreamClosed)();
            }
        });
        $this->stream->on('error', function (\Throwable $e): void {
            if (($this->isCurrent)()) {
                ($this->onStreamFailed)($e);
            }
        });

        if ($initialBytes !== '') {
            $this->buffer->onData($initialBytes);
        }
    }

    /**
     * The close-code door: 1000-1014 except the spec's reserved trio, then
     * whatever upstream accepts (its table predates 1012-1014).
     */
    public static function permissiveCloseChecker(): CloseFrameChecker
    {
        return new class () extends CloseFrameChecker {
            public function __invoke(int $val): bool
            {
                return ($val >= 1000 && $val <= 1014 && !\in_array($val, [1004, 1005, 1006], true)) || parent::__invoke($val);
            }
        };
    }

    /** Write one text message onto the socket, framed and masked. */
    public function sendText(string $message): void
    {
        $this->buffer->sendMessage($message);
    }

    /** Echo a close and end the socket — the goodbye handshake, outbound. */
    public function sendClose(int $code, string $reason = ''): void
    {
        $this->buffer->sendFrame($this->buffer->newCloseFrame($code, $reason));
        $this->stream->end();
    }

    private function control(FrameInterface $frame): void
    {
        switch ($frame->getOpcode()) {
            case RatchetFrame::OP_PING:
                $this->buffer->sendFrame($this->buffer->newFrame($frame->getPayload(), true, RatchetFrame::OP_PONG));
                break;
            case RatchetFrame::OP_CLOSE:
                $payload = $frame->getPayload();
                $code = \strlen($payload) >= 2 ? (int) \unpack('n', \substr($payload, 0, 2))[1] : RatchetFrame::CLOSE_NORMAL;
                $reason = \strlen($payload) > 2 ? \substr($payload, 2) : '';
                if (($this->isWritingAllowed)()) {
                    $this->buffer->sendFrame($this->buffer->newCloseFrame($code === RatchetFrame::CLOSE_NO_STATUS ? RatchetFrame::CLOSE_NORMAL : $code));
                    $this->stream->end();
                }
                ($this->onServerClose)($code, $reason);
                break;
        }
    }
}
