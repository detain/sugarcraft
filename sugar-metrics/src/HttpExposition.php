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
 * BLOCKING precondition (dated 2026-12-21, sugar-metrics-012): a stream
 * fresh off stream_socket_accept() is blocking, and a Slowloris-class
 * reader parks a plain fwrite in the kernel — the two-strike guard only
 * observes writes that RETURN. Hand serve() a non-blocking or
 * externally-deadlined stream, or pass its optional $timeoutSeconds for
 * a stream_select-bounded write loop. Exposure posture: the scrape
 * answers with every metric name, label value and sample this process
 * holds, unauthenticated — front it on loopback or a trusted interface,
 * or behind an authenticating proxy.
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
     * Response headers for a GET of $body — or of a fresh render when no
     * body is handed in.
     *
     * Pairing law (dated 2026-12-21, sugar-metrics-033): a caller that
     * already holds the exposition bytes passes them and the
     * Content-Length is derived from THOSE bytes, so the scrape renders
     * exactly once. The no-arg shape renders again — correct standalone,
     * but an emit landing between the caller's content() and that second
     * render frames a length for bytes nobody handed anyone. response()
     * owns the single-render path internally and never drifts.
     *
     * @return array<string,string>
     */
    public function headers(?string $body = null): array
    {
        return [
            'Content-Type'   => self::CONTENT_TYPE,
            'Content-Length' => (string) strlen($body ?? $this->content()),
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
     *
     * @param float $timeoutSeconds Bounds the whole call — render included —
     *        and only when positive: 0.0 keeps today's unbounded shape
     *        exactly (no select, no mode flip; the two-strike guard stays
     *        the only watchdog). A positive budget runs the write loop
     *        stream_select-bounded: the stream is flipped non-blocking for
     *        the duration, because a blocking fwrite is the park this arm
     *        exists to refuse — it sits in the kernel past any deadline
     *        (sugar-metrics-012) — and a wall-time overrun refuses the
     *        same way the two-strike guard does, naming the partial bytes
     *        already on the wire. It does NOT bound the caller's accept()
     *        or any later use of the stream: the blocking default is
     *        restored before returning, refusal path included, so an app
     *        whose event loop owns a non-blocking stream should pass 0.0
     *        and deadline the request itself.
     */
    public function serve(mixed $client, string $method = 'GET', float $timeoutSeconds = 0.0): int
    {
        // PHP has no `resource` type in signatures (it parses as a class
        // name); the door is the same shape StatsdBackend uses.
        if (is_resource($client) === false) {
            throw new \InvalidArgumentException(Lang::t('exposition.socket_not_resource'));
        }
        if ($timeoutSeconds < 0.0) {
            throw new \InvalidArgumentException(Lang::t('exposition.negative_timeout'));
        }
        $bounded  = $timeoutSeconds > 0.0;
        // Monotonic budget from entry (Registry::time's clock, hrtime): a
        // render slower than the deadline refuses before a byte rides the
        // wire — that is total-or-refused's refused arm, not a stall.
        $deadline = $bounded ? hrtime(true) + (int) round($timeoutSeconds * 1_000_000_000) : 0;
        $payload  = $this->response($method);
        $offset   = 0;
        $total    = strlen($payload);
        $stalled  = 0;
        if ($bounded) {
            @stream_set_blocking($client, false);
        }
        try {
            while ($offset < $total) {
                if ($bounded) {
                    $remaining = $deadline - hrtime(true);
                    if ($remaining <= 0) {
                        throw $this->writeTimeout($timeoutSeconds, $offset, $total);
                    }
                    $read   = null;
                    $write  = [$client];
                    $except = null;
                    $ready  = @stream_select(
                        $read,
                        $write,
                        $except,
                        intdiv($remaining, 1_000_000_000),
                        intdiv($remaining % 1_000_000_000, 1000),
                    );
                    if ($ready === 0) {
                        throw $this->writeTimeout($timeoutSeconds, $offset, $total);
                    }
                    if ($ready === false) {
                        throw new \RuntimeException(Lang::t('exposition.write_failed'));
                    }
                }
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
        } finally {
            if ($bounded) {
                @stream_set_blocking($client, true);
            }
        }

        return $total;
    }

    /**
     * The bounded write loop's overrun: the same refusal the two-strike
     * guard raises, with the partial named — bytes already on the wire are
     * the caller's to reason about (sugar-metrics-012).
     */
    private function writeTimeout(float $timeoutSeconds, int $written, int $total): \RuntimeException
    {
        return new \RuntimeException(Lang::t('exposition.write_timeout', [
            'timeout' => (string) $timeoutSeconds,
            'written' => (string) $written,
            'total'   => (string) $total,
        ]));
    }
}
