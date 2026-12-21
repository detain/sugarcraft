<?php

declare(strict_types=1);

namespace SugarCraft\McpClient;

/**
 * Represents stored OAuth credentials for a single MCP server.
 *
 * A null `expiresAt` means the token's lifetime is UNKNOWN (the server
 * omitted the optional `expires_in`), never "valid forever by design": it is
 * served as-is because there is no deadline to refresh ahead of.
 *
 * `registrationClientUri` is the RFC 7592 per-client management URL. It came
 * after the first nine keys, so a row written before it existed loads with
 * `''` (no update possible) and nothing else changes.
 *
 * `redirectUri` is C-MCP-4.c: the EXACT loopback callback binding the grant
 * was registered and exchanged under (RFC 7591 asks the server to remember it
 * verbatim, so the client keeps a byte-for-byte copy of what it declared).
 * It came after the first ten keys: a row written before it existed — and
 * every `mcp auth add` row, which never had a callback to declare — loads
 * with `''`, meaning "no binding constrained this grant", not "the binding
 * is the empty string".
 *
 * `clientSecretExpiresAt` is the RFC 7591 §3.2.1 `client_secret_expires_at`
 * off the registration response. 0 is the server's promise that the issued
 * secret NEVER expires; null is "no answer recorded" — a row written before
 * this key existed, a login the server issued no secret for, or a public
 * client whose secret {@see OAuthClientRegistration::registerClient()}
 * refuses to carry. The two are different answers and are never collapsed
 * into one another. Nothing renews on it yet: it is recorded so the
 * distinction survives the file.
 */
final readonly class AuthEntry
{
    public function __construct(
        public string $clientId,
        public string $clientSecret,
        public string $registrationAccessToken,
        public string $accessToken,
        public string $refreshToken,
        public ?int $expiresAt,
        public array $scopes = [],
        public string $tokenUrl = '',
        public string $registrationUrl = '',
        public string $registrationClientUri = '',
        public string $redirectUri = '',
        public ?int $clientSecretExpiresAt = null,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            clientId: $data['clientId'] ?? '',
            clientSecret: $data['clientSecret'] ?? '',
            registrationAccessToken: $data['registrationAccessToken'] ?? '',
            accessToken: $data['accessToken'] ?? '',
            refreshToken: $data['refreshToken'] ?? '',
            expiresAt: isset($data['expiresAt']) ? (int) $data['expiresAt'] : null,
            scopes: $data['scopes'] ?? [],
            tokenUrl: $data['tokenUrl'] ?? '',
            registrationUrl: $data['registrationUrl'] ?? '',
            registrationClientUri: $data['registrationClientUri'] ?? '',
            redirectUri: $data['redirectUri'] ?? '',
            // Read with a type check rather than the bare (int) cast the
            // expiresAt line above still carries (that cast is its own open
            // audit row): a second unvalidated cast would widen the gap, and
            // garbage in this key means "no expiry recorded", which is what
            // null already says.
            clientSecretExpiresAt: isset($data['clientSecretExpiresAt']) && is_numeric($data['clientSecretExpiresAt'])
                ? (int) $data['clientSecretExpiresAt']
                : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'clientId' => $this->clientId,
            'clientSecret' => $this->clientSecret,
            'registrationAccessToken' => $this->registrationAccessToken,
            'accessToken' => $this->accessToken,
            'refreshToken' => $this->refreshToken,
            'expiresAt' => $this->expiresAt,
            'scopes' => $this->scopes,
            'tokenUrl' => $this->tokenUrl,
            'registrationUrl' => $this->registrationUrl,
            'registrationClientUri' => $this->registrationClientUri,
            'redirectUri' => $this->redirectUri,
            'clientSecretExpiresAt' => $this->clientSecretExpiresAt,
        ];
    }

    /**
     * Check if the token is already expired.
     */
    public function isExpired(): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= time();
    }

    /**
     * Check if the token expires within the given number of seconds.
     */
    public function expiresWithin(int $seconds): bool
    {
        return $this->expiresAt !== null && $this->expiresAt - time() < $seconds;
    }
}
