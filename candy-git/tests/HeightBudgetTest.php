<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Git\App;
use SugarCraft\Git\CherryPick;
use SugarCraft\Git\DiffViewer;
use SugarCraft\Git\InteractiveRebase;
use SugarCraft\Git\Pane;
use SugarCraft\Git\RebaseAction;
use SugarCraft\Git\RebaseCommit;
use SugarCraft\Git\Renderer;
use SugarCraft\Git\StashEntry;
use SugarCraft\Git\StashManager;
use SugarCraft\Git\WorktreeEntry;
use SugarCraft\Git\Worktrees;

/**
 * candy-git-033 (medium): height budgets overrun on short terminals and
 * fixed overlays clip silently mid-box.
 *
 * The right column stacked branches over log with independent max(1,·)
 * floors, so the pair demanded more rows than the pane area granted (h=8:
 * area 5, demand 6 — the log body vanished behind the hard ceiling while
 * nothing on screen said so). The ~30-row help box was never windowed at
 * all: array_slice-less, its tail was amputated by the ceiling, hiding the
 * pane-specific key sections — the reason a user opens help — on every
 * laptop-height frame (h<=23 probed).
 *
 * The cure under test: budgets derived from the enforced minimums (a pane
 * appears only when its borders plus one body row fit; the pair then splits
 * the remainder exactly, byte-identical to the old half-split wherever both
 * panes fit), and the help box windowed through rowWindow with the
 * '+N above/below' indicators — scrolled by j/k/arrows/PgUp/PgDn/Home/End
 * while the modal keeps swallowing every git-mutating key. Below threshold
 * the box is replaced by a one-row notice that always fits.
 *
 * candy-git-STEP-01 (crown) supersedes the short-frame half of that story:
 * the pane floor and the blank body row between header and overlay were
 * FABRICATED demand at h<=8, so the ceiling amputated the overlay box
 * whole while the panes painted. An open overlay now bills the frame
 * first — panes collapse to zero rows at eight rows or less, the blank
 * body row is dropped when the body is empty, and the help box keeps an
 * honest two-borders-plus-one-row minimum. The windowing, scroll cues and
 * modal swallow are unchanged; the below-threshold notice survives, only
 * where a box truly cannot fit any more (h=5 probed, was h=10).
 */
final class HeightBudgetTest extends TestCase
{
    /** @return list<array{index_status:string,work_status:string,path:string}> */
    private static function statusRows(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['index_status' => ' ', 'work_status' => 'M', 'path' => sprintf('src/file%02d.php', $i)];
        }
        return $rows;
    }

    /** @return list<array{name:string,sha:string,current:bool,remote:bool,ahead:?int,behind:?int,gone:bool}> */
    private static function branchRows(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['name' => sprintf('branch-%02d', $i), 'sha' => sprintf('abc%02d', $i),
                'current' => false, 'remote' => false, 'ahead' => null, 'behind' => null, 'gone' => false];
        }
        return $rows;
    }

    /** @return list<array{sha:string,subject:string,author:string,ago:string}> */
    private static function logRows(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['sha' => sprintf('def%02d', $i), 'subject' => sprintf('ZZSUBJECT%02d', $i),
                'author' => 'A. Hacker', 'ago' => '1 hour ago'];
        }
        return $rows;
    }

    private function sizedApp(int $height, ?Pane $pane = null): App
    {
        $git = new FixtureGit(self::statusRows(20), self::branchRows(15), self::logRows(15));
        return new App(
            $git,
            status: self::statusRows(20),
            branches: self::branchRows(15),
            log: self::logRows(15),
            pane: $pane ?? Pane::Status,
            width: 80,
            height: $height,
        );
    }

    /** @return int physical rows of the rendered frame */
    private static function frameRows(string $view): int
    {
        return count(explode("\n", rtrim($view, "\n")));
    }

    // ---------------------------------------------------------------- the column math

    /**
     * The pair budgets must sum to exactly the column remainder after both
     * frames pay their borders — never more — and never fall back onto the
     * double-counted max(1,·) floors that produced the h=8 demand-6-over-5.
     *
     * @param array<int, int> $heights
     */
    #[DataProvider('heightsProvidingNoOverlayPressure')]
    public function testTheStackedColumnNeverOverDemandsItsArea(int $height): void
    {
        $app  = $this->sizedApp($height);
        $area = $app->listRows();
        self::assertSame(
            max(0, $area - 4),
            $app->branchesBodyRows() + $app->logBodyRows(),
            "h={$height}: branches+log budgets must equal the column remainder exactly"
        );
        self::assertLessThanOrEqual(
            $area,
            ($app->branchesBodyRows() > 0 ? $app->branchesBodyRows() + 2 : 0)
                + ($app->logBodyRows() > 0 ? $app->logBodyRows() + 2 : 0),
            "h={$height}: rendered stacked frames must fit the area"
        );
        self::assertLessThanOrEqual(
            $area,
            $app->statusBodyRows() > 0 ? $app->statusBodyRows() + 2 : 0,
            "h={$height}: status frame must fit, or be hidden (contributing no rows)"
        );
    }

    /** @return array<string, array{int}> */
    public static function heightsProvidingNoOverlayPressure(): array
    {
        $out = [];
        foreach ([4, 5, 6, 7, 8, 9, 10, 11, 13, 15, 17, 20, 23, 24, 26, 30, 40] as $h) {
            $out['h=' . $h] = [$h];
        }
        return $out;
    }

    /**
     * The finding's measured shape (h=8: area 5, demand 6) lands one row
     * lower on a fixture with live rows, because the cursor modeline is
     * itself a bar the budget must pay: at h=9 the area is 5 and the old
     * stack still demanded 6. Now the single spare body row goes to
     * branches and the log pane is HIDDEN (not clipped): its frame title
     * and every body row vanish together instead of lying behind the
     * ceiling.
     */
    public function testTheAreaOfFiveGivesItsOneRowToBranchesAndHidesTheLog(): void
    {
        $app = $this->sizedApp(9);
        self::assertSame(5, $app->listRows());
        self::assertSame(1, $app->branchesBodyRows(), 'branches keeps the single spare body row');
        self::assertSame(0, $app->logBodyRows(), 'the log pane cannot fit and must yield');

        $view = $app->view();
        self::assertLessThanOrEqual(9, self::frameRows($view));
        self::assertStringContainsString('branch-00', $view, 'the surviving pane is shown');
        self::assertStringNotContainsString('ZZSUBJECT00', $view, 'the hidden pane renders no body rows at all');
        self::assertStringNotContainsString(' log ', $view, 'and not even its frame title');
    }

    /**
     * One row shorter and even the surviving pane is unrenderable: BOTH
     * stacked panes hide together, leaving status and chrome — an honest
     * degraded frame, never a clipped lie.
     */
    public function testTheAreaOfFourHidesTheWholeStackedColumn(): void
    {
        $app = $this->sizedApp(8);
        self::assertSame(4, $app->listRows());
        self::assertSame(0, $app->branchesBodyRows());
        self::assertSame(0, $app->logBodyRows());

        $view = $app->view();
        self::assertLessThanOrEqual(8, self::frameRows($view));
        self::assertStringNotContainsString('ZZSUBJECT00', $view);
        self::assertStringNotContainsString(' log ', $view);
        self::assertStringNotContainsString(' branches ', $view);
    }

    /**
     * Byte-identity at the sizes everyone actually uses: wherever the
     * remainder fits both panes (area >= 6) the new paired budgets agree
     * with the historical formulas EXACTLY — the flagship split does not
     * move by one row anywhere it used to render fully.
     */
    public function testTheHalfSplitIsUnchangedWhereverBothPanesFit(): void
    {
        $app  = $this->sizedApp(24);
        $area = $app->listRows();
        self::assertGreaterThanOrEqual(6, $area, 'the both-panes regime');
        // The formulas the renderer shipped before candy-git-033:
        $oldBranches = max(1, intdiv($area, 2) - 2);
        $oldLog      = max(1, ($area - intdiv($area, 2)) - 2);
        self::assertSame($oldBranches, $app->branchesBodyRows(), 'branches split unchanged');
        self::assertSame($oldLog, $app->logBodyRows(), 'log split unchanged');
    }

    // ---------------------------------------------------------------- help windowing

    private function helpApp(int $height, ?Pane $pane = null): App
    {
        [$app, ] = $this->sizedApp($height, $pane)->update(new KeyMsg(KeyType::Char, '?'));
        self::assertTrue($app->showHelp, 'help opens for the test');
        return $app;
    }

    /**
     * The laptop-height probe from the finding: at h=23 the status-pane
     * section of the help box sits below the fold — the box must carry a
     * '+N below' cue so the hidden content is at least announced.
     */
    public function testTheHelpBoxAnnouncesWhatFellOffScreen(): void
    {
        $app  = $this->helpApp(23);
        $view = $app->view();
        self::assertStringContainsString(' Help ', $view);
        self::assertStringContainsString('below', $view, 'the box must cue the hidden tail');
        self::assertStringNotContainsString('Status pane:', $view, 'and the section really is off-screen at scroll 0');
        self::assertLessThanOrEqual(23, self::frameRows($view));
    }

    /**
     * End takes you to the bottom of the manual: the pane-specific section
     * the user came to look up is REACHABLE, and the above-cue appears.
     */
    public function testEndReachesTheHiddenPaneSection(): void
    {
        $app = $this->helpApp(23);
        [$app, ] = $app->update(new KeyMsg(KeyType::End, ''));
        $view = $app->view();
        self::assertStringContainsString('Status pane:', $view, 'the section below the fold reaches the screen');
        self::assertStringContainsString('X=index Y=worktree', $view, 'with its porcelain legend line');
        self::assertStringContainsString('above', $view, 'and the other direction is announced too');
        self::assertLessThanOrEqual(23, self::frameRows($view));
    }

    /**
     * j/k move the window one row and the box follows; Home is the top.
     */
    public function testJkPageTheHelpWindowAndHomeReturnsToTop(): void
    {
        $app = $this->helpApp(23);
        [$app, ] = $app->update(new KeyMsg(KeyType::Char, 'j'));
        [$app, ] = $app->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame(2, $app->helpScroll, 'j pages the window down');
        [$app, ] = $app->update(new KeyMsg(KeyType::Char, 'k'));
        self::assertSame(1, $app->helpScroll, 'k pages it back');
        [$app, ] = $app->update(new KeyMsg(KeyType::Home, ''));
        self::assertSame(0, $app->helpScroll, 'Home returns to the top');
        // Up/Down arrows are the same lane.
        [$app, ] = $app->update(new KeyMsg(KeyType::Down, ''));
        self::assertSame(1, $app->helpScroll);
        // PageDown scrolls by the page budget (a whole window, not a row).
        [$app, ] = $app->update(new KeyMsg(KeyType::PageDown, ''));
        self::assertGreaterThan(1, $app->helpScroll, 'PageDown moves by more than one row');
    }

    /**
     * Scroll is clamped below zero; the upper end is resolved by rowWindow
     * against the live line count, so repeated j past the bottom cannot
     * strand the box in a scrolled-empty state.
     */
    public function testScrollUpCannotGoNegative(): void
    {
        $app = $this->helpApp(23);
        for ($i = 0; $i < 5; $i++) {
            [$app, ] = $app->update(new KeyMsg(KeyType::Char, 'k'));
        }
        self::assertSame(0, $app->helpScroll);
        [$app, ] = $app->update(new KeyMsg(KeyType::End, ''));
        [$app, ] = $app->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame(1000001, $app->helpScroll, 'the raw scroll overshoots; rowWindow clamps it to the tail');
        self::assertStringContainsString('Status pane:', $app->view(), 'while the rendered box still shows the tail');
    }

    /**
     * Closing help resets the window and reopening starts at the top —
     * a box you revisit is never mid-scroll from a past life.
     */
    public function testReopeningHelpResetsTheWindow(): void
    {
        $app = $this->helpApp(23);
        [$app, ] = $app->update(new KeyMsg(KeyType::End, ''));
        [$app, ] = $app->update(new KeyMsg(KeyType::Char, '?'));
        self::assertFalse($app->showHelp);
        self::assertSame(0, $app->helpScroll, 'close resets');
        [$app, ] = $app->update(new KeyMsg(KeyType::Char, '?'));
        self::assertTrue($app->showHelp);
        self::assertSame(0, $app->helpScroll, 'open resets too');
    }

    /**
     * The modal law from candy-git-027 stands: navigation keys page the
     * box, every git-mutating key still dies at the door. 'a' under an
     * open help box must not reach the driver.
     */
    public function testNavigationDoesNotPunchHolesInTheModal(): void
    {
        $git = new FixtureGit(self::statusRows(20), self::branchRows(15), self::logRows(15));
        $app = new App($git, status: self::statusRows(20), branches: self::branchRows(15),
            log: self::logRows(15), width: 80, height: 23);
        [$app, ] = $app->update(new KeyMsg(KeyType::Char, '?'));
        // 'q' is deliberately absent: quitting through the global arm is
        // candy-git-027's pinned design and not a git-state mutation.
        foreach (['a', 's', 'd', 'c', 'R', 'S', 'M'] as $rune) {
            [$app, ] = $app->update(new KeyMsg(KeyType::Char, $rune));
        }
        [$app, ] = $app->update(new KeyMsg(KeyType::Space, ''));
        self::assertTrue($app->showHelp, 'help is still up');
        self::assertFalse($git->stageAllCalled, 'no stage-all behind the box');
        self::assertSame([], $git->stages, 'no single stage either');
        self::assertSame([], $git->commits, 'no commit collector opened behind the box');
        self::assertFalse($app->collectingCommit);
    }

    /**
     * Below threshold (h=5 probed): no box, no silent clip — a one-row
     * notice that always fits inside the reported height. candy-git-STEP-01
     * moved the threshold down from h=10: the box no longer pays a
     * fabricated pane floor, so it fits (windowed) from six rows up.
     */
    public function testTooShortFramesGetANoticeInsteadOfAClippedBox(): void
    {
        $app  = $this->helpApp(5);
        $view = $app->view();
        self::assertStringContainsString('too short', $view, 'the notice says why nothing else does');
        // 'close overlay / quit' is help.ctrl_c, a line the help BOX owns
        // (the hint strip says the shorter 'quit'): if the box were still
        // shipping clipped, this would render.
        self::assertStringNotContainsString('close overlay / quit', $view, 'no clipped key list is shipped');
        self::assertLessThanOrEqual(5, self::frameRows($view), 'and the notice itself survives the ceiling');
    }

    /**
     * candy-git-STEP-02 (candy-git-002): the capacity chain must bill the
     * rows the joined frame actually SHIPS. Every rendered pane frame costs
     * its body budget plus three chrome rows (top border, title row, bottom
     * border), but overlayBodyRows() subtracted only paneArea() — the
     * uncounted title row(s) (one while only the status frame paints, two
     * more once the stacked column joins the horizontal) pushed the help
     * box's bottom border under the hard ceiling at every height where the
     * panes render (h>=12 probed): the frame's last shipped row was a
     * content line or a scroll cue, never the ╰. These pins hold the
     * boundary class — chrome budget + card exactly = h — and assert the
     * last painted row is the card's own border, nothing under-painted.
     */
    #[DataProvider('heightsWherePanesPaintUnderHelp')]
    public function testTheHelpBoxesBottomBorderIsTheLastPaintedRow(int $height): void
    {
        $app   = $this->helpApp($height);
        $lines = explode("\n", rtrim($app->view(), "\n"));
        self::assertLessThanOrEqual($height, self::frameRows($app->view()), 'the frame ships no more rows than the terminal has at h=' . $height);
        self::assertStringContainsString('╰', (string) end($lines), 'h=' . $height . ': the card must close with its own border, not a clipped content row');
    }

    /**
     * The amber notice lane ships a physical row whenever $a->notice is set
     * (armConfirm's warning, the hooks announcement) or a text buffer owns
     * the keyboard — listRows() never billed it, so help open beside one
     * notice row overran by exactly that row and the ceiling ate the card's
     * border (candy-git-STEP-02, candy-git-002).
     */
    #[DataProvider('heightsWherePanesPaintUnderHelp')]
    public function testTheNoticeLaneIsBilledWhileHelpIsOpen(int $height): void
    {
        $git = new FixtureGit(self::statusRows(20), self::branchRows(15), self::logRows(15));
        $app = new App($git, status: self::statusRows(20), branches: self::branchRows(15),
            log: self::logRows(15), width: 80, height: $height, showHelp: true,
            notice: 'armed: D delete branch');
        $view  = $app->view();
        $lines = explode("\n", rtrim($view, "\n"));
        self::assertStringContainsString('armed: D delete branch', $view, 'the notice row ships');
        self::assertLessThanOrEqual($height, self::frameRows($view), 'the frame honors the ceiling at h=' . $height);
        self::assertStringContainsString('╰', (string) end($lines), 'h=' . $height . ': the card still closes inside the terminal');
    }

    /**
     * Above the boundary class the card fits whole and the page keys are
     * view no-ops: at h=70 the porcelain legend is on screen with no
     * windowing cues, and PageDown changes no byte of the frame — the
     * capacity re-derivation must not move what was already fully visible.
     */
    public function testPageDownIsAViewNoOpWhenTheWholeCardFits(): void
    {
        // Three-row lists: the panes render without their own '+N below'
        // cues, so any 'below' in the frame could only come from the card.
        $git = new FixtureGit(self::statusRows(3), self::branchRows(3), self::logRows(3));
        $app = new App($git, status: self::statusRows(3), branches: self::branchRows(3),
            log: self::logRows(3), width: 80, height: 70);
        [$app, ] = $app->update(new KeyMsg(KeyType::Char, '?'));
        [$scrolled, ] = $app->update(new KeyMsg(KeyType::PageDown, ''));
        self::assertGreaterThan($app->helpScroll, $scrolled->helpScroll, 'the raw scroll still moves');
        self::assertSame($app->view(), $scrolled->view(), 'a fully-visible card pages to the same bytes');
        self::assertStringNotContainsString('below', $scrolled->view(), 'no windowing cue when nothing is hidden');
        self::assertStringContainsString('X=index Y=worktree', $scrolled->view(), 'the last card row renders');
    }

    /** @return array<string, array{int}> */
    public static function heightsWherePanesPaintUnderHelp(): array
    {
        $out = [];
        foreach ([12, 13, 15, 16, 18, 19, 22, 23, 24, 30] as $h) {
            $out['h=' . $h] = [$h];
        }
        return $out;
    }

    /**
     * The unreported-size legacy path (height null) keeps showing the whole
     * manual unwindowed — byte-stable first-frame contract.
     */
    public function testAnUnsizedTerminalStillShowsTheWholeBoxUnwindowed(): void
    {
        $git  = new FixtureGit(self::statusRows(3), self::branchRows(3), self::logRows(3));
        $app  = new App($git, status: self::statusRows(3), branches: self::branchRows(3), log: self::logRows(3));
        [$app, ] = $app->update(new KeyMsg(KeyType::Char, '?'));
        $view = $app->view();
        self::assertStringContainsString('show this help', $view);
        self::assertStringContainsString('close overlay / quit', $view, 'the last general row renders');
        self::assertStringContainsString('X=index Y=worktree', $view, 'with the pane section, no cues');
        self::assertStringNotContainsString('below', $view);
    }

    /**
     * candy-git-STEP-01 (crown) acceptance: overlay-first frame budget.
     * With each overlay open on the plan's short-frame grid, its box must
     * be PRESENT — the title row survives the ceiling. Interior cropping
     * is lawful; whole-overlay silence while the panes paint is not.
     *
     * @return array<string, array{int, string}>
     */
    public static function overlayFirstBudgetProvider(): array
    {
        $cases = [];
        foreach ([6, 8, 10, 12] as $height) {
            foreach (['help', 'diff', 'rebase', 'stash', 'worktrees', 'ir'] as $overlay) {
                $cases[$overlay . '@h' . $height] = [$height, $overlay];
            }
        }
        return $cases;
    }

    #[DataProvider('overlayFirstBudgetProvider')]
    public function testEveryOverlayKeepsItsBoxOnShortFrames(int $height, string $overlay): void
    {
        $view   = $this->overlayApp($height, $overlay)->view();
        $needle = match ($overlay) {
            'help'      => ' Help ',
            'diff'      => 'src/A.php',
            'rebase'    => ' rebase ',
            'stash'     => ' stashes ',
            'worktrees' => ' worktrees ',
            default     => ' interactive rebase ',
        };
        self::assertStringContainsString($needle, $view, $overlay . ' box must survive at h=' . $height);
        self::assertLessThanOrEqual($height, self::frameRows($view), $overlay . ' frame must honor the ceiling at h=' . $height);
        if ($height <= 10) {
            // The ceiling slice makes frameRows<=h true by construction, so
            // the collapse itself needs its own pin: at these heights the
            // panes render zero rows and the blank body row they used to
            // bill must ride nowhere — the hint line sits directly under
            // the header (STEP-01).
            $lines = explode("\n", $view);
            self::assertNotSame('', $lines[1], 'no phantom blank row under the header at h=' . $height);
        }
    }

    private function overlayApp(int $height, string $overlay): App
    {
        if ($overlay === 'help') {
            return $this->helpApp($height);
        }
        $status   = self::statusRows(20);
        $branches = self::branchRows(15);
        $log      = self::logRows(15);
        $git      = new FixtureGit($status, $branches, $log);
        $arm = match ($overlay) {
            'diff' => ['diffViewer' => DiffViewer::fromRawDiff('src/A.php', [
                '--- a/src/A.php', '+++ b/src/A.php', '@@ -1,8 +1,8 @@',
                '+body line 0', '+body line 1', '+body line 2', '+body line 3',
            ])],
            'rebase' => ['showRebaseMenu' => true, 'rebaseMenuKind' => 'rebase'],
            'stash' => ['stashManager' => new StashManager(
                [new StashEntry(0, 'abc1234', 'main', 'WIP commit')], cursor: 0)],
            'worktrees' => ['worktrees' => new Worktrees(
                [new WorktreeEntry('/path/one', 'main'), new WorktreeEntry('/path/two', 'feature')], cursor: 0)],
            default => ['interactiveRebase' => new InteractiveRebase(
                [new RebaseCommit('abc1234', 'irsubject', RebaseAction::Pick)], selectingN: false)],
        };
        // String-keyed spread == named arguments (PHP 8.1+): a trailing
        // ...$arm after explicit named args is a parse error, so the base
        // wiring rides the array too.
        return new App(...array_merge([
            'git' => $git, 'status' => $status, 'branches' => $branches,
            'log' => $log, 'width' => 80, 'height' => $height,
        ], $arm));
    }

    // ---------------------------------------------------------------- cherry-pick collect bar

    private function collectingApp(int $height): App
    {
        $git = new FixtureGit(self::statusRows(20), self::branchRows(15), self::logRows(15));
        return new App($git, status: self::statusRows(20), branches: self::branchRows(15),
            log: self::logRows(15), width: 80, height: $height,
            cherryPick: CherryPick::collecting()->withCommitRef('abc1234'));
    }

    /**
     * candy-git-STEP-08 (candy-git-008): the cherry-pick collect state is a
     * deliberate one-row prompt bar (Renderer's barLine, tail-windowed per
     * candy-git-046), and it must survive the frame at EVERY sized height —
     * the register's tight-height band probed green (h=5, the minimum the
     * chrome floor can still carry a bar, through h=10), while the real
     * collapse sat above it: once both stacked panes fit (area >= 6) the
     * right column ships two frame title rows against the base budget's
     * one-row cushion, the frame over-ships by exactly one, and the hard
     * ceiling eats the LAST chrome row — the bar itself. Typed refs went
     * fully caret-blind at h=11..30 (pre-fix probe) while the keyboard
     * stayed bound to the vanished buffer. listRows now bills the stacked
     * regime's extra title row; these pins hold both ends of the band.
     */
    #[DataProvider('heightsCarryingTheCollectBar')]
    public function testTheCherryPickCollectBarSurvivesAtEverySizedHeight(int $height): void
    {
        $app  = $this->collectingApp($height);
        $view = $app->view();
        self::assertStringContainsString('cherry-pick: ', $view,
            'the collect bar must survive the ceiling at h=' . $height);
        self::assertStringContainsString('abc1234', $view,
            'and its accumulated ref tail is on screen at h=' . $height);
        self::assertLessThanOrEqual($height, self::frameRows($view),
            'the frame ships no more rows than the terminal has at h=' . $height);

        // The caret law: what you type is what you see — the freshly
        // appended character must ride the SHIPPED tail window, never fall
        // under the ceiling with the keyboard still bound to the buffer.
        [$typed, ] = $app->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertTrue($typed->cherryPick?->collecting, 'the char went to the buffer');
        self::assertStringContainsString('abc1234z', $typed->view(),
            'the just-typed tail is visible at h=' . $height,);
        self::assertLessThanOrEqual($height, self::frameRows($typed->view()));
    }

    /** @return array<string, array{int}> */
    public static function heightsCarryingTheCollectBar(): array
    {
        $out = [];
        // 5 = the minimum height the collect bar can exist at (at 4 the
        // header + body + hint + notice floor leaves no row for it); 8..10
        // is the register's tight band (status-frame regime); 11..30 is the
        // laptop band where the stacked column pre-ship ate the bar.
        foreach ([5, 8, 9, 10, 11, 12, 13, 16, 23, 30] as $h) {
            $out['h=' . $h] = [$h];
        }
        return $out;
    }

    // ---------------------------------------------------------------- interactive-rebase card chrome

    /**
     * candy-git-STEP-10 (candy-git-010): the interactive-rebase todo list is
     * windowed against `overlayBodyRows() - chromeRows($ir)`, where
     * chromeRows counts the lines that always ship around the list (the two
     * border rows plus the card's static title/preview/footer block) instead
     * of the old single hand-tuned `-10`. The derivation comes to 11 for the
     * todo mode — one more than the magic, and equal to the stash (13) and
     * worktree (9) cards' own static-plus-two-borders total — so the card now
     * closes inside its region exactly like its siblings. The windowed count
     * moves by that one row wherever the max(1,·) floor does not already
     * clamp it: h=24 is the clamped end (reserve would leave 0 rows, floored
     * to the single cursor row, byte-identical to before); h=40 is the moved
     * end (11 picks + '+19 below' under the magic, 10 picks + '+20 below'
     * under the derivation).
     */
    #[DataProvider('rebaseWindowingHeights')]
    public function testTheRebaseTodoWindowBillsItsDerivedChrome(int $height, int $expectedPicks): void
    {
        $app  = $this->irApp($height, 30);
        $view = $app->view();
        // Count only the card's own list rows: the cursor modeline repeats the
        // subject, so a bare 'IRSUBJECT' match would over-count by one.
        $picks = 0;
        foreach (explode("\n", $view) as $line) {
            if (str_contains($line, 'IRSUBJECT') && str_contains($line, '│')) {
                $picks++;
            }
        }
        self::assertSame($expectedPicks, $picks, "todo window at h={$height}");
        self::assertLessThanOrEqual($height, self::frameRows($view));
        // The derivation's payoff: the card closes with its own border, not a
        // row the ceiling ate — the over-ship the single magic left behind.
        $lines = explode("\n", rtrim($view, "\n"));
        self::assertStringContainsString('╰', (string) end($lines), "h={$height}: the rebase card closes inside the frame");
    }

    /** @return array<string, array{int, int}> */
    public static function rebaseWindowingHeights(): array
    {
        return [
            'h=24 clamped to one row' => [24, 1],
            'h=40 derived reserve'    => [40, 10],
        ];
    }

    /**
     * chromeRows() is the SSOT for the reserve. The count-equality arm pins
     * the two bodies are DIFFERENT heights — the reason one remembered magic
     * could not have served both — and the todo figure is exactly the value
     * the windowing test above depends on. Reviewer mutation: bump the todo
     * arm in Renderer::chromeRows() by +1 and the h=40 pick count drops to 9,
     * reddening testTheRebaseTodoWindowBillsItsDerivedChrome.
     */
    public function testChromeRowsCountsEachModesStaticCardChrome(): void
    {
        $todo  = new InteractiveRebase([new RebaseCommit('abc1234', 's', RebaseAction::Pick)], selectingN: false);
        $count = new InteractiveRebase([], selectingN: true);
        // todo: 2 borders + title, blank, preview_only, todo_list, blank,
        //       space/l, d, j/k, esc = 9 static lines.
        self::assertSame(11, Renderer::chromeRows($todo), 'todo-mode chrome');
        // count-input: 2 borders + title, blank, select_count, count, blank,
        //              enter, esc = 7 static lines.
        self::assertSame(9, Renderer::chromeRows($count), 'count-input-mode chrome');
    }

    private function irApp(int $height, int $commitCount): App
    {
        $commits = [];
        for ($i = 0; $i < $commitCount; $i++) {
            $commits[] = new RebaseCommit(sprintf('abc%04d', $i), sprintf('IRSUBJECT%02d', $i), RebaseAction::Pick);
        }
        $git = new FixtureGit(self::statusRows(20), self::branchRows(15), self::logRows(15));
        return new App($git, status: self::statusRows(20), branches: self::branchRows(15),
            log: self::logRows(15), width: 80, height: $height,
            interactiveRebase: new InteractiveRebase($commits, cursor: 0, selectingN: false));
    }
}
