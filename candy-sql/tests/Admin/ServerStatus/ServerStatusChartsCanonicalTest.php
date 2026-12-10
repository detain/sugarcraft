<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests\Admin\ServerStatus;

use PHPUnit\Framework\TestCase;

/**
 * Census guard for the P3-11c-sql seat: the MetricsColumn graph family names
 * the canonical sugar-charts chart classes, not the sugar-dashboard twins.
 *
 * As of 2026-12-12 the dashboard Plot\Chart\Gauge and Plot\Chart\AreaChart are
 * byte-identical twin copies of the canonical sugar-charts classes (each differs
 * only on the namespace line), and the dashboard family is scheduled for shim
 * fusion in a later wave. This guard pins the seat files onto the canonical
 * names so a regression back to the twin copies goes red. The SidebarGauge
 * exception fused on 2026-12-11 (FIX-PHPSTAN wave: phpstan shim-blindness cure
 * pointed it, with MeterCell and MultiSeriesCell, at the canonical
 * sugar-charts classes), so the roster below is empty by design and kept as
 * the fail-closed tripwire for any re-introduced twin import.
 *
 * Mirrors the GetAliasWindow-style dated fail-closed census pattern
 * (sugar-charts/tests/GetAliasWindowTest.php, 2d4c8f883c).
 */
final class ServerStatusChartsCanonicalTest extends TestCase
{
    private const SEAT_DIRECTORY = __DIR__ . '/../../../src/Admin/ServerStatus';

    /**
     * Files owned by this seat: the MetricsColumn graph family.
     *
     * @var array<string, array{0: string, 1: string}> file => [canonical import, twin class tail]
     */
    private const SEAT_FILES = [
        'MetricsColumn.php' => ['use SugarCraft\Charts\Plot\Chart\Gauge;', 'Gauge'],
        'StatusGraphCell.php' => ['use SugarCraft\Charts\Plot\Chart\AreaChart;', 'AreaChart'],
    ];

    /**
     * Dashboard twin imports outside SEAT_FILES. EMPTY as of the 2026-12-11
     * FIX-PHPSTAN fusion wave (SidebarGauge/MeterCell/MultiSeriesCell all
     * point at canonical sugar-charts classes now). Kept as a fail-closed
     * roster: a non-empty entry means a twin import exists that this guard
     * must consciously adjudicate.
     */
    private const KNOWN_REMAINING_TWIN_IMPORTS = [];

    public function testMetricsColumnNamesTheCanonicalChartsGauge(): void
    {
        $this->assertSeatFileOnCanonical('MetricsColumn.php');
    }

    public function testStatusGraphCellNamesTheCanonicalChartsAreaChart(): void
    {
        $this->assertSeatFileOnCanonical('StatusGraphCell.php');
    }

    public function testTheSeatFilesCarryZeroDashboardPlotImports(): void
    {
        foreach (self::SEAT_FILES as $file => $_) {
            $source = $this->readSource($file);
            $twinCount = substr_count($source, 'SugarCraft\\Dashboard\\Plot');
            $this->assertSame(0, $twinCount, sprintf(
                'Expected no dashboard Plot\\Chart names in %s after the P3-11c-sql fusion; found %d.',
                $file,
                $twinCount
            ));
        }
    }

    public function testNoDashboardTwinImportsRemainOutsideTheSeatRoster(): void
    {
        $this->assertSame([], self::KNOWN_REMAINING_TWIN_IMPORTS,
            'The exception roster must stay empty: a new dashboard twin import appeared '
            . 'outside SEAT_FILES — fuse it to sugar-charts or pin it here consciously.');

        foreach (self::KNOWN_REMAINING_TWIN_IMPORTS as $file => $import) {
            $source = $this->readSource($file);
            $this->assertStringContainsString($import, $source, sprintf(
                'Roster drifted: %s no longer carries the dashboard import this guard '
                . 'tracks. When its fusion lands, move it into SEAT_FILES above.',
                $file
            ));
        }
    }

    private function assertSeatFileOnCanonical(string $file): void
    {
        [$canonical] = self::SEAT_FILES[$file];
        $source = $this->readSource($file);

        $this->assertStringContainsString($canonical, $source, sprintf(
            'Expected %s to name the canonical sugar-charts class (%s); '
            . 'the dashboard twin copy is deprecated pending fusion.',
            $file,
            $canonical
        ));
    }

    private function readSource(string $file): string
    {
        $path = self::SEAT_DIRECTORY . '/' . $file;
        $source = file_get_contents($path);
        $this->assertIsString($source, sprintf('Guard cannot read seat source file %s.', $path));

        return $source;
    }
}
