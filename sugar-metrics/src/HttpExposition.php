<?php

declare(strict_types=1);

namespace SugarCraft\Metrics;

use SugarCraft\Metrics\Backend\PrometheusFileBackend;

/**
 * HTTP exposition surface for PrometheusFileBackend (P3-6).
 *
 * Pull-based Prometheus has two homes for the same bytes: the textfile a
 * node collector reads, and the HTTP response a scraper gets. This class
 * owns ONLY the response wire shape — status line, canonical headers,
 * body framing — over the backend's pure exposition() surface, so the
 * file path and the scrape path can never drift: they are literally the
 * same builder.
 *
 * The library arms no listener and no timer (house law: the app owns the
 * event loop). serve() takes a connected client stream handed in by the
 * caller, mirroring how StatsdBackend accepts an existingSocket; the
 * write is total-or-refused (sugar-metrics-041/070 posture), and HEAD
 * carries the GET Content-Length without a body per RFC 9110.
 *
 * Content-Type is the Prometheus text exposition format 0.0.4 declaration
 * every conforming scraper accepts.
 */
final class HttpExposition
{
    /** The media type the text exposition format 0.0.4 requires on the wire. */
    public const CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

    /** @var list<string> Methods a Prometheus scrape may use against this surface. */
    public const ALLOWED_METHODS = ['GET', 'HEAD'];

    public function __construct(private readonly PrometheusFileBackend $backend)
    {
    }

    public static function new(PrometheusFileBackend $backend): self
    {
        return new self($backend);
    }

    /**
     * The current exposition bytes, rendered fresh from backend state. A
     * scrape is live: two calls across a mutation differ, and idle calls
     * ride the backend's incremental render cache without re-encoding.
     */
    public function content(): string
    {
        return $this->backend->exposition();
    }

    /**
     * Response headers for a GET of the current content.
     *
     * @return array<string,string>
     */
    public function headers(): array
    {
        return [
            'Content-Type'   => self::CONTENT_TYPE,
            'Content-Length' => (string) strlen($this->content()),
            'Connection'     => 'close',
        ];
    }

    /**
     * The complete HTTP/1.1 response bytes for $method. Anything other than
     * GET/HEAD is refused with a 405 carrying the Allow list; the backend
     * is never even rendered for a refused method.
     */
    public function response(string $method = 'GET'): string
    {
        $upper = strtoupper($method);
        if (!in_array($upper, self::ALLOWED_METHODS, true)) {
            return "HTTP/1.1 405 Method Not Allowed\r\n"
                . "Allow: GET, HEAD\r\n"
                . "Content-Length: 0\r\n"
                . "Connection: close\r\n"
                . "\r\n";
        }

        $body = $this->content();
        $head = "HTTP/1.1 200 OK\r\n"
            . 'Content-Type: ' . self::CONTENT_TYPE . "\r\n"
            . 'Content-Length: ' . (string) strlen($body) . "\r\n"
            . "Connection: close\r\n"
            . "\r\n";

        // RFC 9110: HEAD carries the GET's Content-Length without a body.
        return $upper === 'GET' ? $head . $body : $head;
    }

    /**
     * Write one response to a caller-owned connected stream and return the
     * byte count sent. Total-or-refused: a stream that accepts zero new
     * bytes twice in a row raises naming the failure instead of half-
     * publishing a scrape (a truncated exposition poisons the whole file
     * for a strict parser).
     */
    public function serve(mixed $client, string $method = 'GET'): int
    {
        // PHP has no `resource` type in signatures (it parses as a class
        // name); the door is the same shape StatsdBackend uses.
        if (is_resource($client) === false) {
            throw new \InvalidArgumentException(Lang::t('exposition.socket_not_resource'));
        }
        $payload = $this->response($method);
        $offset  = 0;
        $total   = strlen($payload);
        $stalled = 0;
        while ($offset < $total) {
            try {
                $written = @fwrite($client, substr($payload, $offset));
            } catch (\TypeError) {
                $written = false;
            }
            if ($written === false || $written === 0) {
                if (++$stalled >= 2) {
                    throw new \RuntimeException(Lang::t('exposition.write_failed'));
                }
                continue;
            }
            $offset += $written;
            $stalled = 0;
        }

        return $total;
    }
}
