<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Middleware;

use React\Promise;
use React\Promise\PromiseInterface;
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware as MiddlewareContract;
use SugarCraft\SshServer\Session;

/**
 * Abstract base for middleware that needs to perform async I/O before
 * delegating to the next handler.
 *
 * Subclasses override {@see handleAsync()} to perform async work
 * (LDAP lookups, OAuth token exchange, database auth, etc.) and
 * return a Promise. When the Promise resolves the chain continues
 * to `$next`. If the Promise rejects, the rejection propagates up
 * and the chain short-circuits.
 *
 * The contract here: this class is a PURE async adapter — `handle()`
 * hands the promise back untouched and never awaits it. The single
 * settle point lives in the transport stack walk
 * ({@see \SugarCraft\SshServer\Transport\DispatchesMiddlewareStack}), which
 * drives the promise to settlement before continuing the chain, so
 * rejections still surface synchronously at dispatch for sync callers.
 *
 * The await is bounded (audit sugar-ssh-server-049): the walk settles it
 * under the server's async ceiling — `Server::withAsyncCeiling()`,
 * default 30 s — or, when the session Context carries one, under the
 * Context deadline, whichever the await lands under. A breach ends the
 * hop refusal-shaped ({@see \SugarCraft\SshServer\Server::EXIT_DENIED},
 * exit 129), not as a stack trace to the entry script; a real LDAP/OAuth
 * hop that legitimately needs a minute should say so with the knob or a
 * deadline instead of inheriting a constant.
 *
 * Usage:
 *
 * ```php
 * final class LdapAuth extends AsyncMiddleware
 * {
 *     public function __construct(private readonly \LdapConnection $ldap)
 *     {
 *     }
 *
 *     protected function handleAsync(Context $ctx, Session $session, callable $next): PromiseInterface
 *     {
 *         return $this->ldap->verify($session->user)->then(
 *             fn () => $next($ctx, $session),
 *             fn (\Throwable $e) => throw new \RuntimeException(
 *                 Lang::t('middleware.async_auth_failed', ['why' => 'ldap']),
 *                 0,
 *                 $e
 *             )
 *         );
 *     }
 * }
 * ```
 *
 * The failure message goes through {@see \SugarCraft\SshServer\Lang}
 * rather than a concatenated English literal: an ssh server answers
 * peers in whatever locale the operator selected, and middleware is
 * part of those answers. The `{why}` slot carries a fixed category
 * string, not `$e->getMessage()`: a middleware rejection surfaces on
 * the ForceCommand channel, and arbitrary internal exception text —
 * paths, backend details — must not ride out to the connecting peer.
 * The detail stays in the chained previous exception, where the entry
 * script's operator (not the client) reads it.
 *
 * The base class declares no constructor, so a subclass constructor does
 * not call `parent::__construct()` — there is nothing to call.
 */
abstract class AsyncMiddleware implements MiddlewareContract
{
    public function handle(Context $ctx, Session $session, callable $next): PromiseInterface
    {
        return $this->handleAsync($ctx, $session, $next);
    }

    /**
     * Perform async work and continue the middleware chain.
     *
     * @param callable(Context, Session): void $next Continue the chain
     * @return Promise\PromiseInterface Resolves when async work is done;
     *                                   the chain proceeds to `$next`.
     *                                   Rejects to short-circuit the chain.
     */
    abstract protected function handleAsync(Context $ctx, Session $session, callable $next): Promise\PromiseInterface;
}
