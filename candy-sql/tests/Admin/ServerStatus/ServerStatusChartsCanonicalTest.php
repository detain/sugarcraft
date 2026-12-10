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
 * names so a regression back to the twin copies goes red, and it rosters the
 * one known remaining dashboard import (SidebarGauge) so the future fusion wave
 * must update this file consciously rather than drift silently.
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
     * Known remaining dashboard import outside this seat (P3-11c-sql covers the
     * MetricsColumn graph family only; the sidebar gauge rides the dashboard
     * fusion wave). Rostered so the guard fails if it is fused without a
     * conscious update here.
     */
    private const KNOWN_REMAINING_TWIN_IMPORTS = [
        'SidebarGauge.php' => 'use SugarCraft\Dashboard\Plot\Chart\Gauge;',
    ];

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

    public function testTheSidebarGaugeExceptionIsRosteredWhileItStillNeedsFusion(): void
    {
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
