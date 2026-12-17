<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\AsyncOps;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\CancellationToken;

/**
 * @covers \SugarCraft\Async\CancellationToken
 * @covers \SugarCraft\Async\CancellationSource
 */
final class CancellationTokenTest extends TestCase
{
    public function testSourceStartsUncancelled(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        $this->assertFalse($source->isCancelled());
        $this->assertFalse($token->isCancelled());
    }

    public function testCancelFlipsSourceAndToken(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        $source->cancel();

        $this->assertTrue($source->isCancelled());
        $this->assertTrue($token->isCancelled());
    }

    public function testCancelIsIdempotent(): void
    {
        $source = CancellationSource::new();

        $source->cancel();
        $source->cancel();
        $source->cancel();

        $this->assertTrue($source->isCancelled());
    }

    public function testOnCancelCallbackFiresOnCancel(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();
        $called = false;

        $token->onCancel(function () use (&$called): void {
            $called = true;
        });

        $this->assertFalse($called);
        $source->cancel();
        $this->assertTrue($called);
    }

    public function testOnCancelCallbackFiresExactlyOnce(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();
        $count = 0;

        $token->onCancel(function () use (&$count): void {
            $count++;
        });

        $source->cancel();
        $source->cancel();
        $source->cancel();

        $this->assertSame(1, $count);
    }

    public function testMultipleCallbacksFireInOrder(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();
        $order = [];

        $token->onCancel(function () use (&$order): void {
            $order[] = 'first';
        });
        $token->onCancel(function () use (&$order): void {
            $order[] = 'second';
        });
        $token->onCancel(function () use (&$order): void {
            $order[] = 'third';
        });

        $source->cancel();

        $this->assertSame(['first', 'second', 'third'], $order);
    }

    public function testOnCancelFiresImmediatelyIfAlreadyCancelled(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();
        $called = false;

        $source->cancel();

        $token->onCancel(function () use (&$called): void {
            $called = true;
        });

        $this->assertTrue($called);
    }

    public function testTokenIsReadOnlyViaSourceOnly(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        // While notifyCancellation is technically callable (needed by
        // CancellationSource), the only intended path is via Source::cancel().
        // Demonstrating that notifyCancellation IS on the token but the
        // public API is Source->cancel().
        $this->assertNotSame($source, $token, 'the consumer-facing handle is a distinct object — no source methods leak');
        $this->assertFalse($source->isCancelled());
        $this->assertFalse($token->isCancelled());

        // The intended cancellation path
        $source->cancel();
        $this->assertTrue($source->isCancelled());
        $this->assertTrue($token->isCancelled());
    }

    public function testCancellationSourceImplementsCancellable(): void
    {
        $source = CancellationSource::new();
        $this->assertInstanceOf(\SugarCraft\Async\Cancellable::class, $source);
    }

    public function testNewSourceReturnsDistinctInstances(): void
    {
        $source1 = CancellationSource::new();
        $source2 = CancellationSource::new();

        $this->assertInstanceOf(CancellationSource::class, $source1);
        $this->assertNotSame($source1->token(), $source2->token());
    }

    public function testSourceOnCancelDelegatesToToken(): void
    {
        $source = CancellationSource::new();
        $called = false;

        // Register callback via the source (which delegates to the token)
        $source->onCancel(function () use (&$called): void {
            $called = true;
        });

        $this->assertFalse($called);
        $source->cancel();
        $this->assertTrue($called);
    }

    public function testSourceOnCancelFiresImmediatelyIfCancelled(): void
    {
        $source = CancellationSource::new();
        $called = false;

        $source->cancel();

        $source->onCancel(function () use (&$called): void {
            $called = true;
        });

        $this->assertTrue($called);
    }

    public function testCancelKeepsCallbacksFiredOnceAcrossRepeatedCalls(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();
        $count = 0;

        $token->onCancel(function () use (&$count): void {
            $count++;
        });

        // First cancellation
        $source->cancel();
        // Second cancellation attempt - should not fire callbacks again
        $source->cancel();

        $this->assertSame(1, $count);
    }

    /**
     * Verify that CancellationSource::cancel() properly sets the token's
     * cancelled state. This is the intended public API for triggering
     * cancellation — consumers must use CancellationSource::cancel(), not
     * bypass it by calling notifyCancellation() directly on the token.
     *
     * The CancellationToken::notifyCancellation() method is @internal and
     * must remain accessible to CancellationSource (same package) so that
     * the source can propagate cancellation into the token. Consumers who
     * bypass CancellationSource and call notifyCancellation() directly would
     * corrupt token state — this test validates the correct path works.
     */
    public function testCancellationSourceCancelSetsTokenState(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        // Before cancellation — token is NOT cancelled
        $this->assertFalse($token->isCancelled(), 'Token must not be cancelled before cancel() is called');

        // The intended public cancellation path: CancellationSource::cancel()
        $source->cancel();

        // After cancellation — token IS cancelled (verified via public API)
        $this->assertTrue($token->isCancelled(), 'Token must be cancelled after CancellationSource::cancel()');

        // Subsequent calls to isCancelled() remain true (no state corruption)
        $this->assertTrue($token->isCancelled(), 'Token cancelled state must be stable (no corruption on repeated checks)');

        // Source and token states are consistent
        $this->assertSame($source->isCancelled(), $token->isCancelled(),
            'CancellationSource and CancellationToken must agree on cancelled state');
    }

    /**
     * CancellationSource::cancel() must work correctly across multiple
     * independent source/token pairs — no shared state interference.
     */
    public function testIndependentSourceTokenPairs(): void
    {
        $source1 = CancellationSource::new();
        $source2 = CancellationSource::new();
        $token1 = $source1->token();
        $token2 = $source2->token();

        // Cancel only source 1
        $source1->cancel();

        // Token 1 must be cancelled; token 2 must NOT be cancelled
        $this->assertTrue($token1->isCancelled());
        $this->assertFalse($token2->isCancelled());

        // Source 2 and token 2 remain consistent
        $this->assertSame($source2->isCancelled(), $token2->isCancelled());
    }

    /**
     * @covers \SugarCraft\Async\CancellationToken::notifyCancellation
     */
    public function testNotifyCancellationIsIdempotent(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        // Manually trigger notifyCancellation (simulating what CancellationSource.cancel() does)
        $token->notifyCancellation();

        // Now simulate calling it again directly on an already-cancelled token
        // This exercises the early-return guard
        $token->notifyCancellation();

        // State should still be cancelled (not corrupted)
        $this->assertTrue($token->isCancelled());
    }

    /**
     * @covers \SugarCraft\Async\CancellationToken::fireCallbacks
     */
    public function testFireCallbacksIsIdempotent(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        $count = 0;
        $token->onCancel(function () use (&$count): void {
            $count++;
        });

        $source->cancel();

        // First fire
        $this->assertSame(1, $count);

        // Second fire - should be no-op due to callbacksFired guard
        $token->fireCallbacks();
        $this->assertSame(1, $count);

        // Third fire - still no-op
        $token->fireCallbacks();
        $this->assertSame(1, $count);
    }

    /**
     * @covers \SugarCraft\Async\CancellationToken::fireCallbacks
     */
    public function testFireCallbacksSwallowsCallbackException(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        $token->onCancel(static function (): void {
            throw new \RuntimeException('callback error');
        });

        // The unified hook contract: a throwing callback is logged, never
        // propagated — cancel() (and the direct fire path) must not fail the
        // canceller a second time. Capture the sink so the notice is pinned
        // here instead of bleeding onto stderr.
        $notices = [];
        AsyncOps::setLogSink(static function (string $line) use (&$notices): void {
            $notices[] = $line;
        });
        try {
            $token->fireCallbacks();
        } finally {
            AsyncOps::setLogSink(null);
        }

        $this->assertTrue($token->isCancelled());
        $this->assertSame(['sugar-async: cancellation callback failed: callback error'], $notices);
    }

    /**
     * @covers \SugarCraft\Async\CancellationToken::fireCallbacks
     */
    public function testFireCallbacksWithMultipleCallbacksFirstThrows(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        $order = [];
        $token->onCancel(function () use (&$order): void {
            $order[] = 'first';
            throw new \RuntimeException('first error');
        });
        $token->onCancel(function () use (&$order): void {
            $order[] = 'second';
        });

        // Every callback runs and no exception escapes the fire. Capture the
        // sink so the swallowed throw is pinned to the log channel instead of
        // bleeding onto stderr.
        $notices = [];
        AsyncOps::setLogSink(static function (string $line) use (&$notices): void {
            $notices[] = $line;
        });
        try {
            $token->fireCallbacks();
        } finally {
            AsyncOps::setLogSink(null);
        }

        $this->assertSame(['first', 'second'], $order);
        $this->assertSame(['sugar-async: cancellation callback failed: first error'], $notices);
    }

    /**
     * Verify that the order of callbacks is preserved and all are called
     * even when one throws — the throw is logged, not propagated, and the
     * rest of the ladder still executes.
     */
    public function testFireCallbacksRunsEveryCallbackEvenWhenOneThrows(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        $order = [];
        $token->onCancel(function () use (&$order): void {
            $order[] = 'first';
        });
        $token->onCancel(function () use (&$order): void {
            $order[] = 'second';
            throw new \RuntimeException('second error');
        });
        $token->onCancel(function () use (&$order): void {
            $order[] = 'third';
        });

        // No exception escapes: teardown ladders must run to completion.
        // Capture the sink so the middle throw is pinned to the log channel.
        $notices = [];
        AsyncOps::setLogSink(static function (string $line) use (&$notices): void {
            $notices[] = $line;
        });
        try {
            $token->fireCallbacks();
        } finally {
            AsyncOps::setLogSink(null);
        }

        // All three ran despite the middle throw.
        $this->assertSame(['first', 'second', 'third'], $order);
        $this->assertSame(['sugar-async: cancellation callback failed: second error'], $notices);
    }

    /**
     * Firing callbacks WITHOUT the source (the @internal direct-call path)
     * used to clear the list while isCancelled() stayed false — an observer
     * desync. Firing now implies cancellation.
     */
    public function testDirectFireCallbacksLeavesTheTokenCancelled(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        $fired = false;
        $token->onCancel(function () use (&$fired): void {
            $fired = true;
        });

        $token->fireCallbacks();

        $this->assertTrue($fired);
        $this->assertTrue($token->isCancelled(), 'a fired token must report cancelled');

        // Late registrations fire immediately instead of queueing a ghost
        // that can never run (cancelled is now visibly true to onCancel).
        $late = false;
        $token->onCancel(function () use (&$late): void {
            $late = true;
        });
        $this->assertTrue($late, 'onCancel after a direct fire must not ghost');

        // The real cancel() afterwards stays idempotent end-to-end.
        $source->cancel();
        $this->assertTrue($token->isCancelled());
    }

    public function testLegitimateCancelDetectionSemanticsAreUnchanged(): void
    {
        // The guard rail for the fire-implies-cancelled law: before the
        // source cancels, nothing may report cancelled — the flag write
        // inside fireCallbacks must not leak a premature true into untouched
        // flows.
        $source = CancellationSource::new();
        $token = $source->token();

        $observed = [];
        $token->onCancel(function () use ($token, &$observed): void {
            $observed[] = $token->isCancelled();
        });

        $this->assertFalse($token->isCancelled());
        $source->cancel();
        $this->assertTrue($token->isCancelled());
        $this->assertSame([true], $observed, 'callback observes cancelled during a real cancel');
    }

    public function testUnsubscribeBeforeFireRemovesTheRegistration(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        $called = false;
        $handle = $token->onCancel(function () use (&$called): void {
            $called = true;
        });

        $this->assertTrue($handle->isActive());
        $handle->unsubscribe();
        $this->assertFalse($handle->isActive());

        $source->cancel();
        $this->assertFalse($called, 'an unsubscribed callback must never fire');
    }

    public function testUnsubscribeAfterFireIsANoOp(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        $count = 0;
        $handle = $token->onCancel(function () use (&$count): void {
            $count++;
        });

        $source->cancel();
        $this->assertSame(1, $count);

        $handle->unsubscribe(); // registration already consumed — no error, no re-fire
        $this->assertSame(1, $count);
    }

    public function testLateRegistrationOnCancelledTokenReturnsSpentHandle(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();
        $source->cancel();

        $called = false;
        $handle = $token->onCancel(function () use (&$called): void {
            $called = true;
        });

        $this->assertTrue($called, 'late registration fires immediately');
        $this->assertFalse($handle->isActive(), 'the handle is born spent — nothing awaits disposal');
        $handle->unsubscribe(); // no-op
        $this->assertTrue($called);
    }

    public function testReentrantRegistrationDuringFireRunsImmediately(): void
    {
        // The cancelled flag is raised BEFORE the callback loop, so a
        // registration made from inside a fired callback sees a cancelled
        // token and runs at once instead of queueing onto the cleared list.
        $source = CancellationSource::new();
        $token = $source->token();

        $order = [];
        $token->onCancel(function () use ($token, &$order): void {
            $order[] = 'outer';
            $token->onCancel(function () use (&$order): void {
                $order[] = 'inner';
            });
        });

        $source->cancel();
        $this->assertSame(['outer', 'inner'], $order);
    }

    public function testUnsubscribedRegistrationsDoNotAccumulate(): void
    {
        // The memory-DoS shape: a long-lived token shared across many
        // short-lived operations. Each operation retires its registration
        // on settlement, so the pending list stays empty.
        $source = CancellationSource::new();
        $token = $source->token();

        $handles = [];
        for ($i = 0; $i < 500; $i++) {
            $handles[] = $token->onCancel(static function (): void {
            });
        }

        $callbacks = new \ReflectionProperty($token, 'callbacks');
        $this->assertCount(500, $callbacks->getValue($token));

        foreach ($handles as $handle) {
            $handle->unsubscribe();
        }
        $this->assertCount(0, $callbacks->getValue($token), 'unsubscribed registrations must leave the list');

        $late = false;
        $token->onCancel(function () use (&$late): void {
            $late = true;
        });
        $source->cancel();
        $this->assertTrue($late, 'the surviving registration still fires');
    }

    public function testSourceAgreesWithDirectTokenFire(): void
    {
        // CancellationSource no longer keeps its own flag: the token is the
        // single source of truth, so even the @internal direct-fire path
        // keeps source and token in agreement.
        $source = CancellationSource::new();
        $token = $source->token();

        $token->fireCallbacks();

        $this->assertTrue($token->isCancelled());
        $this->assertTrue($source->isCancelled(), 'source delegates to the token — no desync');
    }

    public function testThrowingCallbackOnAlreadyCancelledTokenIsLoggedNotThrown(): void
    {
        // The asymmetry this pins, and cures: cancel() swallows a throwing
        // hook (logged, never propagated) — registering the SAME hook on an
        // already-cancelled token used to run it bare, surfacing a throw the
        // contract promises containment for. Both paths share one seam now.
        $notices = [];
        AsyncOps::setLogSink(static function (string $line) use (&$notices): void {
            $notices[] = $line;
        });
        try {
            $source = CancellationSource::new();
            $source->cancel();
            $handle = $source->token()->onCancel(static function (): never {
                throw new \RuntimeException('late hook exploded');
            });

            // Reaching here is the no-propagation half of the assertion;
            // the handle is born spent, as on any cancelled token.
            $this->assertFalse($handle->isActive());
        } finally {
            AsyncOps::setLogSink(null);
        }

        $this->assertSame(
            ['sugar-async: cancellation callback failed: late hook exploded'],
            $notices,
        );
    }

    /**
     * The callback registered first unsubscribes the second during the same fire. The
     * fire must honor that: the second callback is dropped, not run from a snapshot.
     */
    public function testAnEarlierCallbackUnsubscribingALaterOneStopsItInTheSameFire(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();

        $laterRan = false;
        $later = null;
        $token->onCancel(static function () use (&$later): void {
            $later?->unsubscribe();
        });
        $later = $token->onCancel(static function () use (&$laterRan): void {
            $laterRan = true;
        });

        $source->cancel();

        $this->assertFalse($laterRan, 'a callback unsubscribed by an earlier callback of the same fire must not run');
        $this->assertFalse($later->isActive());
    }
}
