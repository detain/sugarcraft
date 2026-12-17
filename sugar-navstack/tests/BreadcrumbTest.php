<?php

declare(strict_types=1);

namespace SugarCraft\NavStack\Tests;

use SugarCraft\NavStack\{Breadcrumb, NavStack};
use SugarCraft\Core\Util\Width;
use SugarCraft\Mouse\Scanner;
use PHPUnit\Framework\TestCase;

final class BreadcrumbTest extends TestCase
{
    // ─── withScanner() ─────────────────────────────────────────────────────

    public function testWithScannerAttachesScanner(): void
    {
        $scanner = Scanner::new();
        $bc = (new Breadcrumb())->withScanner($scanner);

        // Rendering with a scanner attached should produce zone markers
        $s = new NavStack();
        $s->push('Home')->push('Settings');
        $rendered = $bc->render($s);

        // The scanner should be able to scan this rendered output
        $bc->scan($rendered, 10_000);
        $zone = $bc->hit(1, 1);

        // With scanner attached, rendering wraps crumbs in zone markers
        // so scanning should produce at least one zone
        $this->assertNotNull($zone);
    }

    public function testWithScannerReturnsNewInstance(): void
    {
        $original = new Breadcrumb();
        $scanner = Scanner::new();
        $modified = $original->withScanner($scanner);

        $this->assertNotSame($original, $modified);
    }

    public function testWithScannerNullDetachesScanner(): void
    {
        $bc = (new Breadcrumb())->withScanner(null);
        $s = new NavStack();
        $s->push('Home');

        // Rendering without scanner should produce plain text (no zone markers)
        $rendered = $bc->render($s);
        $this->assertStringNotContainsString("\u{E000}", $rendered);

        // hit() returns null when no scanner is attached
        $zone = $bc->hit(1, 1);
        $this->assertNull($zone);

        // scan() with no scanner is a programming error, not a silent
        // no-op — it would record nothing and every later hit() dead-ends.
        $this->expectException(\LogicException::class);
        $bc->scan($rendered, 10_000);
    }

    // ─── scan() / hit() zone detection ────────────────────────────────────

    public function testScanThenHitDetectsCrumbZone(): void
    {
        $scanner = Scanner::new();
        $bc = (new Breadcrumb())->withScanner($scanner);

        $s = new NavStack();
        $s->push('Root')->push('Child');

        $rendered = $bc->render($s);

        // After rendering, scan the output to register zones
        $bc->scan($rendered, 10_000);

        // hit() should find a zone (crumb-1 for "Child" which is at index 1)
        $zone = $bc->hit(1, 1);
        $this->assertNotNull($zone);
        $this->assertStringContainsString('crumb-', $zone->id);
    }

    public function testScanThenHitReturnsNullOutsideZone(): void
    {
        $scanner = Scanner::new();
        $bc = (new Breadcrumb())->withScanner($scanner);

        $s = new NavStack();
        $s->push('Home')->push('Settings');

        $rendered = $bc->render($s);
        $bc->scan($rendered, 10_000);

        // Coordinates far outside any crumb zone should return null
        $zone = $bc->hit(999, 999);
        $this->assertNull($zone);
    }

    public function testScanReturnsSelfForChaining(): void
    {
        $scanner = Scanner::new();
        $bc = (new Breadcrumb())->withScanner($scanner);

        $s = new NavStack();
        $s->push('A');
        $rendered = $bc->render($s);

        $result = $bc->scan($rendered, 10_000);
        $this->assertSame($bc, $result);
    }

    public function testHitWithoutScannerReturnsNull(): void
    {
        $bc = new Breadcrumb(); // no scanner attached
        $zone = $bc->hit(1, 1);
        $this->assertNull($zone);
    }

    // ─── Rendering integration ─────────────────────────────────────────────

    public function testRenderWithScannerAddsZoneMarkers(): void
    {
        $scanner = Scanner::new();
        $bc = (new Breadcrumb())->withScanner($scanner);

        $s = new NavStack();
        $s->push('One')->push('Two');

        $rendered = $bc->render($s);

        // Zone markers use U+E000/U+E001 private-use sentinels
        $this->assertStringContainsString("\u{E000}", $rendered);
        $this->assertStringContainsString("\u{E001}", $rendered);
    }

    public function testRenderWithoutScannerNoZoneMarkers(): void
    {
        $bc = new Breadcrumb(); // no scanner

        $s = new NavStack();
        $s->push('Plain')->push('Text');

        $rendered = $bc->render($s);

        // Without scanner, no zone markers are added
        $this->assertStringNotContainsString("\u{E000}", $rendered);
    }

    // ─── setSeparator() validation ─────────────────────────────────────────────

    public function testSetSeparatorRejectsEmpty(): void
    {
        $bc = new Breadcrumb();
        $this->expectException(\InvalidArgumentException::class);
        $bc->setSeparator('');
    }

    public function testSetSeparatorRejectsNewline(): void
    {
        $bc = new Breadcrumb();
        $this->expectException(\InvalidArgumentException::class);
        $bc->setSeparator("Home \n Settings");
    }

    // ─── itemRenderer return-type enforcement ─────────────────────────────────

    public function testItemRendererReturningNullFallsBackToTitle(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings');

        $bc = (new Breadcrumb())->setItemRenderer(
            fn($item, $i) => $i === 0 ? null : $item->title
        );

        // Index 0 renderer returns null → should fall back to item's own title
        $result = $bc->render($s);
        $this->assertSame('Home › Settings', $result);
    }

    public function testItemRendererReturningNonStringRejectedAtAssignment(): void
    {
        // NS-17: the smoke call moves the catch from first paint to the
        // misconfiguration itself.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('itemRenderer rejected by smoke call: renderer returned int, expected string|null');
        (new Breadcrumb())->setItemRenderer(
            fn($item, $i) => 42 // invalid: must return string|null
        );
    }

    public function testLazyItemRendererStillThrowsAtRenderTime(): void
    {
        $s = new NavStack();
        $s->push('Home');

        $state = 'ok';
        $bc = (new Breadcrumb())->setItemRenderer(
            static function ($item, $i) use (&$state) {
                return $state;
            }
        );
        // Probe passed ('ok'); the renderer breaks only later — the
        // render-time throw stays as the second line of defense.
        $state = 123;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('itemRenderer must return string|null');
        $bc->render($s);
    }

    // ─── MM-04: itemRenderer return honors the single-row invariant (sugar-navstack-008) ──

    public function testItemRendererNewlineReturnThrowsSingleLine(): void
    {
        // The renderer's raw return is the ONE leg emitted untouched, so
        // before MM-04 it was the only channel that could silently mint a
        // second physical row while the width math and the row-offset
        // geometry all assume one. REFUSED, not folded, in the separator
        // family's vocabulary — the exact message is pinned by name, so a
        // fold or a reworded door reddens here. The gate is render-time
        // (the NS-17 smoke call checks TYPE only, so the lazy-breaker
        // pattern above keeps working): the crumb throws before doRender,
        // leaving the frame untouched.
        $s = new NavStack();
        $s->push('Home')->push('Settings');

        $bc = (new Breadcrumb())->setItemRenderer(
            static fn ($item, $i): string => $i === 1 ? "a\nb" : 'X'
        );

        try {
            $bc->render($s);
            $this->fail('multi-line renderer return accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('itemRenderer return must be single-line', $e->getMessage());
        }
    }

    public function testItemRendererCarriageReturnReturnThrowsSingleLine(): void
    {
        // \r is the other half of the refused class — the separator door
        // matches /[\r\n]/ and this gate reuses that regex, so a lone CR
        // (which a terminal resolves to a row rewrite) throws identically.
        $s = new NavStack();
        $s->push('Home');

        $bc = (new Breadcrumb())->setItemRenderer(static fn (): string => "one\rtwo");

        try {
            $bc->render($s);
            $this->fail('CR-bearing renderer return accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('itemRenderer return must be single-line', $e->getMessage());
        }
    }

    public function testSingleRowStyledRendererReturnPaintsUntouched(): void
    {
        // The untouched leg: a plain single-row styled return passes the
        // gate and paints byte-for-byte — the refusal is scoped to the
        // line-shape class, not to host styling (which the trust split
        // keeps raw).
        $s = new NavStack();
        $s->push('Home');

        $bc = (new Breadcrumb())->setItemRenderer(
            static fn ($item): string => "\x1b[1m" . $item->title . "\x1b[0m"
        );

        $this->assertSame("\x1b[1mHome\x1b[0m", $bc->render($s));
    }

    // ─── Breadcrumb ::new() factory ───────────────────────────────────────────

    public function testNewFactory(): void
    {
        $s = new NavStack();
        $s->push('Home')->push('Settings');

        $this->assertSame(
            (new Breadcrumb())->render($s),
            Breadcrumb::new()->render($s)
        );
    }

    // ─── Truncator, zones, and mixed-title edge cases ─────────────────────────

    public function testBreadcrumbCustomTruncatorViaSetTruncator(): void
    {
        $s = new NavStack();
        $s->push('Very Long Root Navigation Item')
          ->push('Medium Length Parent Item')
          ->push('Current Page Title');

        // Custom truncator '>> ' (distinct from default '… ')
        $bc = (new Breadcrumb())->setTruncator('>> ')->setMaxWidth(25);
        $result = $bc->render($s);

        $this->assertStringContainsString('>> ', $result);
        $this->assertStringNotContainsString('…', $result);
        $this->assertStringContainsString('Current Page Title', $result);
    }

    public function testTruncationWithScannerZoneCountMatchesVisibleCrumbs(): void
    {
        // A title that itself contains the separator (' › ') must map to exactly
        // ONE zone: titles are carried as a list (no string round-trip), so
        // 'A › B' must not split into two crumbs and inflate the zone count.
        $scanner = Scanner::new();
        $s = new NavStack();
        $s->push('A › B')->push('C');

        // Wide enough that BOTH crumbs stay visible (width 'A › B › C' = 9).
        $bc = (new Breadcrumb())->withScanner($scanner)->setMaxWidth(20);
        $rendered = $bc->render($s);
        $bc->scan($rendered, 10_000);

        // Two visible crumbs → exactly two zones (crumb-0, crumb-1), NOT three
        // despite the separator inside 'A › B'. The caller's scanner stays
        // empty — withScanner() copies it — so zones are read via scanner().
        $zones = $bc->scanner()->prefixed('crumb-');
        $this->assertCount(2, $zones);
        $this->assertNotNull($bc->scanner()->get('crumb-0'));
        $this->assertNotNull($bc->scanner()->get('crumb-1'));
        $this->assertNull($bc->scanner()->get('crumb-2'));
        $this->assertCount(0, $scanner->prefixed('crumb-'));
    }

    public function testTruncationWithScannerZoneCountShrinksToVisibleAfterTruncation(): void
    {
        // When truncation drops all but the most-recent crumb, the zone count
        // must shrink to match: exactly one visible crumb → exactly one zone.
        $scanner = Scanner::new();
        $s = new NavStack();
        $s->push('A › B')->push('C');

        // Narrow enough that only 'C' survives (width 'A › B › C' = 9 > 5).
        $bc = (new Breadcrumb())->withScanner($scanner)->setMaxWidth(5);
        $rendered = $bc->render($s);
        $bc->scan($rendered, 10_000);

        $owned = $bc->scanner();
        \assert($owned !== null);
        $this->assertCount(1, $owned->prefixed('crumb-'));
        // Zone ids carry the STACK index, not a renumbered visible index:
        // 'C' is stack item 1, so its zone is crumb-1 even though it renders
        // first (and only) after left-elision.
        $this->assertNotNull($owned->get('crumb-1'));
        $this->assertNull($owned->get('crumb-0'));
    }

    // ─── SEC: control-sequence injection ────────────────────────────────────

    public function testRenderSanitizesControlSequenceInjection(): void
    {
        // Titles reaching render() are user-controlled (Shell::pushDirectory /
        // Url::parse). A raw ANSI sequence + NUL + newline must be neutralized.
        $s = new NavStack();
        $s->push('Home');
        $s->push("Ev\x1b[31mil\x00\nName");

        $rendered = (new Breadcrumb())->render($s);

        $this->assertStringNotContainsString("\x1b", $rendered);
        $this->assertStringNotContainsString("\x00", $rendered);
        $this->assertStringNotContainsString("\n", $rendered);
        $this->assertStringNotContainsString('[31m', $rendered);
        $this->assertStringContainsString('Home', $rendered);
        $this->assertStringContainsString('Evil', $rendered);
    }

    // ─── BUG: setMaxWidth() must be a hard cap on the final segment ──────────

    public function testTruncateEllipsizesFinalSegmentToHonorMaxWidth(): void
    {
        $bc = (new Breadcrumb())->setMaxWidth(10);
        // The most-recent segment alone is far wider than maxWidth; upstream
        // keeps it verbatim (busting the cap), we ellipsis-truncate it.
        $result = $bc->renderTitles(['Home', 'AVeryLongCurrentTitle']);

        // setMaxWidth() is a hard cap on the visible width...
        $this->assertLessThanOrEqual(10, Width::string($result));
        // ...achieved by ellipsis-truncating the final segment.
        $this->assertStringEndsWith('…', $result);
    }

    public function testBreadcrumbTitleContainingSeparatorRendersCorrectly(): void
    {
        // A title equal to 'A › B' with default separator ' › '
        // renders as ONE crumb (not two), post-Step-1 fix.
        $bc = new Breadcrumb();
        $result = $bc->renderTitles(['A › B']);

        // Should be exactly one item, no extra splitting
        $this->assertSame('A › B', $result);
        // Must not be split into 'A' and 'B'
        $this->assertStringNotContainsString('A › B ›', $result);
    }

    // ─── truncateSegment() private method coverage ───────────────────────────

    public function testTruncateSegmentWithZeroBudgetReturnsEmpty(): void
    {
        $bc = new Breadcrumb();
        $reflection = new \ReflectionClass($bc);
        $method = $reflection->getMethod('truncateSegment');
        $method->setAccessible(true);

        // budget = 0 triggers the budget <= 0 early-return
        $result = $method->invoke($bc, 'AnyText', 0);
        $this->assertSame('', $result);
    }

    public function testTruncateSegmentWhenSegmentFitsBudgetReturnsUnmodified(): void
    {
        $bc = new Breadcrumb();
        $reflection = new \ReflectionClass($bc);
        $method = $reflection->getMethod('truncateSegment');
        $method->setAccessible(true);

        // budget = 100 is far larger than 'Hi' width of 2 → early-return at line 235
        $result = $method->invoke($bc, 'Hi', 100);
        $this->assertSame('Hi', $result);
    }

    public function testTruncateSegmentWhenEllipsisFillsBudgetTruncatesHard(): void
    {
        $bc = new Breadcrumb();
        $reflection = new \ReflectionClass($bc);
        $method = $reflection->getMethod('truncateSegment');
        $method->setAccessible(true);

        // '…' is 1 cell wide; budget = 1 means no room for content
        // ellipsisWidth (1) >= budget (1) → hard-cut to budget at line 241
        $result = $method->invoke($bc, 'Hello', 1);
        $this->assertLessThanOrEqual(1, Width::string($result));
    }

    // ─── Elision prefix survives scanner zone-wrapping ───────────────────────

    public function testTruncatorPrefixShownWithoutScanner(): void
    {
        // Polarity 1 of the pair: the plain path builds '… ' + survivors.
        $s = new NavStack();
        $s->push('Alpha')->push('Beta')->push('Gamma');

        $rendered = (new Breadcrumb())->setMaxWidth(12)->render($s);

        $this->assertStringStartsWith('… ', $rendered);
        $this->assertStringContainsString('Gamma', $rendered);
    }

    public function testTruncatorPrefixSurvivesWithScannerAttached(): void
    {
        // Polarity 2 of the pair: the zone-wrapping branch used to REPLACE the
        // prefixed result, silently dropping '… '. It must survive, outside
        // the first zone marker (the ellipsis is not a clickable crumb).
        $s = new NavStack();
        $s->push('Alpha')->push('Beta')->push('Gamma');

        $bc = (new Breadcrumb())->withScanner(Scanner::new())->setMaxWidth(12);
        $rendered = $bc->render($s);

        $this->assertStringStartsWith('… ', $rendered);
        // Strip zone sentinels — the visible text still carries the marker.
        $stripped = \preg_replace('/\x{E000}[^\x{E001}]*\x{E001}/u', '', $rendered);
        $this->assertStringContainsString('… ', (string) $stripped);
        $this->assertStringContainsString('Gamma', (string) $stripped);
    }

    // ─── Zone ids carry the stack index across truncation ────────────────────

    public function testZoneIdsCarryStackIndexAndDispatchLandsOnTheClickedCrumb(): void
    {
        // 'Home › Settings › Display' needs 25 cells; at 12 only Display
        // survives, eliding stack items 0 and 1. Its zone must be crumb-2
        // (its stack index), NOT a renumbered crumb-0 — otherwise the
        // README click recipe (popTo($index)) misroutes silently.
        $s = new NavStack();
        $s->push('Home')->push('Settings')->push('Display');

        $bc = (new Breadcrumb())->withScanner(Scanner::new())->setMaxWidth(12);
        $rendered = $bc->render($s);
        $bc->scan($rendered, 10_000);

        $owned = $bc->scanner();
        \assert($owned !== null);
        $this->assertCount(1, $owned->prefixed('crumb-'));
        $this->assertNotNull($owned->get('crumb-2'));
        $this->assertNull($owned->get('crumb-0'));

        // The '… ' prefix is 2 cells; Display spans the cells after it.
        $zone = $bc->hit(5, 1);
        $this->assertNotNull($zone);
        $this->assertSame('crumb-2', $zone->id);

        // Dispatch exactly as the README recipe documents.
        $this->assertMatchesRegularExpression('/crumb-(\d+)/', $zone->id);
        \preg_match('/crumb-(\d+)/', $zone->id, $m);
        $s->popTo((int) $m[1]);
        $this->assertSame('Display', $s->current()->title);
    }

    // ─── withScanner() copies; the caller's scanner is never aliased ─────────

    public function testWithScannerDoesNotAliasTheCallersScanner(): void
    {
        $caller = Scanner::new();
        $s = new NavStack();
        $s->push('Home')->push('Settings');

        $bc = (new Breadcrumb())->withScanner($caller);
        $rendered = $bc->render($s);
        $bc->scan($rendered, 10_000);

        // Zones land in the breadcrumb's OWN copy, never the caller's instance.
        $this->assertCount(0, $caller->prefixed('crumb-'));
        $owned = $bc->scanner();
        \assert($owned !== null);
        $this->assertNotSame($caller, $owned);
        $this->assertCount(2, $owned->prefixed('crumb-'));
    }

    public function testTwoBreadcrumbsFromOneScannerKeepIndependentZones(): void
    {
        $shared = Scanner::new();
        $s = new NavStack();
        $s->push('Home')->push('Settings')->push('Display');

        $wide  = (new Breadcrumb())->withScanner($shared);                    // no truncation → 3 zones
        $tight = (new Breadcrumb())->withScanner($shared)->setMaxWidth(12);   // only Display  → 1 zone

        $wideOut  = $wide->render($s);
        $tightOut = $tight->render($s);
        $wide->scan($wideOut, 10_000);
        $tight->scan($tightOut, 10_000);

        $this->assertNotSame($wide->scanner(), $tight->scanner());
        $this->assertCount(3, $wide->scanner()->prefixed('crumb-'));
        $this->assertCount(1, $tight->scanner()->prefixed('crumb-'));
        $this->assertNull($tight->scanner()->get('crumb-0'));
        $this->assertNotNull($tight->scanner()->get('crumb-2'));
    }

    public function testScannerAccessorIsNullWhenDetached(): void
    {
        $this->assertNull((new Breadcrumb())->scanner());
        $this->assertNull((new Breadcrumb())->withScanner(Scanner::new())->withScanner(null)->scanner());
    }

    // ─── Remediation contracts (zone-forgery era) ────────────────────────────

    public function testItemRendererOutputPassesThroughRaw(): void
    {
        // A theme's styled string is TRUSTED: the sanitizer runs only on the
        // default title fallback, never over renderer output.
        $bc = (new Breadcrumb())->setItemRenderer(
            static fn ($item): string => "\x1b[32m" . $item->title . "\x1b[0m"
        );
        $out = $bc->render((new NavStack())->push('Home'));

        $this->assertSame("\x1b[32mHome\x1b[0m", $out);
    }

    public function testItemRendererNullFallsBackToSanitizedTitle(): void
    {
        $bc = (new Breadcrumb())->setItemRenderer(static fn ($item): ?string => null);
        $out = $bc->render((new NavStack())->push("Ho\x1b[31mm\u{E000}u\x1b[0m"));

        $this->assertStringNotContainsString("\x1b", $out);
        $this->assertStringNotContainsString("\u{E000}", $out);
        $this->assertStringContainsString('Hom', $out);
    }

    // ─── MM-13: itemRenderer trust-boundary behavioral pins (sugar-navstack-017) ──

    public function testItemRendererReceivesRawHostileTitleBytes(): void
    {
        // Raw-input duty (Breadcrumb class docblock, "a renderer returning
        // user data verbatim is responsible for sanitizing"): the closure
        // receives the NavigationItem whose ->title carries the hostile
        // bytes AS STORED — zone sentinels and CR included. A refactor
        // that pre-sanitizes the input hands the theme laundered data and
        // quietly voids that duty; this pin freezes the bytes at the door.
        $hostile = "Sec\rret\u{E000}crumb-0\u{E001}!";
        $seen    = [];
        $bc = (new Breadcrumb())->setItemRenderer(
            static function ($item) use (&$seen): string {
                $seen[] = $item->title;
                return 'X';
            }
        );
        $seen = []; // reset past the assignment probe (NS-17)

        $out = $bc->render((new NavStack())->push($hostile));

        // The EXACT bytes handed to the renderer callback — raw, unsanitized.
        $this->assertSame([$hostile], $seen);
        // 21 raw bytes vs the sanitizer's 15 (CR collapses to a space, each
        // U+E00x sentinel is 3 UTF-8 bytes the sweep deletes): the length
        // pins the renderer saw the stored title, not its sanitized form.
        $this->assertSame(21, strlen($seen[0]));
        $this->assertStringContainsString("\r", $seen[0]);
        $this->assertStringContainsString("\u{E000}crumb-0\u{E001}", $seen[0]);
        // And the renderer's return is what paints (single crumb, no zones).
        $this->assertSame('X', $out);
    }

    public function testRendererAnsiReachesPaintedOutputUntouched(): void
    {
        // The no-re-sanitize path (doRender() consumes the titles the
        // renderer already produced): a theme's SGR must survive from the
        // callback return to the painted bytes untouched. Post-sanitizing
        // the output would strip exactly the styling a theme exists to add.
        $bc = (new Breadcrumb())->setItemRenderer(
            static fn ($item): string => "\x1b[1;38;5;204m" . $item->title . "\x1b[0m"
        );

        $out = $bc->render((new NavStack())->push('Home'));

        $this->assertSame("\x1b[1;38;5;204mHome\x1b[0m", $out);
        $this->assertStringContainsString("\x1b[1;38;5;204m", $out);
        // Width math strips SGR before measuring, so the styled crumb still
        // pays exactly 4 cells — passthrough, not a byte-counting accident.
        $this->assertSame(4, Width::string($out));
    }

    public function testSeparatorAndTruncatorGetDistinctRefusalMessages(): void
    {
        try {
            (new Breadcrumb())->setSeparator("a\nb");
            $this->fail('multiline separator accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('single-line', $e->getMessage());
        }
        try {
            (new Breadcrumb())->setSeparator('');
            $this->fail('empty separator accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('non-empty', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        (new Breadcrumb())->setTruncator("…\r");
    }

    public function testEmptyTruncatorIsAnAllowedSilentMarker(): void
    {
        $bc = (new Breadcrumb())->setTruncator('')->setMaxWidth(7);
        $out = $bc->renderTitles(['alpha', 'beta', 'gammagamma']);

        // No throw, cap honored; the lone survivor ellipsizes into the budget.
        $this->assertSame('gammag…', $out);
    }

    // ─── NS-01: cell-exact width doctrine (kills the false SGR-byte claim) ───

    public function testStyledAndPlainTrailsElideIdentically(): void
    {
        // The flipped doctrine, executably: width math strips SGR bytes
        // first, so a themed trail keeps the SAME surviving crumbs at the
        // same cap as the unstyled one — it does NOT "elide earlier".
        $stack = (new NavStack())->push('Home')->push('Settings')->push('Display');

        $plain  = (new Breadcrumb())->setMaxWidth(20)->render($stack);
        $styled = (new Breadcrumb())
            ->setMaxWidth(20)
            ->setItemRenderer(static fn ($item, int $i): string => "\x1b[31m" . $item->title . "\x1b[0m")
            ->render($stack);

        // Both elide to the same visible set: strip the styling and the
        // plain render is recovered byte-for-byte (survivor parity).
        $this->assertSame($plain, \preg_replace('/\x1b\[[0-9;]*m/', '', $styled));
        // And at a cap that genuinely forces elision the SAME holds.
        $plainTight  = (new Breadcrumb())->setMaxWidth(17)->render($stack);
        $styledTight = (new Breadcrumb())
            ->setMaxWidth(17)
            ->setItemRenderer(static fn ($item, int $i): string => "\x1b[31m" . $item->title . "\x1b[0m")
            ->render($stack);
        $this->assertSame($plainTight, \preg_replace('/\x1b\[[0-9;]*m/', '', $styledTight));
        $this->assertStringStartsWith('… ', $plainTight, 'the tight cap must really elide');
    }

    public function testCutCrumbLosesInteriorStylingByteHonesty(): void
    {
        // Documented caveat (trust-split exception): when the cap forces a
        // CUT, the survivor is a plain byte-prefix — interior SGR bytes do
        // not survive truncate(). Pin so the docblock cannot drift.
        $bc = (new Breadcrumb())
            ->setMaxWidth(4)
            ->setItemRenderer(static fn ($item, int $i): string => "\x1b[31mabcdef\x1b[0m");
        $out = $bc->render((new NavStack())->push('Home'));

        $this->assertStringNotContainsString("\x1b", $out, 'a cut crumb must not carry escape bytes');
        $this->assertSame(4, Width::string($out));
        $this->assertSame('abc…', $out);
    }

    /**
     * NS-11: renderTitles() enforces the ingest size bound now — the one
     * asymmetry vs the constructor that REMAINS (and is documented) is
     * blank refusal: this is the raw-list channel, and a whitespace
     * crumb still pays its cells.
     */
    public function testRenderTitlesRefusesOversizedTitleLikeTheConstructor(): void
    {
        $bc = new Breadcrumb();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('renderTitles() title 1 exceeds 65536 bytes');
        $bc->renderTitles(['ok', str_repeat('x', 65537)]);
    }

    public function testRenderTitlesAcceptsTitleAtTheBound(): void
    {
        $bc  = new Breadcrumb();
        $out = $bc->renderTitles([str_repeat('y', 65536)]);

        $this->assertStringContainsString(str_repeat('y', 65536), $out);
        $this->assertSame([0], $bc->visibleIndices());
    }

    public function testRenderTitlesRendersWhitespaceCrumbPayingItsCells(): void
    {
        $bc = new Breadcrumb();
        // Tab collapses to a space by the title sweep; the blank crumb is
        // NOT refused (deliberate asymmetry vs NavigationItem's blank
        // refusal) and it consumes its 4 cells between the separators.
        $out = $bc->renderTitles(['Alpha', "  \t ", 'Beta']);

        $this->assertSame('Alpha ›      › Beta', $out);
        $this->assertSame([0, 1, 2], $bc->visibleIndices());
    }

    // ─── NS-16: focus visibility ─────────────────────────────────────────────

    public function testTwoArgItemRendererClosuresKeepWorkingWithFocus(): void
    {
        $seen  = [];
        $stack = (new NavStack())->push('A')->push('B')->push('C');
        $bc    = (new Breadcrumb())->setItemRenderer(
            // Exactly TWO parameters: the third focus argument must be
            // silently tolerated by PHP (the back-compat contract).
            function ($item, $i) use (&$seen): ?string {
                $seen[] = $i;
                return 'T' . $i;
            }
        );
        $seen = []; // reset past the assignment probe (NS-17)
        $bc->setFocusedIndex(1);

        $this->assertSame('T0 › T1 › T2', $bc->render($stack));
        $this->assertSame([0, 1, 2], $seen);
        $this->assertSame(1, $bc->focusedIndex());
    }

    public function testFocusedSurvivorSeesTrueExactlyOnce(): void
    {
        $flags = [];
        $stack = (new NavStack())->push('A')->push('B')->push('C');
        $bc    = (new Breadcrumb())->setItemRenderer(
            static function ($item, $i, bool $focused = false) use (&$flags): ?string {
                $flags[] = $focused;
                return $focused ? 'SEL' : 'x';
            }
        );
        $flags = []; // reset past the assignment probe (NS-17)
        $bc->setFocusedIndex(1);

        $this->assertSame('x › SEL › x', $bc->render($stack));
        $this->assertSame([false, true, false], $flags);
        $this->assertSame(1, $bc->focusedIndex());
    }

    public function testFocusOffTheVisibleSetIsTreatedAsNull(): void
    {
        $flags = [];
        $stack = (new NavStack())->push('Alpha')->push('Bravo')->push('Charlie')->push('Delta');
        $bc    = (new Breadcrumb())
            ->setMaxWidth(20)
            ->setItemRenderer(static function ($item, $i, bool $focused = false) use (&$flags): ?string {
                $flags[] = [$i, $focused];
                return $focused ? 'SEL' : $item->title;
            });
        $flags = []; // reset past the assignment probe (NS-17)
        $bc->setFocusedIndex(0);

        // The renderer still runs for every stack item (the flag marks the
        // intent), but the focused crumb is elided by the width math — so
        // NOTHING painted carries the selection and the accessor is null.
        $this->assertSame('… Charlie › Delta', $bc->render($stack));
        $this->assertSame([[0, true], [1, false], [2, false], [3, false]], $flags);
        $this->assertSame([2, 3], $bc->visibleIndices());
        $this->assertNull($bc->focusedIndex());

        // A negative index is simply never a survivor — same clamp, no throw.
        $bc->setFocusedIndex(-1);
        $this->assertStringNotContainsString('SEL', $bc->render($stack));
        $this->assertNull($bc->focusedIndex());
    }

    public function testNoFocusSetMeansEveryCrumbFalse(): void
    {
        $flags = [];
        $stack = (new NavStack())->push('A')->push('B');
        $bc    = (new Breadcrumb())->setItemRenderer(
            static function ($item, $i, bool $focused = false) use (&$flags): ?string {
                $flags[] = $focused;
                return 'x';
            }
        );
        $flags = []; // reset past the assignment probe (NS-17)

        $this->assertStringNotContainsString('SEL', $bc->render($stack));
        $this->assertSame([false, false], $flags);
        $this->assertNull($bc->focusedIndex());
    }

    public function testStackFreeRendersNeverCarryFocus(): void
    {
        $bc = new Breadcrumb();
        $bc->setFocusedIndex(0);
        $bc->renderTitles(['A', 'B']);
        $this->assertNull($bc->focusedIndex(), 'renderTitles has no renderer path — intent cannot be reflected');

        $bc->render(new NavStack()); // empty stack
        $this->assertNull($bc->focusedIndex());
    }

    /**
     * NS-19: the right-to-left running-sum rewrite of truncate() must make
     * EXACTLY the same keep/elide decisions as the old O(n^2) whole-string
     * loop — same survivors, same suffix boundary — across plain, empty,
     * accented, CJK and balanced-SGR titles at every cap, plus a seeded
     * fuzz. The parity property is why the rewrite is byte-safe (zero
     * golden moves); the 10k-stack counts are pinned separately as the
     * complexity-shape anchors quoted in the landing commit.
     */
    public function testTruncateRunningSumMatchesLegacyLoop(): void
    {
        $sep   = ' › ';
        $trunc = '… ';
        $legacy = static function (array $titles, int $cap) use ($sep, $trunc): array {
            $out = [\end($titles)];
            for ($i = \count($titles) - 2; $i >= 0; $i--) {
                $candidate = $trunc . \implode($sep, \array_merge([$titles[$i]], \array_reverse($out)));
                if (Width::string($candidate) <= $cap) {
                    $out[] = $titles[$i];
                } else {
                    break;
                }
            }
            return [\array_reverse($out), \count($out) < \count($titles)];
        };

        $corpus = [
            ['Home', 'Settings', 'Display', 'Sub'],
            ['セクション', '設定', 'A', '日本語テスト'],
            ['Alpha', '', 'Beta', '', 'Gamma'],
            ["\x1b[31mRed\x1b[0m", "\x1b[1mBold Blue\x1b[0m", 'plain', "\x1b[32m項 目\x1b[0m"],
            ['Éclair', 'naïve', '😀 emoji face', 'x'],
        ];
        $mt = new \ReflectionMethod(Breadcrumb::class, 'truncate');

        foreach ($corpus as $titles) {
            foreach ([1, 2, 3, 5, 8, 13, 21, 40, 100, 10_000] as $cap) {
                $bc = new Breadcrumb();
                $bc->setMaxWidth($cap);
                $this->assertSame($legacy($titles, $cap), $mt->invoke($bc, $titles), "cap {$cap} over " . json_encode($titles, JSON_UNESCAPED_UNICODE));
                // The observable path must not trip the hard-cap LogicException either.
                $bc->renderTitles($titles);
            }
        }

        mt_srand(7);
        $pool = ['a', 'ab', 'abc', '', '①', 'カ', "\x1b[31mx\x1b[0m", 'longcrumbname', 'x y'];
        for ($round = 0; $round < 200; $round++) {
            $titles = [];
            for ($n = mt_rand(1, 8); $n > 0; $n--) {
                $titles[] = $pool[mt_rand(0, \count($pool) - 1)];
            }
            $cap = mt_rand(1, 60);
            $bc  = new Breadcrumb();
            $bc->setMaxWidth($cap);
            $this->assertSame($legacy($titles, $cap), $mt->invoke($bc, $titles), 'fuzz ' . json_encode($titles, JSON_UNESCAPED_UNICODE) . " cap {$cap}");
            $bc->renderTitles($titles);
        }
    }

    public function testTruncateComplexityShapeSurvivorAnchors(): void
    {
        $titles = [];
        for ($i = 0; $i < 10_000; $i++) {
            $titles[] = 'Item' . $i;
        }
        foreach ([200_000 => 10_000, 5_000 => 454, 40 => 3] as $cap => $kept) {
            $bc = new Breadcrumb();
            $bc->setMaxWidth($cap);
            $bc->renderTitles($titles);
            $this->assertCount($kept, $bc->visibleIndices(), "survivor count drifted at cap {$cap}");
        }
    }

    // ─── NS-15: empty-trail affordance ─────────────────────────────────────

    public function testEmptyRenderIsByteStableEmptyByDefault(): void
    {
        $bc = new Breadcrumb();
        $this->assertSame('', $bc->render(NavStack::new()));
        $this->assertSame('', $bc->renderTitles([]));
    }

    public function testSetEmptyLabelPaintsThroughTheSanitizerSweep(): void
    {
        $bc = new Breadcrumb();
        $bc->setEmptyLabel("  Ho\u{200B}me  ");

        $this->assertSame('  Home  ', $bc->render(NavStack::new()));
        $this->assertSame('  Home  ', $bc->renderTitles([]));
    }

    public function testEmptyLabelHonoursWidthCapWithoutBreachingIt(): void
    {
        $bc = new Breadcrumb();
        $bc->setEmptyLabel('Alpha Bravo Charlie');
        $bc->setMaxWidth(10);

        // The single pseudo-crumb SURVIVES the cap, so the elision
        // truncator never announces — only the byte-budget cut marker
        // applies (the two vocabularies stay independent, NS-19).
        $this->assertSame('Alpha Bra…', $bc->render(NavStack::new()));

        $bc->setTruncator('[more] ');
        $this->assertSame('Alpha Bra…', $bc->render(NavStack::new()));
    }

    public function testEmptyLabelCarriesNoZones(): void
    {
        $bc = (new Breadcrumb())->withScanner(Scanner::new());
        $bc->setEmptyLabel('Home');

        // Never zone-wrapped: there is no item to dispatch, so the label
        // renders as bare bytes even with a scanner attached.
        $out = $bc->render(NavStack::new());
        $this->assertSame('Home', $out);

        $bc->scan($out, 10_000);
        $this->assertNull($bc->hit(1, 1));
        $this->assertNull($bc->hitItem(NavStack::new(), 2, 1));
        $this->assertSame([], $bc->visibleIndices());
        $this->assertNull($bc->elisionSpan());
    }

    public function testLabelledEmptyRenderClearsStaleGeometry(): void
    {
        $bc = new Breadcrumb();
        $stack = NavStack::new();
        $stack->push('Alpha')->push('Bravo');
        $bc->setMaxWidth(8);
        $this->assertSame('… Bravo', $bc->render($stack));
        $this->assertSame([1], $bc->visibleIndices());

        $bc->setEmptyLabel('Idle');
        $this->assertSame('Idle', $bc->render(NavStack::new()));
        $this->assertSame([], $bc->visibleIndices());
        $this->assertNull($bc->elisionSpan());
    }
}
