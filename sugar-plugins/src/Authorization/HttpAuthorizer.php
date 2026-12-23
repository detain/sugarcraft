<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use Psr\Http\Message\ResponseInterface;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncOps;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Async\TimeoutException;
use SugarCraft\Plugins\Support\EndpointResolver;

use function React\Promise\reject;

/**
 * Asks a web service of the operator's: the request object is POSTed, and the
 * answer object comes back with status 200.
 *
 * The address must be https, or http on this machine. A redirect is an error and
 * is not followed, because it would send the person's identity, and the token, to
 * an address the operator did not write down.
 *
 * Needs `react/http`, which sugar-plugins only suggests.
 */
final class HttpAuthorizer implements AuthorizerInterface
{
    /** @var \Closure(string, array<string, string>, string): PromiseInterface<ResponseInterface> */
    private readonly \Closure $post;

    private bool $closed = false;

    /** @var array<int, PromiseInterface<ResponseInterface>> the requests on their way */
    private array $sent = [];

    /**
     * @param null|string $tokenFile a private file with a bearer token, read for every lookup
     * @param null|\Closure(string, array<string, string>, string): PromiseInterface<ResponseInterface> $post
     *        sends url, headers and body; null for react/http
     *
     * @throws InvalidShapeException when the address is not acceptable
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $url,
        private readonly float $timeoutSeconds,
        private readonly LoopInterface $loop,
        private readonly ?string $tokenFile = null,
        ?\Closure $post = null,
    ) {
        $problem = self::urlProblem($url);
        if ($problem !== null) {
            throw new InvalidShapeException('url', $problem);
        }
        if ($post === null && !self::available()) {
            throw new \LogicException('The http authorizer needs the package react/http.');
        }
        $this->post = $post ?? $this->browser(...);
    }

    public static function available(): bool
    {
        return \class_exists(\React\Http\Browser::class);
    }

    /** What is wrong with an address, in words that do not repeat it, or null. */
    public static function urlProblem(#[\SensitiveParameter] string $url): ?string
    {
        $parts = \preg_match('/[\s\p{C}]/u', $url) === 0 ? \parse_url($url) : false;
        $host = \is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        $scheme = \is_array($parts) ? \strtolower((string) ($parts['scheme'] ?? '')) : '';

        return match (true) {
            $host === '' || $scheme === '' => 'must be a complete address',
            isset($parts['user']) || isset($parts['pass']) => 'must not contain a user name or password; use tokenFile',
            $scheme === 'https', $scheme === 'http' && EndpointResolver::isLoopback($host) => null,
            default => 'must be https, or http on this machine',
        };
    }

    public function authorize(PersonIdentity $person, ?string $pinnedAccount): PromiseInterface
    {
        if ($this->closed) {
            return reject(new AuthorizerException(AuthorizerFailure::Stopped));
        }
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        try {
            if ($this->tokenFile !== null) {
                $headers['Authorization'] = 'Bearer ' . PrivateFile::secret($this->tokenFile, 'the token file');
            }
            $sent = ($this->post)($this->url, $headers, (new AuthorizerRequest($person, $pinnedAccount))->toJson());
        } catch (\Throwable) {
            return reject(new AuthorizerException(AuthorizerFailure::NotStarted));
        }

        $sent = AsyncOps::withDeadline($sent, $this->timeoutSeconds, $this->loop);
        $id = \spl_object_id($sent);
        $this->sent[$id] = $sent;

        return $sent->finally(function () use ($id): void {
            unset($this->sent[$id]);
        })->then(
            self::read(...),
            // The reason may quote the address, so only its kind is kept.
            static fn (\Throwable $e) => throw new AuthorizerException(match (true) {
                $e instanceof OperationCancelledException => AuthorizerFailure::Stopped,
                $e instanceof TimeoutException => AuthorizerFailure::TimedOut,
                $e instanceof \OverflowException, $e->getPrevious() instanceof \OverflowException => AuthorizerFailure::TooLong,
                default => AuthorizerFailure::NotStarted,
            }),
        );
    }

    public function close(): void
    {
        $this->closed = true;
        foreach ($this->sent as $sent) {
            // The deadline takes this on to the request itself.
            $sent->cancel();
        }
    }

    private static function read(ResponseInterface $response): AuthorizerAnswer
    {
        if ($response->getStatusCode() !== 200) {
            throw new AuthorizerException(AuthorizerFailure::Failed, $response->getStatusCode());
        }
        $body = (string) $response->getBody();
        if (\strlen($body) > AuthorizerAnswer::MAX_BYTES) {
            throw new AuthorizerException(AuthorizerFailure::TooLong);
        }

        try {
            return AuthorizerAnswer::fromJson($body);
        } catch (InvalidShapeException) {
            throw new AuthorizerException(AuthorizerFailure::Malformed);
        }
    }

    /**
     * @param array<string, string> $headers
     *
     * @return PromiseInterface<ResponseInterface>
     */
    private function browser(string $url, #[\SensitiveParameter] array $headers, string $body): PromiseInterface
    {
        return (new \React\Http\Browser(null, $this->loop))
            ->withFollowRedirects(false)
            ->withRejectErrorResponse(false)
            // The deadline above cancels the request, so this one only backs it up.
            ->withTimeout($this->timeoutSeconds + 1.0)
            ->withResponseBuffer(AuthorizerAnswer::MAX_BYTES)
            ->post($url, $headers, $body);
    }
}
