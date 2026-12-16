<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\MsTeams;

use CandyCode\Bundles\MsTeams\Support\Endpoint;
use CandyCode\Bundles\MsTeams\Support\Log;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;

/**
 * The bot token: an AAD v2 client_credentials exchange against
 * `{authBase}/{authority}/oauth2/v2.0/token` for scope
 * `https://api.botframework.com/.default`, cached until 60 s before its expiry and
 * de-duplicated while in flight (a webhook burst must not mint a token per
 * activity). The authority is `authTenant` when the account names one (a
 * multi-tenant registration mints against `botframework.com`) and
 * `tenantId` otherwise — the tenant floor never reads `authTenant`.
 *
 * The app password rides the POST body to the configured auth base only —
 * Endpoint::authBase() already refused any plain-HTTP non-loopback override
 * before this class was ever constructed. Failure prose names the exchange,
 * never the secret or the response body (a token endpoint error can echo
 * request fragments).
 */
final class TokenBroker
{
    public const SCOPE = 'https://api.botframework.com/.default';

    /**
     * Seconds a failed exchange keeps the broker from dialling AAD again.
     * Mirrors Jwt::ROSTER_FAILURE_SECONDS (candy-msteams-STEP-23): during an
     * Azure auth outage the FIRST failure opens the window and every caller
     * inside it is refused synchronously, so a queued-turn storm costs one
     * round-trip per window, not one per request.
     */
    public const FAILURE_BACKOFF_SECONDS = 60.0;

    private ?string $token = null;

    private float $expiresAt = 0.0;

    private ?\React\Promise\PromiseInterface $pending = null;

    /** 0.0 outside the failure window; the clock reading of the last failed exchange inside it. */
    private float $failedAt = 0.0;

    /** Why the window opened (secret-free failure prose, never the response body). */
    private ?string $lastFailureReason = null;

    private Browser $http;

    private readonly \Closure $clock;

    /**
     * @param array{appId:string, appPassword:string, tenantId:string, authTenant?:string} $credentials
     * @param \Closure():float|null $clock monotonic seconds seam — production reads microtime, tests freeze the horizon
     */
    public function __construct(
        private readonly array $credentials,
        private readonly Log $log,
        private readonly string $authBase = Endpoint::DEFAULT_AUTH,
        ?\Closure $clock = null,
        /** The Bot Framework scope by default; Graph reads pass their own. */
        private readonly string $scope = self::SCOPE,
    ) {
        $this->clock = $clock ?? static fn (): float => \microtime(true);
        $this->http = (new Browser())
            ->withBase(null)
            ->withTimeout(20.0)
            ->withFollowRedirects(false)
            // See the note in Rest: 4xx/5xx must reach OUR status arms —
            // a refused exchange names its status, not a wrapper exception.
            ->withRejectErrorResponse(false);
    }

    /** @return \React\Promise\PromiseInterface<string> a valid bot access token */
    public function token(): \React\Promise\PromiseInterface
    {
        $now = ($this->clock)();
        if ($this->token !== null && $now < $this->expiresAt) {
            return \React\Promise\resolve($this->token);
        }
        if ($this->pending !== null) {
            return $this->pending;
        }
        if ($this->failedAt > 0.0 && $now - $this->failedAt < self::FAILURE_BACKOFF_SECONDS) {
            // Synthesized retry-after: the window answers without a dial, so
            // an outage cannot become a per-request round-trip storm.
            $retryAfter = (int) \ceil(self::FAILURE_BACKOFF_SECONDS - ($now - $this->failedAt));
            $this->log->warn('msteams_token_backoff', ['retryAfter' => $retryAfter]);

            return \React\Promise\reject(new RestException(
                'msteams token exchange in backoff: ' . ($this->lastFailureReason ?? 'recent refresh failed')
                    . " (retry after {$retryAfter}s)",
                0,
                '',
            ));
        }

        $authority = $this->credentials['authTenant'] ?? $this->credentials['tenantId'];
        $url = \rtrim($this->authBase, '/') . '/' . $authority . '/oauth2/v2.0/token';
        $body = \http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => $this->credentials['appId'],
            'client_secret' => $this->credentials['appPassword'],
            'scope' => $this->scope,
        ]);

        /** @var \React\Promise\PromiseInterface<string> $pending */
        $pending = $this->http->post($url, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'User-Agent' => 'candy-code-msteams-bundle (https://github.com/detain/sugarcraft, 0.1)',
        ], $body)->then(
            function (ResponseInterface $response) use ($url): string {
                $status = $response->getStatusCode();
                if ($status >= 400) {
                    $this->log->warn('msteams_token_error', ['status' => $status]);
                    $this->openFailureWindow("HTTP {$status} from " . \parse_url($url, \PHP_URL_HOST));

                    throw new RestException("msteams token exchange refused (HTTP {$status}) by " . \parse_url($url, \PHP_URL_HOST), $status);
                }
                $decoded = \json_decode((string) $response->getBody(), true);
                $token = \is_array($decoded) ? (string) ($decoded['access_token'] ?? '') : '';
                if ($token === '') {
                    $this->openFailureWindow('response carried no access_token');

                    throw new RestException('msteams token exchange returned no access_token', 0);
                }
                $expiresIn = \is_array($decoded) ? (int) ($decoded['expires_in'] ?? 3600) : 3600;

                $this->token = $token;
                $this->expiresAt = ($this->clock)() + \max(30, $expiresIn - 60);
                $this->clearFailureWindow();
                $this->log->debug('msteams_token_minted', ['expiresIn' => $expiresIn]);

                return $token;
            },
            function (\Throwable $e): never {
                $this->log->warn('msteams_token_failed', ['error' => $e->getMessage()]);
                $this->openFailureWindow($e->getMessage());

                throw new RestException('msteams token exchange failed: ' . $e->getMessage(), 0, '', $e);
            },
        )->finally(function (): void {
            $this->pending = null;
        });

        $this->pending = $pending;

        return $pending;
    }

    /**
     * Force the next token() call to re-exchange (a 401 from serviceUrl means
     * staleness). Clears the failure window too: an explicit invalidation is
     * an operator- or protocol-level demand to dial again immediately.
     */
    public function invalidate(): void
    {
        $this->token = null;
        $this->expiresAt = 0.0;
        $this->clearFailureWindow();
    }

    /** Whether a token is currently held and unexpired (test/telemetry seam). */
    public function hasFreshToken(): bool
    {
        return $this->token !== null && ($this->clock)() < $this->expiresAt;
    }

    /** Open (or re-anchor) the negative window. The reason stays secret-free. */
    private function openFailureWindow(string $reason): void
    {
        $this->failedAt = ($this->clock)();
        $this->lastFailureReason = $reason;
    }

    private function clearFailureWindow(): void
    {
        $this->failedAt = 0.0;
        $this->lastFailureReason = null;
    }
}
