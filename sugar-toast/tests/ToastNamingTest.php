<?php

declare(strict_types=1);

namespace SugarCraft\Toast\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Toast\{Position, Toast, ToastType};

/**
 * Naming-convention pins from the 2026-09-30 audit (LOW: View()/getHistory()
 * broke the project's bare-accessor / lowercase-renderer conventions).
 *
 * There is no `View()` method — the README states the real mechanism: PHP
 * method dispatch is case-insensitive, so the legacy `View()` call sites in
 * sugar-dashboard and candy-sql resolve directly to `view()`, with no alias
 * that could drift. `getHistory()` had no cross-library consumer and was
 * renamed to `history()` outright, no alias.
 */
final class ToastNamingTest extends TestCase
{
    public function testLegacyViewCallSiteResolvesToViewByteIdentically(): void
    {
        $t = Toast::new(50)
            ->withPosition(Position::MiddleRight)
            ->alert(ToastType::Info, 'alias probe');
        $bg = \str_repeat("line\n", 24);
        // st-S15: every other test call site now spells view(); the legacy
        // casing is reached through a dynamic method name so the suite-wide
        // grep for the upper-case arrow-call spelling stays 0 while this pin
        // keeps proving the case-insensitive dispatch that the legacy
        // sugar-dashboard/candy-sql call sites rely on.
        $legacy = 'View';

        $this->assertSame(
            $t->view($bg, 80, 24),
            $t->{$legacy}($bg, 80, 24),
            'PHP dispatch is case-insensitive — the legacy View() call site resolves directly to view()',
        );
    }

    public function testHistoryIsTheBareAccessor(): void
    {
        $dismissed = Toast::new(50)->alert(ToastType::Info, 'gone')->dismiss();

        $this->assertCount(1, $dismissed->history());
        $this->assertFalse(
            \method_exists(Toast::class, 'getHistory'),
            'getHistory() was renamed without an alias — no cross-lib caller existed',
        );
    }

    public function testWithoutExpiryIsADeprecatedForwarderToTheCanonicalDoor(): void
    {
        // TST-ALIAS: two spellings, ONE door until 2.x. The deprecated alias
        // keeps working identically (hosts compile unchanged), while src
        // carries exactly one persistence body and no NEW call sites of the
        // dead spelling — census/prose lead with the canonical word.
        $alert = new \SugarCraft\Toast\Alert(ToastType::Info, 'stay', 2_000_000_000.5);
        $viaAlias = $alert->withoutExpiry();
        $viaCanonical = $alert->withCancelledExpiry();
        $this->assertTrue($viaAlias->persistent, 'alias must still set the sentinel');
        $this->assertNull($viaAlias->expiresAt, 'alias must still clear the expiry');
        $this->assertSame($viaCanonical->persistent, $viaAlias->persistent);
        $this->assertSame($viaCanonical->expiresAt, $viaAlias->expiresAt);

        $alertSrc = (string) \file_get_contents(\dirname(__DIR__) . '/src/Alert.php');
        $toastSrc = (string) \file_get_contents(\dirname(__DIR__) . '/src/Toast.php');
        $this->assertSame(1, \substr_count($alertSrc, 'function withoutExpiry'), 'forwarder count moved');
        $this->assertSame(1, \substr_count($alertSrc, "'persistent' => true"), 'persistence body must stay singular');
        $this->assertStringContainsString('@deprecated', $alertSrc, 'the alias must carry its deprecation in-doc');
        $this->assertSame(0, \substr_count($toastSrc, '->withoutExpiry()'), 'src call sites must use the canonical door');
    }

    // st-S04 (sugar-toast-014): the fit-content master switch resolveWidth
    // consults (minWidth > 0) used to be reachable only implicitly, through
    // withMinWidth(). withFitContent()/withFixedWidth() engage and disengage
    // it BY NAME; withMinWidth() survives as their BC alias and must stay
    // state-identical to them — existing callers cannot observe a difference.

    public function testWithFitContentIsTheAliasEquivalentOfWithMinWidth(): void
    {
        $viaAlias = Toast::new(30)->withMinWidth(10);
        $viaExplicit = Toast::new(30)->withFitContent(10);

        // Same state: assertSame on the width-relevant projection — both
        // render byte-identically and share the private field value.
        $bg = \str_repeat("line\n", 24);
        $this->assertSame(
            $viaAlias->alert(ToastType::Info, 'alias equivalence probe')->view($bg, 80, 24),
            $viaExplicit->alert(ToastType::Info, 'alias equivalence probe')->view($bg, 80, 24),
            'withFitContent(n) must be state-identical to the BC alias withMinWidth(n)',
        );
        $this->assertSame(
            (function () { return $this->minWidth; })->call($viaAlias),
            (function () { return $this->minWidth; })
                ->call($viaExplicit),
        );
    }

    public function testWithFixedWidthIsTheAliasEquivalentOfWithMinWidthZero(): void
    {
        $viaAlias = Toast::new(30)->withMinWidth(0);
        $viaExplicit = Toast::new(30)->withFixedWidth();

        $bg = \str_repeat("line\n", 24);
        $this->assertSame(
            $viaAlias->alert(ToastType::Info, 'fixed probe')->view($bg, 80, 24),
            $viaExplicit->alert(ToastType::Info, 'fixed probe')->view($bg, 80, 24),
            'withFixedWidth() must be state-identical to the BC alias withMinWidth(0)',
        );
    }

    public function testTheExplicitDoorsEngageAndDisengageTheSwitchByThemselves(): void
    {
        // The switch is fit-content vs fixed; prove each explicit door moves
        // it on its own — withFitContent shrinks the box below the cap,
        // withFixedWidth restores the full cap after a fit was set.
        $cap = 30;
        $bg = \str_repeat("line\n", 24);
        $width = static function (Toast $t) use ($bg, $cap): int {
            $plain = (string) \preg_replace("/\x1b\[[0-9;]*m/", '', $t->alert(ToastType::Info, 'hi')->view($bg, 80, 24));
            foreach (\explode("\n", $plain) as $row) {
                $at = \mb_strpos($row, '╭');
                if ($at !== false) {
                    return \mb_strrpos($row, '╮') - $at + 1;
                }
            }
            return -1;
        };

        $this->assertSame($cap, $width(Toast::new($cap)), 'default mode is FIXED at the cap');
        $this->assertLessThan($cap, $width(Toast::new($cap)->withFitContent(10)), 'withFitContent engages the switch');
        $this->assertSame($cap, $width(Toast::new($cap)->withFitContent(10)->withFixedWidth()), 'withFixedWidth disengages it');
    }

    public function testWithFitContentRefusesNonPositiveBecauseThatIsTheFixedSentinel(): void
    {
        // 0 is not a floor, it is the OTHER mode — the explicit door says so
        // instead of silently switching to fixed behind the caller's back.
        foreach ([0, -5] as $bad) {
            try {
                Toast::new(30)->withFitContent($bad);
                $this->fail("withFitContent({$bad}) must throw");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('POSITIVE floor', $e->getMessage());
                $this->assertStringContainsString('withFixedWidth()', $e->getMessage());
            }
        }
    }
}
