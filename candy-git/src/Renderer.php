<?php

declare(strict_types=1);

namespace SugarCraft\Git;

use SugarCraft\Core\Syntax\TokenKind;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Diff\Reader\ScanRowKind;
use SugarCraft\Diff\Reader\UnifiedScan;
use SugarCraft\Style\Border;
use SugarCraft\Style\Layout;
use SugarCraft\Style\Position;
use SugarCraft\Style\Style;

/**
 * Pure view function. Renders three panes side-by-side; the focused
 * pane gets a brighter border accent plus a {@see self::FOCUS_MARKER}
 * text prefix on its title, so focus never rides the color channel alone.
 *
 * Mirrors jesseduffield/lazygit pkg/gui/views + commands — pane borders, focus accent, panel rows. */
final class Renderer
{
    /**
     * Non-color focus channel: prepended to the focused pane's
     * title. U+25B8 is a single-width glyph here (never in an emoji-presentation
     * or wide East-Asian range) and carries no SGR, so it survives NO_COLOR,
     * TERM=dumb, and ASCII-palette degradation. Deliberately not a lang key —
     * it is punctuation, not prose.
     */
    public const FOCUS_MARKER = '▸';

    private const FOCUS_PREFIX = self::FOCUS_MARKER . ' ';
    /**
     * Strip C0/C1 control bytes and every escape sequence from untrusted git
     * output. Applied before concatenation to prevent terminal escape
     * injection. Rides sugar-core's fail-closed sanitizer: the previous `/u`
     * preg pattern returned FALSE on malformed UTF-8 (git subjects can carry
     * arbitrary bytes), which silently skipped ALL stripping — ESC included.
     */
    private static function sanitize(string $s): string
    {
        return Sanitize::untrusted($s);
    }

    /**
     * The amber lane text: the stored arm request while a confirm is armed,
     * else the collector hint while any text buffer owns the keyboard
     * (candy-git-106 — one confirmation grammar, one lane).
     */
    private static function armNotice(App $a): ?string
    {
        if ($a->notice !== null) {
            return $a->notice;
        }

        if (!$a->isTyping()) {
            return null;
        }

        // The commit collector must say so: Enter commits there, so the
        // generic 'enter confirms' hint would lie about the newline chord
        // (candy-git-013).
        return $a->collectingCommit
            ? Lang::t($a->commitGpgSigns ? 'notice.commit_hint_signed' : 'notice.commit_hint')
            : Lang::t('notice.collect_hint');
    }

    /**
     * The one-row preview of a possibly multi-line commit message (CG-15):
     * first line verbatim, then an arrow glyph counting the lines below it.
     * Body text stays in the buffer — it cannot smash the frame layout.
     */
    private static function commitPreview(string $message): string
    {
        $lines = explode("\n", $message);
        if (count($lines) <= 1) {
            return $message;
        }

        return $lines[0] . ' ↵' . (count($lines) - 1) . ' ';
    }

    /**
     * The notice lanes are each exactly one physical row (candy-git-044):
     * multi-line git stderr (checkout conflicts print five to ten lines) is
     * collapsed to one bounded row by joining its non-empty lines with a
     * middot before the budget truncate runs — nothing important is hidden,
     * and extra rows can never push real content past the hard ceiling.
     */
    private static function oneLine(string $s): string
    {
        $kept = [];
        foreach (preg_split('/\r\n|\r|\n/', $s) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '') {
                $kept[] = $trimmed;
            }
        }

        return implode(' · ', $kept);
    }

    public static function render(App $a): string
    {
        $left     = self::statusPane($a);
        $branches = self::branchesPane($a);
        $log      = self::logPane($a);
        // A pane with no fitting budget contributes NO string at all —
        // joinVertical would turn the empty one into a blank row and
        // reintroduce the very overflow the budgets just removed
        // (candy-git-033).
        $right = match (true) {
            $branches === '' => $log,
            $log === ''      => $branches,
            default          => Layout::joinVertical(Position::LEFT, $branches, $log),
        };
        $body = match (true) {
            $left === ''   => $right,
            $right === ''  => $left,
            default        => Layout::joinHorizontal(Position::TOP, $left, '  ', $right),
        };

        // The summary is git's first porcelain line: branch names are user
        // data, and a hostile repo can name a branch with escape payloads or
        // simply a kilometre of text (candy-git-008). Sanitize first, then
        // truncate the whole badge to what the bar leaves after the title —
        // as a styled unit, never by cutting inside an SGR sequence.
        $title  = Style::new()->bold()->foreground(Color::hex('#fde68a'))
            ->render(Lang::t('ui.title.app'));
        $header = $title;
        if ($a->branchSummary !== '') {
            $gap    = '   ';
            $budget = $a->barWidth();
            $avail  = $budget === PHP_INT_MAX ? PHP_INT_MAX : max(0, $budget - Width::of(Lang::t('ui.title.app')) - Width::of($gap));
            $badge  = self::truncate(self::sanitize("[{$a->branchSummary}]"), $avail);
            if ($badge !== '') {
                $header = $title . $gap . Style::new()->foreground(Color::hex('#a78bfa'))->render($badge);
            }
        }

        // The key-hint strip is rebuilt contextually (candy-git-032): the
        // monolithic ~220-268-cell sentence truncated tail-first, so
        // q/?/push — the affordances the strip exists to teach — never
        // survived at any realistic width. Essentials come first, the
        // focused pane's verbs next, rare global verbs last; App's
        // hintRows() pays for a second row on screens that can afford one.
        $help = self::keyHints($a);

        $err = '';
        if ($a->error !== null) {
            $err = "\n " . Style::new()->foreground(Color::hex('#ff5f87'))->bold()
                ->render(self::truncate(Lang::t('ui.error_prefix') . self::oneLine(self::sanitize($a->error)), $a->barWidth()));
        }

        $notice = '';
        // One confirmation grammar (candy-git-106): the amber lane carries the
        // arm's stored request when one is live, else the collector hint while
        // a text buffer owns the keyboard. It is not an error state and does
        // not ride the red slot (candy-git-047).
        $noticeText = self::armNotice($a);
        if ($noticeText !== null) {
            $notice = "\n " . Style::new()->foreground(Color::hex('#fde68a'))->bold()
                ->render(self::truncate(self::oneLine(self::sanitize($noticeText)), $a->barWidth()));
        }

        $success = '';
        if ($a->successMessage !== null) {
            $success = "\n " . Style::new()->foreground(Color::hex('#6ee7b7'))
                ->render(self::truncate(self::oneLine(self::sanitize($a->successMessage)), $a->barWidth()));
        }

        // candy-git-022: the cursor modeline carries deliberately NO Style
        // wrapper. Under TERM=dumb sugar-style answers every decoration
        // with the empty string, so a styled line here would vanish
        // exactly when the reverse-video row cursor also vanishes — and
        // mutating keys would act on invisible rows. Plain text survives
        // every palette; sanitize still fences hostile repo content.
        $cursor = '';
        $cursorTarget = $a->cursorTarget();
        if ($cursorTarget !== null) {
            $cursor = "\n " . self::truncate(
                Lang::t('ui.cursor_line', ['target' => self::sanitize($cursorTarget)]),
                $a->barWidth()
            );
        }

        $commitBar = '';
        if ($a->collectingCommit) {
            // candy-git-013: multi-line buffer, single-row preview; the amend
            // prefill asks for its rewrite honestly in its own prompt.
            $commitBar = "\n " . Style::new()->foreground(Color::hex('#6ee7b7'))
                ->render(self::barLine(
                    Lang::t($a->commitAmend ? 'commit.prompt_amend' : 'commit.prompt'),
                    self::sanitize(self::commitPreview($a->commitMessage)),
                    $a->barWidth()
                ));
        }

        $branchBar = '';
        if ($a->collectingBranchName) {
            // A base captured from a log row changes the question the bar
            // asks (candy-git-038): both keys stay literal for LangCoverageTest.
            $branchPrompt = $a->pendingBranchBase !== null
                ? Lang::t('branch.prompt_from', ['sha' => $a->pendingBranchBase])
                : Lang::t('branch.prompt');
            $branchBar = "\n " . Style::new()->foreground(Color::hex('#fde68a'))
                ->render(self::barLine($branchPrompt, self::sanitize($a->branchName), $a->barWidth()));
        }

        $mergeBar = '';
        if ($a->collectingMergeTarget === true) {
            $mergeBar = "\n " . Style::new()->foreground(Color::hex('#a78bfa'))
                ->render(self::barLine(Lang::t('merge.prompt'), self::sanitize($a->mergeTarget), $a->barWidth()));
        }

        // Stash message buffer, shown inside the stash overlay (candy-git-014):
        // green like a write, the untracked prompt is a distinct key so
        // -u is visible in the bar itself, not only in the chosen verb.
        $stashBar = '';
        $stashFilterBar = '';
        if ($a->stashFiltering) {
            // candy-git-029: the '/' search bar. Amber like the other text
            // buffers; the tail window keeps the just-typed query visible.
            $stashFilterBar = "\n " . Style::new()->foreground(Color::hex('#fde68a'))
                ->render(self::barLine(Lang::t('stash.filter_prompt'), self::sanitize($a->stashFilterQuery), $a->barWidth()));
        }
        if ($a->collectingStash) {
            $stashBar = "\n " . Style::new()->foreground(Color::hex('#6ee7b7'))
                ->render(self::barLine(Lang::t($a->stashUntracked ? 'stash.prompt_untracked' : 'stash.prompt'), self::sanitize($a->stashMessage), $a->barWidth()));
        }

        $diffOverlay = '';
        if ($a->diffViewer !== null) {
            $diffOverlay = self::diffOverlay($a);
        }

        $rebaseOverlay = '';
        if ($a->showRebaseMenu === true) {
            $rebaseOverlay = self::rebaseOverlay($a);
        }

        $overlay = '';
        if ($a->showHelp === true) {
            $overlay = self::helpOverlay($a);
        }

        $stashOverlay = '';
        if ($a->stashManager !== null) {
            $stashOverlay = self::stashOverlay($a);
        }

        $cherryPickBar = '';
        if ($a->cherryPick !== null && $a->cherryPick->collecting) {
            $cherryPickBar = "\n " . Style::new()->foreground(Color::hex('#fde68a'))
                ->render(self::barLine(Lang::t('cherry_pick.prompt'), self::sanitize($a->cherryPick->commitRef), $a->barWidth()));
        }

        $worktreeOverlay = '';
        if ($a->worktrees !== null) {
            $worktreeOverlay = self::worktreeOverlay($a);
        }

        $interactiveRebaseOverlay = '';
        if ($a->interactiveRebase !== null) {
            $interactiveRebaseOverlay = self::interactiveRebaseOverlay($a);
        }

        $chrome = $help . $err . $notice . $success . $cursor . $commitBar . $branchBar . $mergeBar . $stashBar . $stashFilterBar . $diffOverlay . $rebaseOverlay . $stashOverlay . $cherryPickBar . $worktreeOverlay . $interactiveRebaseOverlay . $overlay;
        // candy-git-STEP-01: when the collapsed pane budget left no body and
        // an overlay is open, the empty body must not keep its own row —
        // that blank belonged to the overlay, and the ceiling ate the
        // overlay's first row for it. No overlay (or a painted body) keeps
        // the byte layout unchanged.
        $head = $body === '' && $a->overlayOpen() ? $header : $header . "\n" . $body;
        $frame = $head . "\n " . $chrome;

        // Hard ceiling: whatever the per-pane budgets missed, the frame never
        // ships more rows than the terminal has. The trailing empty
        // piece of explode-on-"\n" keeps the final newline byte-identical.
        if ($a->height !== null) {
            $lines = explode("\n", $frame);
            if (count($lines) > $a->height) {
                $lines = array_slice($lines, 0, $a->height);
            }
            $frame = implode("\n", $lines);
        }

        return $frame . "\n";
    }

    private static function statusPane(App $a): string
    {
        if ($a->statusBodyRows() === 0) {
            return ''; // shorter than a frame: the pane is hidden, not clipped (candy-git-033)
        }
        [$start, $shown, $above, $below] = self::rowWindow(count($a->status), $a->statusCursor, $a->statusBodyRows());
        $rows = [];
        if ($above > 0) {
            $rows[] = self::scrollHint(Lang::t('viewport.above', ['n' => $above]));
        }
        foreach (array_slice($a->status, $start, $shown, true) as $i => $row) {
            $idx  = $row['index_status'] ?? ' ';
            $work = $row['work_status']  ?? ' ';
            $path = self::truncate(self::sanitize($row['path'] ?? ''), $a->statusPathWidth());
            $marker = sprintf('%s%s ', $idx, $work);
            $line = $marker . $path;
            $st = Style::new();
            if ($idx !== ' ') $st = $st->foreground(Color::hex('#6ee7b7'));
            elseif ($work !== ' ') $st = $st->foreground(Color::hex('#fde68a'));
            else $st = $st->foreground(Color::hex('#c5b6dd'));
            if ($a->pane === Pane::Status && $i === $a->statusCursor) {
                $st = $st->reverse();
            }
            $rows[] = $st->render($line);
        }
        if ($rows === []) {
            $rows[] = Style::new()->foreground(Color::hex('#7d6e98'))
                ->render(Lang::t('status.clean'));
        }
        if ($below > 0) {
            $rows[] = self::scrollHint(Lang::t('viewport.below', ['n' => $below]));
        }
        return self::frame($a, Pane::Status, Lang::t('ui.pane.status'), implode("\n", $rows), $a->paneWidth());
    }

    private static function branchesPane(App $a): string
    {
        if ($a->branchesBodyRows() === 0) {
            return ''; // right column too short for even one stacked pane (candy-git-033)
        }
        [$start, $shown, $above, $below] = self::rowWindow(count($a->branches), $a->branchesCursor, $a->branchesBodyRows());
        $rows = [];
        if ($above > 0) {
            $rows[] = self::scrollHint(Lang::t('viewport.above', ['n' => $above]));
        }
        foreach (array_slice($a->branches, $start, $shown, true) as $i => $b) {
            $remote = $b['remote'] ?? false;
            $marker = $b['current'] ? '* ' : ($remote ? '~ ' : '  ');
            // Divergence badge rides %(upstream:track) counts, never git's
            // English words: glyphs only, so no locale fan-out and the
            // header summary keeps its monopoly on prose (candy-git-037).
            $badge = self::trackBadge($b);
            $gap   = $badge === '' ? 0 : 1 + Width::of($badge);
            $line  = $marker . self::truncate(self::sanitize($b['name']), max(1, $a->branchNameWidth() - $gap))
                . ($badge === '' ? '' : ' ' . $badge);
            $st = Style::new();
            $st = $b['current']
                ? $st->bold()->foreground(Color::hex('#fde68a'))
                : ($remote
                    ? $st->foreground(Color::hex('#7d8bb3'))
                    : $st->foreground(Color::hex('#c5b6dd')));
            if ($a->pane === Pane::Branches && $i === $a->branchesCursor) {
                $st = $st->reverse();
            }
            $rows[] = $st->render($line);
        }
        if ($rows === []) {
            // candy-git-093: same dim channel as the status empty state -
            // nothing-to-show is one chrome across all three panes.
            $rows[] = Style::new()->foreground(Color::hex('#7d6e98'))
                ->render(Lang::t('branches.empty'));
        }
        if ($below > 0) {
            $rows[] = self::scrollHint(Lang::t('viewport.below', ['n' => $below]));
        }
        return self::frame($a, Pane::Branches, Lang::t('ui.pane.branches'), implode("\n", $rows), $a->paneWidth());
    }

    /**
     * Compact divergence badge from branches() counts: `[↑2 ↓1]` for ahead and
     * behind, single arrow for one-sided, `[!]` when the upstream vanished.
     * Empty string for untracked or level branches. Glyphs only by design —
     * the badge needs no locale fan-out (candy-git-037).
     *
     * @param array<string, mixed> $b
     */
    private static function trackBadge(array $b): string
    {
        if ($b['remote'] ?? false) {
            return '';
        }
        if ($b['gone'] ?? false) {
            return '[!]';
        }
        $ahead  = $b['ahead'] ?? null;
        $behind = $b['behind'] ?? null;
        if ($ahead === null && $behind === null) {
            return '';
        }
        $parts = [];
        if ($ahead !== null && $ahead > 0) {
            $parts[] = '↑' . $ahead;
        }
        if ($behind !== null && $behind > 0) {
            $parts[] = '↓' . $behind;
        }
        return $parts === [] ? '' : '[' . implode(' ', $parts) . ']';
    }

    private static function logPane(App $a): string
    {
        if ($a->logBodyRows() === 0) {
            return ''; // no stacked-room left below branches (candy-git-033)
        }
        [$start, $shown, $above, $below] = self::rowWindow(count($a->log), $a->logCursor, $a->logBodyRows());
        $rows = [];
        if ($above > 0) {
            $rows[] = self::scrollHint(Lang::t('viewport.above', ['n' => $above]));
        }
        foreach (array_slice($a->log, $start, $shown, true) as $i => $entry) {
            $subject = self::sanitize($entry['subject']);
            // Author and relative age were parsed from git and never shown
            // (candy-git-015). They ride the same physical row as a muted
            // tail; the subject budget shrinks to keep the row inside it.
            $author = self::sanitize((string) ($entry['author'] ?? ''));
            $ago    = self::sanitize((string) ($entry['ago'] ?? ''));
            $meta   = $author === '' && $ago === '' ? '' : '  ·  ' . $author . ($ago === '' ? '' : '  ·  ' . $ago);
            $subjectMax = $a->logSubjectWidth() - ($meta === '' ? 0 : Width::of($meta));
            // Cell-width aware: mb_strlen counts codepoints, so CJK subjects
            // (double-width) overran the pane budget.
            if (Width::of($subject) > $subjectMax) {
                $subject = Width::truncate($subject, max(0, $subjectMax - 1)) . '…';
            }
            if ($a->pane === Pane::Log && $i === $a->logCursor) {
                // An outer reverse over an already-styled row died at the sha
                // span's trailing reset: everything after the sha — the gap,
                // the subject, the whole right side — rendered UNhighlighted
                // inside a "selected" band (candy-git-024). The diff overlay
                // already solves this by carrying the selection in every
                // segment; the log row adopts the same shape.
                $line = Style::new()->foreground(Color::hex('#fde68a'))->reverse()->render((string) $entry['sha'])
                    . Style::new()->reverse()->render('  ')
                    . Style::new()->reverse()->render($subject . $meta);
            } else {
                $line = Style::new()->foreground(Color::hex('#fde68a'))->render((string) $entry['sha'])
                    . '  ' . $subject
                    . Style::new()->foreground(Color::hex('#7d8bb3'))->render($meta);
            }
            $rows[] = $line;
        }
        if ($rows === []) {
            // candy-git-093: same dim channel as the status empty state.
            $rows[] = Style::new()->foreground(Color::hex('#7d6e98'))
                ->render(Lang::t('log.empty'));
        }
        if ($below > 0) {
            $rows[] = self::scrollHint(Lang::t('viewport.below', ['n' => $below]));
        }
        return self::frame($a, Pane::Log, Lang::t('ui.pane.log'), implode("\n", $rows), $a->paneWidth());
    }

    private static function truncate(string $s, int $max): string
    {
        if (Width::of($s) <= $max) {
            return $s;
        }
        return Width::truncate($s, max(0, $max - 1)) . '…';
    }

    /**
     * One-row collect-bar render: prompt + the tail of the buffer that fits
     * + the caret. candy-git-046: the head-anchored truncate used to cut the
     * caret itself off the right once a buffer passed the bar, so users typed
     * blind and one paste could make the text permanently invisible. The tail
     * window always shows what was just typed; a leading ellipsis says the
     * front is hidden, which is exactly the information a head-anchored bar
     * was withholding.
     */
    private static function barLine(string $prompt, string $buffer, int $max): string
    {
        $budget = $max - Width::string($prompt) - 1; // 1 cell for the caret

        return self::truncate($prompt . self::tailWindow($buffer, $budget) . '_', $max);
    }

    /**
     * Longest suffix of $s that fits $display cells, cluster-safely (the same
     * Width::nextCluster splitter as every truncation path), head-clipped
     * with a leading '…'. $s is expected already sanitized by the caller.
     */
    private static function tailWindow(string $s, int $cells): string
    {
        if ($cells <= 0) {
            return '';
        }
        if (Width::of($s) <= $cells) {
            return $s;
        }

        $budget = $cells - 1; // reserve the leading ellipsis cell
        $clusters = [];
        $i = 0;
        $len = strlen($s);
        while ($i < $len) {
            $cluster = Width::nextCluster($s, $i);
            $clusters[] = $cluster;
            $i += strlen($cluster);
        }

        $out = '';
        $outCells = 0;
        for ($k = count($clusters) - 1; $k >= 0; $k--) {
            $w = Width::string($clusters[$k]);
            if ($outCells + $w > $budget) {
                break;
            }
            $out = $clusters[$k] . $out;
            $outCells += $w;
        }

        return '…' . $out;
    }

    /**
     * Row window keeping $cursor visible in $visible rows of a $count-long
     * list, reserving one row per hidden side for the "+N above/below"
     * indicators. $visible = PHP_INT_MAX (size never reported) shows
     * everything — the historical byte-stable frame.
     *
     * @return array{int,int,int,int} start offset, row count, hidden above, hidden below
     */
    private static function rowWindow(int $count, int $cursor, int $visible): array
    {
        if ($count === 0 || $visible >= $count) {
            return [0, $count, 0, 0];
        }
        $cursor = max(0, min($cursor, $count - 1));
        if ($visible <= 1) {
            // One row only: the cursor row wins, indicators cost it a row.
            return [$cursor, 1, 0, 0];
        }
        if ($visible === 2) {
            // Both rows go to content; even a single indicator would push
            // the printed block over budget, so no labels are carried.
            return [max(0, min($cursor, $count - 2)), 2, 0, 0];
        }

        // Three rows or more: reserve one per indicator, and a flush side
        // frees its reserved row for list content.
        $body = $visible - 2;
        $start = max(0, min($cursor - intdiv($body, 2), $count - $body));
        $above = $start;
        $below = $count - $start - $body;
        if ($above === 0) {
            $body = $visible - 1;
            $below = $count - $body;
        } elseif ($below <= 0) {
            $start = $count - $body;
            $above = $start;
            $below = 0;
        }

        return [$start, $body, $above, $below];
    }

    /**
     * Maps a pointer press to the pane (and row) under it (P4-6a, the row's
     * mouse D23 click-to-select seat). The geometry is recomputed from the
     * SAME budgets and windowing the paint path uses — statusBodyRows(),
     * branchesBodyRows(), logBodyRows() and rowWindow() — so the hit test
     * agrees with what the user actually sees. It runs once per click, never
     * during painting.
     *
     * Coordinates are the decoder's: SGR mouse reports are 1-based, wire row
     * 1 is the app header, and the left frame's top border is wire row 2. A
     * frame spans top border, title row, its painted list rows, and bottom
     * border; its outer box is paneWidth() plus four columns of border and
     * padding. The left column owns wire columns 1..paneWidth+4; the
     * two-column gutter swallows the next two; the stacked right column
     * follows at paneWidth+7. A click that lands on a border, the title row,
     * or a scroll indicator focuses the pane without moving its cursor
     * (row null); anything outside the frames returns null.
     *
     * @return array{0: Pane, 1: int|null}|null
     */
    public static function hitTest(App $a, int $x, int $y): ?array
    {
        if ($a->overlayOpen() || $y < 2) {
            return null; // overlay owns the screen; row 1 is the header
        }

        $pw = $a->paneWidth();

        /** @var (callable(int,int,int): array{0:int,1:int,2:int,3:int}|null) $shape */
        $shape = static function (int $count, int $cursor, int $budget): ?array {
            if ($budget <= 0) {
                return null;
            }
            [$start, $shown, $above, $below] = self::rowWindow($count, $cursor, $budget);
            $painted = ($above > 0 ? 1 : 0) + $shown
                + ($count === 0 ? 1 : 0)
                + ($below > 0 ? 1 : 0);
            return [$start, $shown, $above, $painted];
        };

        $status = $shape(count($a->status), $a->statusCursor, $a->statusBodyRows());
        $branches = $shape(count($a->branches), $a->branchesCursor, $a->branchesBodyRows());
        $logs = $shape(count($a->log), $a->logCursor, $a->logBodyRows());

        $leftOuter = $pw + 4;                 // status frame's last wire column
        $rightX = $status !== null ? $leftOuter + 3 : 1; // past the two-cell gutter
        $inLeft = $status !== null && $x >= 1 && $x <= $leftOuter;
        $inRight = !$inLeft && ($branches !== null || $logs !== null)
            && $x >= $rightX && $x <= $rightX + $leftOuter - 1;

        if ($inLeft) {
            return self::hitPane(Pane::Status, $status, $y, 2);
        }
        if (!$inRight) {
            return null; // gutter, dead margin, strip: a click answers nothing
        }

        if ($branches !== null) {
            $logTop = 2 + $branches[3] + 3; // border, title, painted rows, border stack
            if ($y < $logTop) {
                return self::hitPane(Pane::Branches, $branches, $y, 2);
            }
            if ($logs !== null) {
                return self::hitPane(Pane::Log, $logs, $y, $logTop);
            }
            return null;
        }

        return $logs !== null ? self::hitPane(Pane::Log, $logs, $y, 2) : null;
    }

    /**
     * Row arithmetic inside one pane: wire top is the pane's top border row,
     * the title row follows it, and the painted list rows begin below that.
     *
     * @param array{0:int,1:int,2:int,3:int}|null $win [start, shown, above, painted]
     * @return array{0: Pane, 1: int|null}|null
     */
    private static function hitPane(Pane $pane, ?array $win, int $y, int $top): ?array
    {
        if ($win === null) {
            return null;
        }
        [$start, $shown, $above, $painted] = $win;
        if ($y < $top || $y > $top + $painted + 2) {
            return null; // above/below this frame: another region of the screen
        }
        if ($y <= $top + 1 || $y === $top + $painted + 2) {
            return [$pane, null]; // border or title row: focus only
        }
        $listIndex = $y - $top - 2 - ($above > 0 ? 1 : 0);
        if ($listIndex >= 0 && $listIndex < $shown) {
            return [$pane, $start + $listIndex];
        }
        return [$pane, null]; // indicator or empty-state filler: focus only
    }

    /** Dim scroll indicator ("+12 below") for windowed lists. */
    private static function scrollHint(string $text): string
    {
        return Style::new()->foreground(Color::hex('#7d6e98'))->italic()
            ->render(' ' . $text);
    }

    /**
     * Overlay box width: the historical constant is a ceiling, not a floor —
     * a narrow terminal shrinks the box instead of overflowing it.
     */
    private static function overlayWidth(App $a, int $max): int
    {
        if ($a->width === null) {
            return $max;
        }
        // The style box spends 2 columns on the rounded border and 2 more on
        // the horizontal padding OUTSIDE the given content width (measured:
        // width(58) prints a 62-cell border row), so the content budget is
        // terminal width minus 6.
        return max(16, min($max, $a->width - 6));
    }

    private static function frame(App $a, Pane $p, string $title, string $body, int $width): string
    {
        $border = Border::rounded();
        $st = Style::new()->border($border)->padding(0, 1)->width($width);
        if ($a->pane === $p) {
            $st = $st->borderForeground(Color::hex('#ff5f87'));
            // Focus is a dual channel — the accent border plus
            // a text marker, so pane focus stays legible under NO_COLOR,
            // TERM=dumb, an ASCII palette, or any color-stripping path.
            $title = self::FOCUS_PREFIX . $title;
        } else {
            $st = $st->borderForeground(Color::hex('#4a3868'));
        }
        return $st->render(Style::new()->bold()->render($title) . "\n" . $body);
    }

    /**
     * The contextual strip's (key, meaning) pairs in priority order
     * (candy-git-032): general essentials, the focused pane's verbs
     * (only while no overlay owns the keys), then the rare global verbs.
     * Every meaning rides an existing help.* key — the same catalog the
     * help overlay reads, so the strip and the manual can never disagree.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function hintPairs(App $a): array
    {
        $general = [
            ['?', 'help.context_general'],
            ['q', 'help.quit'],
            ['tab', 'help.switch_pane'],
            ['shift+tab', 'help.switch_pane_back'],
            ['R', 'help.refresh'],
        ];
        $pane = $a->overlayOpen() ? [] : match ($a->pane) {
            Pane::Status => [
                ['enter', 'help.diff_viewer'],
                ['s', 'help.stage_single'],
                ['a', 'help.stage_all'],
                ['d', 'help.discard'],
                ['c', 'help.commit'],
            ],
            Pane::Branches => [
                ['space', 'help.checkout'],
                ['n', 'help.new_branch'],
                ['D', 'help.delete_branch'],
            ],
            Pane::Log => [
                ['enter', 'help.log_details'],
                ['V', 'help.cherry_pick'],
            ],
        };
        $global = [
            ['u', 'help.undo'],
            ['ctrl+r', 'help.redo'],
            ['PgUp/PgDn', 'help.viewport'],
            ['f', 'help.fetch'],
            ['p', 'help.pull'],
            ['P', 'help.push'],
            ['S', 'help.stash'],
            ['w', 'help.worktrees'],
            ['i', 'help.interactive_rebase'],
            ['M', 'help.merge'],
            ['r', 'help.rebase'],
            ['A', 'help.amend'],
        ];
        return array_merge($general, $pane, $global);
    }

    /**
     * The key-hint strip itself. The null-height legacy path keeps the
     * monolithic sentence byte-identically (the first-frame contract
     * ViewportTest pins); sized frames get the contextual pair bar, one
     * row on short screens and two once the frame can pay it. A pair that
     * cannot fit a row alone is DROPPED — priority order means what gets
     * dropped is always the rarest verb, never `q`.
     */
    private static function keyHints(App $a): string
    {
        if ($a->height === null) {
            return self::truncate(
                Style::new()->foreground(Color::hex('#7d6e98'))
                    ->render(Lang::t('help.keyhints')),
                $a->barWidth()
            );
        }

        $sep     = ' · ';
        $budget  = $a->barWidth();
        $limit   = $budget === PHP_INT_MAX ? PHP_INT_MAX : $budget - 1; // rows ride behind the frame's leading space
        $maxRows = $a->hintRows();
        $rows    = [[]];
        $width   = 0;
        foreach (self::hintPairs($a) as [$key, $meaningKey]) {
            $meaning = Lang::t($meaningKey);
            $current = count($rows) - 1;
            $cells   = Width::of($key) + 2 + Width::of($meaning);
            $needed  = ($rows[$current] === [] ? 0 : Width::of($sep)) + $cells;
            if ($width + $needed > $limit) {
                if ($rows[$current] === []) {
                    continue; // cannot fit alone: drop the rarest, keep the row honest
                }
                if (count($rows) >= $maxRows) {
                    break; // the budget is spent; priority order chose the loser
                }
                $rows[] = [];
                $width  = 0;
                if ($cells > $limit) {
                    continue; // fresh row, and it still cannot fit alone
                }
                $rows[count($rows) - 1][] = [$key, $meaning];
                $width += $cells;
                continue;
            }
            $width += $needed;
            $rows[$current][] = [$key, $meaning];
        }

        $out = [];
        foreach ($rows as $pairs) {
            if ($pairs === []) {
                continue;
            }
            $cells = [];
            foreach ($pairs as [$key, $meaning]) {
                $cells[] = Style::new()->foreground(Color::hex('#6ee7b7'))->render($key)
                    . '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render($meaning);
            }
            $out[] = self::truncate(implode($sep, $cells), $limit);
        }
        return implode("\n ", $out);
    }

    private static function helpOverlay(App $a): string
    {
        $lines = [
            Style::new()->bold()->foreground(Color::hex('#fde68a'))->render(Lang::t('ui.title.help')),
            '',
            Style::new()->foreground(Color::hex('#c5b6dd'))->render(Lang::t('ui.group.general')),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('?') . '  ' . Lang::t('help.context_general'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('q') . '  ' . Lang::t('help.quit'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('R') . '  ' . Lang::t('help.refresh'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('tab') . '  ' . Lang::t('help.switch_pane'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('shift+tab') . '  ' . Lang::t('help.switch_pane_back'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('c') . '  ' . Lang::t('help.commit'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('A') . '  ' . Lang::t('help.amend'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('n') . '  ' . Lang::t('help.new_branch'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('d') . '  ' . Lang::t('help.discard'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('enter') . '  ' . Lang::t('help.diff_viewer'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('f') . '  ' . Lang::t('help.fetch'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('p') . '  ' . Lang::t('help.pull'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('P') . '  ' . Lang::t('help.push'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('u') . '  ' . Lang::t('help.undo'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('ctrl+r') . '  ' . Lang::t('help.redo'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('S') . '  ' . Lang::t('help.stash'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('V') . '  ' . Lang::t('help.cherry_pick'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('w') . '  ' . Lang::t('help.worktrees'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('i') . '  ' . Lang::t('help.interactive_rebase'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('M') . '  ' . Lang::t('help.merge'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('r') . '  ' . Lang::t('help.rebase'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('ctrl+c') . '  ' . Lang::t('help.ctrl_c'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('esc') . '  ' . Lang::t('help.close_help'),
            '',
            Style::new()->foreground(Color::hex('#c5b6dd'))->render(Lang::t('help.pane_navigation')),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('j/k') . '  ' . Lang::t('help.move_cursor'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('PgUp/PgDn/Home/End') . '  ' . Lang::t('help.viewport'),
            '',
        ];

        if ($a->pane === Pane::Status) {
            $lines = array_merge($lines, [
                Style::new()->foreground(Color::hex('#c5b6dd'))->render(Lang::t('help.pane_status')),
                '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('s') . '  ' . Lang::t('help.stage_single'),
                '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('a') . '  ' . Lang::t('help.stage_all'),
                '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('??') . '  ' . Lang::t('help.porcelain_legend'),
            ]);
        } elseif ($a->pane === Pane::Branches) {
            $lines = array_merge($lines, [
                Style::new()->foreground(Color::hex('#c5b6dd'))->render(Lang::t('help.pane_branches')),
                '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('space') . '  ' . Lang::t('help.checkout'),
                '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('D') . '  ' . Lang::t('help.delete_branch'),
            ]);
        } elseif ($a->pane === Pane::Log) {
            $lines = array_merge($lines, [
                Style::new()->foreground(Color::hex('#c5b6dd'))->render(Lang::t('help.pane_log')),
                '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('enter') . '  ' . Lang::t('help.log_details'),
            ]);
        }

        // The box is windowed, not clipped (candy-git-033): every line used
        // to render into the box and the hard ceiling then amputated its
        // tail, so on laptop-height frames (h<=23 probed) the pane-specific
        // key sections — the reason a user opened help at all — fell
        // off-screen with no cue that more existed. The rowWindow contract
        // (same as the list panes) keeps the reading position visible and
        // carries the '+N above/below' indicators; App's modal key block
        // pages it.
        $visible = $a->overlayBodyRows();
        if ($visible !== PHP_INT_MAX) {
            $visible -= 2; // the box's own two border rows
        }
        if ($visible < 1) {
            // Below threshold: a one-row notice instead of a clipped box.
            // The old floor was <3 — an honest minimum box is two border
            // rows plus one content row, and with the overlay-first budget
            // (candy-git-STEP-01) the fabricated pane floor that once made
            // a 3-row card unwinnable is gone, so a 1-visible row card now
            // fits where it previously silently fell to the notice
            // (candy-git-033 rationale, re-scoped).
            return "\n " . Style::new()->foreground(Color::hex('#fde68a'))
                ->render(self::truncate(Lang::t('help.too_short'), $a->barWidth())) . "\n";
        }
        $count = count($lines);
        [$start, $shown, $above, $below] = self::rowWindow($count, $a->helpScroll, $visible);
        $windowed = [];
        if ($above > 0) {
            $windowed[] = self::scrollHint(Lang::t('viewport.above', ['n' => $above]));
        }
        foreach (array_slice($lines, $start, $shown) as $row) {
            $windowed[] = $row;
        }
        if ($below > 0) {
            $windowed[] = self::scrollHint(Lang::t('viewport.below', ['n' => $below]));
        }
        $lines = $windowed;

        $border = Border::rounded();
        $box = Style::new()
            ->border($border)
            ->borderForeground(Color::hex('#a78bfa'))
            ->foreground(Color::hex('#c5b6dd'))
            ->padding(0, 1)
            ->width(self::overlayWidth($a, 52))
            ->render(implode("\n", $lines));

        return "\n\n" . $box . "\n";
    }

    private static function diffOverlay(App $a): string
    {
        $dv = $a->diffViewer;
        if ($dv === null) {
            return '';
        }

        $lines = [];
        $titleBox = self::overlayWidth($a, 72);
        $lines[] = Style::new()->bold()->foreground(Color::hex('#fde68a'))
            ->render(Lang::t('ui.diff_prefix') . self::truncate(self::sanitize($dv->path), max(6, $titleBox - 10))
                . ' ' . ($dv->readOnly
                    ? Lang::t('diff.side_commit')
                    : ($dv->cached
                        ? Lang::t('diff.side_staged')
                        : Lang::t('diff.side_worktree'))));

        // Syntax pass: accent recognized-language tokens inside diff
        // bodies. '' language (or an unaccentable line) keeps the plain
        // whole-line rendering below byte-for-byte (DiffHighlighter opt-in law).
        $language = DiffHighlighter::languageForPath($dv->path);

        // Window the diff body to the terminal height —
        // every line used to be appended below the frame where nothing could
        // reach it. The window is anchored at scrollOffset, a LINE position
        // the user pages through independently of the hunk selection
        // (candy-git-045: hunk-only navigation stranded every tall hunk at
        // its first screen; candy-git-122: an offset-derived window slices
        // O(visible) rows per navigation instead of re-materialising the
        // whole hunk). The selected hunk keeps its highlight wherever it
        // lies; hunk jumps bring their hunk into view. Lines clip to the box
        // width. The 3 reserved rows are the title, the navigation hint, and
        // one scroll indicator at most.
        $boxW = self::overlayWidth($a, 72);
        $inner = max(10, $boxW - 5);
        // Top-anchored paging (candy-git-045): unlike a selection list, a
        // text viewer reads from its first line — j/k and the page keys
        // move the TOP of the window, and the rowWindow indicator contract
        // is mirrored here by hand.
        $count = count($dv->lines);
        $visible = max(1, $a->overlayBodyRows() - 3);
        if ($count === 0 || $visible >= $count) {
            [$winStart, $winShown, $above, $below] = [0, $count, 0, 0];
        } else {
            $body = max(1, $visible - 2);
            $winStart = max(0, min($dv->scrollOffset, $count - $body));
            $above = $winStart;
            $below = $count - $winStart - $body;
            if ($above === 0) {
                $body = max(1, $visible - 1);
                $below = $count - $winStart - $body;
            } elseif ($below <= 0) {
                $winStart = $count - $body;
                $above = $winStart;
                $below = 0;
            }
            $winShown = $body;
        }
        if ($above > 0) {
            $lines[] = self::scrollHint(Lang::t('viewport.above', ['n' => $above]));
        }

        // The selected-hunk bounds are loop-invariant; hoist them out.
        $selStart = -1;
        $selEnd = -1;
        $hunkIdx = array_search($dv->hunkCursor, $dv->hunkStarts, true);
        if ($hunkIdx !== false) {
            $selStart = (int) $dv->hunkCursor;
            $selEnd = $hunkIdx + 1 < count($dv->hunkStarts)
                ? $dv->hunkStarts[$hunkIdx + 1] - 1
                : count($dv->lines) - 1;
        }

        // Loop-invariant scan of the whole blob, hoisted once: entry $i
        // describes raw row $i (see the color match below).
        $kinds = [];
        foreach (UnifiedScan::lines($dv->lines) as $scanIndex => $scanned) {
            $kinds[$scanIndex] = $scanned->kind;
        }

        foreach (array_slice($dv->lines, $winStart, $winShown, true) as $i => $line) {
            $isSelectedHunkLine = ($i >= $selStart && $i <= $selEnd);

            $st = Style::new();
            $line = self::truncate(self::sanitize($line), $inner);
            // P3-4c-git fold L3: color rides the SAME scanned grammar that
            // navigation learned in fold L1, not a second leading-byte
            // regex of its own. UnifiedScan::lines() returns exactly one
            // entry per raw row, so the list is index-aligned with the
            // viewer's lines; the scan deliberately sees pre-sanitize bytes
            // (control bytes cannot forge a marker; sanitize only decorates
            // what is painted). Section headers, extended headers, the
            // no-newline annotation and anything outside a counted hunk are
            // metadata and keep the context color, as the retired regex
            // intended. Two deliberate divergences, both alignment wins: a
            // header-prefixed row that lands inside an open unspent hunk is
            // content by the hunk grammar, and a degenerate double-at row
            // the navigation grammar already refuses no longer steals the
            // hunk-header purple.
            $st = match ($kinds[$i] ?? ScanRowKind::OutsideHunk) {
                ScanRowKind::Insert => $st->foreground(Color::hex('#6ee7b7')),
                ScanRowKind::Delete => $st->foreground(Color::hex('#ff5f87')),
                ScanRowKind::HunkHeader => $st->foreground(Color::hex('#a78bfa'))->italic(),
                default => $st->foreground(Color::hex('#c5b6dd')),
            };

            if ($isSelectedHunkLine) {
                $st = $st->reverse();
            }

            $spans = DiffHighlighter::tokenizeLine($line, $language);
            if ($spans === null) {
                $lines[] = $st->render(' ' . $line);
                continue;
            }

            // Marker (+/-/space) and unclassified content keep the diff-state
            // color; only recognized tokens steal the accent.
            $row = $st->render(' ' . $line[0]);
            foreach ($spans as $span) {
                $spanStyle = $span->kind === TokenKind::Plain
                    ? $st
                    : self::syntaxAccent($span->kind, $isSelectedHunkLine);
                $row .= $spanStyle->render($span->text);
            }
            $lines[] = $row;
        }
        if ($below > 0) {
            $lines[] = self::scrollHint(Lang::t('viewport.below', ['n' => $below]));
        }

        if ($dv->partialTail === true) {
            // candy-git-040: the capture hit the 4 MiB ceiling; say so where
            // the user reads it, before the hint line. Post-window append,
            // so it cannot displace diff content (same lane as scrollHint).
            $lines[] = Style::new()->foreground(Color::hex('#fde68a'))
                ->render(self::truncate('  ' . Lang::t('diff.partial_tail'), $inner));
        }

        $hint = Style::new()->foreground(Color::hex('#7d6e98'))
            ->render($dv->readOnly
                ? Lang::t('diff.details_hint')
                : ($dv->cached
                    ? Lang::t('diff.navigation_hint_cached')
                    : Lang::t('diff.navigation_hint')));

        $border = Border::rounded();
        $box = Style::new()
            ->border($border)
            ->borderForeground(Color::hex('#a78bfa'))
            ->padding(0, 1)
            ->width($boxW)
            ->render(implode("\n", $lines) . "\n" . $hint);

        return "\n" . $box . "\n";
    }

    /**
     * Accent style for one recognized syntax token inside a diff body line.
     * Hues extend the overlay palette (amber/violet/dim already frame the
     * diff); Plain is never asked for — the caller keeps the line-state
     * color for unclassified text. Exhaustive over TokenKind by design.
     */
    private static function syntaxAccent(TokenKind $kind, bool $selected): Style
    {
        $style = match ($kind) {
            TokenKind::Keyword => Style::new()->foreground(Color::hex('#89b4fa')),
            TokenKind::StringToken => Style::new()->foreground(Color::hex('#fde68a')),
            TokenKind::Number => Style::new()->foreground(Color::hex('#a78bfa')),
            TokenKind::Comment => Style::new()->foreground(Color::hex('#7d6e98'))->italic(),
            TokenKind::Plain => Style::new()->foreground(Color::hex('#c5b6dd')),
        };

        return $selected === true ? $style->reverse() : $style;
    }

    private static function rebaseOverlay(App $a): string
    {
        $kind = $a->rebaseMenuKind;
        $title = match ($kind) {
            'cherry' => 'ui.title.cherry',
            'merge' => 'ui.title.merge',
            default => 'ui.title.rebase',
        };
        $prompt = match ($kind) {
            'cherry' => 'rebase.cherry_prompt',
            'merge' => 'rebase.merge_prompt',
            default => 'rebase.prompt',
        };
        $lines = [
            Style::new()->bold()->foreground(Color::hex('#a78bfa'))
                ->render(Lang::t($title)),
            '',
            Style::new()->foreground(Color::hex('#c5b6dd'))
                ->render(Lang::t($prompt)),
            // candy-git-007 (2026-12-16): one blank lead (the stashOverlay rhythm), not two —
            // a second blank shifted every action row below the family's cadence.
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('c') . '  ' . Lang::t('rebase.continue'),
            '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('a') . '  ' . Lang::t('rebase.abort'),
        ];
        if ($kind === 'rebase') {
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('s') . '  ' . Lang::t('rebase.skip');
        }
        $lines[] = '';
        $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('esc') . '  ' . Lang::t('rebase.cancel');

        $border = Border::rounded();
        $box = Style::new()
            ->border($border)
            ->borderForeground(Color::hex('#a78bfa'))
            ->foreground(Color::hex('#c5b6dd'))
            ->padding(0, 1)
            ->width(self::overlayWidth($a, 40))
            ->render(implode("\n", $lines));

        return "\n\n" . $box . "\n";
    }

    private static function stashOverlay(App $a): string
    {
        $sm = $a->stashManager;
        if ($sm === null) return '';

        $lines = [
            Style::new()->bold()->foreground(Color::hex('#a78bfa'))->render(Lang::t('ui.title.stashes')),
            '',
        ];

        // Window the entries list to the terminal height
        // (13 = title, blanks, and the fixed action footer: s/u/p/a/d//j-k/esc;
        // candy-git-029 added the '/' row)
        // and clip lines to the box width.
        // candy-git-STEP-10 (2026-12-20): this 13 is the same chrome the
        // rebase card now derives in Renderer::chromeRows() — 11 static
        // lines that always ship around the windowed list plus the 2 border
        // rows. It re-verify-equals that derivation today, so the magic is
        // left standing (no behavior change); chromeRows is the reference
        // for what the number means.
        $boxW = self::overlayWidth($a, 64);
        $inner = max(10, $boxW - 5);
        if ($sm->stashes === []) {
            $lines[] = Style::new()->foreground(Color::hex('#7d6e98'))->render(Lang::t('stash.empty'));
        } else {
            [$start, $shown, $above, $below] = self::rowWindow(
                count($sm->stashes), $sm->cursor, max(1, $a->overlayBodyRows() - 13)
            );
            if ($above > 0) {
                $lines[] = self::scrollHint(Lang::t('viewport.above', ['n' => $above]));
            }
            foreach (array_slice($sm->stashes, $start, $shown, true) as $i => $entry) {
                $line = self::truncate(self::sanitize($entry->displayLine()), $inner);
                $st = Style::new()->foreground(Color::hex('#c5b6dd'));
                if ($i === $sm->cursor) {
                    $st = $st->reverse()->foreground(Color::hex('#fde68a'));
                }
                $lines[] = '  ' . $st->render($line);
            }
            if ($below > 0) {
                $lines[] = self::scrollHint(Lang::t('viewport.below', ['n' => $below]));
            }
        }

        $lines[] = '';
        $lines[] = '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('s') . '  ' . Lang::t('stash.push');
        $lines[] = '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('u') . '  ' . Lang::t('stash.push_untracked');
        $lines[] = '  ' . Style::new()->foreground(Color::hex('#fde68a'))->render('p') . '  ' . Lang::t('stash.pop');
        $lines[] = '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('a') . '  ' . Lang::t('stash.apply');
        $lines[] = '  ' . Style::new()->foreground(Color::hex('#ff5f87'))->render('d') . '  ' . Lang::t('stash.drop');
        $lines[] = '  ' . Style::new()->foreground(Color::hex('#fde68a'))->render('/') . '  ' . Lang::t('stash.filter');
        $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('j/k') . '  ' . Lang::t('help.move_cursor');
        $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('esc') . '  ' . Lang::t('help.close_help');

        $border = Border::rounded();
        $box = Style::new()
            ->border($border)
            ->borderForeground(Color::hex('#a78bfa'))
            ->foreground(Color::hex('#c5b6dd'))
            ->padding(0, 1)
            ->width($boxW)
            ->render(implode("\n", $lines));

        return "\n" . $box . "\n";
    }

    private static function worktreeOverlay(App $a): string
    {
        $wt = $a->worktrees;
        if ($wt === null) return '';

        // Window the worktree list and clip paths to the box width.
        $boxW = self::overlayWidth($a, 64);
        $inner = max(10, $boxW - 5);
        $lines = [
            Style::new()->bold()->foreground(Color::hex('#a78bfa'))->render(Lang::t('ui.title.worktrees')),
            '',
        ];

        if ($wt->adding === true) {
            $lines[] = Style::new()->foreground(Color::hex('#c5b6dd'))->render(Lang::t('worktree.add_prompt'));
            // CG-24: Tab toggles which field edits; the caret and the hot
            // label color follow it, so the branch slot is visibly fillable.
            $onPath = $wt->addField === 'path';
            $pathTxt  = Style::new()->foreground($onPath ? Color::hex('#fde68a') : Color::hex('#7d6e98'))
                ->render(self::truncate(self::sanitize($wt->newPath), $inner - 8));
            $lines[] = '  ' . Lang::t('ui.label.path') . $pathTxt . ($onPath ? '_' : '');
            $branchShown = $wt->newBranch !== '' ? self::sanitize($wt->newBranch) : self::sanitize(Lang::t('worktree.branch_head_default'));
            $branchTxt = Style::new()->foreground($onPath ? Color::hex('#7d6e98') : Color::hex('#fde68a'))
                ->render(self::truncate($branchShown, $inner - 10));
            $lines[] = '  ' . Lang::t('ui.label.branch') . $branchTxt . ($onPath ? '' : '_');
            $lines[] = '';
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('tab') . '  ' . Lang::t('worktree.switch_field');
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('enter') . '  ' . Lang::t('worktree.confirm_add');
            // candy-git-031: mid-add, c IS a path letter - the collector owns
            // the keyboard and the cancel arm only stands when not adding.
            // The labeled exit for this mode is the one that actually works.
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('esc') . '  ' . Lang::t('help.close_help');
        } elseif ($wt->removing === true) {
            $current = $wt->current();
            $lines[] = Style::new()->foreground(Color::hex('#ff5f87'))->render(Lang::t('worktree.remove_confirm', ['path' => self::truncate(self::sanitize($current?->path ?? ''), $inner)]));
            $lines[] = '';
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#ff5f87'))->render('enter') . '  ' . Lang::t('worktree.confirm_remove');
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('c') . '  ' . Lang::t('help.close_help');
        } else {
            if ($wt->worktrees === []) {
                $lines[] = Style::new()->foreground(Color::hex('#7d6e98'))->render(Lang::t('worktree.empty'));
            } else {
                // candy-git-STEP-10 (2026-12-20): the 9 here is 7 static
                // lines around the windowed list (title, blank, blank, a, d,
                // j/k, esc) plus the 2 border rows — the same chrome
                // Renderer::chromeRows() derives for the rebase card. It
                // re-verify-equals that derivation today; left as the magic
                // (comment-only, no behavior change).
                [$start, $shown, $above, $below] = self::rowWindow(
                    count($wt->worktrees), $wt->cursor, max(1, $a->overlayBodyRows() - 9)
                );
                if ($above > 0) {
                    $lines[] = self::scrollHint(Lang::t('viewport.above', ['n' => $above]));
                }
                foreach (array_slice($wt->worktrees, $start, $shown, true) as $i => $entry) {
                    $suffix = '';
                    if ($entry->branch !== '') {
                        $suffix .= ' (' . self::sanitize($entry->branch) . ')';
                    } elseif ($entry->detached) {
                        // candy-git-082: detached is a state worth naming,
                        // not a blank column to guess at.
                        $suffix .= ' (' . Lang::t('worktree.detached') . ')';
                    }
                    if ($i === 0) {
                        // The refusal seat for d on row 0 explains itself
                        // when the row is labeled (candy-git-089).
                        $suffix .= ' (' . Lang::t('worktree.main') . ')';
                    }
                    // candy-git-003: the badges are part of the row. Reserve
                    // their width BEFORE clamping the path, then re-clamp the
                    // composed line so a suffix alone can never push the box
                    // past its inner width.
                    $line = self::truncate(self::sanitize($entry->path), max(0, $inner - Width::of($suffix))) . $suffix;
                    $line = self::truncate($line, $inner);
                    $st = Style::new()->foreground(Color::hex('#c5b6dd'));
                    if ($i === $wt->cursor) {
                        $st = $st->reverse()->foreground(Color::hex('#fde68a'));
                    }
                    $lines[] = '  ' . $st->render($line);
                }
                if ($below > 0) {
                    $lines[] = self::scrollHint(Lang::t('viewport.below', ['n' => $below]));
                }
            }
            $lines[] = '';
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('a') . '  ' . Lang::t('worktree.add');
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#ff5f87'))->render('d') . '  ' . Lang::t('worktree.remove');
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('j/k') . '  ' . Lang::t('help.move_cursor');
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('esc') . '  ' . Lang::t('help.close_help');
        }

        $border = Border::rounded();
        $box = Style::new()
            ->border($border)
            ->borderForeground(Color::hex('#a78bfa'))
            ->foreground(Color::hex('#c5b6dd'))
            ->padding(0, 1)
            ->width($boxW)
            ->render(implode("\n", $lines));

        return "\n" . $box . "\n";
    }

    /**
     * Rows of fixed chrome the interactive-rebase card ships around its
     * windowed todo list — the number the row reserve must bill so the box
     * closes inside the overlay region instead of over-shipping one row and
     * letting the hard ceiling eat the tail (candy-git-010).
     *
     * The sibling overlays carry the same total as a hand-tuned magic — the
     * stash card bills 13 (its 11 static lines + 2 borders), the worktree
     * card 9 (7 + 2). This derives the rebase card's number from the lines
     * that always paint, mode-aware, so a footer row added later moves the
     * budget instead of silently drifting it. The two border rows are the
     * charge helpOverlay names verbatim at "the box's own two border rows";
     * the rest are the static $lines the caller appends on every frame of
     * the mode. The conditional error block is NOT counted — it does not
     * always ship, so it is not chrome the window has to reserve for.
     */
    public static function chromeRows(InteractiveRebase $ir): int
    {
        $border = 2; // top + bottom border rows, the helpOverlay 2-row charge
        if ($ir->selectingN === true) {
            // count-input mode: title, blank, select_count, the typed count,
            // blank, enter-confirm, esc. It never windows a list, so this arm
            // exists to show the two bodies are NOT the same height — exactly
            // why one remembered magic could not have served both.
            return $border + 7;
        }
        // todo mode: title, blank, preview_only, todo_list, blank, space/l,
        // d, j/k, esc.
        return $border + 9;
    }

    private static function interactiveRebaseOverlay(App $a): string
    {
        $ir = $a->interactiveRebase;
        if ($ir === null) return '';

        // Window the todo list to the terminal height and clip
        // subjects to the box width.
        $boxW = self::overlayWidth($a, 72);
        $inner = max(10, $boxW - 5);

        $lines = [
            Style::new()->bold()->foreground(Color::hex('#a78bfa'))->render(Lang::t('ui.title.interactive_rebase')),
            '',
        ];

        if ($ir->selectingN === true) {
            $lines[] = Style::new()->foreground(Color::hex('#c5b6dd'))->render(Lang::t('rebase_i.select_count'));
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#fde68a'))->render(Lang::t('ui.count.n') . ($ir->countInput !== '' ? $ir->countInput : '_'));
            $lines[] = '';
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('enter') . '  ' . Lang::t('rebase_i.confirm_count');
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('esc') . '  ' . Lang::t('help.close_help');
        } else {
            $lines[] = Style::new()->foreground(Color::hex('#7d6e98'))->render(Lang::t('rebase_i.preview_only'));
            if ($ir->commits === []) {
                $lines[] = Style::new()->foreground(Color::hex('#7d6e98'))->render(Lang::t('rebase_i.no_commits'));
            } else {
                $lines[] = Style::new()->foreground(Color::hex('#c5b6dd'))->render(Lang::t('rebase_i.todo_list'));
                [$start, $shown, $above, $below] = self::rowWindow(
                    count($ir->commits), $ir->cursor, max(1, $a->overlayBodyRows() - self::chromeRows($ir))
                );
                if ($above > 0) {
                    $lines[] = self::scrollHint(Lang::t('viewport.above', ['n' => $above]));
                }
                foreach (array_slice($ir->commits, $start, $shown, true) as $i => $commit) {
                    $actionColor = match ($commit->action) {
                        RebaseAction::Pick => '#6ee7b7',
                        RebaseAction::Reword => '#fde68a',
                        RebaseAction::Edit => '#a78bfa',
                        RebaseAction::Squash => '#fde68a',
                        RebaseAction::Drop => '#ff5f87',
                    };
                    // Pad the PLAIN action text to 8 cells before colorizing:
                    // sprintf %-8s counted the SGR bytes of the rendered string
                    // as content, so every column collapsed.
                    $subj = self::truncate(self::sanitize($commit->subject), max(1, $inner - 17));
                    if ($i === $ir->cursor) {
                        // Same candy-git-024 shape as the log pane: an outer
                        // reverse over inner-styled spans died at the first
                        // segment's reset. Each segment carries its own.
                        $line = '  '
                            . Style::new()->foreground(Color::hex($actionColor))->reverse()->render(Width::padRight($commit->action->value, 8))
                            . Style::new()->reverse()->render(' ')
                            . Style::new()->foreground(Color::hex('#fde68a'))->reverse()->render($commit->sha)
                            . Style::new()->reverse()->render(' ')
                            . Style::new()->reverse()->render($subj);
                    } else {
                        $line = '  '
                            . Style::new()->foreground(Color::hex($actionColor))->render(Width::padRight($commit->action->value, 8))
                            . ' '
                            . Style::new()->foreground(Color::hex('#fde68a'))->render($commit->sha)
                            . ' '
                            . $subj;
                    }
                    $lines[] = $line;
                }
                if ($below > 0) {
                    $lines[] = self::scrollHint(Lang::t('viewport.below', ['n' => $below]));
                }
            }
            $lines[] = '';
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#6ee7b7'))->render('space/l') . '  ' . Lang::t('rebase_i.cycle_action');
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#ff5f87'))->render('d') . '  ' . Lang::t('rebase_i.drop');
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('j/k') . '  ' . Lang::t('help.move_cursor');
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#7d6e98'))->render('esc') . '  ' . Lang::t('help.close_help');
        }

        if ($ir->error !== null) {
            $lines[] = '';
            $lines[] = '  ' . Style::new()->foreground(Color::hex('#ff5f87'))->render(self::sanitize($ir->error));
        }

        $border = Border::rounded();
        $box = Style::new()
            ->border($border)
            ->borderForeground(Color::hex('#a78bfa'))
            ->foreground(Color::hex('#c5b6dd'))
            ->padding(0, 1)
            ->width($boxW)
            ->render(implode("\n", $lines));

        return "\n" . $box . "\n";
    }
}
