<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Auth;

use SugarCraft\Code\Support\Log;

/**
 * The server's credential state, in one place: the owner token, the
 * read-only viewer grants minted from it, the one-time login codes, the
 * cookie sessions, the WebSocket tickets and the failure throttle. Shared by
 * the auth middleware (which checks) and the API (which mints), so the two
 * can never hold different views of who is signed in.
 */
final class AuthContext
{
    private function __construct(
        public readonly TokenStore $tokens,
        public readonly LoginCodes $loginCodes,
        public readonly CookieSessions $sessions,
        public readonly Tickets $tickets,
        public readonly RateLimiter $limiter,
        public readonly ViewerTokens $viewerTokens,
        public readonly OwnerId $ownerId,
    ) {
    }

    /**
     * Re-read the owner token; when it changed, revoke everything minted
     * under the old one — every cookie session, every unspent ticket and
     * login code, and every viewer grant (D-8: rotation nukes all viewer
     * tokens, no orphans) — so a rotation signs every client out at once
     * rather than at the next restart. Answers whether it changed.
     */
    public function reloadToken(): bool
    {
        if (!$this->tokens->reload()) {
            return false;
        }
        $this->sessions->revokeAll();
        $this->tickets->revokeAll();
        $this->loginCodes->revokeAll();
        $this->viewerTokens->revokeAll();

        return true;
    }

    /** @param (\Closure(): float)|null $clock one clock for every expiry */
    public static function new(TokenStore $tokens, ?\Closure $clock = null): self
    {
        return new self(
            $tokens,
            LoginCodes::new($clock),
            CookieSessions::persisted($tokens, $clock),
            Tickets::new($clock),
            RateLimiter::new($clock),
            ViewerTokens::persisted($tokens, $clock, static function (string $line): void { Log::raw($line); }),
            OwnerId::forTokenStore($tokens),
        );
    }
}
