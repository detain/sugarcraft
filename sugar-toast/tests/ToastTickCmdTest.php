<?php

declare(strict_types=1);

namespace SugarCraft\Toast\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\TickRequest;
use SugarCraft\Toast\Alert;
use SugarCraft\Toast\Toast;
use SugarCraft\Toast\ToastTickMsg;
use SugarCraft\Toast\ToastType;

/**
 * Toast::tickCmd(): a Cmd::tick() for the soonest live expiry while one is
 * pending, null when nothing is waiting to expire.
 */
final class ToastTickCmdTest extends TestCase
{
    private static function request(\Closure $cmd): TickRequest
    {
        $request = $cmd();
        self::assertInstanceOf(TickRequest::class, $request);

        return $request;
    }

    public function testALiveTimedAlertYieldsATickForItsExpiry(): void
    {
        $toast = Toast::new()->push(Alert::new(ToastType::Error, 'Disk full')->withTtl(3.0));

        $cmd = $toast->tickCmd();
        $this->assertInstanceOf(\Closure::class, $cmd);

        $request = self::request($cmd);
        $this->assertGreaterThan(2.5, $request->seconds);
        $this->assertLessThanOrEqual(3.0, $request->seconds);

        $msg = ($request->produce)();
        $this->assertInstanceOf(ToastTickMsg::class, $msg);
        $this->assertSame($toast->nextExpiry(), $msg->at);
    }

    public function testTheTickTargetsTheSoonestOfSeveralAlerts(): void
    {
        $toast = Toast::new()
            ->push(Alert::new(ToastType::Info, 'late')->withTtl(30.0))
            ->push(Alert::new(ToastType::Info, 'soon')->withTtl(2.0));

        $this->assertLessThanOrEqual(2.0, self::request($toast->tickCmd() ?? self::fail('no tick'))->seconds);
    }

    public function testAStaleQueueYieldsAnImmediateZeroTickUntilPruned(): void
    {
        // sugar-toast-032 (chosen shape: immediate 0.0 tick): tickCmd() used
        // to SKIP already-expired entries and answer null once every timed
        // alert had expired — a host driving only this door never learned the
        // stale entries still occupied maxConcurrent slots (the raw queue
        // prunes only on the next write). nextExpiry()/secondsUntilNextExpiry()
        // already surface the past instant / clamp to 0.0; tickCmd() now
        // agrees: a stale queue wakes the host NOW, and null returns only
        // after the prune.
        $toast = Toast::new()->push(Alert::new(ToastType::Info, 'gone')->withTtl(0.01));
        \usleep(30_000);

        $this->assertFalse($toast->hasActiveAlert());

        $cmd = $toast->tickCmd();
        $this->assertInstanceOf(\Closure::class, $cmd, 'a stale-but-unpruned queue must self-heal, not idle');
        $request = self::request($cmd);
        $this->assertSame(0.0, $request->seconds, 'the stale tick fires immediately');
        $this->assertSame($toast->nextExpiry(), ($request->produce)()->at);

        $this->assertNull($toast->pruneExpired()->tickCmd(), 'after the prune, nothing waits to expire');
    }

    public function testAMixedStaleAndLiveQueueTicksAtZeroForTheStaleEntry(): void
    {
        // The dominance leg of the 032 shape: a past expiry is the soonest
        // expiry, so a stale entry parked beside a live one must pull the
        // tick to 0.0 (wake now, prune, self-heal) rather than let the host
        // sleep until the live deadline while the stale entry squats on its
        // maxConcurrent slot. After pruneExpired() the next tick targets the
        // survivor.
        $toast = Toast::new()
            ->push(Alert::new(ToastType::Info, 'stale')->withTtl(0.01))
            ->push(Alert::new(ToastType::Info, 'live')->withTtl(60.0));
        \usleep(30_000);

        $request = self::request($toast->tickCmd() ?? self::fail('no tick'));
        $this->assertSame(0.0, $request->seconds, 'the stale entry dominates the tick');

        $pruned = $toast->pruneExpired();
        $this->assertSame(['live'], \array_map(
            static fn(Alert $a): string => (string) $a->message,
            $pruned->activeAlerts()
        ));
        $this->assertGreaterThan(55.0, self::request($pruned->tickCmd() ?? self::fail('no tick'))->seconds);
    }

    public function testNoTickForAnEmptyPersistentOrDismissedToast(): void
    {
        $this->assertNull(Toast::new()->tickCmd());
        $this->assertNull(Toast::new()->alert(ToastType::Info, 'no duration set')->tickCmd());
        $this->assertNull(Toast::new()->withDuration(5.0)->alert(ToastType::Info, 'x')->cancelAlert(0)->tickCmd());
        $this->assertNull(Toast::new()->withDuration(5.0)->alert(ToastType::Info, 'x')->dismiss()->tickCmd());
    }

    public function testTheInheritedDurationIsTicked(): void
    {
        $toast = Toast::new()->withDuration(5.0)->alert(ToastType::Info, 'x');

        $this->assertGreaterThan(4.0, self::request($toast->tickCmd() ?? self::fail('no tick'))->seconds);
    }
}
