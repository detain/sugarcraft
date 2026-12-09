<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Transport;

/**
 * Incremental RFC 6455 §5.2 frame reader with the full server-to-client
 * validity policy enforced fail-loud: inbound frames must be unmasked,
 * RSV-free, canonically length-encoded, and every violation is reported to
 * the transport as a close action (§5.5.1 codes), never silently swallowed.
 *
 * The decoder is a push state machine: the transport feeds bytes, the
 * decoder invokes the wired callbacks. After the first protocol violation
 * or CLOSE frame it terminates — later pushes are inert.
 *
 * Text-only policy: BINARY data frames are unsupported for this library and
 * close the connection with 1003 (§5.6), matching the transport contract.
 */
final class FrameDecoder
{
    /** @var \Closure(string): void */
    private \Closure $onText;

    /** @var \Closure(string): void */
    private \Closure $onPing;

    /** @var \Closure(string): void */
    private \Closure $onPong;

    /** @var \Closure(int, string): void */
    private \Closure $onClose;

    /** @var \Closure(string, int): void */
    private \Closure $onProtocolError;

    private string $buffer = '';

    private bool $terminated = false;

    /** True between the first fragment of a data message and its FIN frame. */
    private bool $fragmentOpen = false;

    /** Accumulated payload of the message currently under reassembly. */
    private string $fragment = '';

    /**
     * @param  \Closure(string): void       $onText          full (reassembled) TEXT message
     * @param  \Closure(string): void       $onPing          PING payload
     * @param  \Closure(string): void       $onPong          PONG payload
     * @param  \Closure(int, string): void  $onClose         close code + reason
     * @param  \Closure(string, int): void  $onProtocolError (why, close code the transport must send)
     */
    public function __construct(
        callable $onText,
        callable $onPing,
        callable $onPong,
        callable $onClose,
        callable $onProtocolError,
        private readonly int $maxMessageBytes = 4194304,
    ) {
        $this->onText = \Closure::fromCallable($onText);
        $this->onPing = \Closure::fromCallable($onPing);
        $this->onPong = \Closure::fromCallable($onPong);
        $this->onClose = \Closure::fromCallable($onClose);
        $this->onProtocolError = \Closure::fromCallable($onProtocolError);
    }

    /**
     * Feed raw bytes from the socket. Every complete, valid frame is emitted
     * through the wired callbacks in order; a partial frame stays buffered.
     */
    public function push(string $bytes): void
    {
        if ($this->terminated || $bytes === '') {
            return;
        }

        $this->buffer .= $bytes;

        while (!$this->terminated) {
            $consumed = $this->consumeFrame();
            if ($consumed === null) {
                return; // Wait for more bytes.
            }

            $this->buffer = substr($this->buffer, $consumed);
        }
    }

    /**
     * Has the decoder reached its terminal state (violation, CLOSE, or the
     * unsupported-data policy action)?
     */
    public function isTerminated(): bool
    {
        return $this->terminated;
    }

    /**
     * Try to parse one frame off the head of the buffer.
     *
     * @return  null|int  number of bytes consumed, or null when more input is needed
     */
    private function consumeFrame(): ?int
    {
        $buffer = $this->buffer;
        $length = strlen($buffer);
        if ($length < 2) {
            return null;
        }

        $byte0 = \ord($buffer[0]);
        $byte1 = \ord($buffer[1]);

        $fin = ($byte0 & 0x80) !== 0;
        $opcode = $byte0 & 0x0F;

        if (($byte0 & 0x70) !== 0) {
            return $this->fail('RSV bits are set without a negotiated extension', Frame::CLOSE_PROTOCOL_ERROR, 2);
        }

        if (($byte1 & 0x80) !== 0) {
            return $this->fail('a server frame must not be masked', Frame::CLOSE_PROTOCOL_ERROR, 2);
        }

        $isControl = $opcode >= 0x8;
        if (!in_array($opcode, [0x0, 0x1, 0x2, 0x8, 0x9, 0xA], true)) {
            return $this->fail(
                'unknown opcode ' . Frame::opcodeName($opcode) . ' received',
                Frame::CLOSE_PROTOCOL_ERROR,
                2,
            );
        }

        $payloadLength = $byte1 & 0x7F;
        $headerLength = 2;

        if ($payloadLength === 126) {
            if ($length < 4) {
                return null;
            }
            $unpacked = unpack('n', substr($buffer, 2, 2));
            $payloadLength = $unpacked === false ? 0 : $unpacked[1];
            $headerLength = 4;
            if ($payloadLength < 126) {
                return $this->fail(
                    'non-minimal length encoding: 16-bit field carries ' . $payloadLength,
                    Frame::CLOSE_PROTOCOL_ERROR,
                    $headerLength,
                );
            }
        } elseif ($payloadLength === 127) {
            if ($length < 10) {
                return null;
            }
            $high = \ord($buffer[2]);
            if (($high & 0x80) !== 0) {
                return $this->fail(
                    'payload length must fit a 63-bit integer',
                    Frame::CLOSE_PROTOCOL_ERROR,
                    $headerLength,
                );
            }
            $unpacked = unpack('J', substr($buffer, 2, 8));
            $payloadLength = $unpacked === false ? 0 : $unpacked[1];
            $headerLength = 10;
            if ($payloadLength < 65536) {
                return $this->fail(
                    'non-minimal length encoding: 64-bit field carries ' . $payloadLength,
                    Frame::CLOSE_PROTOCOL_ERROR,
                    $headerLength,
                );
            }
        }

        if ($isControl) {
            if (!$fin) {
                return $this->fail(
                    'a control frame must not be fragmented',
                    Frame::CLOSE_PROTOCOL_ERROR,
                    $headerLength,
                );
            }
            if ($payloadLength > 125) {
                return $this->fail(
                    'control payload of ' . $payloadLength . ' bytes exceeds the 125-byte limit',
                    Frame::CLOSE_PROTOCOL_ERROR,
                    $headerLength,
                );
            }
        }

        if ($payloadLength > $this->maxMessageBytes) {
            return $this->fail(
                'frame payload of ' . $this->describeLength($payloadLength) . ' bytes exceeds the '
                . $this->describeLength($this->maxMessageBytes) . '-byte message limit',
                Frame::CLOSE_TOO_LARGE,
                $headerLength,
            );
        }

        if ($length < $headerLength + $payloadLength) {
            return null; // Payload still in flight.
        }

        $payload = substr($buffer, $headerLength, $payloadLength);

        if ($isControl) {
            return $this->dispatchControl($opcode, $payload, $headerLength + $payloadLength);
        }

        return $this->dispatchData($opcode, $fin, $payload, $headerLength + $payloadLength);
    }

    /**
     * @return  int  bytes consumed
     */
    private function dispatchControl(int $opcode, string $payload, int $consumed): int
    {
        if ($opcode === Frame::OP_CLOSE) {
            return $this->handleClose($payload, $consumed);
        }

        // Ping/pong payloads share the close-reason UTF-8 rule (§5.5.1).
        if ($payload !== '' && !mb_check_encoding($payload, 'UTF-8')) {
            return $this->fail(
                'a ' . Frame::opcodeName($opcode) . ' payload must be valid UTF-8',
                Frame::CLOSE_INVALID_PAYLOAD,
                $consumed,
            );
        }

        if ($opcode === Frame::OP_PING) {
            ($this->onPing)($payload);
        } else {
            ($this->onPong)($payload);
        }

        return $consumed;
    }

    /**
     * @return  int  bytes consumed
     */
    private function handleClose(string $payload, int $consumed): int
    {
        $code = Frame::CLOSE_NO_STATUS;
        $reason = '';

        if ($payload === '') {
            // Status 1005 ("no status received") — a placeholder that must
            // never appear as a code byte on the wire (§7.4).
        } elseif (strlen($payload) === 1) {
            return $this->fail(
                'a CLOSE payload shorter than 2 bytes is malformed',
                Frame::CLOSE_PROTOCOL_ERROR,
                $consumed,
            );
        } else {
            $unpacked = unpack('n', substr($payload, 0, 2));
            $code = $unpacked === false ? 0 : $unpacked[1];
            $reason = substr($payload, 2);

            if (!Frame::isReceivableCloseCode($code)) {
                return $this->fail(
                    'close code ' . $code . ' must never appear on the wire',
                    Frame::CLOSE_PROTOCOL_ERROR,
                    $consumed,
                );
            }

            if ($reason !== '' && !mb_check_encoding($reason, 'UTF-8')) {
                return $this->fail(
                    'a close reason must be valid UTF-8',
                    Frame::CLOSE_INVALID_PAYLOAD,
                    $consumed,
                );
            }
        }

        $this->terminated = true;
        ($this->onClose)($code, $reason);

        return $consumed;
    }

    /**
     * @return  int  bytes consumed
     */
    private function dispatchData(int $opcode, bool $fin, string $payload, int $consumed): int
    {
        if ($opcode === Frame::OP_BINARY) {
            return $this->fail(
                'BINARY frames are not supported by this text-only client',
                Frame::CLOSE_UNSUPPORTED_DATA,
                $consumed,
            );
        }

        if ($this->fragmentOpen) {
            if ($opcode !== Frame::OP_CONTINUATION) {
                return $this->fail(
                    'a new ' . Frame::opcodeName($opcode) . ' frame arrived while a fragment is in flight',
                    Frame::CLOSE_PROTOCOL_ERROR,
                    $consumed,
                );
            }

            return $this->continueFragment($fin, $payload, $consumed);
        }

        if ($opcode === Frame::OP_CONTINUATION) {
            return $this->fail(
                'a CONTINUATION frame arrived with no fragment in flight',
                Frame::CLOSE_PROTOCOL_ERROR,
                $consumed,
            );
        }

        // First frame of a (possibly whole) TEXT message.
        if ($opcode !== Frame::OP_TEXT) {
            return $this->fail(
                'opcode ' . Frame::opcodeName($opcode) . ' is reserved by the text-only policy',
                Frame::CLOSE_UNSUPPORTED_DATA,
                $consumed,
            );
        }

        if ($fin) {
            if ($payload !== '' && !mb_check_encoding($payload, 'UTF-8')) {
                return $this->fail(
                    'a TEXT payload must be valid UTF-8',
                    Frame::CLOSE_INVALID_PAYLOAD,
                    $consumed,
                );
            }

            ($this->onText)($payload);

            return $consumed;
        }

        $this->fragmentOpen = true;
        $this->fragment = $payload;

        return $consumed;
    }

    /**
     * @return  int  bytes consumed
     */
    private function continueFragment(bool $fin, string $payload, int $consumed): int
    {
        if (strlen($this->fragment) + strlen($payload) > $this->maxMessageBytes) {
            $this->resetFragment();

            return $this->fail(
                'a fragmented message exceeds the ' . $this->describeLength($this->maxMessageBytes) . '-byte limit',
                Frame::CLOSE_TOO_LARGE,
                $consumed,
            );
        }

        $this->fragment .= $payload;

        if (!$fin) {
            return $consumed;
        }

        $message = $this->fragment;
        $this->resetFragment();

        if ($message !== '' && !mb_check_encoding($message, 'UTF-8')) {
            return $this->fail(
                'a TEXT payload must be valid UTF-8',
                Frame::CLOSE_INVALID_PAYLOAD,
                $consumed,
            );
        }

        ($this->onText)($message);

        return $consumed;
    }

    private function resetFragment(): void
    {
        $this->fragmentOpen = false;
        $this->fragment = '';
    }

    /**
     * Report a violation to the transport, stop consuming, and pretend the
     * offending bytes were consumed so the caller loop terminates.
     *
     * @return  int
     */
    private function fail(string $why, int $closeCode, int $consumed): int
    {
        $this->buffer = '';
        $this->resetFragment();
        $this->terminated = true;
        ($this->onProtocolError)($why, $closeCode);

        return $consumed;
    }

    private function describeLength(int $bytes): string
    {
        if ($bytes >= 1048576 && $bytes % 1048576 === 0) {
            return (int) ($bytes / 1048576) . ' MiB';
        }

        if ($bytes >= 1024 && $bytes % 1024 === 0) {
            return (int) ($bytes / 1024) . ' KiB';
        }

        return (string) $bytes;
    }
}
