<?php

declare(strict_types=1);

namespace SugarCraft\Table\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Mouse\Zones\Manager;
use SugarCraft\Mouse\Zones\MsgZoneInBounds;
use SugarCraft\Mouse\Zones\Zone;
use SugarCraft\Table\Column;
use SugarCraft\Table\Row;
use SugarCraft\Table\RowData;
use SugarCraft\Table\RowSelectedMsg;
use SugarCraft\Table\Table;
use SugarCraft\Table\WrapMode;

/**
 * The zone surface: with a sugar-mouse Manager attached, view() stamps the
 * header line and every painted data row, and a MsgZoneInBounds routed to
 * update()/step() resolves INSIDE the table to the same intents a host
 * would otherwise build by hand — row presses to ClickRowMsg, header
 * presses to SortColumnMsg (repeat clicks toggling asc/desc through
 * sortBy()'s primary flip), wheel to ScrollByMsg. Foreign zones, right and
 * middle buttons, releases and unmapped header cells consume-or-refuse
 * exactly as documented. The default (manager-less) render must stay
 * byte-identical to the pre-zone library — that is the consumer contract.
 *
 * Behavior pins drive real clicks through a real Manager + Scan; coercion
 * pins cover the zone-id grammar and the refused event kinds.
 */
final class TableZoneTest extends TestCase
{
    private const MARK_OPEN = "\u{E000}";
    private const MARK_CLOSE = "\u{E001}";

    /**
     * Unsorted on purpose: 'zeta' leads so an ascending sort visibly moves.
     */
    private function zoneTable(): Table
    {
        return Table::fromColumns([
            Column::new('id', 'ID', 4)->withAlignLeft(),
            Column::new('name', 'Name', 10)->withAlignLeft(),
        ])->withRows([
            Row::new(RowData::from(['id' => '1', 'name' => 'zeta'])),
            Row::new(RowData::from(['id' => '2', 'name' => 'alpha'])),
            Row::new(RowData::from(['id' => '3', 'name' => 'mid'])),
        ]);
    }

    private function fiveZoneRows(): Table
    {
        return Table::fromColumns([
            Column::new('id', 'ID', 4)->withAlignLeft(),
            Column::new('name', 'Name', 10)->withAlignLeft(),
        ])->withRows([
            Row::new(RowData::from(['id' => '1', 'name' => 'r1'])),
            Row::new(RowData::from(['id' => '2', 'name' => 'r2'])),
            Row::new(RowData::from(['id' => '3', 'name' => 'r3'])),
            Row::new(RowData::from(['id' => '4', 'name' => 'r4'])),
            Row::new(RowData::from(['id' => '5', 'name' => 'r5'])),
        ]);
    }

    private function clickIn(Zone $zone): MouseClickMsg
    {
        $col = intdiv($zone->startCol + $zone->endCol, 2);

        return new MouseClickMsg($col, $zone->startRow, MouseButton::Left, MouseAction::Press);
    }

    private function fire(?\Closure $cmd): mixed
    {
        return $cmd === null ? null : $cmd();
    }

    public function testTheManagerlessFrameBytesAreExactlyTheLegacyRender(): void
    {
        // Two independently built tables with identical data must render the
        // same bytes, and attaching/detaching the manager must return them.
        $plain = $this->zoneTable()->view();
        $detached = $this->zoneTable()->withZoneManager(new Manager())->withZoneManager(null)->view();

        $this->assertSame($plain, $detached);
        $this->assertStringNotContainsString(self::MARK_OPEN, $plain);
    }

    public function testTheStampedFrameCarriesHeaderAndRowMarkers(): void
    {
        $manager = new Manager();
        $frame = $this->zoneTable()->withZoneManager($manager)->view();

        $this->assertStringContainsString(self::MARK_OPEN . 'table:header' . self::MARK_CLOSE, $frame);
        foreach ([0, 1, 2] as $i) {
            $this->assertStringContainsString(
                self::MARK_OPEN . 'table:row:' . $i . self::MARK_CLOSE,
                $frame,
                "row zone {$i} must be stamped in the frame"
            );
        }

        $clean = $manager->scan($frame);
        $this->assertStringNotContainsString(self::MARK_OPEN, $clean);

        $header = $manager->get('table:header');
        $this->assertNotNull($header);
        $this->assertSame(2, $header->startRow, 'bordered: line 0 is the top border, the header owns 1-based row 2');

        $first = $manager->get('table:row:0');
        $this->assertNotNull($first);
        $this->assertSame(4, $first->startRow, 'top border, header, separator precede the first data row');
        $this->assertSame(4, $first->endRow);

        $this->assertNull($manager->get('table:row:3'), 'only painted rows own zones');
    }

    public function testAStampedRowClickSelectsThroughTheManagerRouting(): void
    {
        $manager = new Manager();
        $table = $this->zoneTable()->withZoneManager($manager);
        $manager->scan($table->view());

        $zone = $manager->get('table:row:1');
        $this->assertNotNull($zone);

        [$next, $cmd] = $manager->anyInBoundsAndUpdate($table, $this->clickIn($zone));

        $this->assertSame(1, $next->selectedIndex());
        $announcement = $this->fire($cmd);
        $this->assertInstanceOf(RowSelectedMsg::class, $announcement);
        $this->assertSame(1, $announcement->selectedIndex);
    }

    public function testAStampedHeaderClickSortsAndReClickingTogglesTheDirection(): void
    {
        $manager = new Manager();
        $table = $this->zoneTable()->withZoneManager($manager);
        $manager->scan($table->view());

        $header = $manager->get('table:header');
        $this->assertNotNull($header);
        // Name column cells: left border(1) + id(4) + separator(1) => the
        // name span starts at 1-based cell 7; a center click lands inside.
        $nameCell = 1 + 4 + 1 + 5;
        $click = new MouseClickMsg($nameCell, $header->startRow, MouseButton::Left, MouseAction::Press);

        [$asc, $cmdAsc] = $table->update(new MsgZoneInBounds($header, $click));
        $this->assertSame([['key' => 'name', 'asc' => true]], $asc->sortColumns());
        $this->assertNull($cmdAsc, 'sorting alone moves no cursor announcement');
        $ascFrame = $asc->view();
        $this->assertLessThan(
            strpos($ascFrame, 'zeta'),
            strpos($ascFrame, 'alpha'),
            'ascending sort must paint alpha before zeta'
        );

        $manager->scan($asc->view());
        [$desc, $cmdDesc] = $asc->update(new MsgZoneInBounds($header, $click));
        $this->assertSame([['key' => 'name', 'asc' => false]], $desc->sortColumns());
        $this->assertNull($cmdDesc);
        $descFrame = $desc->view();
        $this->assertGreaterThan(
            strpos($descFrame, 'zeta'),
            strpos($descFrame, 'alpha'),
            'the re-click must flip the direction through sortBy\'s primary toggle'
        );
    }

    public function testAHeaderClickOverTheBorderConsumesWithoutEffect(): void
    {
        $manager = new Manager();
        $table = $this->zoneTable()->withZoneManager($manager);
        $manager->scan($table->view());

        $header = $manager->get('table:header');
        $this->assertNotNull($header);
        $edge = new MouseClickMsg($header->startCol, $header->startRow, MouseButton::Left, MouseAction::Press);

        $step = $table->step(new MsgZoneInBounds($header, $edge));

        $this->assertTrue($step->consumed(), 'the click landed in OUR zone — refusal is still an answer');
        $this->assertFalse($step->changed());
        $this->assertNull($step->cmd());
    }

    public function testWheelInsideAStampedRowScrollsThroughTheSameIntent(): void
    {
        $manager = new Manager();
        // Cursor parked mid-window: followCursor keeps the scroll law honest
        // (ST-15) — with five rows in a 2-high viewport the window slides
        // rather than staying pinned at zero.
        $table = $this->fiveZoneRows()->withViewportHeight(2)->withSelectedIndex(2)->withZoneManager($manager);
        $manager->scan($table->view());

        $zone = $manager->get('table:row:2');
        $this->assertNotNull($zone);
        $wheel = new MouseWheelMsg($zone->startCol, $zone->startRow, MouseButton::WheelDown, MouseAction::Press);

        $step = $table->step(new MsgZoneInBounds($zone, $wheel));

        $this->assertTrue($step->consumed());
        // Base window sits at 1..2 (followCursor parked it there); one notch
        // down slides to 2..3 — handleScrollKey clamps at maxScrollY 3.
        $this->assertSame(2, $step->table()->scrollY());
    }

    public function testAForeignZoneIsNeverConsumed(): void
    {
        $manager = new Manager();
        $table = $this->zoneTable()->withZoneManager($manager);
        $manager->scan($table->view());

        $foreign = new Zone('panel:row:1', 2, 4, 17, 4);
        $step = $table->step(new MsgZoneInBounds($foreign, $this->clickIn($foreign)));

        $this->assertFalse($step->consumed());
        $this->assertSame($table, $step->table(), 'an untouched step hands back the SAME instance');
    }

    public function testReleasesAndNonLeftButtonsConsumeWithoutEffect(): void
    {
        $manager = new Manager();
        $table = $this->zoneTable()->withZoneManager($manager);
        $manager->scan($table->view());

        $zone = $manager->get('table:row:1');
        $this->assertNotNull($zone);

        $release = new MouseReleaseMsg($zone->startCol + 1, $zone->startRow, MouseButton::Left, MouseAction::Release);
        $stepRelease = $table->step(new MsgZoneInBounds($zone, $release));
        $this->assertTrue($stepRelease->consumed());
        $this->assertFalse($stepRelease->changed());

        $right = new MouseClickMsg($zone->startCol + 1, $zone->startRow, MouseButton::Right, MouseAction::Press);
        $stepRight = $table->step(new MsgZoneInBounds($zone, $right));
        $this->assertTrue($stepRight->consumed());
        $this->assertFalse($stepRight->changed());
    }

    public function testTheZoneIdNamespaceIsolatesTablesInOneFrame(): void
    {
        $manager = new Manager();
        $left = $this->zoneTable()->withZoneManager($manager)->withZoneId('prices');
        $manager->scan($left->view());

        $this->assertNotNull($manager->get('prices:row:0'));
        $this->assertNotNull($manager->get('prices:header'));
        $this->assertNull($manager->get('table:row:0'), 'the re-namespaced table owns no default ids');

        $zone = $manager->get('prices:row:2');
        $this->assertNotNull($zone);
        $step = $left->step(new MsgZoneInBounds($zone, $this->clickIn($zone)));
        $this->assertSame(2, $step->table()->selectedIndex());
        $this->assertInstanceOf(RowSelectedMsg::class, $this->fire($step->cmd()));
    }

    public function testZoneIdGrammarRefusesColonsAndEmptyNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->zoneTable()->withZoneId('bad:id');
    }

    public function testEmptyZoneIdIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->zoneTable()->withZoneId('');
    }

    public function testRowZonesCarryThePageGlobalIdentityAcrossPages(): void
    {
        $manager = new Manager();
        $table = $this->fiveZoneRows()->withPageSize(2)->withZoneManager($manager);
        $manager->scan($table->view());

        // Page 1 shows view rows 2 and 3 — the ids must carry THOSE numbers,
        // not the on-page slots, so a host click selects the same global row
        // the cursor domain uses.
        $this->assertNotNull($manager->get('table:row:0'), 'page 0 stamps rows 0 and 1');
        $this->assertNull($manager->get('table:row:2'), 'rows beyond the page own no zone yet');

        $secondPage = $table->nextPage();
        $manager->scan($secondPage->view());

        $zone = $manager->get('table:row:2');
        $this->assertNotNull($zone, 'page 1 slot 0 must stamp the page-global index 2');
        $step = $secondPage->step(new MsgZoneInBounds($zone, $this->clickIn($zone)));
        $this->assertSame(2, $step->table()->selectedIndex());
    }

    public function testAZoneClickOnTheCurrentCursorRowAnnouncesNothing(): void
    {
        $manager = new Manager();
        $table = $this->zoneTable()->withSelectedIndex(1)->withZoneManager($manager);
        $manager->scan($table->view());

        $zone = $manager->get('table:row:1');
        $this->assertNotNull($zone);
        $step = $table->step(new MsgZoneInBounds($zone, $this->clickIn($zone)));

        $this->assertTrue($step->consumed());
        $this->assertNull($step->cmd(), 'the number did not move — RowSelectedMsg announces movement, not presence');
    }

    public function testMultilineRowsMergeAllPaintedLinesIntoOneZone(): void
    {
        $manager = new Manager();
        $table = Table::fromColumns([
            Column::new('id', 'ID', 4)->withAlignLeft(),
            Column::new('name', 'Name', 6)->withAlignLeft()->withWrapMode(WrapMode::WordWrap),
        ])
            ->withRows([Row::new(RowData::from(['id' => '1', 'name' => 'a long wrapping name here']))])
            ->withMultilineMode()
            ->withZoneManager($manager);

        $manager->scan($table->view());

        $zone = $manager->get('table:row:0');
        $this->assertNotNull($zone);
        $this->assertGreaterThan(1, $zone->height(), 'every painted line of the wrapped row shares the one zone');

        $step = $table->step(new MsgZoneInBounds($zone, $this->clickIn($zone)));
        $this->assertSame(0, $step->table()->selectedIndex());
    }
}
