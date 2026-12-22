<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Server\Auth\AuthContext;
use SugarCraft\Code\Server\Auth\CookieSessions;
use SugarCraft\Code\Server\Auth\Tickets;
use SugarCraft\Code\Server\ServerConfig;


/**
 * The HTTP half of the transport (Appendix O §8.2, §8.3): health, sign-in,
 * WebSocket tickets and sign-out. Everything a session DOES travels over the
 * WebSocket; these four exist to get a browser onto it safely.
 *
 * - `GET /api/health` — public; `{ok, protocol, web}` and nothing else, so an
 *   unauthenticated prober learns neither the version nor the project root.
 *   `web` is the honest UI-presence flag (D-2): it reports whether the served
 *   root actually carries an `index.html` right now, re-probed per request.
 * - `POST /api/login` — `{"code": …}` (the one-time code from the URL
 *   fragment) or `{"token": …}` (the owner token) for an HttpOnly,
 *   SameSite=Strict session cookie PLUS a `loginSecret` in the JSON body
 *   (ISS-007): the page keeps the secret in localStorage — origin-scoped
 *   where the cookie is not — and {@see AuthMiddleware} requires it on
 *   everything the cookie authenticates. `account` ({@see TokenStore::account()},
 *   also in a ticket's answer) lets a page that was signed out tell whether
 *   the same operator is back, before it hands on what was typed into it. A wrong one counts against the
 *   address; a matching owner token never does (ISS-008).
 * - `POST /api/ticket` — cookie plus login secret only: a single-use,
 *   30-second ticket for `/ws?ticket=…`, bound to that cookie's session.
 * - `POST /api/logout` — ends the cookie session, and with it every
 *   WebSocket that session minted a ticket for (ISS-009).
 * - `POST /api/hooks/{name}` — AUT-6 inbound webhook delivery: secret in the
 *   {@see HookWebhooks::SECRET_HEADER} header, body spliced into the
 *   configured prompt, and the turn admitted through the same background
 *   door `bg.spawn` uses. Mounted only when hooks are configured.
 */
final class ApiController
{
    /**
     * @param \Closure(string, string): void|null $onSessionRevoked the server's hook to close the sockets a revoked session opened, and what they are told
     * @param HookWebhooks|null           $webhooks         AUT-6 delivery handler; null when no hooks are configured — `/api/hooks/…` then falls through to the ordinary 404, which is the default-off mount
     * @param StaticFiles|null            $static           the file server whose UI presence `/api/health` reports; null answers `web: false` (D-2)
     */
    public function __construct(
        private readonly AuthContext $auth,
        private readonly ServerConfig $config,
        private readonly AuthMiddleware $credentials,
        private readonly ?\Closure $onSessionRevoked = null,
        private readonly ?HookWebhooks $webhooks = null,
        private readonly ?StaticFiles $static = null,
    ) {
    }

    /** @return ResponseInterface|PromiseInterface<ResponseInterface> a webhook launch answers when it settles */
    public function __invoke(ServerRequestInterface $request): ResponseInterface|PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $method = $request->getMethod();

        // AUT-6 ahead of the match: a hook name is operator data, not a route
        // table, and an unmounted handler must not change what any other path
        // answers. The 404 for unknown names comes from the handler itself,
        // byte-identical to the default arm below.
        if ($this->webhooks !== null && \str_starts_with($path, ServerConfig::HOOK_ROUTE_PREFIX)) {
            return $this->webhooks->handle(
                $request,
                \substr($path, \strlen(ServerConfig::HOOK_ROUTE_PREFIX)),
                ClientAddress::key(ClientAddress::of($request, $this->config->trustedProxies)),
            );
        }

        return match ($path) {
            '/api/health' => $method === 'GET' || $method === 'HEAD'
                ? Responses::json(200, ['ok' => true, 'protocol' => ServerConfig::PROTOCOL_MAJOR, 'web' => $this->static?->uiAvailable() ?? false])
                : self::methodNotAllowed('GET'),
            '/api/login' => $method === 'POST' ? $this->login($request) : self::methodNotAllowed('POST'),
            '/api/ticket' => $method === 'POST' ? $this->ticket($request) : self::methodNotAllowed('POST'),
            '/api/logout' => $method === 'POST' ? $this->logout($request) : self::methodNotAllowed('POST'),
            default => Responses::error(404, 'not_found', 'no such endpoint'),
        };
    }

    private function login(ServerRequestInterface $request): ResponseInterface
    {
        $body = self::jsonBody($request);
        $code = $body['code'] ?? null;
        $token = $body['token'] ?? null;
        $address = ClientAddress::key(ClientAddress::of($request, $this->config->trustedProxies));

        // ISS-008: the owner token is tested before the lockout gate — this
        // endpoint is the one place the token hides in the BODY, where only
        // the handler can see it, which is why AuthMiddleware lets the whole
        // path through to here. A code never gets spent while locked out; a
        // refusal here strikes and locks like any other failed credential.
        $owner = \is_string($token) && $this->auth->tokens->matches($token);
        if (!$owner) {
            $retry = $this->auth->limiter->retryAfter($address);
            if ($retry > 0) {
                return Responses::error(429, 'rate_limited', 'too many failed sign-ins from this address', ['Retry-After' => (string) $retry]);
            }
        }

        $granted = $owner || (\is_string($code) && $this->auth->loginCodes->consume($code));
        if (!$granted) {
            $this->credentials->strike($address);

            return Responses::error(401, 'unauthorized', 'that login code or token is not valid');
        }

        // ISS-007: the cookie alone is ambient to every port on this host;
        // the secret rides the JSON body, into localStorage, and comes back
        // on every request that wants the cookie's authority.
        $secret = \bin2hex(\random_bytes(32));
        $session = $this->auth->sessions->open($secret);
        // The browser has one sign-in. The one it came with would otherwise
        // outlive "Sign out" in any copy of its cookie, over every restart.
        $former = AuthMiddleware::cookie($request, $this->config->trustedProxies);
        if ($former !== null) {
            $this->end($former, 'this browser signed in again');
        }

        return Responses::json(200, ['ok' => true, 'loginSecret' => $secret, 'account' => $this->auth->tokens->account()], ['Set-Cookie' => $this->cookieHeader($request, $session, CookieSessions::LIFETIME_SECONDS)]);
    }

    private function ticket(ServerRequestInterface $request): ResponseInterface
    {
        $session = $request->getAttribute(AuthMiddleware::ATTR_SESSION);
        if ($request->getAttribute(AuthMiddleware::ATTR_PRINCIPAL) !== 'cookie' || !\is_string($session)) {
            return Responses::error(400, 'cookie_required', 'tickets are for signed-in browsers; other clients authenticate the upgrade directly');
        }

        return Responses::json(
            200,
            ['ticket' => $this->auth->tickets->mint($session), 'expiresInSeconds' => Tickets::TTL_SECONDS, 'account' => $this->auth->tokens->account()],
            // The session slid when it was validated; the cookie slides with it.
            ['Set-Cookie' => $this->cookieHeader($request, $session, CookieSessions::LIFETIME_SECONDS)],
        );
    }

    private function logout(ServerRequestInterface $request): ResponseInterface
    {
        $session = $request->getAttribute(AuthMiddleware::ATTR_SESSION);
        if (\is_string($session)) {
            $this->end($session, 'you have signed out');
        }

        return Responses::json(200, ['ok' => true], ['Set-Cookie' => $this->cookieHeader($request, '', 0)]);
    }

    private function end(string $session, string $reason): void
    {
        $this->auth->sessions->revoke($session);
        // ISS-009: revoking the session must also end what it opened —
        // the sockets keep their principal for life unless someone closes them.
        if ($this->onSessionRevoked !== null) {
            ($this->onSessionRevoked)($session, $reason);
        }
    }

    private function cookieHeader(ServerRequestInterface $request, string $value, int $maxAge): string
    {
        // Port-scoped name (ISS-007): see AuthMiddleware::cookieName() for
        // why the name is hygiene and the login secret is authority. The
        // `__Host-` prefix is adopted there under TLS (D-29, OD-13 flip) —
        // one decision, shared with the reader so name and attribute can
        // never disagree; cleartext keeps the bare name.
        return AuthMiddleware::cookieName($request, $this->config->trustedProxies) . '=' . $value
            . '; Path=/; HttpOnly; SameSite=Strict; Max-Age=' . $maxAge
            . (ClientAddress::isSecure($request, $this->config->trustedProxies) ? '; Secure' : '');
    }

    /**
     * The request body as a JSON object; empty when it is not one. Depth-capped
     * like every client payload (Appendix O §8.7).
     *
     * @return array<string, mixed>
     */
    private static function jsonBody(ServerRequestInterface $request): array
    {
        try {
            $decoded = \json_decode((string) $request->getBody(), true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($decoded) && !\array_is_list($decoded) ? $decoded : [];
    }

    private static function methodNotAllowed(string $allow): ResponseInterface
    {
        return Responses::error(405, 'method_not_allowed', 'method not allowed', ['Allow' => $allow]);
    }
}
