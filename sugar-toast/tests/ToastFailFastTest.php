<?php

declare(strict_types=1);

namespace SugarCraft\Toast\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Toast\{Alert, Action, HistoryLog, Toast, ToastType};

/**
 * Fail-fast refusals: bad config
 * and bad data must die at the door with a descriptive error instead of
 * producing a silently dead notification system, an epoch-1970 invisible
 * alert, a NAN-full progress bar, or a HistoryLog that only explodes later
 * inside a consumer loop.
 */
final class ToastFailFastTest extends TestCase
{
    public function testADurationTypedIntoTheExpiresAtSlotIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('absolute epoch timestamp');
        Toast::new(50)->alert(ToastType::Info, 'hi', 5.0);
    }

    public function testProgressToastRefusesTheSameSlotMixup(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Toast::new(50)->progressToast(ToastType::Info, 'loading', 0.5, 30.0);
    }

    public function testARealPastEpochTimestampStillQueues(): void
    {
        // The guard must refuse duration-shaped numbers, not legitimately
        // expired alerts — every lifecycle test in the suite pushes those.
        $t = Toast::new(50)->alert(ToastType::Info, 'stale', \microtime(true) - 10);
        $this->assertInstanceOf(Toast::class, $t); // accepted at the door; expiry semantics untouched
    }

    public function testNonFiniteExpiresAtIsRefusedAtEveryDoor(): void
    {
        // 004: NAN slips through every comparison, so it cleared the old
        // epoch floor and minted an immortal alert — nextExpiry() answers
        // NAN, pruneExpired() never removes it, and secondsUntilNextExpiry()
        // pins at 0.0, livelocking a host following the documented
        // Cmd::tick recipe. INF is the same silent-immortal outcome.
        foreach ([\NAN, \INF] as $bad) {
            $label = \is_nan($bad) ? 'NAN' : 'INF';
            try {
                Toast::new(50)->alert(ToastType::Info, 'hi', $bad);
                $this->fail("alert() must refuse \$expiresAt {$label}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('NAN/INF', $e->getMessage());
            }
            try {
                Toast::new(50)->progressToast(ToastType::Info, 'p', 0.5, $bad);
                $this->fail("progressToast() must refuse \$expiresAt {$label}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('NAN/INF', $e->getMessage());
            }
            try {
                new Alert(ToastType::Info, 'hi', $bad);
                $this->fail("the Alert constructor must refuse \$expiresAt {$label}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('NAN/INF', $e->getMessage());
            }
        }
    }

    public function testTheAlertConstructorGuardsItsOwnExpiryInvariant(): void
    {
        // 006 parse-don't-validate: the type carrying the invariant enforced
        // it nowhere — a pre-built sub-epoch Alert rode push() straight into
        // the queue, born expired and unrefused.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('duration-shaped');
        new Alert(ToastType::Info, 'hi', 5.0);
    }

    public function testExpiryMethsCannotSmuggleNonFinitePastTheCtorGuard(): void
    {
        // withExpiry()/withExtendedExpiry() resolve microtime + duration and
        // rebuild through mutate() → the constructor leg fires for a
        // non-finite request instead of minting an immortal alert.
        $alert = Alert::new(ToastType::Info, 'x');
        foreach ([\NAN, \INF] as $bad) {
            try {
                $alert->withExpiry($bad);
                $this->fail('withExpiry() must refuse non-finite durations');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('NAN/INF', $e->getMessage());
            }
            try {
                $alert->withExtendedExpiry($bad);
                $this->fail('withExtendedExpiry() must refuse non-finite durations');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('NAN/INF', $e->getMessage());
            }
        }
    }

    public function testEveryRelativeTtlDoorRefusesNonPositiveAndNonFiniteSeconds(): void
    {
        // 002: alert()/progressToast() $ttlSeconds and Alert::withExpiry()/
        // withExtendedExpiry() resolved microtime + $s with no is_finite / >0
        // check — a zero/negative value sailed past the epoch floor (now-5 is
        // still above it) and minted a born-expired alert that queued in
        // silence. The sibling withDuration()/withTtl() doors already refused
        // this shape (bug-005 idiom below); so do these four now, each on the
        // shared Alert::TTL_RULE wording.
        $doors = [
            'alert()' => static fn (float $s): mixed => Toast::new(50)->alert(ToastType::Info, 'gone', ttlSeconds: $s),
            'progressToast()' => static fn (float $s): mixed => Toast::new(50)->progressToast(ToastType::Info, 'p', 0.5, ttlSeconds: $s),
            'withExpiry()' => static fn (float $s): mixed => Alert::new(ToastType::Info, 'x')->withExpiry($s),
            'withExtendedExpiry()' => static fn (float $s): mixed => Alert::new(ToastType::Info, 'x')->withExtendedExpiry($s),
        ];
        foreach ($doors as $name => $door) {
            foreach ([0.0, -1.0, -5.0, -30.0, \NAN, \INF] as $bad) {
                try {
                    $door($bad);
                    $this->fail("{$name} must refuse a non-positive/non-finite ttl of " . \var_export($bad, true));
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringContainsString(Alert::TTL_RULE, $e->getMessage(), $name);
                }
            }
        }
        // Valid shapes stay valid.
        $this->assertNotNull(Toast::new(50)->alert(ToastType::Info, 'ok', ttlSeconds: 5.0));
        $this->assertNotNull(Alert::new(ToastType::Info, 'ok')->withExpiry(5.0));
        $this->assertNotNull(Alert::new(ToastType::Info, 'ok')->withExtendedExpiry(5.0));
    }

    public function testNonPositiveAndNonFiniteDurationAreRefused(): void
    {
        // 005: withDuration(0)/(-1) was accepted — every later alert born
        // expired, nothing rendered, nothing errored, and
        // secondsUntilNextExpiry() pinned at 0.0 until the next write
        // pruned. The sibling knobs already refused this shape; so does
        // this door now.
        foreach ([0.0, -1.0, \NAN, \INF] as $bad) {
            try {
                Toast::new(50)->withDuration($bad);
                $this->fail('withDuration(' . \var_export($bad, true) . ') must throw');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('positive seconds = TTL', $e->getMessage());
            }
        }
        $this->assertNotNull(Toast::new(50)->withDuration(5.0));
        $this->assertNotNull(Toast::new(50)->withDuration(null));
    }

    public function testZeroAndNegativeMaxConcurrentAreRefused(): void
    {
        foreach ([0, -1] as $bad) {
            try {
                Toast::new(50)->withMaxConcurrent($bad);
                $this->fail("withMaxConcurrent({$bad}) must throw");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('silently suppresses', $e->getMessage());
            }
        }
        // Valid shapes stay valid.
        $this->assertNotNull(Toast::new(50)->withMaxConcurrent(1));
        $this->assertNotNull(Toast::new(50)->withMaxConcurrent(null));
    }

    public function testNonFiniteProgressIsRefusedAtEveryDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Alert(ToastType::Info, 'm', null, \NAN);
    }

    public function testInfiniteProgressIsRefusedByWithProgress(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Alert(ToastType::Info, 'm'))->withProgress(\INF);
    }

    public function testFiniteOutOfRangeProgressStillClampsAsDocumented(): void
    {
        // 2026-11-03 policy: only NON-FINITE dies; out-of-range clamping is
        // pinned behaviour elsewhere (AlertTest -5.0 -> 0, ToastProgressTest
        // 1.5 -> full) and stays.
        $this->assertSame(0.0, (new Alert(ToastType::Info, 'm'))->withProgress(-5.0)->progress);
        $this->assertSame(1.0, (new Alert(ToastType::Info, 'm'))->withProgress(1.5)->progress);
    }

    public function testHistoryLogRefusesGarbagePayloads(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HistoryLog(['garbage']);
    }

    public function testHistoryLogRefusesNullEntries(): void
    {
        $alert = new Alert(ToastType::Info, 'ok');
        $this->expectException(\InvalidArgumentException::class);
        new HistoryLog([$alert, null, $alert]);
    }

    public function testHistoryLogRefusesStringKeyedArrays(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HistoryLog(['a' => new Alert(ToastType::Info, 'ok')]);
    }

    public function testHistoryLogAcceptsEmptyAndHonestLists(): void
    {
        $log = new HistoryLog();
        $log = $log->push(new Alert(ToastType::Info, 'filed'), null);
        $this->assertCount(1, $log);
    }

    public function testHistoryLogIsCountable(): void
    {
        $log = new HistoryLog();
        $this->assertInstanceOf(\Countable::class, $log);
        $this->assertSame(0, \count($log));
    }

    // TST-WIDTH: the box-width knobs join the fail-fast family. A typo'd
    // width used to floor silently to a 1-cell box — permanently unreadable,
    // no error, the exact "silently suppresses every alert" shape
    // withMaxConcurrent() already refuses. withMinWidth is the asymmetric
    // sibling: 0 there is the FIXED-WIDTH sentinel, not garbage.
    // st-S04 (sugar-toast-010): the construction door used to be the hole in
    // this family — new Toast(0) silently floored to a 3-cell box. The ctor
    // now shares the withMaxWidth refusal; one width, one message family.

    public function testCtorRefusesZeroAndNegativeWidthSharingTheMaxWidthFamily(): void
    {
        foreach ([0, -1, -640] as $bad) {
            try {
                new \SugarCraft\Toast\Toast($bad);
                $this->fail("new Toast({$bad}) must throw — the ctor door cannot accept what withMaxWidth() refuses");
            } catch (\InvalidArgumentException $e) {
                // Same message family as withMaxWidth(): the helper is the
                // single body, so the ctor cannot drift from the setter.
                $this->assertStringContainsString('positive cells', $e->getMessage());
                $this->assertStringContainsString('1-cell box', $e->getMessage());
                $this->assertStringStartsWith('new Toast() $maxWidth:', $e->getMessage());
            }
        }
    }

    public function testFactoryDoorRefusesNonPositiveWidthToo(): void
    {
        // Toast::new() delegates to the ctor — the refusal must ride through
        // the factory spelling, not just the bare constructor.
        try {
            \SugarCraft\Toast\Toast::new(0);
            $this->fail('Toast::new(0) must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('positive cells', $e->getMessage());
        }
    }

    public function testPositiveCtorWidthStillConstructsAndRenders(): void
    {
        $t = new \SugarCraft\Toast\Toast(30);
        $this->assertStringContainsString('ok', $t->info('ok')->view('', 60, 8));
    }

    public function testWithMaxWidthRefusesNonPositiveNamingSemantics(): void
    {
        foreach ([0, -1, -640] as $bad) {
            try {
                Toast::new()->withMaxWidth($bad);
                $this->fail("withMaxWidth({$bad}) must throw");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('positive cells', $e->getMessage());
                $this->assertStringContainsString('1-cell box', $e->getMessage());
            }
        }
    }

    public function testPositiveMaxWidthAndFixedZeroMinWidthStillWork(): void
    {
        $t = Toast::new(40)->withMaxWidth(20)->withMinWidth(0);
        $this->assertStringContainsString('ok', $t->info('ok')->view('', 60, 8));
    }

    public function testWithMinWidthRefusesOnlyNegativeAndSaysWhy(): void
    {
        try {
            Toast::new()->withMinWidth(-1);
            $this->fail('withMinWidth(-1) must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('FIXED-WIDTH sentinel', $e->getMessage());
            // TST-MINFIT: the message must carry the master-switch truth —
            // 0 holds the full width cap; positives ENGAGE fit-content.
            $this->assertStringContainsString('no fit-content', $e->getMessage());
            $this->assertStringContainsString('positive cells enable fit-content', $e->getMessage());
        }
    }

    public function testCtorAndBothDoorsShareOneExpiryRuleAndWording(): void
    {
        // TST-VALID: both doors kept (friendlier subject), routed through
        // Alert::EXPIRY_RULE so ctor and door messages cannot diverge.
        $messages = [];
        foreach ([
            'ctor' => static fn () => new \SugarCraft\Toast\Alert(\SugarCraft\Toast\ToastType::Info, 'x', 5.0),
            'alert' => static fn () => \SugarCraft\Toast\Toast::new()->alert('info', 'x', 5.0),
            'progress' => static fn () => \SugarCraft\Toast\Toast::new()->progressToast('info', 'x', 0.5, 5.0),
        ] as $door => $call) {
            try {
                $call();
                $this->fail("{$door} accepted a sub-epoch expiry");
            } catch (\InvalidArgumentException $e) {
                $messages[$door] = $e->getMessage();
            }
        }
        foreach ($messages as $door => $message) {
            $this->assertStringContainsString(\SugarCraft\Toast\Alert::EXPIRY_RULE, $message, $door);
            $this->assertStringContainsString('NAN/INF', $message, $door);
        }
        $this->assertStringStartsWith('alert() $expiresAt', $messages['alert']);
        $this->assertStringStartsWith('Alert $expiresAt', $messages['ctor']);
    }
}
