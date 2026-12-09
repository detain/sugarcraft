<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Transport;

use SugarCraft\WsRpc\HandshakeException;
use SugarCraft\WsRpc\WsUrl;

/**
 * Builds and validates the RFC 6455 §4.2.1 opening handshake, as pure string
 * functions with no I/O — the transport wires them to a socket, tests wire
 * them to fixtures.
 *
 * Mirrors RFC 6455 §4.2.2 (client side) and §4.2.3 (processing the reply).
 */
final class Handshake
{
    /**
     * The globally fixed GUID concatenated with the key before hashing
     * (RFC 6455 §1.3). Not a secret; a corruption check.
     */
    public const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    /** The only WebSocket version this client speaks. */
    public const VERSION = '13';

    /** Hard cap on accepted header-block size — a runaway reply is cut off. */
    public const MAX_HEADER_BYTES = 16384;

    /**
     * @codeCoverageIgnore trivial entropy wrapper
     */
    public static function clientKey(): string
    {
        return base64_encode(random_bytes(16));
    }

    /**
     * The {@see clientKey()} a server must hash into the reply's accept value.
     */
    public static function acceptValue(string $key): string
    {
        return base64_encode(sha1($key . self::GUID, true));
    }

    /**
     * @param  list<string>           $subprotocols
     * @param  array<string, string>  $headers
     */
    public static function request(string $key, WsUrl $url, array $subprotocols = [], array $headers = []): string
    {
        $lines = [
            'GET ' . $url->resource() . ' HTTP/1.1',
            'Host: ' . $url->authority(),
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Key: ' . $key,
            'Sec-WebSocket-Version: ' . self::VERSION,
        ];

        if ($subprotocols !== []) {
            $lines[] = 'Sec-WebSocket-Protocol: ' . implode(', ', $subprotocols);
        }

        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return implode("\r\n", $lines) . "\r\n\r\n";
    }

    /**
     * Validate a complete reply header block against the expectations of a
     * client that sent the given key. Throws {@see HandshakeException} naming
     * every rejection cause; returns the negotiated {@see HandshakeOutcome}.
     *
     * @param  list<string>  $offered  client subprotocol offers, in preference order
     */
    public static function parseResponse(string $head, string $key, array $offered = []): HandshakeOutcome
    {
        if (strlen($head) > self::MAX_HEADER_BYTES) {
            throw new HandshakeException(
                'Handshake refused: header block of ' . strlen($head) . ' bytes exceeds the '
                . self::MAX_HEADER_BYTES . '-byte limit'
            );
        }

        $lines = preg_split('/\R+/', $head) ?: [];
        $status = array_shift($lines);

        if (!is_string($status) || preg_match('#^HTTP/1\.[01] (\d{3})#', $status, $match) !== 1) {
            throw new HandshakeException(
                'Handshake refused: malformed status line ' . self::quote(is_string($status) ? $status : '')
            );
        }

        $code = (int) $match[1];

        $headers = [];
        foreach ($lines as $line) {
            if (!is_string($line) || $line === '') {
                continue;
            }

            $split = strpos($line, ':');
            if ($split === false) {
                continue; // A stray line is not a header; the strict checks below decide.
            }

            $name = strtolower(trim(substr($line, 0, $split)));
            $value = trim(substr($line, $split + 1));
            $headers[$name] = $headers[$name] ?? $value; // First spelling wins, per HTTP.
        }

        if ($code !== 101) {
            throw new HandshakeException(
                'Handshake refused: server answered HTTP status ' . $code . ', expected 101 Switching Protocols'
            );
        }

        if (!self::hasToken($headers['upgrade'] ?? '', 'websocket')) {
            throw new HandshakeException('Handshake refused: missing or wrong "Upgrade: websocket" header');
        }

        if (!self::hasToken($headers['connection'] ?? '', 'upgrade')) {
            throw new HandshakeException('Handshake refused: missing or wrong "Connection: Upgrade" header');
        }

        $accept = $headers['sec-websocket-accept'] ?? '';
        $expected = self::acceptValue($key);
        if (!hash_equals($expected, $accept)) {
            throw new HandshakeException(
                'Handshake refused: Sec-WebSocket-Accept mismatch (server echoed ' . self::quote($accept)
                . ', expected ' . self::quote($expected) . ')'
            );
        }

        $chosen = $headers['sec-websocket-protocol'] ?? null;
        if ($chosen !== null && $chosen !== '') {
            if ($offered === [] || !in_array($chosen, $offered, true)) {
                throw new HandshakeException(
                    'Handshake refused: server selected subprotocol ' . self::quote($chosen)
                    . ' which this client never offered'
                );
            }
        } else {
            $chosen = null;
        }

        return new HandshakeOutcome($chosen, $headers);
    }

    /**
     * Case-insensitive membership test for a comma-separated token list
     * (RFC 7230 §7).
     */
    private static function hasToken(string $headerValue, string $token): bool
    {
        foreach (explode(',', $headerValue) as $candidate) {
            if (strcasecmp(trim($candidate), $token) === 0) {
                return true;
            }
        }

        return false;
    }

    private static function quote(string $value): string
    {
        return '"' . mb_substr($value, 0, 80) . '"';
    }
}
