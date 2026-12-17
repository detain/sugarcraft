<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Tree;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Components\Tree\OrgChart;
use SugarCraft\Dashboard\Components\Tree\OrgChartNode;
use SugarCraft\Dashboard\Components\Tree\OrgChartStyle;
use SugarCraft\Core\Util\Color;

final class OrgChartTest extends TestCase
{
    public function testNewCreatesDefaultInstance(): void
    {
        $orgChart = OrgChart::new();
        $this->assertInstanceOf(OrgChart::class, $orgChart);
    }

    public function testSetSizeReturnsSizerInterface(): void
    {
        $orgChart = OrgChart::new();
        $result = $orgChart->setSize(65, 12);
        $this->assertInstanceOf(\SugarCraft\Dashboard\Foundation\Sizer::class, $result);
    }

    public function testRenderReturnsNonEmptyString(): void
    {
        $orgChart = OrgChart::new()->setSize(65, 12);
        $rendered = $orgChart->render();
        $this->assertNotEmpty($rendered);
    }

    public function testRenderContainsBorderCharacters(): void
    {
        $orgChart = OrgChart::new()->setSize(65, 12);
        $rendered = $orgChart->render();
        $this->assertStringContainsString('╭', $rendered);
        $this->assertStringContainsString('╮', $rendered);
        $this->assertStringContainsString('╰', $rendered);
        $this->assertStringContainsString('╯', $rendered);
    }

    public function testWithRootByName(): void
    {
        $orgChart = OrgChart::new();
        $result = $orgChart->withRootByName('John Doe', 'CEO');
        $this->assertInstanceOf(OrgChart::class, $result);
    }

    public function testWithReport(): void
    {
        $orgChart = OrgChart::new();
        $result = $orgChart->withReport('Jane Smith', 'CTO', 'Engineering');
        $this->assertInstanceOf(OrgChart::class, $result);
    }

    public function testWithCollapsed(): void
    {
        $orgChart = OrgChart::new();
        $result = $orgChart->withCollapsed(true);
        $this->assertInstanceOf(OrgChart::class, $result);
    }

    public function testWithStyle(): void
    {
        $orgChart = OrgChart::new();
        $result = $orgChart->withStyle(OrgChartStyle::LeftRight);
        $this->assertInstanceOf(OrgChart::class, $result);
    }

    public function testWithBorderStyle(): void
    {
        $orgChart = OrgChart::new();
        $result = $orgChart->withBorderStyle('bold');
        $this->assertInstanceOf(OrgChart::class, $result);
    }

    public function testOrgChartNodeWithReport(): void
    {
        $ceo = new OrgChartNode('CEO');
        $cto = new OrgChartNode('CTO', 'Chief Technology Officer');
        $result = $ceo->withReport($cto);
        $this->assertInstanceOf(OrgChartNode::class, $result);
        $this->assertCount(1, $result->reports);
    }

    public function testOrgChartNodeFluentReportAddition(): void
    {
        $ceo = new OrgChartNode('CEO');
        $result = $ceo->withReportByName('CTO', 'Chief Technology Officer')
                      ->withReportByName('CFO', 'Chief Financial Officer');
        $this->assertCount(2, $result->reports);
    }

    public function testGetInnerSize(): void
    {
        $orgChart = OrgChart::new()->setSize(65, 12);
        $size = $orgChart->innerSize();
        $this->assertIsArray($size);
        $this->assertCount(2, $size);
        $this->assertEquals(65, $size[0]);
        $this->assertEquals(12, $size[1]);
    }

    public function testSmallDimensionsReturnEmpty(): void
    {
        $orgChart = OrgChart::new()->setSize(5, 5);
        $rendered = $orgChart->render();
        $this->assertSame('', $rendered);
    }

    public function testDenseReportsRenderWithoutThrowing(): void
    {
        // sugar-dashboard-002: the vertical-connector fill pads with
        // $width - strlen($vLine), but $vLine's '│' is 3 bytes against a
        // one-cell glyph, so a dense report row drives the count negative
        // (width=20 → content width 18, 18 reports → reportWidth 1, the
        // index-16 connector needs 18-19 = -1) and str_repeat threw
        // ValueError, taking the whole render down.
        $orgChart = OrgChart::new()->setSize(20, 8);
        for ($i = 0; $i < 18; $i++) {
            $orgChart = $orgChart->withReport('R' . $i);
        }
        $rendered = $orgChart->render();
        $this->assertNotSame('', $rendered);
        $this->assertStringContainsString('│', $rendered);
    }

    public function testTinyWidthWithReportsRendersWithoutThrowing(): void
    {
        // The seat's literal repro: width=8 is fenced by render()'s
        // width<20 early return, so it renders empty rather than throwing —
        // pinned so a future change to that fence cannot re-expose the
        // connector fill through this geometry.
        $orgChart = OrgChart::new()
            ->setSize(8, 12)
            ->withReport('Alice', 'CTO')
            ->withReport('Bob', 'CFO');
        $this->assertSame('', $orgChart->render());
    }
}
