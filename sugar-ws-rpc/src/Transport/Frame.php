<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Transport;

/**
 * RFC 6455 §5 wire frames: opcode constants, close-code constants, and the
 * client-side encoders. Client-to-server frames are always masked (§5.3);
 * the XOR masking is applied here so callers never handle key bytes.
 *
 * Mirrors RFC 6455 §5.2 (base framing) and §5.5 (close codes).
 */
final class Frame
{
    public const OP_CONTINUATION = 0x0;
    public const OP_TEXT = 0x1;
    public const OP_BINARY = 0x2;
    public const OP_CLOSE = 0x8;
    public const OP_PING = 0x9;
    public const OP_PONG = 0xA;

    public const CLOSE_NORMAL = 1000;
    public const CLOSE_GOING_AWAY = 1001;
    public const CLOSE_PROTOCOL_ERROR = 1002;
    public const CLOSE_UNSUPPORTED_DATA = 1003;
    public const CLOSE_NO_STATUS = 1005;
    public const CLOSE_ABNORMAL = 1006;
    public const CLOSE_INVALID_PAYLOAD = 1007;
    public const CLOSE_POLICY_VIOLATION = 1008;
    public const CLOSE_TOO_LARGE = 1009;
    public const CLOSE_MANDATORY_EXTENSION = 1010;
    public const CLOSE_INTERNAL_ERROR = 1011;
    public const CLOSE_RESTART = 1012;
    public const CLOSE_TRY_AGAIN = 1013;

    /** Longest close reason the wire allows (§5.5.1: 123 bytes after the 2-byte code). */
    public const MAX_CLOSE_REASON_BYTES = 123;

    /**
     * Encode a masked TEXT frame carrying UTF-8 payload.
     */
    public static function text(string $payload): string
    {
        return self::encode(self::OP_TEXT, $payload, fin: true);
    }

    /**
     * Encode a masked control frame (PING or PONG). Control payloads must be
     * <=125 bytes and unfragmented (§5.5); callers that pass more are refused.
     */
    public static function control(int $opcode, string $payload = ''): string
    {
        if (strlen($payload) > 125) {
            throw new \InvalidArgumentException(
                'A ' . self::opcodeName($opcode) . ' payload of ' . strlen($payload) . ' bytes exceeds the 125-byte control limit'
            );
        }

        return self::encode($opcode, $payload, fin: true);
    }

    /**
     * Encode a masked CLOSE frame. The reason is truncated to the wire cap on
     * a UTF-8 boundary so the remaining bytes never split a codepoint.
     */
    public static function close(int $code, string $reason = ''): string
    {
        $reason = mb_strcut($reason, 0, self::MAX_CLOSE_REASON_BYTES, 'UTF-8');
        $payload = pack('n', $code) . $reason;

        return self::encode(self::OP_CLOSE, $payload, fin: true);
    }

    /**
     * @codeCoverageIgnore trivial constant maps
     */
    public static function ping(string $payload = ''): string
    {
        return self::control(self::OP_PING, $payload);
    }

    /**
     * @codeCoverageIgnore trivial constant maps
     */
    public static function pong(string $payload = ''): string
    {
        return self::control(self::OP_PONG, $payload);
    }

    /**
     * Is this close code legal for a client to SEND? Reserved codes (1005,
     * 1006, 1015) and handshake-failure codes are status-only.
     */
    public static function isSendableCloseCode(int $code): bool
    {
        return in_array($code, [1000, 1001, 1003], true)
            || ($code >= 1008 && $code <= 1013)
            || ($code >= 4000 && $code <= 4999);
    }

    /**
     * Map any close code to one we may legally echo: non-sendable inputs fall
     * back to a generic internal error rather than an invalid close.
     */
    public static function echoableCloseCode(int $code): int
    {
        return self::isSendableCloseCode($code) ? $code : self::CLOSE_INTERNAL_ERROR;
    }

    /**
     * Is this close code legal to have been RECEIVED on the wire? 1005/1006/1015
     * are status placeholders that must never appear in a frame; 1015 is
     * expressly disallowed (§7.4).
     */
    public static function isReceivableCloseCode(int $code): bool
    {
        return in_array($code, [1000, 1001, 1002, 1003, 1007, 1008, 1009, 1010, 1011, 1012, 1013, 1024], true)
            || ($code >= 3000 && $code <= 4999);
    }

    /**
     * Human-readable opcode name for exception messages.
     */
    public static function opcodeName(int $opcode): string
    {
        return match ($opcode) {
            self::OP_CONTINUATION => 'CONTINUATION',
            self::OP_TEXT => 'TEXT',
            self::OP_BINARY => 'BINARY',
            self::OP_CLOSE => 'CLOSE',
            self::OP_PING => 'PING',
            self::OP_PONG => 'PONG',
            default => sprintf('UNKNOWN(0x%02X)', $opcode),
        };
    }

    /**
     * The full RFC 6455 §5.2 framing step, masked for the client side.
     */
    private static function encode(int $opcode, string $payload, bool $fin): string
    {
        $byte0 = ($fin ? 0x80 : 0x00) | ($opcode & 0x0F);
        $length = strlen($payload);

        if ($length <= 125) {
            $header = chr($byte0) . chr(0x80 | $length);
        } elseif ($length <= 0xFFFF) {
            $header = chr($byte0) . chr(0x80 | 126) . pack('n', $length);
        } else {
            $header = chr($byte0) . chr(0x80 | 127) . pack('J', $length);
        }

        $mask = random_bytes(4);

        return $header . $mask . self::maskPayload($payload, $mask);
    }

    private static function maskPayload(string $payload, string $mask): string
    {
        $masked = '';
        $length = strlen($payload);
        for ($offset = 0; $offset < $length; ++$offset) {
            $masked .= $payload[$offset] ^ $mask[$offset % 4];
        }

        return $masked;
    }
}
