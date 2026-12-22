<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers;

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use SugarCraft\Code\Memory\SecretRedactor;

/**
 * A failed HTTP call, read once while the exception still holds its response:
 * what to tell the user, and the verdicts the turn loop acts on.
 *
 * The text is the server's own sentence behind the status ("HTTP 401: Incorrect
 * API key provided."). Guzzle's text is the fallback only: it names the method
 * and the URL, and on a streamed request it has no body at all, so the reason
 * for the failure was lost.
 *
 * A server's sentence can quote what it was sent, so the text is redacted here:
 * the credentials of this very request by value, whatever they look like, and
 * everything {@see SecretRedactor} knows by shape.
 */
final readonly class ProviderFailure
{
    /** An error body is a sentence; what is past this is never shown or classified. */
    private const BODY_LIMIT = 64 * 1024;

    /** The request headers that hold a credential. */
    private const CREDENTIAL_HEADERS = ['Authorization', 'Proxy-Authorization', 'x-api-key', 'api-key', 'x-goog-api-key'];

    /** A shorter value is a placeholder for a keyless server ("EMPTY"), and blanking it would eat ordinary words. */
    private const MIN_CREDENTIAL_LENGTH = 8;

    private function __construct(
        public string $message,
        public ?ProviderFailureKind $kind,
        public bool $transient,
        public bool $contextOverflow,
    ) {
    }

    public static function of(\Throwable $failure): self
    {
        $failure = self::withReadableBody($failure);
        $overflow = ContextOverflow::matches($failure);

        $body = $failure instanceof GuzzleException ? SglangProvider::errorBodyMessage($failure) : null;
        $text = match (true) {
            $body === null => $failure->getMessage(),
            // The overflow prefix already says what happened.
            $overflow => $body,
            default => 'HTTP ' . TransientFailure::statusCode($failure) . ': ' . $body,
        };
        $text = self::redact($text, $failure);

        return new self(
            $overflow ? ContextOverflow::describe($text) : $text,
            ProviderFailureKind::of($failure),
            TransientFailure::isTransient($failure),
            $overflow,
        );
    }

    /**
     * What a refused request says, for a provider that throws its own wording:
     * the server's sentence if there is one, without this request's credentials.
     */
    public static function textOf(GuzzleException $failure): string
    {
        return self::redact(SglangProvider::errorBodyMessage($failure) ?? $failure->getMessage(), $failure);
    }

    /** $text without the credentials it quotes, whatever they look like. */
    public static function withoutCredentials(string $text, #[\SensitiveParameter] ?string ...$credentials): string
    {
        foreach ($credentials as $credential) {
            if ($credential !== null && strlen($credential) >= self::MIN_CREDENTIAL_LENGTH) {
                $text = str_replace($credential, SecretRedactor::MARKER, $text);
            }
        }

        return $text;
    }

    /** The failure as the error response of a provider that reports rather than throws. */
    public function toResponse(): CompleteResponse
    {
        return new CompleteResponse(
            content: '',
            isError: true,
            errorMessage: $this->message,
            errorTransient: $this->transient,
            errorContextOverflow: $this->contextOverflow,
            errorKind: $this->kind,
        );
    }

    /**
     * The same failure with a body that can be read more than once. The body of
     * a streamed request comes off the socket and is gone after one read, and
     * both the overflow verdict and the user's text need it.
     */
    private static function withReadableBody(\Throwable $failure): \Throwable
    {
        if (!$failure instanceof RequestException) {
            return $failure;
        }

        $response = $failure->getResponse();
        if ($response === null || $response->getBody()->isSeekable()) {
            return $failure;
        }

        try {
            $body = Utils::copyToString($response->getBody(), self::BODY_LIMIT);
        } catch (\Throwable) {
            $body = '';
        }

        return new RequestException(
            $failure->getMessage(),
            $failure->getRequest(),
            $response->withBody(Utils::streamFor($body)),
            $failure,
            $failure->getHandlerContext(),
        );
    }

    private static function redact(string $text, \Throwable $failure): string
    {
        if ($failure instanceof RequestException) {
            $text = self::withoutCredentials($text, ...self::credentialsOf($failure->getRequest()));
        }

        return SecretRedactor::new()->redact($text);
    }

    /** @return list<string> */
    private static function credentialsOf(RequestInterface $request): array
    {
        $credentials = [];
        foreach (self::CREDENTIAL_HEADERS as $header) {
            foreach ($request->getHeader($header) as $value) {
                $credentials[] = trim((string) preg_replace('/^(?:Bearer|Basic|Token)\s+/i', '', $value));
            }
        }

        return $credentials;
    }
}
