<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SugarCraft\AnsiParser\Parser\CsiHandler;
use SugarCraft\AnsiParser\Parser\GridAwareCsiHandler;
use SugarCraft\AnsiParser\Parser\HandlerAdapter;
use SugarCraft\AnsiParser\Parser\NullHandler;
use SugarCraft\AnsiParser\Parser\OscHandler;
use SugarCraft\AnsiParser\Parser\Parser;
use SugarCraft\AnsiParser\Parser\RecordingOscHandler;
use SugarCraft\AnsiParser\Support\RecordingCsiHandler;

/**
 * Both halves of the finding sugar-ansi-parser-028 capability split: the
 * DECSTBM no-bottom leg resolves {@see GridAwareCsiHandler} by instanceof,
 * so a grid-aware sink is asked for its live height and a plain
 * {@see CsiHandler} sink is dispatched with the documented default instead
 * of a method it does not declare.
 */
final class GridAwareDispatchTest extends TestCase
{
    public function testCsiHandlerDeclaresNoGeometry(): void
    {
        // The acceptance grep, pinned: geometry left the base contract.
        $declared = array_map(
            static fn (object $m): string => $m->getName(),
            (new ReflectionClass(CsiHandler::class))->getMethods()
        );

        $this->assertNotContains('gridRows', $declared);
        $this->assertNotContains('gridCols', $declared);
    }

    public function testGridAwareExtendsCsiHandler(): void
    {
        $this->assertContains(CsiHandler::class, class_implements(GridAwareCsiHandler::class));
        $this->assertInstanceOf(GridAwareCsiHandler::class, new RecordingCsiHandler());
    }

    /**
     * Grid-aware half: the sink sees ITS OWN numbers — rows: 7 answers the
     * no-bottom default, not the constant, and the probe is recorded by the
     * spy like every other leg.
     */
    public function testGridAwareSinkReceivesItsLiveRowCountAsBottomDefault(): void
    {
        $rec = new RecordingCsiHandler(rows: 7, cols: 42);
        $parser = new Parser(new HandlerAdapter($rec, new RecordingOscHandler(), new NullHandler()));

        $parser->feed("\x1b[5r");

        $this->assertSame(
            [
                ['type' => 'gridRows', 'detail' => null],
                ['type' => 'decstbm', 'detail' => ['top' => 5, 'bottom' => 7]],
            ],
            $rec->log,
        );
    }

    /**
     * Grid-aware half, explicit bottom: the live height is NOT queried when
     * the sequence carries one — dispatch is exactly what the bytes said.
     */
    public function testExplicitBottomProbesNoGeometryOnGridAwareSink(): void
    {
        $rec = new RecordingCsiHandler(rows: 7, cols: 42);
        $parser = new Parser(new HandlerAdapter($rec, new RecordingOscHandler(), new NullHandler()));

        $parser->feed("\x1b[5;20r");

        $this->assertSame(
            [['type' => 'decstbm', 'detail' => ['top' => 5, 'bottom' => 20]]],
            $rec->log,
        );
    }

    /**
     * Plain half: a sink that is NOT grid-aware still dispatches DECSTBM —
     * with the documented default bottom. A regression that routes the old
     * query at this sink is a call to an undefined method (fatal), so this
     * test passing IS the branch proof; the callback roster pins the three
     * parameter shapes around it.
     */
    public function testPlainCsiHandlerSinkStillDispatchesDecstbmWithDefaultBottom(): void
    {
        $csi = $this->createMock(CsiHandler::class);
        $this->assertFalse($csi instanceof GridAwareCsiHandler);

        $calls = [];
        $csi->method('decstbm')->willReturnCallback(
            static function (int $top, int $bottom) use (&$calls): void {
                $calls[] = [$top, $bottom];
            },
        );
        $parser = new Parser(new HandlerAdapter($csi, $this->createMock(OscHandler::class), new NullHandler()));

        $parser->feed("\x1b[5r");     // no bottom → documented default
        $parser->feed("\x1b[r");       // both default → 1, default
        $parser->feed("\x1b[5;20r");   // explicit → passthrough

        $this->assertSame(
            [
                [5, HandlerAdapter::DEFAULT_GRID_ROWS],
                [1, HandlerAdapter::DEFAULT_GRID_ROWS],
                [5, 20],
            ],
            $calls,
        );
    }

    /**
     * The default is the fresh-vterm number: sugar-vterm's `Terminal::new()`
     * ships 80x24, so a geometry-less sink observes the height a default-
     * sized grid answered before the split (finding sugar-ansi-parser-028 BC).
     */
    public function testDefaultBottomMatchesFreshVtermHeight(): void
    {
        $this->assertSame(24, HandlerAdapter::DEFAULT_GRID_ROWS);
    }
}
