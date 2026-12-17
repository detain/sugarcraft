<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;
use SugarCraft\Git\App;
use SugarCraft\Git\DiffViewer;
use SugarCraft\Git\Pane;
use SugarCraft\Git\Renderer;

/**
 * The mouse click-to-select seat (P4-6a, D23) and its release-arming flip
 * (candy-git-012): a left PRESS focuses the pane under the pointer and
 * records where it landed; the cursor move onto the painted row — the action
 * — rides the RELEASE whose zone matches that press origin, so a
 * press-drag-off cancels (the lazygit convention).
 *
 * The coordinates below are DERIVED FROM THE RENDER, not hard-coded blind:
 * the fixture app is painted at 120x40 and every click lands on a cell whose
 * wire position the differential probe measured from the frame borders (the
 * left frame spans columns 1..59, the two-cell gutter 60..61, the right frame
 * 62..120; branches rows 4..5, the log frame's single row 9). Paint is ground
 * truth — if the layout moves, these pins move with it by construction of the
 * helper, and a hit test that disagrees with the render goes red.
 *
 * The wheel legs (candy-git-004, T-5) hold the same seat to its scrolling
 * half: a notch steps the pane under the pointer by exactly the move j/k (or,
 * with Shift, the Page keys) perform — movement, never the click's row jump —
 * overlays own the wheel the way they swallow clicks, and dead cells keep
 * answering to no pane.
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

    private static function release(int $x, int $y): MouseReleaseMsg
    {
        return new MouseReleaseMsg($x, $y, MouseButton::Left, MouseAction::Release);
    }

    /** The full click: press to focus, matching release to act (candy-git-012). */
    private static function click(App $app, int $x, int $y): App
    {
        [$pressed] = $app->update(self::press($x, $y));
        [$released] = $pressed->update(self::release($x, $y));

        return $released;
    }

    // The release-arming flip (candy-git-012): each select pin below now
    // drives a FULL click (press to focus + record the origin, matching
    // release to move the cursor). The press-half is pinned on its own in
    // testAPressAloneFocusesWithoutMovingTheCursor, and the drag-off cancel
    // in testADragOffReleaseActsOnNeitherRow.

    public function testAClickOnAPaintedStatusRowFocusesThePaneAndMovesTheCursor(): void
    {
        $app = self::paintedApp();

        $next = self::click($app, 30, 5);

        $this->assertSame(Pane::Status, $next->pane);
        $this->assertSame(1, $next->statusCursor, 'beta.txt is row index one');
        $this->assertSame(0, $next->branchesCursor, 'the other cursors stay put');
        $this->assertSame(0, $next->logCursor);
    }

    public function testAClickOnABranchesRowSelectsIt(): void
    {
        $app = self::paintedApp();

        $next = self::click($app, 90, 4);

        $this->assertSame(Pane::Branches, $next->pane);
        $this->assertSame(0, $next->branchesCursor);
    }

    public function testAClickOnTheStackedLogFrameSelectsItsRow(): void
    {
        $app = self::paintedApp(Pane::Status);

        $next = self::click($app, 90, 9);

        $this->assertSame(Pane::Log, $next->pane);
        $this->assertSame(0, $next->logCursor);
    }

    public function testAClickOnABorderOrTitleRowFocusesWithoutMovingTheCursor(): void
    {
        $app = self::paintedApp(Pane::Status);

        $border = self::click($app, 90, 7); // the log frame's top border
        $this->assertSame(Pane::Log, $border->pane);
        $this->assertSame(0, $border->logCursor, 'a border click selects no row');

        $title = self::click($app, 90, 8); // the log frame's title row
        $this->assertSame(Pane::Log, $title->pane);
        $this->assertSame(0, $title->logCursor);
    }

    public function testAPressAloneFocusesWithoutMovingTheCursor(): void
    {
        // candy-git-012: the press-half is focus + drag-start only. The
        // cursor waits for the matching release, so a press-drag-off can
        // cancel. Reverting the action gate to Press reddens the cursor
        // assertion below.
        $app = self::paintedApp();

        [$pressed] = $app->update(self::press(30, 5));

        $this->assertSame(Pane::Status, $pressed->pane, 'the press still routes focus');
        $this->assertSame(0, $pressed->statusCursor, 'the press alone selects no row');
        $this->assertNotNull($pressed->mousePress, 'the press records its origin for the release to match');
    }

    public function testADragOffReleaseActsOnNeitherRow(): void
    {
        // candy-git-012: press beta (status row 1), release over the
        // branches pane. The release zone disagrees with the press origin,
        // so branches does not act and status never fires — the cursor
        // stays where it was. This is the drag-off cancel.
        $app = self::paintedApp();

        [$pressed] = $app->update(self::press(30, 5));
        [$released] = $pressed->update(self::release(90, 5));

        $this->assertSame(0, $released->statusCursor, 'the pressed row never fires on a foreign release');
        $this->assertSame(0, $released->branchesCursor, 'the row released over does not act either');
        $this->assertNull($released->mousePress, 'the cancelled press is consumed');
    }

    public function testACancelledPressCannotBeResurrectedByALaterRelease(): void
    {
        // The press is consumed by the mismatched release, so a second
        // release back on the original row answers to nothing — the action
        // waits for its own fresh press.
        $app = self::paintedApp();

        [$pressed] = $app->update(self::press(30, 5));
        [$cancelled] = $pressed->update(self::release(90, 5));
        [$late] = $cancelled->update(self::release(30, 5));

        $this->assertSame(0, $late->statusCursor, 'a stray release cannot fire a press it already cancelled');
        $this->assertSame($cancelled, $late, 'the late release is a no-op once the origin is gone');
    }

    public function testAReleaseWithoutAPressOriginIsANoOp(): void
    {
        // A bare release (no preceding press) acts on nothing — the action
        // is keyed to a live press origin, never to the pointer alone.
        $app = self::paintedApp();

        [$next] = $app->update(self::release(30, 5));

        $this->assertSame($app, $next);
    }

    public function testAClickInTheGutterIsANoOp(): void
    {
        $app = self::paintedApp();

        $next = self::click($app, 60, 4); // the two-cell gutter

        $this->assertSame($app, $next);
    }

    public function testAClickOnTheHeaderTheStripOrTheMarginIsANoOp(): void
    {
        $app = self::paintedApp();

        foreach ([[30, 1], [30, 11], [200, 4]] as [$x, $y]) {
            $next = self::click($app, $x, $y);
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

        $next = self::click($app, 30, 4);

        $this->assertSame($app, $next, 'the help overlay swallows the pointer');
    }

    public function testForeignButtonPressesAndStrayReleasesAreIgnored(): void
    {
        $app = self::paintedApp();

        // A MouseClickMsg carrying a Release action is not the wire shape
        // (InputReader routes releases to MouseReleaseMsg) and must stay a
        // no-op in the click arm.
        [$released] = $app->update(new MouseClickMsg(30, 4, MouseButton::Left, MouseAction::Release));
        $this->assertSame($app, $released);

        [$right] = $app->update(new MouseClickMsg(30, 4, MouseButton::Right, MouseAction::Press));
        $this->assertSame($app, $right);

        [$rightUp] = $app->update(new MouseReleaseMsg(30, 4, MouseButton::Right, MouseAction::Release));
        $this->assertSame($app, $rightUp, 'a non-left release is not the click terminator');
    }

    public function testASelectingClickKeepsTheBannersAndTheArmedConfirm(): void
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

        $next = self::click($armed, 30, 4);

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

    // --------------------------------------------------------------- wheel
    // (candy-git-004, T-5): scrolling is the same state move the keys make —
    // these pins compare the wheel against the keyboard it mirrors.

    /** @return list<array{index_status:string,work_status:string,path:string}> */
    private static function deepStatus(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['index_status' => ' ', 'work_status' => 'M', 'path' => sprintf('file-%02d.txt', $i)];
        }
        return $rows;
    }

    /** @return list<array{sha:string,subject:string,author:string,ago:string}> */
    private static function deepLog(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['sha' => sprintf('c%06d', $i), 'subject' => 'commit ' . $i, 'author' => 'me', 'ago' => '1 hour ago'];
        }
        return $rows;
    }

    /** Deep lists so a page step actually lands inside the data (no clamp). */
    private static function deepApp(Pane $focused = Pane::Status, int $rows = 6): App
    {
        return (new App(
            new FixtureGit(self::deepStatus($rows), self::branchRows(), self::deepLog($rows)),
            pane: $focused,
            width: self::WIDTH,
            height: self::HEIGHT,
        ))->refresh();
    }

    /** @return list<string> */
    private static function deepDiffLines(int $count): array
    {
        $lines = ['diff --git a/src/A.php b/src/A.php', '--- a/src/A.php', '+++ b/src/A.php'];
        $i     = 0;
        while (count($lines) < $count) {
            $lines[] = '@@ -' . ($i * 4 + 1) . ',4 +' . ($i * 4 + 1) . ',4 @@';
            $lines[] = '-old line ' . $i;
            $lines[] = '+new line ' . $i;
            $lines[] = ' context ' . $i;
            $i++;
        }
        return $lines;
    }

    private static function wheel(int $x, int $y, bool $down = true, bool $shift = false): MouseWheelMsg
    {
        return new MouseWheelMsg($x, $y, $down ? MouseButton::WheelDown : MouseButton::WheelUp, MouseAction::Press, $shift);
    }

    /** First painted body row of $pane under $x — render-derived, never blind. */
    private static function yInto(App $app, Pane $pane, int $x): int
    {
        for ($y = 2; $y < self::HEIGHT; $y++) {
            $hit = Renderer::hitTest($app, $x, $y);
            if ($hit !== null && $hit[0] === $pane && $hit[1] !== null) {
                return $y;
            }
        }
        throw new \RuntimeException('no painted row for pane ' . $pane->name . ' under x=' . $x);
    }

    /** Painted row $row of $pane under $x. */
    private static function yWithRow(App $app, Pane $pane, int $row, int $x): int
    {
        for ($y = 2; $y < self::HEIGHT; $y++) {
            if (Renderer::hitTest($app, $x, $y) === [$pane, $row]) {
                return $y;
            }
        }
        throw new \RuntimeException("no painted row {$row} for pane " . $pane->name . ' under x=' . $x);
    }

    public function testAWheelNotchStepsThePaneUnderThePointerAndTheReverseNotchUndoesIt(): void
    {
        $app = self::deepApp(Pane::Status);
        $y   = self::yInto($app, Pane::Log, 90);

        [$down] = $app->update(self::wheel(90, $y));

        $this->assertSame(Pane::Log, $down->pane, 'the pointer pane takes focus (the click law)');
        $this->assertSame(1, $down->logCursor);
        $this->assertSame(0, $down->statusCursor, 'the pane behind keeps its place');

        [$up] = $down->update(self::wheel(90, $y, down: false));

        $this->assertSame(0, $up->logCursor, 'wheel-up is the exact inverse');
    }

    public function testTheWheelMovesOneStepItNeverJumpsToTheRowItCovers(): void
    {
        $app = self::deepApp(Pane::Status);
        $y   = self::yWithRow($app, Pane::Log, 5, 90);

        [$next] = $app->update(self::wheel(90, $y));

        $this->assertSame(1, $next->logCursor, 'row five under the pointer still steps the cursor one, not five');
    }

    public function testTheWheelClampsAtBothEdgesOfTheList(): void
    {
        $app = self::deepApp(Pane::Log);

        [$end] = $app->update(new KeyMsg(KeyType::End, ''));
        $this->assertSame(5, $end->logCursor, 'six rows is short of the window depth, so End pins the last without deepening');

        [$pastBottom] = $end->update(self::wheel(90, self::yInto($end, Pane::Log, 90)));
        $this->assertSame(5, $pastBottom->logCursor, 'the bottom clamp holds');

        [$pastTop] = $app->update(self::wheel(90, self::yInto($app, Pane::Log, 90), down: false));
        $this->assertSame(0, $pastTop->logCursor, 'the top clamp holds');
    }

    public function testAShiftWheelPagesExactlyLikeThePageKey(): void
    {
        $app = self::deepApp(Pane::Status, 30);
        $y   = self::yInto($app, Pane::Status, 30);

        [$wheeled] = $app->update(self::wheel(30, $y, shift: true));
        [$paged]   = $app->update(new KeyMsg(KeyType::PageDown, ''));

        $this->assertSame($paged->statusCursor, $wheeled->statusCursor, 'the fast wheel IS the page key');
        $this->assertGreaterThan(1, $wheeled->statusCursor, 'a page must out-step a single notch');

        [$notched] = $app->update(self::wheel(30, $y));
        $this->assertSame(1, $notched->statusCursor, 'an unshifted notch stays one row');
    }

    public function testTheWheelScrollsTheHelpCardInsteadOfThePanesBehindIt(): void
    {
        $app = (new App(
            new FixtureGit(self::deepStatus(6), self::branchRows(), self::deepLog(6)),
            pane: Pane::Status,
            showHelp: true,
            width: self::WIDTH,
            height: self::HEIGHT,
        ))->refresh();

        $this->assertNull(Renderer::hitTest($app, 30, 5), 'the overlay owns the screen');

        [$down] = $app->update(self::wheel(30, 5));
        $this->assertSame(1, $down->helpScroll, 'the card scrolls under the pointer');
        $this->assertSame(Pane::Status, $down->pane);
        $this->assertSame(0, $down->statusCursor, 'no pane behind it moved');
        $this->assertSame(0, $down->logCursor);

        [$up] = $app->update(self::wheel(30, 5, down: false));
        $this->assertSame(0, $up->helpScroll, 'the max(0, ...) floor is the key path law');

        [$shift] = $app->update(self::wheel(30, 5, shift: true));
        [$paged] = $app->update(new KeyMsg(KeyType::PageDown, ''));
        $this->assertSame($paged->helpScroll, $shift->helpScroll, 'shift-wheel pages exactly like the help PageDown');
        $this->assertGreaterThan(1, $shift->helpScroll);
    }

    public function testTheWheelScrollsTheDiffPagerUnderThePointer(): void
    {
        $diff = DiffViewer::fromRawDiff('src/A.php', self::deepDiffLines(40));
        $app  = (new App(
            new FixtureGit(self::deepStatus(6), self::branchRows(), self::deepLog(6)),
            pane: Pane::Status,
            diffViewer: $diff,
            width: self::WIDTH,
            height: self::HEIGHT,
        ))->refresh();

        $this->assertNull(Renderer::hitTest($app, 30, 5), 'the pager owns the screen');

        [$down]  = $app->update(self::wheel(30, 5));
        [$keyJ] = $app->update(new KeyMsg(KeyType::Char, 'j'));
        $this->assertSame(1, $down->diffViewer->scrollOffset);
        $this->assertSame($keyJ->diffViewer->scrollOffset, $down->diffViewer->scrollOffset, 'plain notch == j/k (one law)');

        [$up] = $app->update(self::wheel(30, 5, down: false));
        $this->assertSame(0, $up->diffViewer->scrollOffset);

        [$shift] = $app->update(self::wheel(30, 5, shift: true));
        [$paged] = $app->update(new KeyMsg(KeyType::PageDown, ''));
        $this->assertSame($paged->diffViewer->scrollOffset, $shift->diffViewer->scrollOffset, 'shift-wheel pages exactly like the pager PageDown');
    }

    public function testDeadCellsAnswerToNoPaneForTheWheelEither(): void
    {
        $app = self::deepApp(Pane::Status);

        foreach ([[60, 4], [30, 1], [200, 4]] as [$x, $y]) {
            $this->assertNull(Renderer::hitTest($app, $x, $y), "cell {$x},{$y} is dead");
            [$next] = $app->update(self::wheel($x, $y));
            $this->assertSame($app, $next, 'the wheel does not smuggle a scroll through a dead cell');
        }
    }

    public function testAWheelOverADeadCellRoutesToTheBufferWhileTyping(): void
    {
        $app = (new App(
            new FixtureGit(self::deepStatus(6), self::branchRows(), self::deepLog(6)),
            pane: Pane::Log,
            collectingCommit: true,
            commitMessage: 'wip',
            width: self::WIDTH,
            height: self::HEIGHT,
        ))->refresh();

        $gy = self::yInto($app, Pane::Log, 90);

        [$routed] = $app->update(self::wheel(60, $gy));

        $this->assertSame(Pane::Log, $routed->pane);
        $this->assertSame(1, $routed->logCursor, 'the focused pane takes the step');
        $this->assertSame('wip', $routed->commitMessage, 'the buffer the keys would feed is untouched');

        [$direct] = $app->update(self::wheel(30, self::yInto($app, Pane::Status, 30)));

        $this->assertSame(Pane::Status, $direct->pane, 'over a painted pane the wheel scrolls what it covers (where a click would select)');
        $this->assertSame(1, $direct->statusCursor);
        $this->assertSame(0, $direct->logCursor);
    }

    public function testTheWheelIgnoresTheReleaseHalfOfEveryNotchAndForeignButtons(): void
    {
        $app = self::deepApp(Pane::Status);
        $y   = self::yInto($app, Pane::Log, 90);

        [$released] = $app->update(new MouseWheelMsg(90, $y, MouseButton::WheelDown, MouseAction::Release));
        $this->assertSame($app, $released, 'a notch arrives as a Press/Release pair: stepping both would double every click of the wheel');

        [$foreign] = $app->update(new MouseWheelMsg(90, $y, MouseButton::Left, MouseAction::Press));
        $this->assertSame($app, $foreign, 'a wheel message with a non-wheel button answers to nothing');
    }

    public function testAWheelStepKeepsTheBannersAndTheArmedConfirm(): void
    {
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

        [$next] = $armed->update(self::wheel(30, 4));

        $this->assertSame(Pane::Status, $next->pane, 'the wheel still routes focus');
        $this->assertSame('boom', $next->error, 'navigation acks nothing (candy-git-047/098)');
        $this->assertSame('done', $next->successMessage);
        $this->assertSame('psst', $next->notice);
        $this->assertSame('delete branch?', $next->pendingConfirm);
    }
}
