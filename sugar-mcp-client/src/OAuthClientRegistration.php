<?php

declare(strict_types=1);

namespace SugarCraft\McpClient;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use SugarCraft\Core\Util\AtomicJsonFile;

/**
 * Handles OAuth 2.0 Dynamic Client Registration (RFC 7591) for MCP servers.
 *
 * Registers candy-code with a remote MCP server on first connection,
 * receives credentials automatically, stores tokens at
 * ~/.local/share/candy-code/mcp-auth.json, and refreshes them ahead of expiry.
 *
 * THE FILE IS SHARED BETWEEN PROCESSES. A long-lived TUI refreshes tokens
 * while `candy-code mcp auth login|remove` runs in another shell, so every
 * write is a read-modify-write of ONE key under an exclusive lock on a
 * sidecar (`<file>.lock`), re-reading the file fresh under that lock and
 * publishing through a 0600 temp file + rename(). Writing back this object's
 * cached map instead (audit MCP-7) erased every login another process had
 * made since the cache was filled, and the old in-place, chmod-afterwards
 * write could be observed torn (read back as "no credentials") and briefly
 * world-readable. Token REFRESHES dial the endpoint inside that same lock
 * ({@see refreshGuarded()}, ISS-093(g)) — checking expiry against a memo and
 * saving afterwards let two processes both spend the same refresh token.
 *
 * SYNC-HTTP POSTURE — dated 2026-12-21 (audit sugar-mcp-client-021, STEP-14
 * probe). The finding read the blocking form here as raw curl; at the tip it
 * is synchronous Guzzle on the injectable client seam, and no raw-curl call
 * has ever lived in this file (empty `git log -S`). The one raw-curl path in
 * the auth story is host-side — `McpAuthCommand::fetchOAuthMetadata()` in
 * candy-code — and reaches this library only through the caller's injected
 * `metadataFetcher` seam. The sync posture is deliberate, not an oversight:
 * the package ships no ReactPHP loop (every transport — stdio, SSE,
 * streamable HTTP — is synchronous Guzzle), so there is no loop here for
 * these calls to block, and an async reshape would move the whole transport
 * family, not one class. The registration legs ({@see registerClient()},
 * {@see fetchToken()}) are PROCESS-STARTUP-ONLY: reachable only from the
 * `mcp auth add` / `mcp auth login` command paths, which the TUI runs in a
 * forked child (candy-code `McpLoginFork`), so the interactive loop never
 * pays for a dial made here. The one request-time leg is {@see validAuth()}'s
 * refresh, which rides the SAME synchronous transport as the request it
 * attaches a bearer to — it adds no blocking the wire does not already
 * carry. tests/OAuthSyncHttpDesignPinTest.php scans this file and
 * OAuthLoopbackFlow.php to keep the posture: no raw-curl form lands on the
 * registration/loopback flow, the flow delegates all egress through this
 * class or its injected seams, and the login keeps its sync legs outside the
 * callback wait.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc7591
 */
final class OAuthClientRegistration
{
    private const TOKEN_EXPIRY_BUFFER_SECONDS = 300;

    private Client $httpClient;

    /** @var array<string, AuthEntry>|null */
    private ?array $authCache = null;

    /**
     * Stat signature of the file {@see $authCache} was decoded from.
     *
     * @var list<int>|null
     */
    private ?array $authCacheSignature = null;

    private string $authFilePath;

    /** @var \Closure(string): callable */
    private readonly \Closure $lockGuard;

    public function __construct(
        ?Client $httpClient = null,
        ?string $authFilePath = null,
        ?callable $lockGuard = null,
    ) {
        $this->httpClient = $httpClient ?? new Client(['timeout' => 30]);
        $this->authFilePath = $authFilePath ?? $this->defaultAuthFilePath();
        $this->lockGuard = $lockGuard !== null ? \Closure::fromCallable($lockGuard) : self::timedFlockGuard();
    }

    /**
     * Register a new OAuth client with the given server and receive credentials.
     *
     * @param string $registrationUrl The server's dynamic client registration endpoint
     * @param string $clientName Human-readable name for this client
     * @param array<string, string> $scopes Requested OAuth scopes
     * @param list<string>|null $redirectUris Loopback callback URIs for the
     *                                        authorization-code login, known only AFTER
     *                                        the ephemeral socket is bound. NULL keeps
     *                                        today's out-of-band list byte-stable — the
     *                                        `add` path never had a redirect to declare
     *                                        and must not start advertising one.
     * @return array{clientId: string, clientSecret: string, clientSecretExpiresAt: int|null, registrationAccessToken: string, registrationClientUri: string}
     */
    public function registerClient(
        string $registrationUrl,
        string $clientName,
        array $scopes = [],
        ?array $redirectUris = null,
    ): array {
        $metadata = [
            'client_name' => $clientName,
            'redirect_uris' => $redirectUris ?? ['urn:ietf:wg:oauth:2.0:oob'],
            // 'refresh_token' is no decoration (RFC 7591 §2 lists it among the
            // grant_types values a client registers): validAuth() renews an
            // expiring login through the refresh_token grant, and a server that
            // gates issuance on the registered grant list hands this client no
            // refresh token at all — the row then expires into validAuth()'s
            // "re-run login" throw on a login that could have been renewed.
            'grant_types' => ['authorization_code', 'refresh_token', 'client_credentials'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'client_secret_basic',
        ];

        if ($scopes !== []) {
            // `scope` is a REGISTERABLE client metadata member: RFC 7591 §2
            // defines it as "a string containing a space-separated list of the
            // scopes of the request that the client is requesting to be
            // granted", so the registration body is exactly where it belongs.
            // The RFC's §3.1 is the RESPONSE clause, whose one required member
            // is client_id — there is no "send client_id alone first" rule for
            // a REQUEST that cannot have a client_id yet: the id is what this
            // call goes to receive. Stripping the requested scopes here would
            // register a client that can never be granted what fetchToken() and
            // exchangeAuthorizationCode() then ask for.
            $metadata['scope'] = implode(' ', $scopes);
        }

        // RFC 7591 §3.1: the client metadata IS the request body — its members
        // (`redirect_uris`, `grant_types`, …) sit at the top level of the JSON
        // object. This used to be wrapped in a `client_metadata` envelope
        // (audit MCP-10), which a spec-following server reads as a request
        // with no `redirect_uris` and refuses (`invalid_redirect_uri` /
        // `invalid_client_metadata`), so `mcp auth login` failed exactly where
        // discovery had just succeeded.
        $data = $this->requestJson($registrationUrl, [
            'method' => 'POST',
            'json' => $metadata,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);

        // RFC 7591 §3.2.1: `client_id` is the one REQUIRED member of the
        // response. `client_secret` is issued only to confidential clients,
        // and `registration_access_token` / `registration_client_uri` belong
        // to RFC 7592 management, which a server is free not to run — so
        // both are read when present (the responses this method always
        // accepted still parse to the same array) and stored as '' when not,
        // which {@see updateRegistration()} already refuses by name. The
        // credential members below read through {@see stringFieldOf()}, which
        // keeps that tolerance for an ABSENT member and refuses one that is
        // present with the wrong type.
        $clientId = $data['client_id'] ?? null;
        if (!\is_string($clientId) || $clientId === '') {
            throw new \RuntimeException('Dynamic client registration response missing required field client_id');
        }

        // The response carries the metadata the SERVER settled on, and
        // `token_endpoint_auth_method: none` is its verdict that this client is
        // public — it authenticates at the token endpoint with nothing. A
        // `client_secret` issued beside that verdict belongs to no method any
        // request of this class can perform, so it is never carried to the
        // store: '' is the same honest "no usable secret" the refresh-less arm
        // of {@see exchangeAuthorizationCode()} writes, and
        // fetchToken()/refreshToken() post a secret only when it is non-empty.
        $publicClient = ($data['token_endpoint_auth_method'] ?? null) === 'none';
        $issuedSecret = self::stringFieldOf($data, 'client_secret', 'Registration response');
        $clientSecret = $publicClient ? null : $issuedSecret;

        // RFC 7591 §3.2.1 REQUIRES `client_secret_expires_at` whenever a secret
        // is issued, and its 0 is the server's promise that the secret never
        // expires — so 0 and null (no answer recorded: no secret carried, or a
        // server that omitted the field) are different answers and are kept
        // different. The field used to be read by nobody, which left the stored
        // row unable to tell a non-expiring secret from an unrecorded one.
        $secretExpiry = $data['client_secret_expires_at'] ?? null;
        if ($secretExpiry !== null && !is_numeric($secretExpiry)) {
            throw new \RuntimeException('Registration response carries a non-numeric client_secret_expires_at');
        }

        return [
            'clientId' => $clientId,
            'clientSecret' => $clientSecret ?? '',
            'clientSecretExpiresAt' => ($clientSecret === null || $secretExpiry === null)
                ? null
                : (int) $secretExpiry,
            'registrationAccessToken' => self::stringFieldOf($data, 'registration_access_token', 'Registration response') ?? '',
            // RFC 7592 §3: the per-client management URL. It is the ONLY
            // address a later read/update/delete of this registration may go
            // to — the registration endpoint itself only creates clients — so
            // it is carried onto the stored entry ('' when the server runs no
            // management protocol, which {@see updateRegistration()} refuses).
            'registrationClientUri' => self::stringFieldOf($data, 'registration_client_uri', 'Registration response') ?? '',
        ];
    }

    /**
     * Fetch an access token using the registered client credentials.
     *
     * @param string $tokenUrl The server's token endpoint
     * @param string $clientId The client ID from registration
     * @param string $clientSecret The client secret from registration (may be empty)
     * @param array<string, string> $scopes Requested scopes
     * @return array{accessToken: string, refreshToken: string, expiresIn: int|null}
     *         `expiresIn` is null when the server omitted `expires_in` — see {@see expiresAtFor()}.
     */
    public function fetchToken(
        string $tokenUrl,
        string $clientId,
        string $clientSecret,
        array $scopes = [],
    ): array {
        $body = [
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
        ];

        if ($clientSecret !== '') {
            $body['client_secret'] = $clientSecret;
        }

        if ($scopes !== []) {
            $body['scope'] = implode(' ', $scopes);
        }

        $data = $this->requestJson($tokenUrl, [
            'method' => 'POST',
            'form_params' => $body,
            'headers' => ['Accept' => 'application/json'],
        ]);

        [$accessToken, $expiresIn] = self::tokenFieldsOf($data, 'Token response');

        return [
            'accessToken' => $accessToken,
            'refreshToken' => $data['refresh_token'] ?? '',
            'expiresIn' => $expiresIn,
        ];
    }

    /**
     * Refresh an access token using a refresh token.
     *
     * @param string $tokenUrl The server's token endpoint
     * @param string $clientId The client ID
     * @param string $clientSecret The client secret
     * @param string $refreshToken The refresh token
     * @return array{accessToken: string, refreshToken: string, expiresIn: int|null}
     */
    public function refreshToken(
        string $tokenUrl,
        string $clientId,
        string $clientSecret,
        string $refreshToken,
    ): array {
        $body = [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshToken,
        ];

        if ($clientSecret !== '') {
            $body['client_secret'] = $clientSecret;
        }

        $data = $this->requestJson($tokenUrl, [
            'method' => 'POST',
            'form_params' => $body,
            'headers' => ['Accept' => 'application/json'],
        ]);

        [$accessToken, $expiresIn] = self::tokenFieldsOf($data, 'Refresh response');

        return [
            'accessToken' => $accessToken,
            'refreshToken' => $data['refresh_token'] ?? $refreshToken,
            'expiresIn' => $expiresIn,
        ];
    }

    /**
     * Exchange an authorization code (plus the PKCE verifier that
     * produced the challenge the authorize URL carried) for tokens.
     *
     * The response validation mirrors {@see fetchToken()} exactly: an
     * `access_token` is required, `expires_in` is not (RFC 6749 §5.1 makes it
     * RECOMMENDED, and a missing one comes back as a null `expiresIn` —
     * unknown expiry — instead of failing a login the server granted). The
     * returned `refreshToken` is `''` when the server omitted one, which is
     * legal for authorization-code grants. The caller of a refresh-less entry
     * serves the access token until it expires and then re-runs the browser
     * login; {@see validAuth()} honours that in both arms, rather than
     * calling refresh with an empty token and failing deep in the wire.
     *
     * The secret rides the form body (client_secret_post). Registration
     * advertises client_secret_basic (:56's `token_endpoint_auth_method`),
     * and that mismatch is deliberately NOT "fixed" here: every working
     * request this class makes today — fetchToken, refreshToken — posts the
     * credentials in the body against the same endpoint, so the exchange
     * keeps parity with the POSTURE THAT WORKS rather than the capability
     * string the registration happens to advertise.
     *
     * @param string $tokenUrl The server's token endpoint
     * @param string $clientId The client ID from registration
     * @param string $clientSecret The client secret from registration (may be empty)
     * @param string $code The authorization code from the callback
     * @param string $redirectUri The exact redirect_uri the authorize URL carried
     * @param string $codeVerifier The PKCE verifier whose S256 challenge was sent
     * @return array{accessToken: string, refreshToken: string, expiresIn: int|null, scopes: list<string>}
     */
    public function exchangeAuthorizationCode(
        string $tokenUrl,
        string $clientId,
        string $clientSecret,
        string $code,
        string $redirectUri,
        string $codeVerifier,
    ): array {
        $body = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $clientId,
            'code_verifier' => $codeVerifier,
        ];

        if ($clientSecret !== '') {
            $body['client_secret'] = $clientSecret;
        }

        $data = $this->requestJson($tokenUrl, [
            'method' => 'POST',
            'form_params' => $body,
            'headers' => ['Accept' => 'application/json'],
        ]);

        [$accessToken, $expiresIn] = self::tokenFieldsOf($data, 'Authorization-code response');

        $scope = $data['scope'] ?? '';

        return [
            'accessToken' => $accessToken,
            // An omitted refresh_token is stored as '' — the honest shape of
            // "this entry cannot refresh", which validAuth() reads as a
            // guard rather than as a token to send.
            'refreshToken' => $data['refresh_token'] ?? '',
            'expiresIn' => $expiresIn,
            'scopes' => $scope === '' ? [] : explode(' ', (string) $scope),
        ];
    }

    /**
     * The absolute expiry to store for a token response's `expiresIn`.
     *
     * Null in, null out: a server that omitted `expires_in` did not promise a
     * lifetime, and inventing one would either refresh a token that is still
     * good or keep sending one that is not. `time() + null` would silently
     * store "expires now" instead, so every writer of an entry goes through
     * here.
     */
    public static function expiresAtFor(?int $expiresIn, ?int $now = null): ?int
    {
        return $expiresIn === null ? null : ($now ?? time()) + $expiresIn;
    }

    /**
     * The `access_token` and optional `expires_in` of a token-endpoint reply
     * (RFC 6749 §5.1), shared by all three grants so they cannot drift apart.
     *
     * `access_token` is required and must be a non-empty string: it is sent as
     * a bearer verbatim. `expires_in` is optional — absent or null yields null
     * (unknown expiry) — but when present it must be numeric, because the old
     * `(int)` cast turned a malformed value into "expires at epoch + 0".
     *
     * @param array<string, mixed> $data
     * @return array{0: string, 1: int|null}
     */
    private static function tokenFieldsOf(array $data, string $what): array
    {
        $accessToken = $data['access_token'] ?? null;
        if (!\is_string($accessToken) || $accessToken === '') {
            throw new \RuntimeException("{$what} missing access_token");
        }

        $expiresIn = $data['expires_in'] ?? null;
        if ($expiresIn !== null && !is_numeric($expiresIn)) {
            throw new \RuntimeException("{$what} carries a non-numeric expires_in");
        }

        return [$accessToken, $expiresIn === null ? null : (int) $expiresIn];
    }

    /**
     * A string member of a registration or registration-update response.
     *
     * Absent, or present as JSON null, reads as null: that is the caller's
     * "the server does not run this" default, and it is what keeps a plain
     * RFC 7591-only issuer working exactly as it always did. A member that IS
     * there and is not a string is refused — coercing server-authored
     * credential material to '' loses the credential without a word, and the
     * login then dies at the NEXT endpoint with an error that names nothing.
     *
     * @param array<string, mixed> $data
     */
    private static function stringFieldOf(array $data, string $field, string $what): ?string
    {
        if (!\array_key_exists($field, $data) || $data[$field] === null) {
            return null;
        }

        if (!\is_string($data[$field])) {
            throw new \RuntimeException("{$what} field {$field} is not a string");
        }

        return $data[$field];
    }

    /**
     * Persist auth data for a server to the auth file.
     *
     * Only $serverUrl's row is replaced: the rest of the file is whatever is on
     * disk under the lock, NOT this object's cache — see the class doc-block.
     *
     * @param string $serverUrl The server's URL (used as key)
     * @param AuthEntry $entry The auth entry to persist
     */
    public function saveAuth(string $serverUrl, AuthEntry $entry): void
    {
        $this->mutateAuthFile(static function (array $raw) use ($serverUrl, $entry): array {
            $raw[$serverUrl] = $entry->toArray();
            return $raw;
        });
    }

    /**
     * Load all auth entries from the auth file.
     *
     * Memoized, but only for as long as the file on disk is the one the memo
     * was decoded from: a long-lived TUI must see a login or a token rotation
     * another process published, or it keeps sending (and refreshing with) a
     * token that process already replaced. Every write here publishes a new
     * inode by rename(), so the stat compare is one syscall per call and the
     * file is re-decoded only when it actually changed.
     *
     * A present-but-unparseable file reads as no credentials, as it always
     * has: a broken file must cost a login, not the session. The WRITE path
     * refuses that same file instead ({@see mutateAuthFile()}).
     *
     * @return array<string, AuthEntry>
     */
    public function loadAuth(): array
    {
        $signature = $this->fileSignature();
        if ($signature === null) {
            $this->authCache = null;
            $this->authCacheSignature = null;
            return [];
        }

        if ($this->authCache !== null && $signature === $this->authCacheSignature) {
            return $this->authCache;
        }

        $raw = $this->readRawAuth();
        if ($raw === null) {
            return [];
        }

        $this->authCache = $this->decodeEntries($raw);
        $this->authCacheSignature = $signature;
        return $this->authCache;
    }

    /**
     * Get an auth entry for a server, auto-refreshing if within the buffer window.
     *
     * Nothing is ever written before a token exchange has SUCCEEDED: the store
     * is changed only by {@see refreshGuarded()}, after the token endpoint
     * answered with a usable token. A failed refresh throws and leaves the
     * stored entry exactly as it was.
     *
     * An entry with no `expiresAt` (the server omitted `expires_in`) has an
     * unknown lifetime and is served as-is: there is no deadline to refresh
     * ahead of. Re-running login replaces it.
     *
     * @param string $serverUrl The server URL
     * @param string $tokenUrl The token endpoint for refresh
     * @return AuthEntry|null The valid auth entry, or null if none exists
     * @throws \RuntimeException When the entry is expired and cannot be renewed
     *                           without the user, or a refresh fails
     */
    public function validAuth(string $serverUrl, string $tokenUrl): ?AuthEntry
    {
        $authData = $this->loadAuth();
        $entry = $authData[$serverUrl] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry->isExpired()) {
            if ($entry->refreshToken === '') {
                // Audit MCP-8: this arm used to "re-register" — a body-less PUT
                // to the registration ENDPOINT (RFC 7592 updates go to the
                // per-client registration_client_uri, with full metadata),
                // then SAVE an entry whose access token was the client id with
                // no expiry, then try a client_credentials grant that an
                // authorization-code client (what `mcp auth login` makes) is
                // normally refused. When that grant failed, the never-expiring
                // bogus bearer stayed on disk and every later request sent it.
                //
                // There is no grant to guess here. Updating a registration
                // never issues an access token, client_credentials belongs to
                // a different client shape, and a fresh authorization code
                // needs the human in the browser — which a request path must
                // never launch (see the buffer-window arm below). So the honest
                // answer is to stop, leave the stored entry untouched, and name
                // the command that renews it.
                throw new \RuntimeException(
                    "The stored OAuth login for {$serverUrl} has expired and the server issued no refresh token, "
                    . 'so it cannot be renewed automatically. '
                    . "Re-run `candy-code mcp auth login {$serverUrl}` to sign in again "
                    . "(or `/mcp add {$serverUrl}` in the TUI if it was registered that way)."
                );
            }

            return $this->refreshGuarded($serverUrl, $entry, $tokenUrl);
        }

        if ($entry->expiresAt !== null && $entry->expiresAt - time() < self::TOKEN_EXPIRY_BUFFER_SECONDS) {
            // DEFECT FIX: an authorization-code entry with no
            // refresh_token (legal — RFC 6749 makes the field optional)
            // used to reach refreshToken() here with '' as the token,
            // turning every request inside the buffer window into a doomed
            // wire call whose server error the user saw. An empty refresh
            // token means "cannot refresh", not "refresh with nothing":
            // serve the unexpired entry as-is and let the existing
            // isExpired() arm — earlier in this method — own the eventual
            // expiry: an auth-code entry that expires without a refresh
            // token lands on its throw, which is what tells the user to
            // re-run login (audit MCP-8 replaced the re-registration
            // guess that used to sit there).
            // That arm is deliberately NOT widened to re-run the browser
            // flow: launching a human-in-the-loop prompt from a request
            // path is not something this class should ever do.
            if ($entry->refreshToken === '') {
                return $entry;
            }

            return $this->refreshGuarded($serverUrl, $entry, $tokenUrl);
        }

        return $entry;
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::validAuth()} instead. REMOVED-IN: 2.0.0.
     */
    public function getValidAuth(string $serverUrl, string $tokenUrl): ?AuthEntry { return $this->validAuth($serverUrl, $tokenUrl); }

    /**
     * The server-keyed read path for request-time attachment.
     *
     * Loads the stored entry for a server URL and hands it to
     * {@see validAuth()} using the token endpoint that entry PERSISTS — so a caller holding only the server URL (an
     * {@see HttpMcpServer} composing its request headers) gets the refresh
     * behavior for free, and a rotated token is written back through
     * {@see refreshGuarded()}'s locked save path.
     *
     * A legacy row saved before endpoints were persisted carries an empty
     * tokenUrl: there is nothing to refresh against, so the stored entry is
     * served exactly as-is — if its token has since expired, the server's own
     * 401 is the honest outcome, and re-running `mcp auth add` records the
     * endpoints. This asymmetry is deliberate: inventing an endpoint is worse
     * than a visible rejection.
     *
     * C-MCP-4.c adds the callback-binding verdict. `login` persists the exact
     * loopback `redirect_uri` its grant was registered and exchanged under;
     * a caller that is itself inside a live flow passes that flow's binding as
     * `$currentFlowRedirectUri`, and a stored binding that differs from it
     * answers `null` — the STORED value is the authority, because it is the
     * one the authorization server still remembers for this client. Serving
     * a token earned under a different callback to a flow that cannot receive
     * its completion would strand the grant on a port nobody listens on. Two
     * shapes pass unconstrained: a flow that presents no binding (the
     * request-attach callers hold only the server URL) is today's byte-exact
     * behavior, and a row that persisted no binding — every `add` row, and
     * every `login` row written before this field existed — declared nothing,
     * so it constrains nothing until a re-login declares one.
     *
     * @param string|null $currentFlowRedirectUri The EXACT redirect_uri the
     *     calling flow registered with, or null when the caller is not a
     *     flow and has no binding to check.
     */
    public function validAuthFor(string $serverUrl, ?string $currentFlowRedirectUri = null): ?AuthEntry
    {
        $entry = $this->loadAuth()[$serverUrl] ?? null;

        if ($entry === null) {
            return null;
        }

        if (
            $currentFlowRedirectUri !== null
            && $entry->redirectUri !== ''
            && $entry->redirectUri !== $currentFlowRedirectUri
        ) {
            return null;
        }

        if ($entry->tokenUrl === '') {
            return $entry;
        }

        return $this->validAuth($serverUrl, $entry->tokenUrl);
    }

    /**
     * Update this client's registration at the server (RFC 7592 §2.2).
     *
     * The request goes to the per-client `registration_client_uri` captured at
     * registration (never the registration endpoint, which only creates
     * clients), authenticated with the registration access token, and carries
     * the FULL client metadata: RFC 7592 treats every field the body omits as
     * a request to delete it. `client_id` (and `client_secret`, when one was
     * issued) are added from the stored entry.
     *
     * WHY this is no longer on the token path (audit MCP-8): an update
     * re-describes the client, it never issues an access token, so it cannot
     * revive an expired login — {@see validAuth()} asks for a new login
     * instead. It stays a public operation for changing a registration (say,
     * new redirect URIs), and it touches only the registration fields of the
     * stored row: the tokens on it are carried through as they are on disk.
     *
     * @param string $serverUrl The server whose stored entry to update
     * @param array<string, mixed> $clientMetadata The complete RFC 7591 client metadata
     * @return AuthEntry The stored entry after the update
     */
    public function updateRegistration(string $serverUrl, array $clientMetadata): AuthEntry
    {
        $entry = $this->loadAuth()[$serverUrl] ?? null;
        if ($entry === null) {
            throw new \RuntimeException("No stored registration for {$serverUrl}");
        }

        if ($entry->registrationClientUri === '' || $entry->registrationAccessToken === '') {
            throw new \RuntimeException(
                "The registration for {$serverUrl} carries no registration_client_uri and registration access token, "
                . 'so the server offers no way to update it (RFC 7592). '
                . "Re-run `candy-code mcp auth login {$serverUrl}` to register afresh."
            );
        }

        $body = $clientMetadata;
        $body['client_id'] = $entry->clientId;
        if ($entry->clientSecret !== '') {
            $body['client_secret'] = $entry->clientSecret;
        }

        $data = $this->requestJson($entry->registrationClientUri, [
            'method' => 'PUT',
            'json' => $body,
            'headers' => [
                'Authorization' => "Bearer {$entry->registrationAccessToken}",
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);

        // RFC 7592 §2.2: the server MUST NOT change the client id. A reply
        // naming another client is not this registration, so nothing of it is
        // stored.
        if (($data['client_id'] ?? null) !== $entry->clientId) {
            throw new \RuntimeException('Client update response does not name the registered client_id');
        }

        // The server MAY rotate the secret and the registration token; a
        // member it omits leaves the stored one in place, and a member it sends
        // with the wrong type is refused rather than quietly keeping the old
        // value ({@see stringFieldOf()}). A rotation re-reads the expiry with
        // the secret: RFC 7591 §3.2.1 ships the two together, so the row must
        // not keep the superseded promise for a credential that no longer is.
        $rotatedSecret = self::stringFieldOf($data, 'client_secret', 'Client update response');
        $secretExpiry = $data['client_secret_expires_at'] ?? null;
        if ($secretExpiry !== null && !is_numeric($secretExpiry)) {
            throw new \RuntimeException('Client update response carries a non-numeric client_secret_expires_at');
        }

        // Row 022's verdict binds at BOTH store sites. RFC 7592 §2.2 answers
        // with the metadata the server now holds for this client, so a settled
        // `token_endpoint_auth_method: none` is its current declaration that
        // the client authenticates at the token endpoint with nothing — and
        // then no secret in that reply, rotated or carried over, belongs to a
        // method any request of this class can perform. The row ends as
        // registerClient() leaves a public client: '' carrying no expiry
        // promise for a credential it does not hold. A reply that names no
        // method withdraws no verdict, so the rotation arms below stand.
        $publicClient = ($data['token_endpoint_auth_method'] ?? null) === 'none';

        $changes = [
            'clientSecret' => $publicClient ? '' : ($rotatedSecret ?? $entry->clientSecret),
            'clientSecretExpiresAt' => $publicClient
                ? null
                : ($rotatedSecret === null
                    ? $entry->clientSecretExpiresAt
                    : ($secretExpiry === null ? null : (int) $secretExpiry)),
            'registrationAccessToken' => self::stringFieldOf($data, 'registration_access_token', 'Client update response') ?? $entry->registrationAccessToken,
            'registrationClientUri' => self::stringFieldOf($data, 'registration_client_uri', 'Client update response') ?? $entry->registrationClientUri,
        ];

        $updated = null;
        $this->mutateAuthFile(static function (array $raw) use ($serverUrl, $changes, &$updated): array {
            $row = $raw[$serverUrl] ?? null;
            if (!\is_array($row)) {
                throw new \RuntimeException("The stored registration for {$serverUrl} was removed during the update");
            }

            $raw[$serverUrl] = array_replace($row, $changes);
            $updated = AuthEntry::fromArray($raw[$serverUrl]);
            return $raw;
        });

        return $updated;
    }

    /**
     * Reconstruct an AuthEntry from a refreshed token response. Identity and
     * registration fields carry over from the entry being renewed; only the
     * three token fields come off the wire.
     */
    private static function entryFromRefresh(AuthEntry $entry, array $refreshed): AuthEntry
    {
        return new AuthEntry(
            clientId: $entry->clientId,
            clientSecret: $entry->clientSecret,
            registrationAccessToken: $entry->registrationAccessToken,
            accessToken: $refreshed['accessToken'],
            refreshToken: $refreshed['refreshToken'],
            expiresAt: self::expiresAtFor($refreshed['expiresIn']),
            scopes: $entry->scopes,
            tokenUrl: $entry->tokenUrl,
            registrationUrl: $entry->registrationUrl,
            registrationClientUri: $entry->registrationClientUri,
            redirectUri: $entry->redirectUri,
            clientSecretExpiresAt: $entry->clientSecretExpiresAt,
        );
    }

    /**
     * ISS-093(g): refresh through ONE locked read-check-refresh-save pass.
     *
     * The old sequence judged expiry against this object's (possibly stale)
     * memo, dialed the token endpoint, and only then entered the sidecar lock
     * to save. Two processes racing on the same expiring token therefore BOTH
     * dialed, and on servers that rotate `refresh_token` on use the loser's
     * new row was dead the moment the winner's rotation replaced it — worse,
     * whichever save landed LAST won the file, so the loser could overwrite
     * the winner's row with a refresh token the server had already replaced.
     * The lock now spans the whole pass: the file is re-read fresh inside
     * {@see mutateAuthFile()}, the row is double-checked against the entry we
     * set out to renew, and only an unchanged row permits the dial.
     *
     * A row that changed under us is SERVED, not overwritten: another process
     * renewed it, that is the outcome we wanted anyway, and no request leaves
     * this process. A vanished row (deleted while we held the lock) falls
     * through to a normal refresh — our stored refresh token is still the
     * server's current one for that grant, and re-creating the row from a
     * successful renewal is a better answer than failing an in-flight request
     * over a concurrent `mcp auth remove`.
     *
     * The "a failed refresh leaves the stored entry untouched" contract
     * survives the reshape: `refreshToken()` throwing inside the closure
     * propagates through {@see mutateAuthFile()}, whose finally releases the
     * lock without a byte written.
     *
     * @return AuthEntry the renewed row, or the peer-renewed row found under the lock
     */
    private function refreshGuarded(string $serverUrl, AuthEntry $stale, string $tokenUrl): AuthEntry
    {
        $renewed = null;

        $this->mutateAuthFile(function (array $raw) use ($serverUrl, $stale, $tokenUrl, &$renewed): ?array {
            $fresh = $this->decodeEntries($raw)[$serverUrl] ?? null;

            if ($fresh !== null && ($fresh->accessToken !== $stale->accessToken || $fresh->expiresAt !== $stale->expiresAt)) {
                $renewed = $fresh;
                // "nothing changed" — the file already carries the renewal.
                return null;
            }

            $renewed = self::entryFromRefresh(
                $stale,
                $this->refreshToken($tokenUrl, $stale->clientId, $stale->clientSecret, $stale->refreshToken),
            );

            $raw[$serverUrl] = $renewed->toArray();
            return $raw;
        });

        // mutateAuthFile() only returns after the closure ran (or it threw),
        // and both of the closure's arms above assign $renewed first.
        assert($renewed instanceof AuthEntry);

        return $renewed;
    }

    /**
     * Execute an HTTP request and parse the JSON response, validating it is an array.
     *
     * @param string $url
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function requestJson(string $url, array $options): array
    {
        try {
            $response = $this->httpClient->request(
                $options['method'] ?? 'GET',
                $url,
                // MCP-4 (audit re-run F-1): these legs carry the refresh token,
                // the authorization code, and registration access tokens. A
                // redirect must never move them off the issuer the store is
                // keyed to, so the refusal is FORCED FIRST — a caller's
                // options array can never re-arm Guzzle's follow-by-default.
                ['allow_redirects' => false] + array_diff_key($options, ['method' => true]),
            );

            $body = $response->getBody()->getContents();
            if ($body === '') {
                throw new \RuntimeException("Empty response body from {$url}");
            }

            $data = json_decode($body, true);
            if (!is_array($data)) {
                throw new \RuntimeException("Non-array JSON response from {$url}");
            }

            return $data;
        } catch (GuzzleException $e) {
            // THE CAUSE TRAVELS WITH THE WRAPPER (v4-F20 sweep: last
            // same-shape site found under src/MCP/), message byte-unchanged.
            throw new \RuntimeException("HTTP request to {$url} failed: {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * Clear the cached auth data (forces re-read from disk on next load).
     */
    public function clearCache(): void
    {
        $this->authCache = null;
        $this->authCacheSignature = null;
    }

    /**
     * Delete auth data for a specific server.
     *
     * Same locked read-modify-write as {@see saveAuth()}: removing one server
     * must not resurrect or erase anybody else's row.
     *
     * @param string $serverUrl The server URL to remove
     */
    public function deleteAuth(string $serverUrl): void
    {
        $this->mutateAuthFile(static function (array $raw) use ($serverUrl): ?array {
            if (!\array_key_exists($serverUrl, $raw)) {
                return null;
            }

            unset($raw[$serverUrl]);
            return $raw;
        });
    }

    private function defaultAuthFilePath(): string
    {
        $home = getenv('HOME') ?: (getenv('USERPROFILE') ?: '/tmp');
        return $home . '/.local/share/candy-code/mcp-auth.json';
    }

    /**
     * Apply $mutate to the auth file's CURRENT contents and publish the result.
     *
     * $mutate receives the decoded file read fresh under the exclusive sidecar
     * lock and returns the full map to write, or null for "nothing changed".
     * Rows it does not touch are carried through as raw arrays, never
     * round-tripped through {@see AuthEntry}, so a field a newer build added
     * survives an older build's write.
     *
     * A file that exists but does not decode as a JSON object is REFUSED here,
     * where it used to be overwritten. The old answer was the read path's `[]`
     * used as the merge base, which is not forgiveness but deletion: every
     * credential the file held was gone the moment the write landed, and the
     * user was never told. Refusing names the file, keeps its bytes for the
     * user to repair or remove, and matches the config writer's doctrine
     * (`Bootstrap::userConfigForMerge()`). Our own writes can no longer produce
     * such a file — they are atomic — so it means a hand edit or another tool.
     *
     * @param callable(array<array-key, mixed>): (array<array-key, mixed>|null) $mutate
     */
    /**
     * The library's default guard: an exclusive flock on the sidecar, waiting
     * in slices up to the deadline and failing CLOSED — a writer that cannot
     * get the lock must not rewrite the file under another writer. The release
     * callable unlocks and closes but NEVER unlinks: removing a lock races a
     * writer blocked on the old inode into a new one.
     *
     * @return \Closure(string): callable
     */
    public static function timedFlockGuard(float $deadlineSeconds = 30.0): \Closure
    {
        return static function (string $lockPath) use ($deadlineSeconds): callable {
            $handle = @fopen($lockPath, 'cb+');

            if ($handle === false) {
                throw new \RuntimeException("Could not open lock sidecar: {$lockPath}");
            }

            @chmod($lockPath, 0600);

            $deadline = \microtime(true) + $deadlineSeconds;

            while (!flock($handle, \LOCK_EX | \LOCK_NB)) {
                if (\microtime(true) >= $deadline) {
                    fclose($handle);

                    throw new \RuntimeException("Could not acquire lock sidecar within {$deadlineSeconds}s: {$lockPath}");
                }

                \usleep(50_000);
            }

            return static function () use ($handle): void {
                flock($handle, \LOCK_UN);
                fclose($handle);
            };
        };
    }

    private function mutateAuthFile(callable $mutate): void
    {
        $dir = \dirname($this->authFilePath);
        // Race-safe: a concurrent writer may create it between the two checks.
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Failed to create auth directory: {$dir}");
        }

        $release = ($this->lockGuard)($this->authFilePath . '.lock');

        try {
            $raw = $this->readRawAuth();
            if ($raw === null) {
                throw new \RuntimeException(
                    "Refusing to rewrite {$this->authFilePath}: it exists but is not a readable JSON object "
                    . 'of MCP credentials, and overwriting it would drop every entry it holds. '
                    . 'Repair or remove the file, then retry.'
                );
            }

            $next = $mutate($raw);
            if ($next !== null) {
                // withPermissions() chmods the temp inode BEFORE a payload byte
                // is written, and rename() carries that mode onto the target, so
                // the tokens are never on disk with looser bits than 0600 —
                // the old write chmod'ed only after the bytes had landed.
                AtomicJsonFile::new($this->authFilePath)->withPermissions(0600)->write($next);
                $raw = $next;
            }

            // The memo becomes the merged on-disk state, never "our map plus
            // our one change".
            $this->authCache = $this->decodeEntries($raw);
            $this->authCacheSignature = $this->fileSignature();
        } finally {
            $release();
        }
    }

    // The exclusive SIDECAR lock that serialises mutateAuthFile() comes from
    // the lockGuard seam: the host injects its TimedFileLock-backed guard so the
    // two share exclusivity (rider R6); the library default is timedFlockGuard()
    // below, which never imports anything back from the host. A sidecar, never
    // the auth file itself: every write replaces that file's inode by rename(),
    // so a lock on it would guard a file no longer on disk. Fails CLOSED.

    /**
     * The auth file decoded, `[]` when it is missing or empty (nothing to
     * lose), or null when it exists but is not a JSON object.
     *
     * A non-empty top-level LIST is refused like any other non-object: this
     * file is always keyed by server URL. `[]` itself is accepted because the
     * old writer encoded an empty map that way.
     *
     * @return array<array-key, mixed>|null
     */
    private function readRawAuth(): ?array
    {
        clearstatcache(true, $this->authFilePath);
        if (!file_exists($this->authFilePath)) {
            return [];
        }

        $content = @file_get_contents($this->authFilePath);
        if ($content === false) {
            return null;
        }

        if (trim($content) === '') {
            return [];
        }

        $data = json_decode($content, true);
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return null;
        }

        return $data;
    }

    /**
     * @param array<array-key, mixed> $raw
     * @return array<string, AuthEntry>
     */
    private function decodeEntries(array $raw): array
    {
        $authData = [];
        foreach ($raw as $url => $entry) {
            if (is_array($entry)) {
                $authData[(string) $url] = AuthEntry::fromArray($entry);
            }
        }

        return $authData;
    }

    /**
     * Identity of the file currently at the auth path, or null when none is.
     *
     * Device + inode change on every rename() publish (ours and AtomicJsonFile
     * users'); size, mtime and ctime catch an in-place edit by another tool.
     *
     * @return list<int>|null
     */
    private function fileSignature(): ?array
    {
        clearstatcache(true, $this->authFilePath);
        $stat = @stat($this->authFilePath);
        if ($stat === false) {
            return null;
        }

        return [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']];
    }
}
