<?php

declare(strict_types=1);

namespace ChannelBridge\Teams;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;

/**
 * Transport-level request-body ceiling for the Teams webhook (tooling-003).
 *
 * WHY A BRIDGE-LOCAL CLASS: the review seat named react/http's
 * `LimitBodySize`, and react/http v1.12.0 ships no such middleware — the
 * vendored set is StreamingRequest/LimitConcurrentRequests/
 * RequestBodyBuffer/RequestBodyParser (verified against
 * candy-code/vendor/react/http). The bounded pre-handler buffering the seat
 * meant is reachable with the real API: HttpServer's DEFAULT chain buffers
 * each body up to post_max_size (64 MiB on the CLI ini this daemon runs
 * under) before the handler sees a byte, so the webhook opts out of it with
 * StreamingRequestMiddleware, THIS gate answers a declared oversize with 413
 * before any body byte is buffered and before the JWT door runs, and
 * RequestBodyBufferMiddleware(MAX_BODY_BYTES) re-imposes the same ceiling on
 * chunked (unknown-length) bodies — a chunked flood past the ceiling gets
 * its body discarded and dies at the handler's bad-JSON 400, memory bounded
 * either way.
 *
 * The short-circuit carries `Connection: close`: the refused body bytes are
 * still sitting on the socket, and re-attaching the parser (the keep-alive
 * fate of a response written over an unconsumed body) would feed the
 * flooder's own body back in as the next request line.
 *
 * The decision core is a pure static so the vendor-free tools/tests harness
 * (the tools-guards job runs a bare phpunit PHAR with no composer autoload)
 * can table-test it; __invoke follows the react/http documented custom
 * middleware contract — return a Response without calling $next to
 * short-circuit the chain.
 */
final class LimitBodySize
{
    public function __construct(private readonly int $maxSize)
    {
        if ($maxSize <= 0) {
            throw new \InvalidArgumentException('body size limit must be positive');
        }
    }

    /**
     * @param callable(ServerRequestInterface): mixed $next
     *
     * @return ResponseInterface|mixed the 413, or whatever $next returns
     */
    public function __invoke(ServerRequestInterface $request, callable $next): mixed
    {
        if (self::oversized(self::declaredLength($request), $this->maxSize)) {
            return new Response(
                413,
                ['Content-Type' => 'application/json', 'Connection' => 'close'],
                '{"error":"too large"}',
            );
        }

        return $next($request);
    }

    /**
     * The framed body length, or null when the wire never declared one.
     * Content-Length is the framing both halves of the story share: the
     * streaming chain's HttpBodyStream carries the same header value, and a
     * unit drive can only ever hand the middleware a framed request.
     */
    public static function declaredLength(ServerRequestInterface $request): ?int
    {
        $header = $request->getHeaderLine('Content-Length');
        if ($header !== '') {
            return (int) $header;
        }

        return $request->getBody()->getSize();
    }

    /** Pure decision core: a declared length strictly past the ceiling. */
    public static function oversized(?int $declaredLength, int $maxSize): bool
    {
        return $declaredLength !== null && $declaredLength > $maxSize;
    }
}
