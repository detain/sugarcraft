<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Transport;

use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Server;
use SugarCraft\SshServer\Session;

/**
 * Shared middleware-stack walk owning the library's single promise settle point.
 *
 * The single-settle restructure: before this, every AsyncMiddleware promise was
 * awaited TWICE — once synchronously inside AsyncMiddleware::handle() and again
 * by the transport dispatch hop that received it (findings #43/#48). The
 * middleware chain is now pure async composition: a middleware hands back its
 * promise untouched, and this walk drives exactly one await per hop via
 * {@see PromiseAwait::settle()} — the only call site in `src/`, pinned by
 * PromiseDispatchTest's source census.
 *
 * Cooperative cancellation has two consult points, both deadline-free (no
 * polling timers are armed — the loop is never probed for context state):
 * the per-hop `done()` guard below refuses to START a middleware on a dead
 * context, and the settle entry guard refuses to AWAIT a promise whose
 * context died while its middleware was running (rejections and cancellations
 * alike surface at the dispatch frame, keeping the sync-caller contract that
 * PromiseDispatchTest pins: transport `run()` throws).
 *
 * The walk also ANSWERS: since the 2026-11 audit it returns the status the
 * session ended with, read through {@see Server::resolveStatus()} — the
 * spawned child's code when a spawner ran one, `Server::EXIT_DENIED`
 * when a middleware refused the session or the context died, and `0`
 * when the stack simply had nothing to run. A middleware that stops the
 * chain is either the terminal (a spawner, which records its child's
 * code) or a refusal (which says so with
 * {@see Session::markRefused()}); the walk cannot tell those apart on
 * its own, so it never pretends to.
 *
 * The walk also owns the await CEILING it hands each settle: an operator
 * knob (`Server::withAsyncCeiling()`, stored per transport instance via
 * {@see self::armAsyncCeiling()}, default {@see PromiseAwait::DEFAULT_CEILING_SECONDS})
 * bounds every hop, and the hop's Context deadline moves that bound when
 * one is present (audit 049). A ceiling breach is refusal-shaped: the hop
 * ends through the walk's own error channel — markRefused() +
 * {@see Server::EXIT_DENIED} — instead of a raw RuntimeException stack
 * trace reaching the entry script over the ForceCommand channel. Genuine
 * middleware rejections and context errors keep propagating untouched.
 */
trait DispatchesMiddlewareStack
{
    /**
     * Await ceiling handed to every settle this walk drives, armed once
     * per serve() through {@see self::armAsyncCeiling()}.
     */
    private float $asyncCeiling = PromiseAwait::DEFAULT_CEILING_SECONDS;

    /**
     * Set the await ceiling for the promise hops this walk settles.
     *
     * The Server-side door is `Server::withAsyncCeiling()`; this is the
     * transport seam it lands on, the {@see KeepaliveArming} pattern with
     * one deliberate difference: the method ships on the trait, so both
     * bundled transports carry it without an `implements` clause of their
     * own — PHP traits cannot declare interface implementation (verified
     * parse error on 8.3), and an interface would have pushed an
     * `implements` edit into every transport file. `Server::serve()`
     * therefore probes for the method by name and throws when a custom
     * transport lacks it: a ceiling that cannot be honoured is a
     * configuration error, not a silent default.
     *
     * @throws \InvalidArgumentException when $seconds is not a positive finite number
     */
    public function armAsyncCeiling(float $seconds): void
    {
        if (!\is_finite($seconds) || $seconds <= 0.0) {
            throw new \InvalidArgumentException(\sprintf(
                'asyncCeiling must be a positive finite number of seconds, got %s',
                \var_export($seconds, true),
            ));
        }
        $this->asyncCeiling = $seconds;
    }

    /**
     * @param list<Middleware> $stack
     */
    private function dispatch(Context $ctx, Session $session, array $stack, int $idx): int
    {
        if ($idx >= \count($stack)) {
            return Server::resolveStatus($session);
        }
        if ($ctx->done()) {
            // Nothing was served and nobody was asked: that is a refusal
            // as far as the caller reading `$?` is concerned.
            $session->markRefused();
            return Server::EXIT_DENIED;
        }
        // Audit 045: the walk is one-shot per level. A middleware that
        // calls $next twice (the forgot-return-around-a-loop slip) would
        // run the rest of the stack — and Spawn's terminal child — twice.
        $nextCalled = false;
        $next = function (Context $c, Session $s) use ($stack, $idx, &$nextCalled): void {
            if ($nextCalled) {
                throw new \LogicException(\sprintf(
                    'Middleware %s dispatched $next more than once; the stack walks down at most one level per call',
                    $stack[$idx]::class,
                ));
            }
            $nextCalled = true;
            $this->dispatch($c, $s, $stack, $idx + 1);
        };
        $result = $stack[$idx]->handle($ctx, $session, $next);
        if ($result instanceof \React\Promise\PromiseInterface) {
            try {
                PromiseAwait::settle($result, $this->asyncCeiling, ctx: $ctx);
            } catch (\RuntimeException $e) {
                // Audit 049: a ceiling breach is a refusal, not a crash.
                // The breach is the ONE settle failure this walk answers
                // itself — recognised by the timer error settle() wraps —
                // and it ends through the same channel the done() guard
                // above uses, so the entry script reads EXIT_DENIED where
                // it used to read a stack trace. A middleware rejection
                // that merely happens to chain a TimeoutException is the
                // accepted price of the class test: naming it a refusal
                // still answers 129, and the alternative — a bespoke
                // breach exception — would rewrite the adoption shape
                // PromiseAwaitTest pins (RuntimeException wrapping the
                // timer error). Everything else re-raises verbatim.
                if (!$e->getPrevious() instanceof \React\Promise\Timer\TimeoutException) {
                    throw $e;
                }
                $session->markRefused();
                return Server::EXIT_DENIED;
            }
        } elseif ($result !== null) {
            // Fail-loud at the one place the contract can be enforced:
            // the interface cannot express void|Promise natively (PHP
            // rejects void inside union returns), so a middleware that
            // is not natively typed and hands back a stray value - the
            // accidental `return $next(...)` class of slip - dies here
            // with a named culprit instead of being silently dropped.
            throw new \TypeError(\sprintf(
                '%s::handle() returned %s; a middleware must return nothing or a PromiseInterface.',
                \get_class($stack[$idx]),
                \get_debug_type($result),
            ));
        }

        return Server::resolveStatus($session);
    }
}
