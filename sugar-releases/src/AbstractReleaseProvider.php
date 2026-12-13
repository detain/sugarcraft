<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\ResponseInterface;

/**
 * Shared walk/delivery machinery for the non-GitHub feeds of this lib
 * (BO-27). A concrete feed names its starting URL and its transport shape;
 * everything else — paging a `Link: rel="next"` train under a hop cap,
 * refusing on status, deleting half-written sinks, honouring a retry
 * budget, and phrasing refusals through the renderer seam — matches the
 * GitHub client's shipped laws, restated here once for the family.
 */
abstract class AbstractReleaseProvider implements ReleaseProviderInterface
{
    private ?ClientInterface $http;

    /** @var \Closure(string, array<string, string>): string */
    private \Closure $render;

    /** @var list<mixed> state the concrete class threads through with* copies */
    private readonly array $extra;

    /**
     * @param list<mixed> $extra subclass constructor tail, replayed verbatim by every with* hop
     */
    protected function __construct(
        private readonly ReleaseSource $source,
        ?ClientInterface $http,
        private readonly ?RetryPolicy $retries,
        private readonly int $pageLimit,
        ?\Closure $render,
        array $extra,
    ) {
        $this->http = $http;
        $this->render = $render ?? static fn (string $key, array $params): string => Lang::t($key, $params);
        $this->extra = $extra;
    }

    /** The URL the walk seeds when the caller supplies no first page. */
    abstract protected function feedStartUrl(): string;

    /**
     * Client-construction options for the lazily-built default transport.
     *
     * @return array<string, mixed>
     */
    abstract protected function transportOptions(): array;

    /**
     * Per-request headers, layered over whatever the transport was built
     * with. Feed authentication lives here so a fake-handler test can watch
     * the wire bytes instead of trusting client config.
     *
     * @return array<string, string>
     */
    protected function requestHeaders(): array
    {
        return [];
    }

    /**
     * The base holds its walk state private and PHP grants private-parent
     * property reads only to the declaring class, so a subclass dialect's own
     * with* hops rebuild through this view instead of touching the props.
     *
     * @return array{0: ReleaseSource, 1: ?ClientInterface, 2: ?RetryPolicy, 3: int, 4: \Closure(string, array<string, string>): string}
     */
    final protected function replayState(): array
    {
        return [$this->source, $this->http, $this->retries, $this->pageLimit, $this->render];
    }

    /**
     * Build the entry list shared by every dialect: decode, unwrap, drop
     * non-rows, and normalize each toward the GitHub spelling the selector
     * reads.
     *
     * @return list<array<array-key, mixed>>
     */
    protected function normalizeEntries(mixed $decoded): array
    {
        $entries = [];
        foreach ($this->unwrapFeed($decoded) as $entry) {
            if (\is_array($entry)) {
                $entries[] = $this->normalizeEntry($entry);
            }
        }

        return $entries;
    }

    /**
     * A decoded feed body as a list of entry rows. The default reads a JSON
     * array directly (GitLab answers a bare list); feeds that wrap their
     * entries unwrap them here.
     *
     * @return list<array<array-key, mixed>>
     */
    protected function unwrapFeed(mixed $decoded): array
    {
        return \is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * Reshape one entry toward the GitHub spelling the selector reads. A
     * nested `assets.links[]` collection (the GitLab vocabulary) becomes the
     * `{name, browser_download_url}` pair list the pairing rule matches;
     * rows named in {@see static::UNPUBLISHED_LINK_NAMES} are auto-archives and
     * metadata, not published artifacts, and drop out.
     *
     * @param array<array-key, mixed> $entry
     *
     * @return array<array-key, mixed>
     */
    protected function normalizeEntry(array $entry): array
    {
        $links = $entry['assets']['links'] ?? null;
        if (\is_array($links)) {
            $entry['assets'] = ReleaseListNormalizer::assetsFromLinks($links, static::UNPUBLISHED_LINK_NAMES) ?? [];
        }

        return $entry;
    }

    /**
     * Page the feed up to the hop cap and hand back every entry, unjudged
     * (the {@see ReleaseSelector} judges). `$firstPage` seeds the walk when
     * given; hops only continue while the `Link:` header names the same
     * authority the walk started on, and a status of 400-or-up ends the walk
     * with a refusal naming it.
     *
     * @return array{0: ?string, 1: list<array<string, mixed>>}
     */
    public function listReleases(?string $firstPage = null): array
    {
        $pageUrl = $firstPage ?? $this->feedStartUrl();
        $authority = ReleaseProvider::authorityOf($pageUrl);
        $entries = [];
        for ($page = 1; $page <= $this->pageLimit; $page++) {
            $refusal = $this->get($pageUrl, 'selfupdate.fetch_failed', '', null, $response);
            if ($refusal !== null) {
                return [$refusal, []];
            }
            if ($response->getStatusCode() >= 400) {
                return [$this->phrase('selfupdate.fetch_failed', '', 'HTTP ' . $response->getStatusCode()), []];
            }
            foreach ($this->normalizeEntries(\json_decode((string) $response->getBody()->getContents(), true)) as $entry) {
                $entries[] = $entry;
            }
            if ($page >= $this->pageLimit) {
                break;
            }
            $next = ReleaseProvider::nextPageUrl($response->getHeaderLine('Link'));
            if ($next === null || $authority === '' || ReleaseProvider::authorityOf($next) !== $authority) {
                break;
            }
            $pageUrl = $next;
        }

        return [null, $entries];
    }

    /**
     * Fetch one artifact: either its bytes in the return slot, or, when
     * `$sink` names a path, streamed straight to disk. Failures (transport
     * death or 400-or-up status) answer refusal wording and remove any
     * half-filled sink before returning.
     *
     * @return array{0: ?string, 1: string}
     */
    public function fetchAsset(string $url, string $asset, ?string $sink = null): array
    {
        $refusal = $this->get($url, 'selfupdate.download_failed', $asset, $sink, $response);
        if ($refusal !== null) {
            if ($sink !== null) {
                $this->discard($sink);
            }

            return [$refusal, ''];
        }
        $status = $response->getStatusCode();
        if ($status >= 400) {
            if ($sink !== null) {
                $this->discard($sink);
            }

            return [$this->phrase('selfupdate.download_failed', $asset, 'HTTP ' . $status), ''];
        }

        return [null, $sink === null ? (string) $response->getBody()->getContents() : ''];
    }

    /** Pin the transport (a test mounts a fake feed as a Guzzle handler); null restores the lazy default client. */
    public function withHttp(?ClientInterface $http): static
    {
        $copy = clone $this;
        $copy->http = $http;

        return $copy;
    }

    public function withRetryPolicy(?RetryPolicy $retries): static
    {
        $state = $this->replayState();

        return new static($state[0], $state[1], $retries, $state[3], $state[4], ...$this->extra);
    }

    /** Hop cap for {@see listReleases()}; must be at least 1 (fail fast, not silently permissive). */
    public function withPageLimit(int $limit): static
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('page limit must be at least 1, got: ' . $limit);
        }

        $state = $this->replayState();

        return new static($state[0], $state[1], $state[2], $limit, $state[4], ...$this->extra);
    }

    /**
     * Route refusal wording (`fn (string $key, array $params): string`
     * receiving `selfupdate.fetch_failed` / `selfupdate.download_failed`).
     */
    public function withRenderer(?\Closure $render): static
    {
        $state = $this->replayState();

        return new static($state[0], $state[1], $state[2], $state[3], $render ?? $state[4], ...$this->extra);
    }

    /**
     * Protected views over the shared walk state so a subclass dialect's own
     * with* hops rebuild the full constructor call without leaking it wider
     * than the class family.
     */
    protected function source(): ReleaseSource
    {
        return $this->source;
    }

    protected function retryBudget(): ?RetryPolicy
    {
        return $this->retries;
    }

    protected function hopCap(): int
    {
        return $this->pageLimit;
    }

    /**
     * The base ceilings every feed transport shares: blocking-operation
     * bounds, never a clock on the whole request (E646). The Accept spelling
     * is the only per-feed difference; headers the dialect adds ride
     * {@see requestHeaders()} so they reach the wire on every request.
     *
     * @return array<string, mixed>
     */
    protected static function baseTransportOptions(ReleaseSource $source, string $accept): array
    {
        $options = [
            'connect_timeout' => ReleaseProvider::CONNECT_TIMEOUT_SECONDS,
            'read_timeout' => ReleaseProvider::READ_TIMEOUT_SECONDS,
            // Statuses are judged by hand in this lib; Guzzle exception magic
            // would phrase failures in someone else's words.
            'http_errors' => false,
            // Trust-boundary bytes answer through TLS here exactly as the
            // GitHub client demands: verification spelled out, never implied.
            'verify' => true,
            'headers' => [
                'Accept' => $accept,
                'User-Agent' => $source->userAgent,
            ],
        ];
        if (\defined('CURLOPT_LOW_SPEED_LIMIT') && \defined('CURLOPT_LOW_SPEED_TIME')) {
            $options['curl'] = [
                \CURLOPT_LOW_SPEED_LIMIT => ReleaseProvider::LOW_SPEED_LIMIT_BYTES_PER_SECOND,
                \CURLOPT_LOW_SPEED_TIME => ReleaseProvider::LOW_SPEED_STALL_SECONDS,
            ];
        } else {
            // Without curl the handler ignores the connect ceiling option, so
            // the bound rides the whole-request stand-in instead.
            $options['timeout'] = ReleaseProvider::CONNECT_TIMEOUT_SECONDS;
        }

        return $options;
    }

    private function client(): ClientInterface
    {
        if ($this->http === null) {
            $this->http = new Client($this->transportOptions());
        }

        return $this->http;
    }

    /**
     * One GET within the retry budget: transfer deaths and 429/5xx statuses
     * re-issue while the policy has attempts (the sleeper seam means tests
     * never wait); everything else answers its response for the caller's
     * status judgment, or the refusal text once attempts run out. Feed
     * headers ride every request, so a fake-handler test watches the wire
     * bytes rather than trusting client construction alone.
     */
    private function get(string $url, string $failureKey, string $asset, ?string $sink, ?ResponseInterface &$response): ?string
    {
        $limit = $this->retries === null ? 1 : \max(1, $this->retries->attempts);
        $reason = '';
        $options = ['headers' => $this->requestHeaders()];
        for ($attempt = 1; $attempt <= $limit; $attempt++) {
            if ($attempt > 1 && $this->retries !== null) {
                $this->retries->sleepAfter($attempt - 1);
            }
            try {
                if ($sink !== null) {
                    $options['sink'] = $sink;
                }
                $candidate = $this->client()->request('GET', $url, $options);
            } catch (TransferException $e) {
                $reason = $e->getMessage();
                if ($this->retries === null || $attempt >= $limit) {
                    return $this->phrase($failureKey, $asset, $reason);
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

        return $this->phrase($failureKey, $asset, $reason);
    }

    /** @param array<string, string> $params */
    private function phrase(string $key, string $asset, string $reason): string
    {
        $params = $key === 'selfupdate.fetch_failed'
            ? ['reason' => $reason]
            : ['asset' => $asset, 'reason' => $reason];
        // Feed the same {app} slot the GitHub client's wording uses; a host
        // renderer filling it itself is never overwritten (+= keeps its value).
        $params += ['app' => $this->source->app];

        return ($this->render)($key, $params);
    }

    /** Remove a sink the transport half-filled before it failed (the caller's error path never has to remember it). */
    private function discard(string $path): void
    {
        if (\is_file($path)) {
            @\unlink($path);
        }
    }
}
