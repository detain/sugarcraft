<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\DirectoryPicker;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\Directories\DirectoryBrowser;
use SugarCraft\Code\Support\Directories\DirectoryBrowserException;
use SugarCraft\Code\Support\Directories\DirectoryListing;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Components\ListOverlayBox;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Code\Tui\OverlayWidth;
use SugarCraft\Style\Style;

/**
 * The `/new` folder picker: choose the directory a new session starts in.
 *
 * Opens on the current project root with "▶ Start session here" highlighted,
 * so `/new` + Enter is the plain new session it always was. Browsing is the
 * shared {@see DirectoryBrowser} (the one behind the web UI's `fs.listDirs`),
 * UNROOTED here — the local TUI is the user's own machine — so `..` climbs to
 * `/`; a directory this process cannot read is refused rather than entered,
 * and links are listed by their resolved path.
 *
 * Carve-out (pointer review 2026-12): deliberately no sugar-quickpick — the
 * D29 migration took HistorySearch and MessagePicker; this tree keeps its
 * own keyboard-first list.
 *
 * Keys (also in {@see \SugarCraft\Code\Commands\KeyBindingRegistry}):
 *  - ↑/↓ (k/j), PgUp/PgDn, Home/End move; Enter on a directory or → (l)
 *    opens it; Enter on "▶ Start session here" or `s` chooses the directory
 *    on screen; Backspace or ← (h) goes to the parent; `.` shows or hides
 *    dot-directories; `/` types or pastes a path (Enter goes, Esc stops);
 *    `f` filters by name as you type (↑/↓ move, Enter opens, Esc shows all);
 *    Esc (q) cancels.
 *  - Choosing a directory that is NOT the current project root asks first —
 *    candy-code serves one root per process, so the answer is a restart
 *    there — `y`/Enter confirms, `n`/Esc does not.
 *
 * Display state only: the decision comes back as a
 * {@see DirectoryPickerAction} for {@see \SugarCraft\Code\Chat} to carry
 * out. Every painted line is fitted to the width it is handed.
 */
final class DirectoryPicker
{
    /** Lines kept free under the list for a notice or the restart question. */
    private const STATUS_LINES = 2;

    private const PAGE = 10;

    private function __construct(
        private readonly DirectoryBrowser $browser,
        private readonly string $currentRoot,
        private readonly DirectoryListing $listing,
        private readonly int $selected,
        private readonly bool $showHidden,
        private readonly ?string $typed,
        private readonly ?string $confirm,
        private readonly ?string $notice,
        private readonly ?string $filter = null,
    ) {
    }

    /**
     * A picker on $root (the current project root): the directory a plain
     * Enter starts the session in. Falls back to the process directory, then
     * `/`, when $root cannot be listed.
     */
    public static function open(string $root): self
    {
        $browser = DirectoryBrowser::new();
        $current = \realpath($root);
        $current = $current === false ? $root : $current;
        $listing = null;
        foreach ([$root, \getcwd() ?: '/', '/'] as $candidate) {
            try {
                $listing = $browser->list($candidate);
                break;
            } catch (DirectoryBrowserException) {
                continue;
            }
        }

        return new self($browser, $current, $listing ?? new DirectoryListing('/', null, [], false, false, false), 0, false, null, null, null);
    }

    /**
     * `/new <path>`: skip the browsing and choose $path as if picked — a
     * different root still asks for confirmation in the picker. A path that
     * does not resolve leaves the picker open on the root with the reason.
     *
     * @return array{0: self, 1: ?DirectoryPickerAction}
     */
    public function chooseTyped(string $path): array
    {
        try {
            $real = $this->browser->resolve($path, $this->currentRoot);
        } catch (DirectoryBrowserException $e) {
            return [$this->with(notice: $e->getMessage()), null];
        }

        return $this->choose($real);
    }

    /** The directory on screen. */
    public function path(): string
    {
        return $this->listing->path;
    }

    /** 0 = "▶ Start session here", then one per listed directory. */
    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function showsHidden(): bool
    {
        return $this->showHidden;
    }

    /** The path being typed after `/`, or null when not typing. */
    public function typedPath(): ?string
    {
        return $this->typed;
    }

    /** The name filter being typed after `f`, or null when not filtering. */
    public function filter(): ?string
    {
        return $this->filter;
    }

    /** The directory a restart is waiting to be confirmed for. */
    public function confirming(): ?string
    {
        return $this->confirm;
    }

    public function notice(): ?string
    {
        return $this->notice;
    }

    public function listing(): DirectoryListing
    {
        return $this->listing;
    }

    /**
     * Pasted text: into the filter or the path being typed (starting a path
     * if neither is).
     */
    public function withPaste(string $text): self
    {
        $line = \trim((string) \preg_replace('/[\x00-\x1f\x7f]+/', '', \str_replace(["\r", "\n"], ' ', $text)));

        return $this->filter !== null
            ? $this->filtered($this->filter . $line)
            : $this->with(typed: ($this->typed ?? '') . $line, notice: null);
    }

    /** @return array{0: self, 1: ?DirectoryPickerAction} */
    public function update(KeyMsg $msg): array
    {
        if ($this->confirm !== null) {
            return $this->updateConfirm($msg);
        }
        if ($this->typed !== null) {
            return [$this->updateTyping($msg), null];
        }
        if ($this->filter !== null) {
            return [$this->updateFiltering($msg, $this->filter), null];
        }

        $rune = $msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt ? $msg->rune : '';
        $count = \count($this->listing->entries) + 1;

        return match (true) {
            $msg->type === KeyType::Escape, $rune === 'q' => [$this, DirectoryPickerAction::cancel()],
            $msg->type === KeyType::Up, $rune === 'k' => [$this->select($this->selected - 1), null],
            $msg->type === KeyType::Down, $rune === 'j' => [$this->select($this->selected + 1), null],
            $msg->type === KeyType::PageUp => [$this->select($this->selected - self::PAGE), null],
            $msg->type === KeyType::PageDown => [$this->select($this->selected + self::PAGE), null],
            $msg->type === KeyType::Home => [$this->select(0), null],
            $msg->type === KeyType::End => [$this->select($count - 1), null],
            $msg->type === KeyType::Enter => $this->selected === 0 ? $this->choose($this->listing->path) : [$this->descend(), null],
            $msg->type === KeyType::Right, $rune === 'l' => [$this->descend(), null],
            $msg->type === KeyType::Backspace, $msg->type === KeyType::Left, $rune === 'h' => [$this->up(), null],
            $rune === '.' => [$this->go($this->listing->path, !$this->showHidden), null],
            $rune === '/' => [$this->with(typed: '', notice: null), null],
            $rune === 'f' => [$this->filtered(''), null],
            $rune === 's' => $this->choose($this->listing->path),
            default => [$this, null],
        };
    }

    /**
     * A click on one painted row (D23, plan :203): the absolute
     * select-highlight twin of {@see self::update()}'s arrows. The second
     * element is ALWAYS null — a click selects, it never activates. Opening
     * a directory, starting the session, and climbing to the parent stay
     * keyboard actions, one deliberate `↵` away: a stray click must not be
     * able to walk the session into a different root.
     *
     * While a confirm question or a typed path owns the box, it is not a row
     * list any more and every row is refused — exactly what the keys do.
     *
     * @return array{0: self, 1: ?DirectoryPickerAction}
     */
    public function updateClick(int $row): array
    {
        if ($this->confirm !== null || $this->typed !== null) {
            return [$this, null];
        }
        if ($row < 0 || $row > \count($this->listing->entries)) {
            return [$this, null];
        }
        if ($row === $this->selected) {
            return [$this, null];
        }

        return [$this->select($row), null];
    }

    /**
     * The styled line per row actually on screen, keyed by the same absolute
     * row index the renderer stamps `dir-row:` zones with and the whitelist in
     * {@see \SugarCraft\Code\Chat::dirPickerRowIndex()} re-checks.
     * {@see self::render()} paints these very lines. The empty-listing and
     * truncation state lines are not rows and never carry a zone.
     *
     * @return array<int, string>
     */
    public function rowZoneLines(int $width, int $height, Theme $theme): array
    {
        $body = \max(1, $height - ListOverlayBox::CHROME_ROWS - self::STATUS_LINES);
        $rows = $this->rowLabels();
        [$from, $to] = self::window(\count($rows), $this->selected, $body);

        $lines = [];
        for ($i = $from; $i < $to; $i++) {
            $line = self::fit($rows[$i], $width);
            $style = Style::new();
            if ($i === $this->selected) {
                $style = $style->reverse();
            } elseif ($i === 0) {
                $style = $style->foreground($theme->shellPrimary)->bold();
            } elseif (!$this->listing->entries[$i - 1]->readable) {
                $style = $style->foreground($theme->shellMuted);
            }
            $lines[$i] = $style->render($line);
        }

        return $lines;
    }

    /** @return array{0: self, 1: ?DirectoryPickerAction} */
    private function updateConfirm(KeyMsg $msg): array
    {
        $rune = $msg->type === KeyType::Char ? \strtolower($msg->rune) : '';
        if ($msg->type === KeyType::Enter || $rune === 'y') {
            return [$this, DirectoryPickerAction::relaunch((string) $this->confirm)];
        }
        if ($msg->type === KeyType::Escape || $rune === 'n') {
            return [$this->with(confirm: null), null];
        }

        return [$this, null];
    }

    private function updateTyping(KeyMsg $msg): self
    {
        $typed = (string) $this->typed;

        return match (true) {
            $msg->type === KeyType::Escape => $this->with(typed: null),
            $msg->type === KeyType::Enter => \trim($typed) === ''
                ? $this->with(typed: null)
                : $this->with(typed: null)->go(\trim($typed), $this->showHidden),
            $msg->type === KeyType::Backspace => $this->with(typed: \mb_substr($typed, 0, \max(0, \mb_strlen($typed) - 1))),
            $msg->type === KeyType::Space => $this->with(typed: $typed . ' '),
            $msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt && $msg->rune !== '' => $this->with(typed: $typed . $msg->rune),
            default => $this,
        };
    }

    private function updateFiltering(KeyMsg $msg, string $filter): self
    {
        return match (true) {
            $msg->type === KeyType::Escape => $this->filtered(null),
            $msg->type === KeyType::Up => $this->select($this->selected - 1),
            $msg->type === KeyType::Down => $this->select($this->selected + 1),
            // With nothing found this stays put: it must not start a session.
            $msg->type === KeyType::Enter => $this->descend(),
            $msg->type === KeyType::Backspace => $this->filtered(\mb_substr($filter, 0, \max(0, \mb_strlen($filter) - 1))),
            $msg->type === KeyType::Space => $this->filtered($filter . ' '),
            $msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt && $msg->rune !== '' => $this->filtered($filter . $msg->rune),
            default => $this,
        };
    }

    /** The directory on screen listed again through $filter, its first match highlighted; null lists all. */
    private function filtered(?string $filter): self
    {
        $filter = $filter === null ? null : \mb_substr($filter, 0, DirectoryBrowser::MAX_FILTER_LENGTH);
        try {
            $listing = $this->browser->list($this->listing->path, $this->showHidden, null, \trim($filter ?? ''));
        } catch (DirectoryBrowserException $e) {
            return $this->with(notice: $e->getMessage());
        }
        $selected = \trim($filter ?? '') !== '' && $listing->entries !== [] ? 1 : 0;

        return new self($this->browser, $this->currentRoot, $listing, $selected, $this->showHidden, null, null, null, $filter);
    }

    /** @return array{0: self, 1: ?DirectoryPickerAction} */
    private function choose(string $path): array
    {
        if ($path === $this->currentRoot) {
            return [$this, DirectoryPickerAction::here($path)];
        }

        return [$this->with(confirm: $path, notice: null), null];
    }

    private function descend(): self
    {
        $entry = $this->listing->entries[$this->selected - 1] ?? null;
        if ($entry === null) {
            return $this;
        }
        if (!$entry->readable) {
            return $this->with(notice: Lang::t('tui.dirpicker.unreadable', ['path' => PaneLabel::safe($entry->path)]));
        }

        return $this->go($entry->path, $this->showHidden);
    }

    private function up(): self
    {
        $parent = $this->listing->parent;

        return $parent === null ? $this : $this->go($parent, $this->showHidden, \basename($this->listing->path));
    }

    /** List $path; land on $focus (a child's name) when given, else on "start here". */
    private function go(string $path, bool $showHidden, ?string $focus = null): self
    {
        try {
            $listing = $this->browser->list($path, $showHidden, $this->listing->path);
        } catch (DirectoryBrowserException $e) {
            return $this->with(notice: $e->getMessage());
        }
        if (!$listing->readable) {
            return $this->with(notice: Lang::t('tui.dirpicker.unreadable', ['path' => PaneLabel::safe($listing->path)]));
        }
        $selected = 0;
        if ($focus !== null) {
            foreach ($listing->entries as $i => $entry) {
                if ($entry->name === $focus) {
                    $selected = $i + 1;
                    break;
                }
            }
        } elseif ($listing->path === $this->listing->path) {
            $selected = \min($this->selected, \count($listing->entries));
        }

        return new self($this->browser, $this->currentRoot, $listing, $selected, $showHidden, null, null, null);
    }

    private function select(int $index): self
    {
        $max = \count($this->listing->entries);

        return $this->with(selected: \max(0, \min($max, $index)), notice: null);
    }

    // ── painting ────────────────────────────────────────────────────────

    /**
     * The box's content width and total height for a terminal of $cols ×
     * $rows, inside a shell whose frame takes $shellChromeCols — the same
     * rule {@see \SugarCraft\Code\Tui\SessionPicker::overlayGeometry()}
     * sizes the session list by. The painted box is 4 columns wider (border
     * and padding).
     *
     * @return array{0: int, 1: int}
     */
    public static function overlayGeometry(int $cols, int $rows, int $shellChromeCols): array
    {
        $inner = \max(20, $cols - $shellChromeCols);

        return [\max(16, OverlayWidth::picker($inner)), \max(8, $rows - 4)];
    }

    public function render(int $width, int $height, Theme $theme): string
    {
        $muted = Style::new()->foreground($theme->shellMuted);
        $lines = \array_values($this->rowZoneLines($width, $height, $theme));
        if ($this->listing->entries === []) {
            $lines[] = $muted->render(self::fit(
                '  ' . Lang::t(match (true) {
                    !$this->listing->readable => 'tui.dirpicker.cannot_read',
                    \trim($this->filter ?? '') !== '' => 'palette.no_matches',
                    default => 'tui.dirpicker.empty',
                }),
                $width,
            ));
        }
        if ($this->listing->truncated) {
            $lines[] = $muted->render(self::fit('  ' . Lang::t('tui.dirpicker.truncated'), $width));
        }

        return ListOverlayBox::render(
            $width,
            $theme,
            Lang::t('tui.dirpicker.title') . ($this->showHidden ? ' · ' . Lang::t('tui.dirpicker.hidden_on') : ''),
            $this->pathLine($width),
            Lang::t('tui.dirpicker.box_title'),
            [...$lines, ...$this->statusLines($width, $theme)],
            Lang::t(match (true) {
                $this->confirm !== null => 'tui.dirpicker.hints.confirm',
                $this->typed !== null => 'tui.dirpicker.hints.typing',
                $this->filter !== null => 'tui.dirpicker.hints.filtering',
                default => 'tui.dirpicker.hints.browse',
            }),
        );
    }

    /**
     * The body rows as plain text: "▶ Start session here", then each
     * directory with its project badge.
     *
     * @return list<string>
     */
    public function rowLabels(): array
    {
        $rows = ['▶ ' . Lang::t('tui.dirpicker.start_here')];
        foreach ($this->listing->entries as $entry) {
            $rows[] = '  ' . PaneLabel::safe($entry->name) . '/'
                . ($entry->project ? '  [' . Lang::t('tui.dirpicker.project') . ']' : '')
                . ($entry->readable ? '' : '  (' . Lang::t('tui.dirpicker.no_access') . ')');
        }

        return $rows;
    }

    /** The directory on screen, or the path being typed; cut from the left, because a path's end tells it apart. */
    private function pathLine(int $width): string
    {
        if ($this->typed !== null) {
            return self::prompt(Lang::t('tui.dirpicker.path_prompt'), $this->typed, $width);
        }

        return self::fitLeft(
            PaneLabel::safe($this->listing->path) . ($this->listing->project ? '  [' . Lang::t('tui.dirpicker.project') . ']' : ''),
            $width,
        );
    }

    /**
     * What the last key led to: the restart question, a notice, or the filter being typed.
     *
     * @return list<string>
     */
    private function statusLines(int $width, Theme $theme): array
    {
        $warn = Style::new()->foreground($theme->shellWarning);
        if ($this->confirm !== null) {
            // Both lines: it names the directory itself, and cut to one line
            // its "(y/n)" would be lost.
            return \array_map(
                static fn (string $line): string => $warn->bold()->render($line),
                self::twoLines(Lang::t('tui.dirpicker.confirm', ['path' => PaneLabel::safe($this->confirm)]), $width),
            );
        }

        if ($this->notice !== null) {
            return ['', $warn->render(self::fit(PaneLabel::safe($this->notice), $width))];
        }

        return $this->filter === null ? [] : ['', Style::new()->foreground($theme->shellPrimary)->render(
            self::fit(self::prompt(Lang::t('tui.dirpicker.filter_prompt'), $this->filter, $width), $width),
        )];
    }

    /** The line being typed on, its end in view. */
    private static function prompt(string $label, string $typed, int $width): string
    {
        return $label . ' ' . self::fitLeft(PaneLabel::safe($typed) . '▏', \max(1, $width - Width::string($label) - 1));
    }

    /**
     * $text over at most two lines of $width cells, broken between words; a
     * second line that still does not fit keeps its END (where "(y/n)" is).
     *
     * @return array{0: string, 1: string}
     */
    private static function twoLines(string $text, int $width): array
    {
        if (Width::string($text) <= $width) {
            return [$text, ''];
        }
        $first = '';
        $words = \explode(' ', $text);
        while ($words !== [] && Width::string(\ltrim($first . ' ' . $words[0])) <= $width) {
            $first = \ltrim($first . ' ' . \array_shift($words));
        }
        if ($first === '') {
            return [self::fit($text, $width), self::fitLeft($text, $width)];
        }

        return [$first, self::fitLeft(\implode(' ', $words), $width)];
    }

    /**
     * The slice of $count rows a body $height tall shows, keeping $selected
     * in view (centred once it is past the first screen).
     *
     * @return array{0: int, 1: int}
     */
    private static function window(int $count, int $selected, int $height): array
    {
        if ($count <= $height) {
            return [0, $count];
        }
        $from = \max(0, \min($selected - \intdiv($height, 2), $count - $height));

        return [$from, $from + $height];
    }

    /** $text cut (with "…") or space-padded to exactly $width cells; callers pass PaneLabel::safe() text. */
    private static function fit(string $text, int $width): string
    {
        if ($width <= 0) {
            return '';
        }
        if (Width::string($text) > $width) {
            // Canonical cluster walk (m18 fold, cc-fix-1111): replaces an O(n^2)
            // per-codepoint re-measure loop; a cluster straddling the budget is
            // dropped whole instead of leaving a dangling flag/selector fragment.
            $text = Width::truncate($text, $width - 1) . '…';
        }

        return $text . \str_repeat(' ', \max(0, $width - Width::string($text)));
    }

    /** $text cut from the LEFT ("…/tail") to at most $width cells: a path's end is what tells it apart. */
    private static function fitLeft(string $text, int $width): string
    {
        if ($width <= 0) {
            return '';
        }
        if (Width::string($text) <= $width) {
            return $text;
        }
        // Canonical cell-slice tail (m18 fold, cc-fix-1111): the longest suffix
        // that fits width-1 cells is exactly what dropAnsi keeps after skipping
        // the leading total-(width-1) cells; a straddling wide cluster is dropped
        // whole, so the tail always starts on a clean cell boundary.
        return '…' . Width::dropAnsi($text, Width::string($text) - ($width - 1));
    }

    private function with(
        ?int $selected = null,
        string|false|null $typed = false,
        string|false|null $confirm = false,
        string|false|null $notice = false,
    ): self {
        return new self(
            $this->browser,
            $this->currentRoot,
            $this->listing,
            $selected ?? $this->selected,
            $this->showHidden,
            $typed === false ? $this->typed : $typed,
            $confirm === false ? $this->confirm : $confirm,
            $notice === false ? $this->notice : $notice,
            $this->filter,
        );
    }
}
