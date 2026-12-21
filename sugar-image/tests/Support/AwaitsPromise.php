<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests\Support;

use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

/**
 * ONE home for the test-side promise await of this package.
 *
 * WHY THIS FILE EXISTS (finding sugar-image-063). Eight private copies of the
 * same loop-driven await had drifted across the suite: the safety timeout was
 * 10.0 in ImageSourceTransportCeilingTest against 5.0 in every copy that had
 * one at all, three copies (AsyncRendererTest, SyncAsyncRendererTest,
 * PacedAsyncRendererTest) carried no timeout and no settled-check — a promise
 * that never settles there returned null in silence instead of failing — and
 * only the SSRF/Ceiling pair had the pre-flight guard. A fix landed in one
 * copy stayed invisible to the other seven: the DuplicatedTestHelperDrift
 * shape, one directory away from its twins.
 *
 * WHY NOT sugar-testing's AsyncResult. The finding named it as the canonical
 * home, but no AsyncResult class exists in sugar-testing — or anywhere in the
 * monorepo — at the time of writing, so adoption would mean first inventing a
 * cross-package test API. The seat's zero-new-dep posture keeps the trait as
 * the default; if AsyncResult ever lands upstream, this file is the single
 * call surface to migrate.
 *
 * The timeout policy is parameterised and every former default survives
 * byte-equal at the call sites: ImageSourceTransportCeilingTest passes its
 * 10.0 explicitly, awaitIdle keeps its 1.0, and the 5.0 default stands where
 * the four guarded copies had it. The three formerly timeout-free copies now
 * take the 5.0 default — for a promise that settles (the only kind these
 * tests await) the pump is token-for-token what it was; the change is confined
 * to the pathological never-settles arm, which fails loud instead of hanging
 * the runner. That is the finding's own fix ("fold the settled-check into one
 * implementation"), not a timing change.
 */
trait AwaitsPromise
{
    /**
     * Run the loop until $promise settles (or a safety timeout fires).
     *
     * Skips Loop::run() entirely when the promise has already settled
     * synchronously (a pre-flight guard rejection settles before the loop
     * runs), so the guard cases return without waiting on the timer.
     *
     * @throws \RuntimeException when the timeout fires before settlement
     * @throws \Throwable the rejection reason, rethrown fail-loud
     */
    protected function awaitPromise(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $resolved = null;
        $rejected = null;
        $settled  = false;

        $promise->then(
            function ($value) use (&$resolved, &$settled): void {
                $resolved = $value;
                $settled  = true;
                Loop::stop();
            },
            function ($reason) use (&$rejected, &$settled): void {
                $rejected = $reason;
                $settled  = true;
                Loop::stop();
            },
        );

        if (!$settled) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        if (!$settled) {
            throw new \RuntimeException('Promise did not settle within timeout');
        }
        if ($rejected !== null) {
            throw $rejected;
        }

        return $resolved;
    }

    /** Let already-queued rejections settle without expecting a resolution. */
    protected function awaitIdle(float $timeout = 1.0): void
    {
        $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($timer);
    }
}
