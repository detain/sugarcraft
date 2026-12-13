<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Transport;

/**
 * Immutable transport knobs: subprotocols, headers, timeouts, sizing, liveness.
 *
 * Value-object discipline per house law: every with*() returns a fresh
 * instance via mutate(); nothing is writable after birth. Request timeouts
 * are the RPC layer's business (ClientOptions) — the only timers here are
 * transport plumbing: the connect deadline and the ping/pong keepalive, both
 * clean under the timeout ban because they bound machine-to-machine ceremony, not user-paced
 * work.
 */
final class TransportConfig
{
    public const DEFAULT_MAX_MESSAGE_BYTES = 4 * 1024 * 1024;
    public const HARD_CAP_MESSAGE_BYTES = 64 * 1024 * 1024;
    public const DEFAULT_PONG_TIMEOUT_SECONDS = 10.0;
    /** Sentinel: null is a legal value on the nullable fields, so "leave unchanged" needs its own token. */
    private const KEEP = '@@keep@@';

    /** @param list<string> $subprotocols @param array<string, string> $headers */
    private function __construct(
        public readonly array $subprotocols,
        public readonly array $headers,
        public readonly ?float $connectTimeout,
        public readonly bool $tlsVerify,
        public readonly int $maxMessageBytes,
        public readonly ?float $pingInterval,
        public readonly float $pongTimeout,
    ) {
    }

    public static function new(): self
    {
        return new self(
            subprotocols: [],
            headers: [],
            connectTimeout: null,
            tlsVerify: true,
            maxMessageBytes: self::DEFAULT_MAX_MESSAGE_BYTES,
            pingInterval: null,
            pongTimeout: self::DEFAULT_PONG_TIMEOUT_SECONDS,
        );
    }

    /** @param list<string> $subprotocols offer order is preserved; duplicates refused */
    public function withSubprotocols(array $subprotocols): self
    {
        foreach ($subprotocols as $protocol) {
            if (!is_string($protocol) || $protocol === '') {
                throw new \InvalidArgumentException('subprotocol entries must be non-empty strings');
            }
            if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $protocol) !== 1) {
                throw new \InvalidArgumentException(sprintf('subprotocol %s is not a valid token', $protocol));
            }
        }
        if (count($subprotocols) !== count(array_unique($subprotocols))) {
            throw new \InvalidArgumentException('subprotocol offers must be unique');
        }

        return $this->mutate(subprotocols: $subprotocols);
    }

    /** @param array<string, string> $headers extra HTTP request headers (e.g. Authorization) */
    public function withHeaders(array $headers): self
    {
        foreach ($headers as $name => $value) {
            if (!is_string($name) || $name === '' || preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $name) !== 1) {
                throw new \InvalidArgumentException('header names must be valid HTTP tokens');
            }
            if (!is_string($value) || strpbrk($value, "\r\n") !== false) {
                throw new \InvalidArgumentException('header values must not contain CR or LF');
            }
        }

        return $this->mutate(headers: $headers);
    }

    /** Connect/handshake deadline in seconds; null applies the transport default. */
    public function withConnectTimeout(?float $seconds): self
    {
        if ($seconds !== null && $seconds <= 0.0) {
            throw new \InvalidArgumentException('connect timeout must be positive or null');
        }

        return $this->mutate(connectTimeout: $seconds);
    }

    public function withMaxMessageBytes(int $bytes): self
    {
        if ($bytes < 1 || $bytes > self::HARD_CAP_MESSAGE_BYTES) {
            throw new \InvalidArgumentException(sprintf(
                'max message size must be between 1 and %d bytes',
                self::HARD_CAP_MESSAGE_BYTES,
            ));
        }

        return $this->mutate(maxMessageBytes: $bytes);
    }

    /** Turn certificate verification off — for pinning/lab setups only; refuse to pretend it is safe. */
    public function withTlsVerify(bool $verify): self
    {
        return $this->mutate(tlsVerify: $verify);
    }

    /** Keepalive cadence in seconds; null disables pinging. */
    public function withPingInterval(?float $seconds): self
    {
        if ($seconds !== null && $seconds <= 0.0) {
            throw new \InvalidArgumentException('ping interval must be positive or null');
        }

        return $this->mutate(pingInterval: $seconds);
    }

    /** How long to wait for the pong before declaring the peer dead. */
    public function withPongTimeout(float $seconds): self
    {
        if ($seconds <= 0.0) {
            throw new \InvalidArgumentException('pong timeout must be positive');
        }

        return $this->mutate(pongTimeout: $seconds);
    }

    private function mutate(
        ?array $subprotocols = null,
        ?array $headers = null,
        mixed $connectTimeout = self::KEEP,
        ?bool $tlsVerify = null,
        ?int $maxMessageBytes = null,
        mixed $pingInterval = self::KEEP,
        ?float $pongTimeout = null,
    ): self {
        return new self(
            $subprotocols ?? $this->subprotocols,
            $headers ?? $this->headers,
            $connectTimeout === self::KEEP ? $this->connectTimeout : $connectTimeout,
            $tlsVerify ?? $this->tlsVerify,
            $maxMessageBytes ?? $this->maxMessageBytes,
            $pingInterval === self::KEEP ? $this->pingInterval : $pingInterval,
            $pongTimeout ?? $this->pongTimeout,
        );
    }

    public function subprotocols(): array
    {
        return $this->subprotocols;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function connectTimeout(): ?float
    {
        return $this->connectTimeout;
    }

    public function tlsVerify(): bool
    {
        return $this->tlsVerify;
    }

    public function maxMessageBytes(): int
    {
        return $this->maxMessageBytes;
    }

    public function pingInterval(): ?float
    {
        return $this->pingInterval;
    }

    public function pongTimeout(): float
    {
        return $this->pongTimeout;
    }
}
