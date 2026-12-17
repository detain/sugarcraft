<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Canvas\Canvas;
use SugarCraft\Charts\LineChart\LineChart;
use SugarCraft\Charts\Support\CellGrid;

/**
 * Pins the README's withCanvas() bridge story (sugar-charts-027 CRITICAL,
 * sugar-charts-032, sugar-charts-048).
 *
 * The flagship snippet once named `SugarCraft\Dashboard\Plot\Braille\BrailleCanvas`
 * as the withCanvas() argument and listed a sugar-cellbuffer Buffer as a
 * CellGrid implementor; both fatals were reproducible by copy-paste, since
 * withCanvas() is nominally typed ?CellGrid and neither class implements
 * it. Three arms keep that from re-drifting:
 *  - every class the snippet names resolves from this lib alone (a
 *    `composer require sugarcraft/sugar-charts` consumer has no
 *    sugar-dashboard to autoload);
 *  - the exact call chain byte-renders into a caller-supplied Canvas,
 *    deterministically;
 *  - the implementor list stays true to the type system, and the README
 *    carries neither the dashboard import nor the "dashboard provides
 *    braille mode" claim the finding struck.
 */
final class ReadmeCanvasBridgeTest extends TestCase
{
    public function testSnippetClassesResolveFromTheLibAlone(): void
    {
        foreach ([
            Canvas::class,
            LineChart::class,
            CellGrid::class,
            'SugarCraft\Charts\Canvas\BrailleGrid',
        ] as $fqn) {
            self::assertTrue(
                class_exists($fqn) || interface_exists($fqn),
                "{$fqn} must resolve via this lib's autoloader — the README snippet names it",
            );
        }
    }

    public function testBridgeSnippetRendersIntoACallerCanvas(): void
    {
        $render = static fn(): string => LineChart::new([1, 4, 2, 8, 6], 80, 24)
            ->withBraille(true)
            ->withCanvas(new Canvas(80, 24))
            ->view();

        $first  = $render();
        $second = $render();

        self::assertNotSame('', $first, 'the documented chain must emit a frame');
        self::assertSame($first, $second, 'the bridge render must be byte-deterministic');
    }

    public function testBridgeImplementorListStaysTrueToTheType(): void
    {
        self::assertTrue(is_a(Canvas::class, CellGrid::class, true), 'Canvas is the shipped CellGrid implementor');

        // The README names these as NOT passable to withCanvas(); the type
        // system must keep agreeing. is_a() autoloads where the class is
        // present (sugar-dashboard is require-dev) and answers false where
        // a consumer's install cannot see it at all — false is the asserted
        // truth either way.
        foreach ([
            'SugarCraft\Dashboard\Plot\Braille\BrailleCanvas',
            'SugarCraft\Charts\Plot\Braille\BrailleCanvas',
            'SugarCraft\CellBuffer\Buffer',
            'SugarCraft\Charts\Canvas\BrailleGrid',
        ] as $notAGrid) {
            self::assertFalse(
                is_a($notAGrid, CellGrid::class, true),
                "{$notAGrid} must NOT implement CellGrid — the README says so",
            );
        }
    }

    public function testReadmeCarriesNoDashboardBridgeImportOrProviderClaim(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__) . '/README.md');

        self::assertStringNotContainsString(
            'use SugarCraft\Dashboard',
            $readme,
            'sugar-charts must NEVER depend on sugar-dashboard (CALIBER P3-11 law); no snippet may import from it',
        );
        self::assertStringNotContainsString(
            'provides the `BrailleCanvas` used by braille mode',
            $readme,
            'braille mode is lib-local; the Related row must not name sugar-dashboard as its provider',
        );
    }
}
