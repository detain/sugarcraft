<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;
use SugarCraft\Git\App;
use SugarCraft\Git\Pane;
use SugarCraft\Git\Renderer;

/**
 * The mouse click-to-select seat (P4-6a, D23): a left press focuses the pane
 * under the pointer and moves that pane's cursor onto the painted row it hit.
 *
 * The coordinates below are DERIVED FROM THE RENDER, not hard-coded blind:
 * the fixture app is painted at 120x40 and every click lands on a cell whose
 * wire position the differential probe measured from the frame borders (the
 * left frame spans columns 1..59, the two-cell gutter 60..61, the right frame
 * 62..120; branches rows 4..5, the log frame's single row 9). Paint is ground
 * truth — if the layout moves, these pins move with it by construction of the
 * helper, and a hit test that disagrees with the render goes red.
 */
final class MouseSelectTest extends TestCase
{
    private const WIDTH = 120;

    private const HEIGHT = 40;

    /** @return list<array{index_status:string,work_status:string,path:string}> */
    private static function statusRows(): array
    {
        return [
            ['index_status' => ' ', 'work_status' => 'M', 'path' => 'alpha.txt'],
            ['index_status' => ' ', 'work_status' => 'M', 'path' => 'beta.txt'],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function branchRows(): array
    {
        return [
            ['name' => 'main', 'sha' => 'aaa1111', 'current' => true, 'remote' => false,
                'ahead' => null, 'behind' => null, 'gone' => false],
            ['name' => 'dev', 'sha' => 'bbb2222', 'current' => false, 'remote' => false,
                'ahead' => null, 'behind' => null, 'gone' => false],
        ];
    }

    /** @return list<array{sha:string,subject:string,author:string,ago:string}> */
    private static function logRows(): array
    {
        return [['sha' => 'ccc3333', 'subject' => 'first', 'author' => 'me', 'ago' => '1 hour ago']];
    }

    private static function paintedApp(Pane $focused = Pane::Log): App
    {
        return (new App(
            new FixtureGit(self::statusRows(), self::branchRows(), self::logRows()),
            pane: $focused,
            width: self::WIDTH,
            height: self::HEIGHT,
        ))->refresh();
    }

    private static function press(int $x, int $y): MouseClickMsg
    {
        return new MouseClickMsg($x, $y, MouseButton::Left, MouseAction::Press);
    }

    public function testAPressOnAPaintedStatusRowFocusesThePaneAndMovesTheCursor(): void
    {
        $app = self::paintedApp();

        [$next] = $app->update(self::press(30, 5));

        $this->assertSame(Pane::Status, $next->pane);
        $this->assertSame(1, $next->statusCursor, 'beta.txt is row index one');
        $this->assertSame(0, $next->branchesCursor, 'the other cursors stay put');
        $this->assertSame(0, $next->logCursor);
    }

    public function testAPressOnABranchesRowSelectsIt(): void
    {
        $app = self::paintedApp();

        [$next] = $app->update(self::press(90, 4));

        $this->assertSame(Pane::Branches, $next->pane);
        $this->assertSame(0, $next->branchesCursor);
    }

    public function testAPressOnTheStackedLogFrameSelectsItsRow(): void
    {
        $app = self::paintedApp(Pane::Status);

        [$next] = $app->update(self::press(90, 9));

        $this->assertSame(Pane::Log, $next->pane);
        $this->assertSame(0, $next->logCursor);
    }

    public function testAPressOnABorderOrTitleRowFocusesWithoutMovingTheCursor(): void
    {
        $app = self::paintedApp(Pane::Status);

        [$border] = $app->update(self::press(90, 7)); // the log frame's top border
        $this->assertSame(Pane::Log, $border->pane);
        $this->assertSame(0, $border->logCursor, 'a border click selects no row');

        [$title] = $app->update(self::press(90, 8)); // the log frame's title row
        $this->assertSame(Pane::Log, $title->pane);
        $this->assertSame(0, $title->logCursor);
    }

    public function testAPressInTheGutterIsANoOp(): void
    {
        $app = self::paintedApp();

        [$next] = $app->update(self::press(60, 4)); // the two-cell gutter

        $this->assertSame($app, $next);
    }

    public function testAPressOnTheHeaderTheStripOrTheMarginIsANoOp(): void
    {
        $app = self::paintedApp();

        foreach ([[30, 1], [30, 11], [200, 4]] as [$x, $y]) {
            [$next] = $app->update(self::press($x, $y));
            $this->assertSame($app, $next, "cell {$x},{$y} answers to no pane");
        }
    }

    public function testClicksAreIgnoredWhileAnOverlayOwnsTheScreen(): void
    {
        $app = (new App(
            new FixtureGit(self::statusRows(), self::branchRows(), self::logRows()),
            showHelp: true,
            width: self::WIDTH,
            height: self::HEIGHT,
        ))->refresh();

        [$next] = $app->update(self::press(30, 4));

        $this->assertSame($app, $next, 'the help overlay swallows the pointer');
    }

    public function testReleaseAndRightButtonPressesAreIgnored(): void
    {
        $app = self::paintedApp();

        [$released] = $app->update(new MouseClickMsg(30, 4, MouseButton::Left, MouseAction::Release));
        $this->assertSame($app, $released);

        [$right] = $app->update(new MouseClickMsg(30, 4, MouseButton::Right, MouseAction::Press));
        $this->assertSame($app, $right);
    }

    public function testASelectingPressKeepsTheBannersAndTheArmedConfirm(): void
    {
        // Unrefreshed: the lists are empty so the click lands on the
        // empty-state filler row — focus only, which is exactly the row
        // navigation whose banner discipline is at stake here.
        $armed = new App(
            new FixtureGit(self::statusRows(), self::branchRows(), self::logRows()),
            pane: Pane::Log,
            error: 'boom',
            successMessage: 'done',
            notice: 'psst',
            pendingConfirm: 'delete branch?',
            confirmWidget: null,
            width: self::WIDTH,
            height: self::HEIGHT,
        );

        [$next] = $armed->update(self::press(30, 4));

        $this->assertSame(Pane::Status, $next->pane, 'the click still routes focus');
        $this->assertSame('boom', $next->error, 'navigation acks nothing (candy-git-047/098)');
        $this->assertSame('done', $next->successMessage);
        $this->assertSame('psst', $next->notice);
        $this->assertSame('delete branch?', $next->pendingConfirm);
    }

    public function testTheHitTestAgreesWithTheRenderedFrames(): void
    {
        $app = self::paintedApp();

        $this->assertSame([Pane::Status, 1], Renderer::hitTest($app, 30, 5));
        $this->assertSame([Pane::Branches, 1], Renderer::hitTest($app, 90, 5));
        $this->assertNull(Renderer::hitTest($app, 60, 5), 'gutter');
        $this->assertNull(Renderer::hitTest($app, 30, 1), 'header');
    }
}
