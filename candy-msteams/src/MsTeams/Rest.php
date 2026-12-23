<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\MsTeams;

use CandyCode\Bundles\MsTeams\Support\Endpoint;
use CandyCode\Bundles\MsTeams\Support\Log;
use CandyCode\Bundles\MsTeams\Support\RetryPolicy;
use CandyCode\Bundles\MsTeams\Support\TextSafety;
use Psr\Http\Message\ResponseInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Http\Browser;
use React\Promise\Promise;
use React\Promise\PromiseInterface;

/**
 * Bot Framework REST over the activity's serviceUrl (docs/SPEC.md §8.6): every outbound
 * is an activity post to {serviceUrl}/v3/conversations/{conversationId}/
 * activities, authenticated with the broker-minted bot token. The reply
 * window expires — ConversationRouter never calls back into this class
 * expecting old activity ids to still answer; the SessionMap
 * last_conversation row is the durable re-key (docs/SPEC.md §9.1).
 *
 * serviceUrl is ACTIVITY data, so it passes two floors before any dial:
 * https-only unless it is a loopback host AND the operator opted into
 * channels.msteams.transport.insecureLoopbackProxy (the test-fake and
 * local-proxy case), and — for https — a Bot Framework service host. The
 * bearer rides only to those hosts: a refusal never sends a byte, so no
 * token leaves for a stranger's host.
 *
 * Rate limits: a 429 is retried at most twice, honouring Retry-After (capped
 * at 30 s) — a Teams flood guard is a pause, not a verdict. After the last
 * retry the failure surfaces once, logged with the body redacted.
 */
final class Rest
{
    /** Bot Framework service hosts (suffix match): the only https hosts that receive the bearer for activities. */
    private const SERVICE_DOMAINS = ['botframework.com', 'smba.trafficmanager.net', 'msg.teams.microsoft.com'];

    /** Bot Framework media hosts: attachment bytes are fetched with the bearer from these only. */
    private const MEDIA_DOMAINS = ['botframework.com', 'smba.trafficmanager.net'];

    public const MAX_POST_RETRIES = 2;

    /** msteams-16: the drain quantum for a budgeted fetchBinary — one chunk is the most a lying header may overshoot. */
    public const MEDIA_CHUNK_BYTES = 8192;

    /**
     * candy-msteams-021: the floor budget when a caller passes NO cap — an
     * absent budget never means an unbounded read. Mirrors the account
     * layer's documented media.maxMb=100 default; explicit caller budgets
     * still bind as before.
     */
    public const MEDIA_MAX_BYTES = 104_857_600;

    public const RETRY_AFTER_CAP_SECONDS = 30.0;

    private const ERROR_BODY_LOG_BYTES = 200;

    private Browser $http;

    private LoopInterface $loop;

    private TextSafety $safety;

    /** Wire arms still awaiting their final settle — POSTs, PUTs, media GETs (drain + dispose law, candy-msteams-003). */
    private int $inFlight = 0;

    private int $flightSeq = 0;

    /** @var array<int, PromiseInterface<mixed>> */
    private array $flights = [];

    /** @var array<int, TimerInterface> live retry timers only — handles self-remove when they fire (candy-msteams-004). */
    private array $retryTimers = [];

    private int $timerSeq = 0;

    /**
     * One-shot bound on the deferred re-arm in drain(): the first time the
     * loop reports itself running, drain defers to a future tick; a second
     * consecutive running hit terminal-cancels instead of re-arming again,
     * so a perpetually-busy loop can never livelock the tick queue
     * (candy-msteams-007).
     */
    private bool $drainDeferred = false;

    /** Set once a drain has cancelled the in-flight legs: nothing may arm a retry after that. */
    private bool $disposing = false;

    /**
     * A JSON read from Microsoft Graph, with the Graph token. Only a Graph URL is
     * ever dialled from here, and a read is never retried: a thread snapshot that
     * arrives late is worth less than the answer going out without it.
     *
     * @return PromiseInterface<array<mixed>>
     */
    public function graphGet(string $url): PromiseInterface
    {
        if ($this->graphTokens === null) {
            return \React\Promise\reject(new RestException('graph reads are not configured', 0, $url));
        }
        if (!\str_starts_with($url, 'https://graph.microsoft.com/')) {
            return \React\Promise\reject(new RestException('refusing a non-Graph read', 0, $url));
        }

        return $this->graphTokens->token()->then(function (string $token) use ($url): PromiseInterface {
            return $this->http->request('GET', $url, [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ])->then(
                function (ResponseInterface $response) use ($url): array {
                    $status = $response->getStatusCode();
                    $raw = (string) $response->getBody();
                    if ($status >= 400) {
                        throw new RestException("msteams graph {$status} on read", $status, $url);
                    }
                    $decoded = \json_decode($raw, true);

                    return \is_array($decoded) ? $decoded : [];
                },
                function (\Throwable $e) use ($url): never {
                    throw new RestException('msteams graph read failed: ' . $e->getMessage(), 0, $url, $e);
                },
            );
        });
    }

    public function __construct(
        private readonly TokenBroker $tokens,
        private readonly Log $log,
        private readonly bool $insecureLoopbackProxy = false,
        ?LoopInterface $loop = null,
        ?TextSafety $safety = null,
        ?Browser $http = null,
        /** Reads from Microsoft Graph (thread context) mint their own token; null means none are configured. */
        private readonly ?TokenBroker $graphTokens = null,
    ) {
        $this->loop = $loop ?? Loop::get();
        $this->safety = $safety ?? new TextSafety();
        $this->http = $http ?? (new Browser())
            ->withBase(null)
            ->withTimeout(20.0)
            ->withFollowRedirects(false)
            // react/http defaults to REJECTING 4xx/5xx before a handler ever
            // sees the Response — that would kill the 401-staleness signal
            // and turn Retry-After headers into opaque exceptions. Status is
            // OUR decision to make, so the wire stays honest down here.
            ->withRejectErrorResponse(false);
    }

    /**
     * POST an activity into a conversation. Returns the created-activity
     * body (its `id` is what retireApproval later replaces).
     *
     * @param array<string,mixed> $activity
     *
     * @return PromiseInterface<array<string,mixed>>
     */
    public function sendActivity(string $serviceUrl, string $conversationId, array $activity): PromiseInterface
    {
        $path = '/v3/conversations/' . \rawurlencode($conversationId) . '/activities';
        try {
            $target = $this->authorized($serviceUrl, $path);
        } catch (RestException $e) {
            return \React\Promise\reject($e);
        }

        return $this->ledger(fn (): PromiseInterface => $this->request('POST', $target, $activity, self::MAX_POST_RETRIES));
    }

    /**
     * What Teams knows about one member of a conversation or team. Read with the bot's
     * own token, so it needs no Graph permission. Somebody waits for the answer, hence
     * the single retry.
     *
     * @return PromiseInterface<array<mixed>>
     */
    public function conversationMember(string $serviceUrl, string $conversationId, string $userId): PromiseInterface
    {
        $path = '/v3/conversations/' . \rawurlencode($conversationId) . '/members/' . \rawurlencode($userId);
        try {
            $target = $this->authorized($serviceUrl, $path);
        } catch (RestException $e) {
            return \React\Promise\reject($e);
        }

        return $this->ledger(fn (): PromiseInterface => $this->request('GET', $target, [], 1));
    }

    /**
     * Wait (bounded) for in-flight wire arms to settle; whatever is still open
     * at the deadline is cancelled, and every armed retry timer is swept on
     * EVERY exit — a disposed Rest never leaves a timer live (candy-msteams-004).
     * The reactor runs only while waiting — callers are shutdown paths, not
     * request handlers.
     *
     * Re-entry guard (candy-msteams-007, 2026-12-15): a caller invoking drain()
     * from inside a timer or stream callback of the SAME loop would nest a
     * second run() frame over one deadline, and the inner stop() releases only
     * the nested frame — the outer driver keeps the caller's own budget alive
     * past it. So drain runs its reactor only when the loop is idle; when the
     * loop reports itself running, the settle/cancel pass is re-armed via
     * futureTick() instead of driving (no wall-clock timers, E646-clean). The
     * re-arm is one-shot: if the loop is still running when the deferred pass
     * lands, open arms are cancelled on the spot — exactly like an expired
     * deadline — so a busy loop can never livelock the tick queue. The
     * isRunning() probe is a wrapper-protocol courtesy: stock React loops do
     * not publish it, and the idle drive leg below runs byte-identical for
     * them.
     */
    public function drain(float $seconds): void
    {
        if ($this->inFlight === 0) {
            $this->drainDeferred = false;
            $this->clearRetryTimers();

            return;
        }
        if (\method_exists($this->loop, 'isRunning') && $this->loop->isRunning()) {
            if (!$this->drainDeferred) {
                $this->drainDeferred = true;
                $this->loop->futureTick(function () use ($seconds): void {
                    $this->drain($seconds);
                });

                return;
            }
            $this->drainDeferred = false;
            $this->log->warn('msteams_drain_cancelled', ['open' => $this->inFlight, 'deferred' => true]);
            $this->disposing = true;
            $this->clearRetryTimers();
            foreach ($this->flights as $flight) {
                $flight->cancel();
            }

            return;
        }
        $this->drainDeferred = false;
        $deadline = \microtime(true) + $seconds;
        $check = $this->loop->addPeriodicTimer(0.05, function () use ($deadline): void {
            if ($this->inFlight === 0 || \microtime(true) >= $deadline) {
                $this->loop->stop();
            }
        });
        $this->loop->run();
        $this->loop->cancelTimer($check);

        if ($this->inFlight === 0) {
            $this->clearRetryTimers();

            return;
        }
        $this->log->warn('msteams_drain_cancelled', ['open' => $this->inFlight]);
        $this->disposing = true;
        $this->clearRetryTimers();
        foreach ($this->flights as $flight) {
            $flight->cancel();
        }
    }

    /**
     * REPLACE a previously sent activity (adaptive-card retirement: the
     * same PUT the Bot Framework spec answers with the updated record).
     * Registered in the in-flight ledger and shares the POST retry budget —
     * a dispose must be able to abort it mid-flight (candy-msteams-003).
     *
     * @param array<string,mixed> $activity
     *
     * @return PromiseInterface<array<string,mixed>>
     */
    public function updateActivity(string $serviceUrl, string $conversationId, string $activityId, array $activity): PromiseInterface
    {
        $path = '/v3/conversations/' . \rawurlencode($conversationId) . '/activities/' . \rawurlencode($activityId);
        try {
            $target = $this->authorized($serviceUrl, $path);
        } catch (RestException $e) {
            return \React\Promise\reject($e);
        }

        return $this->ledger(fn (): PromiseInterface => $this->request('PUT', $target, $activity, self::MAX_POST_RETRIES));
    }

    /**
     * Raw attachment bytes (docs/SPEC.md §8.7 v1 stance): https + the Bot Framework
     * media hosts ONLY. A Graph/SharePoint content url is NOT fetchable
     * without delegated consent — that is P3.5's file-consent leg — and
     * dialing it here would hand our bot token to a stranger, so the
     * allowlist refuses before any request exists. The bearer rides only
     * the allowlisted platform hosts. The signed query of a legit url is
     * bearer material: error prose carries the PATH only.
     *
     * msteams-16: the cap binds WHILE STREAMING — a lying-or-huge
     * Content-Length refuses before a single body byte is read, and the
     * drain counts bytes in fixed chunks, aborting (and closing the
     * stream) the moment the budget is crossed. An absent budget now
     * defaults to MEDIA_MAX_BYTES (candy-msteams-021): no leg reads
     * unbounded; the account-layer belt still governs the caller's own
     * number.
     *
     * @return PromiseInterface<string>
     */
    public function fetchBinary(string $url, ?int $maxBytes = null): PromiseInterface
    {
        $scheme = \strtolower((string) (\parse_url($url, \PHP_URL_SCHEME) ?: ''));
        $host = \strtolower((string) (\parse_url($url, \PHP_URL_HOST) ?: ''));
        $platformMedia = ($scheme === 'https' && self::hostIn($host, self::MEDIA_DOMAINS));
        $testLoopback = ($this->insecureLoopbackProxy && Endpoint::isLoopback($host) && ($scheme === 'https' || $scheme === 'http'));
        if (!$platformMedia && !$testLoopback) {
            return \React\Promise\reject(new RestException(
                'msteams media url refused (https + Bot Framework media host required; Graph-hosted content is deferred to P3.5): ' . $host));
        }
        $safeLabel = (string) (\parse_url($url, \PHP_URL_PATH) ?: '/');
        // candy-msteams-021: an absent budget is the platform cap, not an
        // unlimited read — the declared-size door and the chunked drain are
        // the only path to the bytes now.
        $budget = $maxBytes ?? self::MEDIA_MAX_BYTES;

        return $this->ledger(fn (): PromiseInterface => $this->fetchWire($url, $budget, $safeLabel, $platformMedia));
    }

    /**
     * The media GET itself, registered as an in-flight arm (candy-msteams-003):
     * a dispose aborts a hanging fetch just like an activity post.
     *
     * @return PromiseInterface<string>
     */
    private function fetchWire(string $url, int $budget, string $safeLabel, bool $platformMedia): PromiseInterface
    {
        $response = $platformMedia
            ? $this->tokens->token()->then(fn (string $token): PromiseInterface => $this->http->request('GET', $url, ['Authorization' => 'Bearer ' . $token]))
            : $this->http->get($url);

        return $response->then(
            function (ResponseInterface $response) use ($safeLabel, $budget): string {
                $status = $response->getStatusCode();
                if ($status >= 400) {
                    throw new RestException("msteams media fetch {$status} for {$safeLabel}", $status);
                }
                $body = $response->getBody();

                // candy-msteams-021 (STEP-10 close leg): no path may resolve a
                // body without closing it. The refusal arms closed at the door;
                // the finally now releases the stream on the whole-body return
                // too — and on any read failure mid-drain.
                try {
                    // msteams-16, story one — the DECLARED size, before a single
                    // body byte is read (this also closes the account layer's
                    // "declared size is a hint" trust at the fetch door):
                    $declared = $response->getHeaderLine('Content-Length');
                    if ($declared !== '' && \ctype_digit($declared) && (int) $declared > $budget) {
                        throw new RestException(
                            "msteams media body refused: declares {$declared} bytes against a {$budget} byte budget for {$safeLabel}",
                            0,
                            $safeLabel,
                        );
                    }

                    // msteams-16, story two — the ACTUAL drain in fixed chunks: a
                    // lying header (small claim, endless stream) trips HERE, at
                    // most one chunk past the cap, and the stream is released in
                    // the finally — no silent 100 MB buffer.
                    $bytes = '';
                    while (!$body->eof()) {
                        $chunk = $body->read(self::MEDIA_CHUNK_BYTES);
                        if ($chunk === '') {
                            break;
                        }
                        $bytes .= $chunk;
                        if (\strlen($bytes) > $budget) {
                            throw new RestException(
                                "msteams media body refused: exceeds the {$budget} byte budget for {$safeLabel}",
                                0,
                                $safeLabel,
                            );
                        }
                    }

                    return $bytes;
                } finally {
                    $body->close();
                }
            },
            function (\Throwable $e) use ($safeLabel): never {
                // msteams-20 leg 028: a wire failure can embed the FULL
                // request target — a media URL's signed query is bearer
                // material, and this interpolated text rides the rejected
                // RestException (and through it the log). The signature is
                // cut out before interpolation; the previous Throwable
                // stays attached verbatim for the developer path.
                $reason = self::scrubSignature($e->getMessage());

                throw new RestException("msteams media fetch failed for {$safeLabel}: {$reason}", 0, '', $e);
            },
        );
    }

    /**
     * Cut the SAS signature out of a failure prose before it is embedded in
     * an exception message or a log line (msteams-20 leg 028). Matches the
     * whole query run around `sig=` (the parameter set is one blob: cutting
     * a single value would leave the URL shape to re-leak on retry prose).
     */
    private static function scrubSignature(string $reason): string
    {
        return (string) \preg_replace('/\?\S*sig=\S*/i', '?[signature-redacted]', $reason);
    }

    /**
     * Seconds to wait before a 429 retry: the Retry-After header as sent,
     * clamped to [0, RETRY_AFTER_CAP_SECONDS]; absent or unparseable means
     * the one-second default.
     */
    public static function retryAfterSeconds(string $header, ?int $now = null): float
    {
        $header = \trim($header);
        if ($header === '') {
            return 1.0;
        }
        if (\is_numeric($header)) {
            return \max(0.0, \min(self::RETRY_AFTER_CAP_SECONDS, (float) $header));
        }

        // RFC 7231 also allows an HTTP-date: wait until that instant, which may
        // already have passed (then no wait at all).
        $at = \strtotime($header);
        if ($at === false) {
            return 1.0;
        }

        return \max(0.0, \min(self::RETRY_AFTER_CAP_SECONDS, (float) ($at - ($now ?? \time()))));
    }

    /** @param list<string> $domains */
    private static function hostIn(string $host, array $domains): bool
    {
        foreach ($domains as $domain) {
            if ($host === $domain || \str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{url: string, path: string} */
    private function authorized(string $serviceUrl, string $path): array
    {
        $scheme = \strtolower((string) (\parse_url($serviceUrl, \PHP_URL_SCHEME) ?: ''));
        $host = \strtolower((string) (\parse_url($serviceUrl, \PHP_URL_HOST) ?: ''));
        $loopback = $this->insecureLoopbackProxy && Endpoint::isLoopback($host) && ($scheme === 'http' || $scheme === 'https');
        if ($host === '' || ($scheme !== 'https' && !($scheme === 'http' && $loopback))) {
            throw new RestException(
                'msteams serviceUrl refused (https required'
                . ($scheme === 'http' ? '; plain http only with channels.msteams.transport.insecureLoopbackProxy on a loopback host' : '')
                . '): ' . ($host === '' ? $serviceUrl : $host),
                0,
                $path,
            );
        }
        if (!$loopback && !self::hostIn($host, self::SERVICE_DOMAINS)) {
            throw new RestException('msteams serviceUrl refused (not a Bot Framework service host): ' . $host, 0, $path);
        }

        return ['url' => \rtrim($serviceUrl, '/') . $path, 'path' => $path];
    }

    /**
     * @param array<string,mixed> $body
     *
     * @return PromiseInterface<array<string,mixed>>
     */
    private function request(string $method, array $target, array $body, int $retriesLeft = 0): PromiseInterface
    {
        return $this->tokens->token()->then(function (string $token) use ($method, $target, $body, $retriesLeft): PromiseInterface {
            $headers = [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'User-Agent' => 'candy-code-msteams-bundle (https://github.com/detain/sugarcraft, 0.1)',
            ];
            $payload = $body === [] ? '' : (string) \json_encode($body, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);

            return $this->http->request($method, $target['url'], $headers, $payload)->then(
                function (ResponseInterface $response) use ($method, $target, $body, $retriesLeft): array|PromiseInterface {
                    $status = $response->getStatusCode();
                    // candy-msteams-021 (STEP-10 close leg): the body is read
                    // exactly once and the stream released before branching;
                    // every arm below (401/429/4xx/204/decode) runs on a closed
                    // stream, and the 429 retry reads its OWN fresh response.
                    $stream = $response->getBody();
                    $raw = (string) $stream;
                    $stream->close();
                    if ($status === 401) {
                        // The token went stale mid-flight (tenant rotation):
                        // drop the cache so the NEXT call re-mints, and
                        // surface THIS one — no silent retry loop.
                        $this->tokens->invalidate();
                    }
                    if ($status === 429 || $status === 503) {
                        // Both are the server turning the request away before it acted,
                        // so the replay is safe for any method; Retry-After sets the wait.
                        $retryAfter = self::retryAfterSeconds($response->getHeaderLine('Retry-After'));
                        $this->log->warn($status === 429 ? 'msteams_429' : 'msteams_503', ['path' => $target['path'], 'retryAfter' => $retryAfter, 'retriesLeft' => $retriesLeft]);
                        if ($retriesLeft > 0) {
                            return $this->pause($retryAfter)->then(
                                fn (): PromiseInterface => $this->request($method, $target, $body, $retriesLeft - 1),
                            );
                        }
                        $reason = $status === 429 ? 'rate limited' : 'unavailable';
                        throw new RestException("msteams {$status} {$reason} on {$method} {$target['path']}", $status, $target['path']);
                    }
                    if ($status >= 500 && RetryPolicy::replaySafe($method, $status) && $retriesLeft > 0) {
                        $delay = RetryPolicy::backoffSeconds(self::MAX_POST_RETRIES - $retriesLeft);
                        $this->log->warn('msteams_retry', ['path' => $target['path'], 'status' => $status, 'delay' => $delay, 'retriesLeft' => $retriesLeft]);

                        return $this->pause($delay)->then(
                            fn (): PromiseInterface => $this->request($method, $target, $body, $retriesLeft - 1),
                        );
                    }
                    if ($status >= 400) {
                        $this->log->warn('msteams_rest_error', [
                            'path' => $target['path'],
                            'status' => $status,
                            'body' => $this->safety->outbound(\substr($raw, 0, self::ERROR_BODY_LOG_BYTES)),
                        ]);
                        throw new RestException("msteams {$status} on {$method} {$target['path']}", $status, $target['path']);
                    }
                    if ($raw === '' || $status === 204) {
                        return [];
                    }
                    $decoded = \json_decode($raw, true);

                    return \is_array($decoded) ? $decoded : [];
                },
                function (\Throwable $e) use ($method, $target, $body, $retriesLeft): PromiseInterface {
                    if ($e instanceof RestException) {
                        throw $e;
                    }
                    // No response arrived, so the server may or may not have acted:
                    // only an idempotent method is replayed here.
                    // A cancelled flight is a drain, not a dropped connection: a retry
                    // scheduled now would outlive the drain, so it is never armed.
                    if (!$this->disposing && $retriesLeft > 0 && RetryPolicy::replaySafe($method, null)) {
                        $delay = RetryPolicy::backoffSeconds(self::MAX_POST_RETRIES - $retriesLeft);
                        $this->log->warn('msteams_retry', ['path' => $target['path'], 'error' => $e->getMessage(), 'delay' => $delay, 'retriesLeft' => $retriesLeft]);

                        return $this->pause($delay)->then(
                            fn (): PromiseInterface => $this->request($method, $target, $body, $retriesLeft - 1),
                        );
                    }
                    $this->log->warn('msteams_rest_failed', ['path' => $target['path'], 'error' => $e->getMessage()]);
                    throw new RestException("msteams {$method} {$target['path']} failed: {$e->getMessage()}", 0, $target['path'], $e);
                },
            );
        });
    }

    /**
     * Register a wire arm with the in-flight ledger (candy-msteams-003): every
     * outbound leg — activity POST, activity PUT, media GET — counts toward the
     * drain window, so a dispose aborts them all, not just the posts.
     *
     * @template T
     *
     * @param callable(): PromiseInterface<T> $launch
     *
     * @return PromiseInterface<T>
     */
    private function ledger(callable $launch): PromiseInterface
    {
        $id = ++$this->flightSeq;
        $this->inFlight++;
        $flight = $launch()->finally(function () use ($id): void {
            $this->inFlight--;
            unset($this->flights[$id]);
        });
        $this->flights[$id] = $flight;

        return $flight;
    }

    /** Sweep every armed retry timer — the dispose law (candy-msteams-004): the loop comes back empty. */
    private function clearRetryTimers(): void
    {
        foreach ($this->retryTimers as $timer) {
            $this->loop->cancelTimer($timer);
        }
        $this->retryTimers = [];
    }

    /** @return PromiseInterface<null> */
    private function pause(float $seconds): PromiseInterface
    {
        return new Promise(function (callable $resolve) use ($seconds): void {
            // candy-msteams-004: a fired handle removes itself — the list
            // tracks live retries, never a graveyard for the sweep to chew.
            $id = ++$this->timerSeq;
            $this->retryTimers[$id] = $this->loop->addTimer($seconds, function () use ($resolve, $id): void {
                unset($this->retryTimers[$id]);
                $resolve(null);
            });
        });
    }
}
