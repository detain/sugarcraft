<?php

declare(strict_types=1);

namespace SugarCraft\Toast\Tests;

use SugarCraft\Toast\{Alert, HistoryLog, Position, Toast, ToastType};
use PHPUnit\Framework\TestCase;

final class ToastHistoryLogTest extends TestCase
{
    public function testHistoryLogRecordsDismissedAlerts(): void
    {
        $t = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->success('First')
            ->error('Second');

        $dismissed = $t->dismiss();
        $history = $dismissed->history();

        $this->assertCount(2, $history);
        $this->assertSame('First', $history[0]->message);
        $this->assertSame('Second', $history[1]->message);
    }

    public function testDismissReturnsNewInstance(): void
    {
        $t = Toast::new(50)->success('msg');
        $d = $t->dismiss();

        $this->assertNotSame($t, $d);
        $this->assertSame([], $t->history());  // original unchanged
        $this->assertCount(1, $d->history());
    }

    public function testHistoryLogImmutability(): void
    {
        $t1 = Toast::new(50)->success('a')->error('b');
        $t2 = $t1->dismiss();

        $this->assertSame([], $t1->history());
        $this->assertCount(2, $t2->history());
    }

    public function testExpiredAlertsAreRecordedOnDismiss(): void
    {
        // In-step flip (WCAG 2.2.1 recovery accounting, 2026-11-03):
        // dismiss() used to SILENTLY DISCARD expired-but-unpruned alerts — a
        // transient error could expire unseen and leave no recovery trace.
        // Dismissal is an explicit host act, so every queued survivor —
        // expired or not — now rides the history log.
        $t = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->alert(ToastType::Success, 'keep')
            ->alert(ToastType::Error, 'expired', \microtime(true) - 1);

        $dismissed = $t->dismiss();
        $history = $dismissed->history();

        $this->assertCount(2, $history);
        $this->assertSame('keep', $history[0]->message);
        $this->assertSame('expired', $history[1]->message);
    }

    public function testABornExpiredArrivalIsFiledToHistoryByTheNextWrite(): void
    {
        // sugar-toast-008: an alert already isExpired() at write time used to
        // leave appendBounded()'s expired-on-write prune with zero trace —
        // DropNewest files its refusal and DropOldest files its evictee, so
        // the silent disappearance broke the lib's own "no message vanishes
        // silently" law for the one lossy path that shares its shape (rode the
        // queue, never rendered, history is the only trace). Probe: history 0
        // -> 1 with a follow-up write.
        $t = Toast::new(50)
            ->alert(ToastType::Error, 'gone', \microtime(true) - 1)
            ->success('fresh');

        $history = $t->history();
        $this->assertCount(1, $history, 'the pruned expired arrival is filed exactly once');
        $this->assertSame('gone', $history[0]->message);
        $this->assertSame(['fresh'], \array_map(
            static fn(Alert $a): string => (string) $a->message,
            $t->activeAlerts()
        ), 'the filing is a side effect, not a queue change');
    }

    public function testPruneExpiredAndClearStayUnfiledBulkDiscards(): void
    {
        // The counterpart pin: pruneExpired()/clear() are the explicit
        // bulk-discard doors (their intent IS discarding) and must NOT file —
        // only the opportunistic write-time prune in appendBounded() does.
        $toast = Toast::new(50)->alert(ToastType::Error, 'stale', \microtime(true) - 1);
        $this->assertSame([], $toast->history(), 'the arrival itself files nothing');

        $this->assertSame([], $toast->pruneExpired()->history(), 'pruneExpired() is a bulk discard, not a filing');
        $this->assertSame([], $toast->clear()->history(), 'clear() is a bulk discard, not a filing');
    }

    public function testHistoryLogAll(): void
    {
        $log = new HistoryLog();
        $a1 = new Alert(ToastType::Info, 'one');
        $a2 = new Alert(ToastType::Error, 'two');

        $log2 = $log->push($a1);
        $log3 = $log2->push($a2);

        $this->assertSame([], $log->all());
        $this->assertSame([$a1], $log2->all());
        $this->assertSame([$a1, $a2], $log3->all());
    }

    public function testHistoryLogCount(): void
    {
        $log = new HistoryLog();
        $this->assertSame(0, $log->count());

        $log2 = $log->push(new Alert(ToastType::Info, 'a'));
        $this->assertSame(1, $log2->count());
    }

    public function testDismissedFlagStillWorksWithHistory(): void
    {
        $t = Toast::new(50)->success('msg')->dismiss();
        $bg = "background";

        $this->assertSame($bg, $t->view($bg));
    }

    public function testNewFactorySeedsThroughTheFailFastDoor(): void
    {
        // CONV-03: siblings all ship ::new(); HistoryLog had only the bare
        // ctor. The factory delegates, so the ingress law is identical —
        // an empty seed, a valid list, and a garbage payload each behave
        // exactly as `new self(...)` would.
        $this->assertSame([], HistoryLog::new()->all());
        $alert = new Alert(ToastType::Info, 'seeded');
        $log = HistoryLog::new([$alert]);
        $this->assertSame([$alert], $log->all());
        $this->assertSame(1, $log->count());

        $this->expectException(\InvalidArgumentException::class);
        HistoryLog::new(['not-an-alert']);
    }

    public function testPushAllIsResultEquivalentToTheRepeatedPushLoop(): void
    {
        // sugar-toast-030: dismiss() used to fold an N-alert queue through
        // push() one alert at a time — N whole-list copies. pushAll() must be
        // RESULT-equivalent to that loop under every limit shape the class
        // supports, so the swap is invisible to callers.
        $alerts = [];
        for ($i = 1; $i <= 40; $i++) {
            $alerts[] = new Alert(ToastType::Info, "a{$i}");
        }

        // Keep-everything shape (the withHistoryLimit(null) policy).
        $looped = new HistoryLog();
        foreach ($alerts as $alert) {
            $looped = $looped->push($alert, null);
        }
        $merged = (new HistoryLog())->pushAll($alerts, null);
        $this->assertSame(
            \array_map(fn(Alert $a): string => (string) $a->message, $looped->all()),
            \array_map(fn(Alert $a): string => (string) $a->message, $merged->all()),
            'unbounded pushAll must keep every entry in order, like the loop'
        );
        $this->assertCount(40, $merged->all());

        // Bounded shape: flood past the cap — oldest evicted first.
        $looped = new HistoryLog();
        foreach ($alerts as $alert) {
            $looped = $looped->push($alert, 7);
        }
        $merged = (new HistoryLog())->pushAll($alerts, 7);
        $this->assertSame(
            \array_map(fn(Alert $a): string => (string) $a->message, $looped->all()),
            \array_map(fn(Alert $a): string => (string) $a->message, $merged->all()),
            'bounded pushAll must retain the same newest-7 suffix as the loop'
        );
        $this->assertCount(7, $merged->all());

        // Pre-existing overshoot: an over-cap legacy log (built without a
        // limit, as Toast's history() door permits) meets the same trim
        // timing — the first append trims in the loop, one slice does here.
        $seed = new HistoryLog(\array_slice($alerts, 0, 10));
        $looped = $seed;
        foreach (\array_slice($alerts, 10) as $alert) {
            $looped = $looped->push($alert, 6);
        }
        $merged = $seed->pushAll(\array_slice($alerts, 10), 6);
        $this->assertSame(
            \array_map(fn(Alert $a): string => (string) $a->message, $looped->all()),
            \array_map(fn(Alert $a): string => (string) $a->message, $merged->all())
        );
        $this->assertSame(['a35', 'a36', 'a37', 'a38', 'a39', 'a40'],
            \array_map(fn(Alert $a): string => (string) $a->message, $merged->all()));

        // Empty fold is the loop's zero-iteration case: untouched, and no
        // trim applied even to an over-cap log.
        $this->assertSame($seed, $seed->pushAll([], 2));
        $this->assertCount(10, $seed->pushAll([])->all());

        // Ingress law matches push(): garbage payloads die at the ctor door.
        $this->expectException(\InvalidArgumentException::class);
        (new HistoryLog())->pushAll(['not-an-alert']);
    }
}
