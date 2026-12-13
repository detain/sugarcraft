<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\ResponseInterface;

/**
 * GitHub Releases API client: asset and version discovery, in one class.
 *
 * The engine legs this serves are the two halves of every self-update:
 * discovery ({@see listReleases()}, the paginated release list the
 * {@see ReleaseSelector} then judges) and delivery ({@see fetchAsset()}, one
 * artifact GET — a sidecar body or a phar streamed straight to a sink file,
 * never through RAM). Both halves answer refusal TEXT rather than throwing,
 * worded through the render seam, so callers fail loud in the app's own
 * catalogue while the transport stays reportable as data.
 *
 * The laws this class exists to hold together:
 *
 *  - PAGINATE, THEN DECIDE: GitHub pages the release list and the release a
 *    user asked for can ride any page, so the walk follows
 *    `Link: rel="next"` hops up to the page cap (hostile loops cannot make it
 *    fetch forever). A page whose body is not a JSON array contributes
 *    nothing.
 *  - SAME-AUTHORITY HOPS: the next URL is a server-supplied header, and a
 *    response that names another host is not a page, it is a redirect to
 *    somewhere else — the walk ends at any hop whose scheme/authority does
 *    not match the first page it was asked for. This is the containment law
 *    {@see UpdateCheck} already holds for its async route; the synchronous
 *    walk now holds it too. An empty authority names no origin, so a page
 *    whose own URL parse_url cannot decompose never seeds a hop: the walk
 *    ends after that page.
 *  - STATUS IS JUDGMENT: `http_errors` is off everywhere in this lib, so a
 *    404 arrives as a plain response. Every leg answers 400-and-up with a
 *    refusal naming the status, and a sink the transport half-filled is
 *    deleted before the refusal comes back (DST-3-P4 — the caller's error
 *    path never has to remember it).
 *  - TRANSIENT FAILURES RETIRE, QUOTA NOT SPENT: with a {@see RetryPolicy}
 *    attached, 429/5xx answers and transfer exceptions re-issue on the
 *    policy's typed backoff curve; without one (the default) every leg is a
 *    single call, byte-for-byte the shape the engine suite pins. The sleeper
 *    seam means no test ever actually sleeps.
 *  - E646 CEILINGS, NOT CLOCKS: the default client bounds connect (5s), each
 *    read (60s) and — only when curl is loaded — the stall floor (fewer than
 *    1024 B/s for 60s). A large phar on a slow link is legitimate work and
 *    gets no total-request timeout. On a curl-less runtime StreamHandler
 *    ignores `connect_timeout` outright, so the connect ceiling rides the
 *    `timeout` option there (S-X09) and the leg is inert when curl exists.
 *
 * Report wording defaults to {@see Lang}; hosts route it through their own
 * catalogue with {@see withRenderer()} (parameters: `reason` for list-leg
 * failures, `asset` + `reason` for artifact failures).
 */
final class ReleaseProvider implements ReleaseProviderInterface
{
    /** DST-3-P3: the curl stall killer — fewer than this many bytes per second… */
    public const LOW_SPEED_LIMIT_BYTES_PER_SECOND = 1024;

    /** …for this many seconds aborts the transfer (E646: bounds SLOTHOOD, not length). */
    public const LOW_SPEED_STALL_SECONDS = 60;

    /** E646: ceiling on establishing the connection. */
    public const CONNECT_TIMEOUT_SECONDS = 5.0;

    /** E646: ceiling on any single read operation (the StreamHandler bound). */
    public const READ_TIMEOUT_SECONDS = 60.0;

    /** DST-3-P5: cap on `Link: rel="next"` hops so a hostile loop cannot fetch forever. */
    public const DEFAULT_PAGE_LIMIT = 5;

    private ?ClientInterface $http;

    /** @var \Closure(string, array<string, string>): string */
    private \Closure $render;

    private function __construct(
        private readonly ReleaseSource $source,
        ?ClientInterface $http,
        private readonly ?RetryPolicy $retries,
        private readonly int $pageLimit,
        ?\Closure $render,
    ) {
        $this->http = $http;
        $this->render = $render ?? static fn (string $key, array $params): string => Lang::t($key, $params);
    }

    public static function new(ReleaseSource $source): self
    {
        return new self($source, null, null, self::DEFAULT_PAGE_LIMIT, null);
    }

    /** Pin the transport (a test mounts a fake release server as a Guzzle handler); null builds the default client lazily. */
    public function withHttp(?ClientInterface $http): self
    {
        $c = clone $this;
        $c->http = $http;

        return $c;
    }

    public function withRetryPolicy(?RetryPolicy $retries): self
    {
        return new self($this->source, $this->http, $retries, $this->pageLimit, $this->render);
    }

    /** Hop cap for {@see listReleases()}; must be at least 1 (fail fast, not silently permissive). */
    public function withPageLimit(int $limit): self
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('page limit must be at least 1, got: ' . $limit);
        }

        return new self($this->source, $this->http, $this->retries, $limit, $this->render);
    }

    /**
     * Route refusal wording (`fn (string $key, array $params): string`
     * receiving `selfupdate.fetch_failed` / `selfupdate.download_failed`).
     */
    public function withRenderer(?\Closure $render): self
    {
        return new self($this->source, $this->http, $this->retries, $this->pageLimit, $render);
    }

    /**
     * Walk the release list and hand back every entry, unjudged — the
     * {@see ReleaseSelector} decides. `$firstPage` overrides the starting URL
     * (the engine's seam); null asks {@see ReleaseSource::releasesUrl()}.
     *
     * @return array{0: ?string, 1: list<array<string, mixed>>} [refusal text (null on success), entries]
     */
    public function listReleases(?string $firstPage = null): array
    {
        $pageUrl = $firstPage ?? $this->source->releasesUrl();
        $authority = self::authorityOf($pageUrl);
        $releases = [];
        for ($page = 1; $page <= $this->pageLimit; $page++) {
            $refusal = $this->get($pageUrl, 'selfupdate.fetch_failed', '', null, $response);
            if ($refusal !== null) {
                return [$refusal, []];
            }
            // DST-3-P4 (the engine's own list-loop law, inherited): a page
            // that fails to answer is a refusal naming the status, NOT an
            // empty contribution — a half-readable train must never order
            // as if the missing page held nothing.
            if ($response->getStatusCode() >= 400) {
                return [$this->render('selfupdate.fetch_failed', '', 'HTTP ' . $response->getStatusCode()), []];
            }
            $decoded = \json_decode((string) $response->getBody()->getContents(), true);
            if (\is_array($decoded)) {
                $releases = \array_merge($releases, $decoded);
            }
            if ($page >= $this->pageLimit) {
                break;
            }
            // The law is on every hop (MINOR-1, P3-8 review): an authority of
            // '' names NO origin, so an unparseable seed never matches — and
            // never chains — an unparseable hop.
            $next = self::nextPageUrl($response->getHeaderLine('Link'));
            if ($next === null || $authority === '' || self::authorityOf($next) !== $authority) {
                break;
            }
            $pageUrl = $next;
        }

        return [null, $releases];
    }

    /**
     * One artifact GET, judged the same way everywhere (DST-3-P4): with a
     * `$sink` the bytes stream there and the body answers ''; without one the
     * body comes back as text. A transport failure, a status of 400 or more
     * (after the retry budget, when one is attached), or a half-written sink
     * that this call is abandoning — every refusal shape deletes the sink it
     * may have touched before handing the refusal back.
     *
     * @return array{0: ?string, 1: string} [refusal text (null on success), body (empty when a sink was used)]
     */
    public function fetchAsset(string $url, string $asset, ?string $sink = null): array
    {
        $refusal = $this->get($url, 'selfupdate.download_failed', $asset, $sink, $response);
        if ($refusal !== null) {
            if ($sink !== null) {
                self::forget($sink);
            }

            return [$refusal, ''];
        }
        $status = $response->getStatusCode();
        if ($status >= 400) {
            if ($sink !== null) {
                self::forget($sink);
            }

            return [$this->render('selfupdate.download_failed', $asset, 'HTTP ' . $status), ''];
        }

        return [null, $sink === null ? (string) $response->getBody()->getContents() : ''];
    }

    /**
     * The request shape every default client in this lib builds (connect and
     * read ceilings, http_errors off, TLS peer verification explicitly on,
     * the GitHub Accept header and the source's User-Agent, the curl
     * low-speed pair when curl exists, and the curl-less `timeout` stand-in
     * when it does not).
     *
     * @return array<string, mixed>
     */
    public static function clientOptions(ReleaseSource $source): array
    {
        $options = [
            // E646: ceilings on the two blocking operations, not a clock on
            // the whole request — read_timeout is the StreamHandler ceiling;
            // on curl the low-speed pair below is what catches the stalled
            // bulk transfer.
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
            'read_timeout' => self::READ_TIMEOUT_SECONDS,
            // The suite's clients assert their own answers (status >= 400 is
            // checked by hand) instead of running on Guzzle's exception
            // magic, so the failure text is ours in both paths.
            'http_errors' => false,
            // G5-F1: spelled out, never implied. Guzzle's default already
            // verifies, but every download here answers for trust-boundary
            // bytes (a phar swap), so the setting that must never silently
            // turn off is written down at the construction point where the
            // audit can see it — and pinned by the options test.
            'verify' => true,
            'headers' => [
                'Accept' => 'application/vnd.github+json',
                // The GitHub API rejects a request with no user agent.
                'User-Agent' => $source->userAgent,
            ],
        ];
        // DST-3-P3: the constants exist only when ext-curl is loaded, and
        // only the curl handler reads them. A curl-less runtime keeps the
        // StreamHandler shape (read_timeout in force) instead of fataling on
        // a constant lookup. Raw CURLOPT_* values travel in the 'curl'
        // option (the handler ignores top-level ints), and this pair sits on
        // Guzzle's supported allow-list — the named-option machinery has no
        // low-speed equivalents to route through.
        if (\defined('CURLOPT_LOW_SPEED_LIMIT') && \defined('CURLOPT_LOW_SPEED_TIME')) {
            $options['curl'] = [
                \CURLOPT_LOW_SPEED_LIMIT => self::LOW_SPEED_LIMIT_BYTES_PER_SECOND,
                \CURLOPT_LOW_SPEED_TIME => self::LOW_SPEED_STALL_SECONDS,
            ];
            // On curl the connect ceiling above is honored directly. Without
            // the extension, StreamHandler ignores connect_timeout outright
            // (S-X09), so the connect bound rides 'timeout' — the open
            // deadline survives and the per-read ceiling above still bounds
            // reads; no total clock is imposed on the transfer.
        } else {
            $options['timeout'] = self::CONNECT_TIMEOUT_SECONDS;
        }

        return $options;
    }

    /**
     * The `next` hop of an RFC 8288 Link header, or null to end the walk.
     * GitHub pages the release list as `Link: <url>; rel="next", <url>;
     * rel="last"`; only the next relation is followed, and a header without
     * one (or a malformed one) is simply the end of the list.
     */
    public static function nextPageUrl(string $linkHeader): ?string
    {
        if ($linkHeader === '') {
            return null;
        }
        foreach (\explode(',', $linkHeader) as $part) {
            // '<target>; rel="next"' — params follow the first ';'. A
            // quoted rel needs the closing quote OR a word end to be
            // exactly 'next' (rel="next-page" is not a next hop).
            if (
                \preg_match('/<([^>]+)>;?\s*(.*)/', \trim($part), $m) === 1
                && \preg_match('/\brel\s*=\s*"?next(?![\w-])/', $m[2]) === 1
            ) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * scheme + host + default-port-resolved, as one comparable string; '' for
     * URLs parse_url cannot decompose ('' names NO origin — the walk treats
     * it as walk-ending rather than as a match for any other '').
     */
    public static function authorityOf(string $url): string
    {
        $parts = \parse_url($url);
        if (!\is_array($parts) || !isset($parts['host'])) {
            return '';
        }
        $scheme = $parts['scheme'] ?? '';
        $port = $parts['port'] ?? match (\strtolower($scheme)) {
            'https' => 443,
            'http' => 80,
            default => 0,
        };

        return \strtolower($scheme) . '://' . \strtolower($parts['host']) . ':' . $port;
    }

    private function client(): ClientInterface
    {
        if ($this->http === null) {
            // Lazily-built default: only this provider ever sees it, and the
            // moment a caller pins a transport with withHttp() this branch
            // stops firing.
            $this->http = new Client(self::clientOptions($this->source));
        }

        return $this->http;
    }

    /**
     * Issue one GET under the retry budget. Answers the response on
     * success-or-budget-depleted-status, or the refusal text when the
     * transport itself died (transient shapes keep re-issuing while the
     * policy has attempts left; a non-retryable status returns its response
     * for the caller's own judgment, keeping "404 means the sidecar is a lie"
     * wording where the leg's meaning lives).
     */
    private function get(string $url, string $failureKey, string $asset, ?string $sink, ?ResponseInterface &$response): ?string
    {
        $limit = $this->retries === null ? 1 : \max(1, $this->retries->attempts);
        $reason = '';
        for ($attempt = 1; $attempt <= $limit; $attempt++) {
            if ($attempt > 1 && $this->retries !== null) {
                $this->retries->sleepAfter($attempt - 1);
            }
            try {
                $candidate = $this->client()->request('GET', $url, $sink === null ? [] : ['sink' => $sink]);
            } catch (TransferException $e) {
                $reason = $e->getMessage();
                if ($this->retries === null || $attempt >= $limit) {
                    return $this->render($failureKey, $asset, $reason);
                }
                continue;
            }
            $status = $candidate->getStatusCode();
            if (
                $status >= 400
                && $this->retries !== null
                && RetryPolicy::retryableStatus($status)
                && $attempt < $limit
            ) {
                $reason = 'HTTP ' . $status;
                continue;
            }
            $response = $candidate;

            return null;
        }

        return $this->render($failureKey, $asset, $reason);
    }

    /** @param array<string, string> $params */
    private function render(string $key, string $asset, string $reason): string
    {
        $params = $key === 'selfupdate.fetch_failed'
            ? ['reason' => $reason]
            : ['asset' => $asset, 'reason' => $reason];
        // The default Lang renderer's wording carries {app}; the source names
        // it. An engine-supplied renderer fills the same value itself — +=
        // means it can never be overwritten by a caller-supplied param.
        $params += ['app' => $this->source->app];

        return ($this->render)($key, $params);
    }

    private static function forget(string $path): void
    {
        if (\is_file($path)) {
            @\unlink($path);
        }
    }
}
