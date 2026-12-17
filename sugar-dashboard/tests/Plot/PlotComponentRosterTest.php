<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Plot;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Roster guard for the Plot test foundation (sugar-dashboard-STEP-08, covers
 * sugar-dashboard-147).
 *
 * Every REAL declaration under src/Plot (the 27 re-materialized types from
 * owner ruling halt-4 2026-12-10; the 37 class_alias shims are owned by
 * tests/Plot/AliasesTest under the facade law) must name the test file that
 * executes its behavior. The provider is the pin; the derivation walk is the
 * generator. A new re-materialized Plot type without a home in the test tree
 * reddens the drift leg here - the house roster-guard idiom, same shape as
 * the alias-site census in AliasesTest::testProviderIsExactlyTheAliasSitesInSrc.
 */
final class PlotComponentRosterTest extends TestCase
{
    /**
     * rel-path-under-src/Plot => [FQN, owning test file relative to the package root].
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function rosterProvider(): array
    {
        return [
            'Braille/BrailleCanvas' => ['SugarCraft\\Dashboard\\Plot\\Braille\\BrailleCanvas', 'tests/Plot/Braille/BrailleCanvasTest.php'],
            'Braille/DualSampleGraph' => ['SugarCraft\\Dashboard\\Plot\\Braille\\DualSampleGraph', 'tests/Plot/Braille/DualSampleGraphTest.php'],
            'Canvas/Canvas' => ['SugarCraft\\Dashboard\\Plot\\Canvas\\Canvas', 'tests/Plot/Canvas/CanvasTest.php'],
            // CanvasPoint is a bare coordinate VO: its round-trip pin lives with the rest of the value objects.
            'Canvas/CanvasPoint' => ['SugarCraft\\Dashboard\\Plot\\Canvas\\CanvasPoint', 'tests/RematerializationTest.php'],
            'Canvas/DrawingOps' => ['SugarCraft\\Dashboard\\Plot\\Canvas\\DrawingOps', 'tests/Plot/Canvas/CanvasTest.php'],
            'Chart/AreaPoint' => ['SugarCraft\\Dashboard\\Plot\\Chart\\AreaPoint', 'tests/RematerializationTest.php'],
            'Chart/BubblePoint' => ['SugarCraft\\Dashboard\\Plot\\Chart\\BubblePoint', 'tests/RematerializationTest.php'],
            'Chart/Candlestick' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Candlestick', 'tests/RematerializationTest.php'],
            'Chart/ChartDataPoint' => ['SugarCraft\\Dashboard\\Plot\\Chart\\ChartDataPoint', 'tests/RematerializationTest.php'],
            'Chart/ChartRenderContext' => ['SugarCraft\\Dashboard\\Plot\\Chart\\ChartRenderContext', 'tests/RematerializationTest.php'],
            'Chart/FunnelStage' => ['SugarCraft\\Dashboard\\Plot\\Chart\\FunnelStage', 'tests/RematerializationTest.php'],
            'Chart/OHLCPoint' => ['SugarCraft\\Dashboard\\Plot\\Chart\\OHLCPoint', 'tests/RematerializationTest.php'],
            'Chart/PartitionSegment' => ['SugarCraft\\Dashboard\\Plot\\Chart\\PartitionSegment', 'tests/Plot/Chart/PartitionSegmentTest.php'],
            'Chart/SparkArea' => ['SugarCraft\\Dashboard\\Plot\\Chart\\SparkArea', 'tests/Plot/Chart/SparkAreaTest.php'],
            'Chart/Sparkline' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Sparkline', 'tests/Plot/Chart/SparklineRenderTest.php'],
            'Chart/SparklineArea' => ['SugarCraft\\Dashboard\\Plot\\Chart\\SparklineArea', 'tests/Plot/Chart/SparklineAllocationTest.php'],
            'Chart/SparklineBar' => ['SugarCraft\\Dashboard\\Plot\\Chart\\SparklineBar', 'tests/Plot/Chart/SparklineAllocationTest.php'],
            'Chart/WaterfallItem' => ['SugarCraft\\Dashboard\\Plot\\Chart\\WaterfallItem', 'tests/RematerializationTest.php'],
            'DistanceFade' => ['SugarCraft\\Dashboard\\Plot\\DistanceFade', 'tests/Plot/DistanceFadeTest.php'],
            'Gradient101' => ['SugarCraft\\Dashboard\\Plot\\Gradient101', 'tests/Plot/Gradient101Test.php'],
            'Plot' => ['SugarCraft\\Dashboard\\Plot\\Plot', 'tests/Plot/PlotTest.php'],
            'ProcRow/ProcColumns' => ['SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcColumns', 'tests/Plot/ProcRow/ProcColumnsTest.php'],
            'ProcRow/ProcGraphTracker' => ['SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcGraphTracker', 'tests/Plot/ProcRow/ProcGraphTrackerTest.php'],
            // ProcRow's own construction + non-finite refusal is exercised on the composer path.
            'ProcRow/ProcRow' => ['SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcRow', 'tests/Plot/ProcRow/ProcRowComposerTest.php'],
            'ProcRow/ProcRowComposer' => ['SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcRowComposer', 'tests/Plot/ProcRow/ProcRowComposerTest.php'],
            'ProcRow/ProcRowPalette' => ['SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcRowPalette', 'tests/Plot/ProcRow/ProcRowPaletteTest.php'],
            'RingBuffer' => ['SugarCraft\\Dashboard\\Plot\\RingBuffer', 'tests/Plot/RingBufferTest.php'],
        ];
    }

    /**
     * The census: every file under src/Plot that does NOT ship a class_alias(
     * line is a real Dashboard declaration and must appear in the roster
     * above - and nothing in the roster may point at a file that went back to
     * being a shim. Fail-closed on drift in either direction.
     */
    public function testRosterIsExactlyTheRealDeclarationsInSrcPlot(): void
    {
        $derived = self::deriveRealDeclarations();
        $expected = array_keys(self::rosterProvider());
        sort($derived);
        sort($expected);

        $this->assertSame(
            $expected,
            $derived,
            'src/Plot real declarations drifted from the pinned roster (a re-materialization or re-shimming needs a deliberate roster edit)',
        );
        $this->assertCount(27, $expected, 'the halt-4 rematerialization roster is 27 types');
    }

    #[DataProvider('rosterProvider')]
    public function testEveryRosteredClassResolvesAndIsItsOwnDeclaration(string $fqn): void
    {
        $this->assertTrue(class_exists($fqn), "{$fqn} stopped resolving");
        // A shim would reflect back the canonical Charts name; the roster is
        // for REAL types only.
        $this->assertSame($fqn, (new \ReflectionClass($fqn))->getName(), "{$fqn} is a class_alias shim, not a real declaration");
    }

    #[DataProvider('rosterProvider')]
    public function testOwningTestFileExistsAndNamesTheClass(string $fqn, string $testFile): void
    {
        $path = dirname(__DIR__, 2) . '/' . $testFile;
        $this->assertFileExists($path, "{$fqn} has no owning test file at {$testFile}");

        $short = substr($fqn, (int) strrpos($fqn, '\\') + 1);
        $source = (string) file_get_contents($path);
        $this->assertStringContainsString(
            $short,
            $source,
            "{$testFile} does not mention {$short} - the roster mapping is stale",
        );
    }

    /**
     * Same discovery rule as AliasesTest (files whose source contains
     * `class_alias(` are shim sites); the complement is the real-declaration
     * roster. The two providers together must tile src/Plot exactly once.
     *
     * @return list<string>
     */
    private static function deriveRealDeclarations(): array
    {
        $root = dirname(__DIR__, 2);
        $prefix = $root . '/src/Plot/';
        $derived = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src/Plot', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            if (str_contains((string) file_get_contents($file->getPathname()), 'class_alias(')) {
                continue;
            }
            $derived[] = str_replace('.php', '', substr($file->getPathname(), strlen($prefix)));
        }

        return $derived;
    }
}
