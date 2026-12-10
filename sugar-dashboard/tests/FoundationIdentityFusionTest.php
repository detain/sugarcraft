<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Guards the P3-12 Foundation identity fusion (owner GAP-2 ruling 2026-12-10).
 *
 * The thirteen shared Foundation names shipped by sugar-dashboard are retired
 * shims: each dash spelling must resolve to the ONE canonical sugar-charts
 * declaration, never to a second copy. This is the façade law made executable
 * — one alias smoke-test instead of a mirrored suite (see AGENTS.md, #1275 /
 * #1312 / #1314), while the behaviour pins stay on the canonical charts tests.
 */
final class FoundationIdentityFusionTest extends TestCase
{
    /**
     * The fused roster: exactly these thirteen dash names alias onto exactly
     * these charts canonical names. Fail-closed both directions — a dash
     * Foundation file that re-acquires a real declaration, a canonical name
     * that is dropped, or the list drifting all redden here.
     */
    private const FUSED = [
        'Buffer' => 'SugarCraft\Charts\Plot\Foundation\Buffer',
        'Cell' => 'SugarCraft\Charts\Plot\Foundation\Cell',
        'ColorMode' => 'SugarCraft\Charts\Plot\Foundation\ColorMode',
        'Drawable' => 'SugarCraft\Charts\Plot\Foundation\Drawable',
        'GradientStore' => 'SugarCraft\Charts\Plot\Foundation\GradientStore',
        'Item' => 'SugarCraft\Charts\Plot\Foundation\Item',
        'NetAutoScale' => 'SugarCraft\Charts\Plot\Foundation\NetAutoScale',
        'Rect' => 'SugarCraft\Charts\Plot\Foundation\Rect',
        'SizedItem' => 'SugarCraft\Charts\Plot\Foundation\SizedItem',
        'Sizer' => 'SugarCraft\Charts\Plot\Foundation\Sizer',
        'Style' => 'SugarCraft\Charts\Plot\Foundation\Style',
        'Theme' => 'SugarCraft\Charts\Plot\Foundation\Theme',
        'Threshold' => 'SugarCraft\Charts\Plot\Foundation\Threshold',
    ];

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function fusedNames(): array
    {
        $rows = [];
        foreach (array_keys(self::FUSED) as $short) {
            $rows[$short] = ['SugarCraft\Dashboard\Foundation\\' . $short];
        }

        return $rows;
    }

    /**
     * @param class-string $dashName
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fusedNames')]
    public function testEachDashboardFoundationNameResolvesToTheCanonicalChartsClass(string $dashName): void
    {
        $short = substr($dashName, (int) strrpos($dashName, '\\') + 1);
        $canonical = self::FUSED[$short];

        self::assertTrue(
            class_exists($dashName) || interface_exists($dashName),
            "The dashboard foundation name {$dashName} must keep resolving (external importers depend on it)."
        );
        self::assertTrue(
            class_exists($canonical) || interface_exists($canonical),
            "The canonical charts name {$canonical} must exist for the {$short} alias to bind."
        );
        self::assertSame(
            $canonical,
            (new ReflectionClass($dashName))->getName(),
            "The dashboard spelling {$dashName} must be an ALIAS of the canonical charts class, not a second copy."
        );
    }

    /**
     * The roster itself is the contract: thirteen shared names fused, no more,
     * no less. Renumbering or silently dropping a shim reddens here even if
     * every per-name leg still passes.
     */
    public function testTheFusedRosterIsExactlyTheThirteenSharedFoundationNames(): void
    {
        self::assertCount(13, self::FUSED);
        $dashDir = dirname(__DIR__) . '/src/Foundation';
        $expected = scandir($dashDir) ?: [];
        $shimNames = [];
        foreach ($expected as $entry) {
            if (!str_ends_with($entry, '.php')) {
                continue;
            }
            $short = substr($entry, 0, -4);
            $source = (string) file_get_contents($dashDir . '/' . $entry);
            if (str_contains($source, 'class_alias(')) {
                $shimNames[] = $short;
            }
        }
        sort($shimNames);
        $roster = array_keys(self::FUSED);
        sort($roster);
        self::assertSame(
            $roster,
            $shimNames,
            'Every dash Foundation shim on disk must be fused in the roster, and the roster must not name a file that is not a shim.'
        );
    }

    /**
     * Instance-level identity: an object built through the dash spelling is
     * instanceof the canonical class (the dossier's TypeError class — charts
     * objects refused by dash-typed slots — cannot re-form).
     */
    public function testObjectsBuiltThroughEitherSpellingSatisfyBothTypeBorders(): void
    {
        $style = new \SugarCraft\Charts\Plot\Foundation\Style();
        $viaDash = new \SugarCraft\Dashboard\Foundation\Cell('x', $style);
        $viaCharts = new \SugarCraft\Charts\Plot\Foundation\Cell('y', $style);

        self::assertInstanceOf(\SugarCraft\Charts\Plot\Foundation\Cell::class, $viaDash);
        self::assertInstanceOf(\SugarCraft\Dashboard\Foundation\Cell::class, $viaCharts);
    }

    /**
     * The dash-only five deliberately STAY real declarations (they have no
     * charts counterpart); a shim creeping into any of them would make this
     * leg red, proving the five-name boundary is held.
     */
    public function testTheFiveDashboardOnlyFoundationNamesStayRealDeclarations(): void
    {
        foreach (['EdgeStyle', 'EnumCoerce', 'Measurable', 'Segment', 'StyleParser'] as $short) {
            $dashName = 'SugarCraft\Dashboard\Foundation\\' . $short;
            self::assertTrue(
                class_exists($dashName) || interface_exists($dashName),
                "The dashboard-only name {$dashName} must keep resolving."
            );
            self::assertSame(
                $dashName,
                (new ReflectionClass($dashName))->getName(),
                "The dashboard-only name {$dashName} must remain its own canonical declaration, not an alias of charts."
            );
        }
    }
}
