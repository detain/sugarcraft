<?php

declare(strict_types=1);

namespace SugarCraft\NavStack\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Mouse\Scanner;
use SugarCraft\NavStack\BreadcrumbSettings;
use SugarCraft\NavStack\NavigationItem;

/**
 * P2-5 settings value object: every validation door keeps its exact
 * pre-P2-5 refusal message, defaults match the shipped breadcrumb
 * configuration, and each with* leaves the receiver untouched.
 */
final class BreadcrumbSettingsTest extends TestCase
{
    public function testDefaultsMatchTheShippedBreadcrumbConfiguration(): void
    {
        $s = BreadcrumbSettings::new();

        self::assertSame(' › ', $s->separator);
        self::assertSame('… ', $s->truncator);
        self::assertSame(0, $s->maxWidth);
        self::assertSame('crumb', $s->zonePrefix);
        self::assertSame('', $s->emptyLabel);
        self::assertNull($s->itemRenderer);
        self::assertNull($s->scanner);
    }

    public function testSeparatorDoorKeepsBothRefusalsByteIdentical(): void
    {
        $s = BreadcrumbSettings::new();

        try {
            $s->withSeparator('');
            self::fail('empty separator must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Breadcrumb separator must be non-empty', $e->getMessage());
        }

        try {
            $s->withSeparator("a\nb");
            self::fail('multi-line separator must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Breadcrumb separator must be single-line', $e->getMessage());
        }

        // Zone sentinels are stripped, not refused — and the strip runs
        // before the empty check, so a sentinel-only value hits the
        // non-empty refusal.
        self::expectExceptionMessage('Breadcrumb separator must be non-empty');
        $s->withSeparator("\u{E000}\u{E001}");
    }

    public function testTruncatorStripsSentinelsAndRefusesMultiLine(): void
    {
        $s = BreadcrumbSettings::new();

        self::assertSame('', $s->withTruncator('')->truncator, 'empty truncator stays legal');

        try {
            $s->withTruncator("a\rb");
            self::fail('CR-carrying truncator must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Breadcrumb truncator must be single-line', $e->getMessage());
        }

        self::assertSame('~~', $s->withTruncator("~~\u{E001}")->truncator);
    }

    public function testMaxWidthDoorRefusesNegativesOnly(): void
    {
        $s = BreadcrumbSettings::new();

        try {
            $s->withMaxWidth(-1);
            self::fail('negative cap must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Breadcrumb maxWidth must be >= 0 (0 disables the cap)', $e->getMessage());
        }

        self::assertSame(0, $s->withMaxWidth(0)->maxWidth);
        self::assertSame(42, $s->withMaxWidth(42)->maxWidth);
    }

    public function testZonePrefixDoorEnforcesTheMouseAlphabet(): void
    {
        $s = BreadcrumbSettings::new();
        $message = 'Breadcrumb zone prefix must be non-empty and use only [A-Za-z0-9._:-]';

        foreach (['', 'bad prefix', "x\ty", "\u{E000}"] as $hostile) {
            try {
                $s->withZonePrefix($hostile);
                self::fail('prefix ' . \json_encode($hostile) . ' must throw');
            } catch (\InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }

        self::assertSame('a.b-c_d:1', $s->withZonePrefix('a.b-c_d:1')->zonePrefix);
    }

    public function testRendererDoorKeepsTheNs17SmokeCall(): void
    {
        $s = BreadcrumbSettings::new();

        try {
            $s->withItemRenderer(static fn(): int => 7);
            self::fail('non-string renderer must fail the smoke call');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(
                'itemRenderer rejected by smoke call: renderer returned int, expected string|null',
                $e->getMessage()
            );
        }

        $nullish = static fn(NavigationItem $i, int $n, bool $f): ?string => null;
        self::assertNotNull($s->withItemRenderer($nullish)->itemRenderer);
    }

    public function testScannerLegCarriesTheReferenceAsGiven(): void
    {
        $s     = BreadcrumbSettings::new();
        $scan  = new Scanner();

        self::assertSame($scan, $s->withScanner($scan)->scanner);
        // withScanner(null) is an explicit DETACH, not "unset" — the
        // scannerSet leg keeps this honest (derive merging trap).
        self::assertNull($s->withScanner($scan)->withScanner(null)->scanner);
    }

    public function testTransitionsLeaveTheReceiverUntouched(): void
    {
        $s = BreadcrumbSettings::new();

        $derived = $s
            ->withSeparator(' | ')
            ->withMaxWidth(10)
            ->withEmptyLabel('home');

        self::assertSame(' › ', $s->separator);
        self::assertSame(0, $s->maxWidth);
        self::assertSame('', $s->emptyLabel);
        self::assertSame(' | ', $derived->separator);
        self::assertSame(10, $derived->maxWidth);
        self::assertSame('home', $derived->emptyLabel);
        // Untouched legs carry forward.
        self::assertSame('crumb', $derived->zonePrefix);
        self::assertSame('… ', $derived->truncator);
    }
}
