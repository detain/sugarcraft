<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc;

/**
 * A parsed ws:// or wss:// endpoint — the client's address grammar.
 *
 * Everything is resolved at the boundary: scheme, host, port, path and query
 * land here as typed parts, and the rest of the library trusts them. Bad
 * input fails loudly at parse() rather than leaking a half-valid string into
 * a socket address. The fragment is dropped per RFC 6455 §3 (a WebSocket
 * client never transmits it), and userinfo is refused outright — put
 * credentials in TransportConfig headers instead of the URL, where a stray
 * "user:pass@" cannot silently misroute a TCP connect.
 */
final class WsUrl
{
    public const DEFAULT_PORT_PLAIN = 80;
    public const DEFAULT_PORT_TLS = 443;
    private const MAX_LENGTH = 65_535;

    private function __construct(
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
        public readonly string $path,
        public readonly ?string $query,
    ) {
    }

    /**
     * Parse an absolute ws/wss URL.
     *
     * @throws \InvalidArgumentException on any malformed or unsupported URL
     */
    public static function parse(string $url): self
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException(sprintf(
                'WebSocket URL must be between 1 and %d bytes, got %d',
                self::MAX_LENGTH,
                strlen($url),
            ));
        }

        $scheme = strtolower(strtok($url, '://') ?? '');
        if ($scheme !== 'ws' && $scheme !== 'wss') {
            throw new \InvalidArgumentException(sprintf(
                'WebSocket URL must use the ws:// or wss:// scheme, got %s:// (for https origins pass wss://)',
                $scheme === '' ? 'missing' : $scheme,
            ));
        }
        if (!str_starts_with(strtolower($url), $scheme . '://')) {
            throw new \InvalidArgumentException(sprintf('WebSocket URL %s is malformed', $url));
        }

        $rest = substr($url, strlen($scheme) + 3);

        // RFC 6455 §5.4: the client reference omits the fragment entirely.
        $fragmentAt = strpos($rest, '#');
        if ($fragmentAt !== false) {
            $rest = substr($rest, 0, $fragmentAt);
        }

        $query = null;
        $queryAt = strpos($rest, '?');
        if ($queryAt !== false) {
            $query = substr($rest, $queryAt + 1);
            $rest = substr($rest, 0, $queryAt);
        }

        $path = '/';
        $pathAt = strpos($rest, '/');
        if ($pathAt !== false) {
            $path = substr($rest, $pathAt);
            $rest = substr($rest, 0, $pathAt);
        }

        [$host, $port] = self::parseAuthority($rest, $url);

        if ($port === null) {
            $port = $scheme === 'wss' ? self::DEFAULT_PORT_TLS : self::DEFAULT_PORT_PLAIN;
        }

        return new self($scheme, $host, $port, $path, $query);
    }

    /**
     * @return array{string, ?int} host (lowercased, IPv6 brackets stripped) and optional port
     */
    private static function parseAuthority(string $authority, string $original): array
    {
        if ($authority === '') {
            throw new \InvalidArgumentException(sprintf('WebSocket URL %s has no host', $original));
        }
        if (str_contains($authority, '@')) {
            throw new \InvalidArgumentException(sprintf(
                'WebSocket URLs must not carry userinfo; set an Authorization header via TransportConfig::withHeaders() instead (%s)',
                $original,
            ));
        }

        $host = $authority;
        $port = null;

        if (str_starts_with($authority, '[')) {
            $closeAt = strpos($authority, ']');
            if ($closeAt === false) {
                throw new \InvalidArgumentException(sprintf('WebSocket URL %s has an unterminated IPv6 literal', $original));
            }
            $host = strtolower(substr($authority, 1, $closeAt - 1));
            if (!self::isIpv6($host)) {
                throw new \InvalidArgumentException(sprintf('WebSocket URL %s has an invalid IPv6 literal', $original));
            }
            $tail = substr($authority, $closeAt + 1);
            if ($tail !== '') {
                if (!str_starts_with($tail, ':')) {
                    throw new \InvalidArgumentException(sprintf('WebSocket URL %s has trailing garbage after the host', $original));
                }
                $port = self::parsePort(substr($tail, 1), $original);
            }

            return [$host, $port];
        }

        if (str_contains($authority, ':')) {
            [$host, $portText] = explode(':', $authority, 2);
            if (str_contains($portText, ':')) {
                throw new \InvalidArgumentException(sprintf(
                    'WebSocket URL %s needs brackets around an IPv6 host (ws://[::1]/)',
                    $original,
                ));
            }
            $port = self::parsePort($portText, $original);
        }

        $host = strtolower($host);
        if (preg_match('/^[a-z0-9._-]+$/', $host) !== 1) {
            throw new \InvalidArgumentException(sprintf('WebSocket URL %s has an invalid host', $original));
        }

        return [$host, $port];
    }

    private static function parsePort(string $text, string $original): int
    {
        if ($text === '' || preg_match('/^\d{1,5}$/', $text) !== 1) {
            throw new \InvalidArgumentException(sprintf('WebSocket URL %s has an invalid port', $original));
        }
        $port = (int) $text;
        if ($port < 1 || $port > 65_535) {
            throw new \InvalidArgumentException(sprintf('WebSocket URL %s has an out-of-range port', $original));
        }

        return $port;
    }

    private static function isIpv6(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    public function scheme(): string
    {
        return $this->scheme;
    }

    public function host(): string
    {
        return $this->host;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function query(): ?string
    {
        return $this->query;
    }

    /** Hostname in URL form: IPv6 literals wear their brackets again. */
    public function hostAuthority(): string
    {
        return str_contains($this->host, ':') ? '[' . $this->host . ']' : $this->host;
    }

    /** Host[:port] with the port only when it is not the scheme default. */
    public function authority(): string
    {
        $default = $this->scheme === 'wss' ? self::DEFAULT_PORT_TLS : self::DEFAULT_PORT_PLAIN;
        if ($this->port === $default) {
            return $this->hostAuthority();
        }

        return $this->hostAuthority() . ':' . $this->port;
    }

    /** Request target for the HTTP upgrade (RFC 6455 §5.4 origin-form). */
    public function resource(): string
    {
        if ($this->query === null || $this->query === '') {
            return $this->path;
        }

        return $this->path . '?' . $this->query;
    }

    /** Lowercased scheme://authority, the form the Host header and logs use. */
    public function origin(): string
    {
        return $this->scheme . '://' . $this->authority();
    }

    /** Normalized absolute URL for display and logging. */
    public function url(): string
    {
        return $this->origin() . $this->resource();
    }

    public function isSecure(): bool
    {
        return $this->scheme === 'wss';
    }

    public function equals(self $other): bool
    {
        return $this->url() === $other->url();
    }
}
