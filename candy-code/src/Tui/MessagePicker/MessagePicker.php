<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\MessagePicker;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;
use SugarCraft\QuickPick\Item;
use SugarCraft\QuickPick\QuickPick;

use function array_map;
use function count;
use function mb_str_split;
use function mb_stripos;
use function mb_strlen;
use function mb_substr;
use function max;
use function min;
use function str_repeat;
use function str_pad;

/** * The message picker (plan_comparison C-TUI-3): a pure overlay
     * state machine in the {@see \SugarCraft\Code\Tui\HistorySearch} shape — the
     * widget decides, the host applies — whose rows are the session's
     * conversation checkpoints, each labelled with the prompt that checkpoint
     * restores.
 *
 * The host opens it with the checkpoint prompts in the order the store
 * reports them ({@see \SugarCraft\Code\Session\EnhancedSessionStore::listCheckpoints()}
 * — newest first), so a row's position IS the rewind position the `--chat`
 * form of `/rewind` counts: the first row is one step back, the second two.
 * Typing filters the rows by case-insensitive containment in real time;
 * recency stays the rank, so the freshest match is always the first row.
 * Accepting a filtered row still reports the row's ORIGINAL position, never
 * its place in the hit list — filtering moves what you see, not what a
 * rewind step counts back through.
 *
 * Escape answers {@see MessagePickerAction::close()} and Enter answers
 * {@see MessagePickerAction::accept(int)}; {@see self::update()} returns
 * them beside the next state, and neither writes to the conversation itself.
 * That is the DirectoryPicker's keyboard-owned law again: every mutation of
 * the session belongs to the host that reads this class's answer.
 *
 * S-X06 (2026-11-13): this class's with*() methods hand-carry their constructor
 * inputs (fewer than seven, so exempt from the mutate() sweep); the ruling and
 * its guard live in tests/Support/MutateDriftGuardTest.php.
 *
 * CC2-PICKERS (plan :202): the filter machinery is sugar-quickpick — rows
 * ride as {@see MessageRowItem}s walked by the engine's predicate, while
 * this class keeps the visible rules (unanchored containment, newest-first
 * rank, wrapping highlight) pinned in tests/Tui/PickerParityPinsTest.php.
 * The reported row shapes are the same contract the host reads.
*/
final class MessagePicker
{
    /** Title and query lines above the box. */
    private const HEADER_LINES = 2;

    /** Border (2) and the hint footer (1) around the body. */
    private const CHROME_LINES = 3;

    /**
     * D23 (plan :203): a painted row's click id is this prefix plus the
     * row's FILTERED ordinal — its index into {@see self::matches()}, the
     * same space {@see self::zones()} keys its spans by. The ordinal is a
     * display position, not a rewind step: accepting stays Enter's alone,
     * exactly as the class docblock's keyboard-owned law says (C-TUI-3.d).
     */
    public const ZONE_PREFIX = 'msg-row:';

    /**
     * @param list<array{stepsBack: int, prompt: string}> $rows newest-first, each with its rewind position
     * @param QuickPick $pick the hit-list backing: every row as a
     *   {@see MessageRowItem}, filtered by the current query through
     *   sugar-quickpick's engine. The lib's own filter text is
     *   deliberately never used — see engine().
     */
    private function __construct(
        private readonly array $rows,
        private readonly string $query,
        private readonly int $selected,
        private readonly QuickPick $pick,
    ) {
    }

    /**
     * A picker over the checkpoint prompts as the store listed them —
     * newest-first. Row positions become the rewind steps from one.
     *
     * @param list<string> $promptsNewestFirst
     */
    public static function open(array $promptsNewestFirst): self
    {
        $rows = [];
        $stepsBack = 1;
        foreach ($promptsNewestFirst as $prompt) {
            $rows[] = ['stepsBack' => $stepsBack, 'prompt' => (string) $prompt];
            $stepsBack++;
        }

        return new self($rows, '', 0, self::engine($rows, ''));
    }

    /**
     * The CC2-PICKERS (plan :202) engine behind the hit list, the same
     * shape {@see \SugarCraft\Code\Tui\HistorySearch} settled on: rows ride
     * as items and the CURRENT query walks them through the predicate,
     * while the lib's own filter text stays empty so neither
     * MAX_FILTER_LENGTH nor the anchored substring path ever engages
     * (recency stays the rank: containment anywhere, newest first). The
     * wrapping highlight stays here too — quickpick's cursor clamps.
     *
     * @param list<array{stepsBack: int, prompt: string}> $rows
     */
    private static function engine(array $rows, string $query): QuickPick
    {
        $items = array_map(
            static fn (array $row): MessageRowItem => new MessageRowItem((int) $row['stepsBack'], (string) $row['prompt']),
            $rows,
        );

        return QuickPick::new($items)
            ->withFilterFn(static fn (Item $item): bool => $query === '' || mb_stripos($item->value(), $query) !== false);
    }

    public function query(): string
    {
        return $this->query;
    }

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    /** @return list<array{stepsBack: int, prompt: string}> every row, newest-first */
    public function rows(): array
    {
        return $this->rows;
    }

    /** @return list<array{stepsBack: int, prompt: string}> the filter result, newest-first */
    public function matches(): array
    {
        $hits = [];
        foreach ($this->pick->items() as $item) {
            if ($item instanceof MessageRowItem) {
                $hits[] = $item->row();
            }
        }

        return $hits;
    }

    /** The highlighted row, or null when there is nothing to highlight. */
    public function selectedRow(): ?array
    {
        return $this->matches()[$this->selected] ?? null;
    }

    /**
     * The rewind position of the highlighted row — what an Accept reports —
     * or null when the filter matches nothing.
     */
    public function selectedStepsBack(): ?int
    {
        $row = $this->selectedRow();

        return $row === null ? null : $row['stepsBack'];
    }

    /**
     * The painted block's size under the same arithmetic as
     * {@see self::view()} — the seat centres the box with these numbers, and
     * sugar-overlay's Veil measures the bytes themselves, so the two must
     * agree to the cell or every zone lands off its row.
     *
     * @return array{0: int, 1: int} [block columns, block rows]
     */
    public function naturalSize(int $cols, int $rows, int $shellChromeCols = 0): array
    {
        [$width, $height] = self::overlayGeometry($cols, $rows, $shellChromeCols);
        $hits = $this->matches();
        [$from, $to] = self::window(count($hits), $this->selected, max(1, $height - self::HEADER_LINES - self::CHROME_LINES));

        $content = $to - $from;
        if ($hits === []) {
            $content++;
        }
        if ($from > 0) {
            $content++;
        }
        if ($to < count($hits)) {
            $content++;
        }

        return [$width + 4, $content + 6];
    }

    /**
     * D23 (plan :203): the box's painted rows as block-local click spans,
     * `[row, from, to, id]` — the same contract the media form hands its
     * seat. The geometry is view()'s twin, walked in the same order, so a
     * drift between the two puts a zone on the wrong line; the pins in
     * tests/Tui/MessagePicker/MessagePickerRowsAnswerClickTest.php check
     * these spans against the rendered bytes themselves. The "more above"
     * and "more below" rails are chrome, not rows: they carry no id.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: string}>
     */
    public function zones(int $cols, int $rows, int $shellChromeCols = 0): array
    {
        [$width, $height] = self::overlayGeometry($cols, $rows, $shellChromeCols);
        $hits = $this->matches();
        [$from, $to] = self::window(count($hits), $this->selected, max(1, $height - self::HEADER_LINES - self::CHROME_LINES));

        $zones = [];
        for ($i = $from; $i < $to; $i++) {
            // 3 header lines, then the box's top border, before content row 0.
            $zones[] = [4 + ($i - $from), 0, $width, self::ZONE_PREFIX . $i];
        }

        return $zones;
    }

    /**
     * Land a completed click on a row: the highlight moves, nothing else.
     * A stale frame can age the ordinal out of the hit list between press
     * and release, and a click on the already-lit row is a no-op — both
     * answer with the same instance. The accept the row would report is a
     * rewind, and rewinds belong to Enter alone (C-TUI-3.d); clicks never
     * wrap either, they land on the painted row exactly, as the session
     * picker and the history box already do.
     */
    public function click(string $zoneId): self
    {
        if (preg_match('/\A' . preg_quote(self::ZONE_PREFIX, '/') . '(\d+)\z/', $zoneId, $m) !== 1) {
            return $this;
        }

        $row = (int) $m[1];
        if ($row >= count($this->matches()) || $row === $this->selected) {
            return $this;
        }

        return new self($this->rows, $this->query, $row, $this->pick);
    }

    /**
     * Feed the overlay one keystroke.
     *
     * @return array{0: self, 1: ?MessagePickerAction} [next, action]
     */
    public function update(KeyMsg $msg): array
    {
        return match (true) {
            $msg->type === KeyType::Escape => [$this, MessagePickerAction::close()],
            $msg->type === KeyType::Enter => $this->accept(),
            $msg->type === KeyType::Up => [$this->select($this->selected - 1), null],
            $msg->type === KeyType::Down => [$this->select($this->selected + 1), null],
            $msg->type === KeyType::Backspace => [$this->withQuery(mb_substr($this->query, 0, max(0, mb_strlen($this->query, 'UTF-8') - 1))), null],
            $msg->type === KeyType::Space => [$this->withQuery($this->query . ' '), null],
            $msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt && $msg->rune !== '' => [$this->withQuery($this->query . $msg->rune), null],
            default => [$this, null],
        };
    }

    /**
     * The whole overlay box for a terminal of $cols x $rows: the title, the
     * live query line, the windowed row list and the hint footer, drawn with
     * $theme. $shellChromeCols is the frame the host already spends on the
     * shell (the other Chat overlays pass theirs; the picker stands alone at 0).
     */
    public function view(int $cols, int $rows, Theme $theme, int $shellChromeCols = 0): string
    {
        [$width, $height] = self::overlayGeometry($cols, $rows, $shellChromeCols);
        $body = max(1, $height - self::HEADER_LINES - self::CHROME_LINES);
        $hits = $this->matches();
        [$from, $to] = self::window(count($hits), $this->selected, $body);

        $lines = [];
        for ($i = $from; $i < $to; $i++) {
            $style = Style::new();
            if ($i === $this->selected) {
                $style = $style->reverse();
            }
            $lines[] = $style->render(self::fit(
                ' ' . str_pad((string) $hits[$i]['stepsBack'], 2, ' ', STR_PAD_LEFT) . ' ' . PaneLabel::safe((string) $hits[$i]['prompt']),
                $width,
            ));
        }
        if ($hits === []) {
            $lines[] = Style::new()->foreground($theme->shellMuted)->render(self::fit(
                '  ' . Lang::t($this->rows === [] ? 'tui.msgpicker.empty' : 'tui.msgpicker.no_match'),
                $width,
            ));
        }
        if ($from > 0) {
            $lines[] = Style::new()->foreground($theme->shellMuted)->render(self::fit('  ' . Lang::t('tui.msgpicker.more_above', ['count' => $from]), $width));
        }
        if ($to < count($hits)) {
            $lines[] = Style::new()->foreground($theme->shellMuted)->render(self::fit('  ' . Lang::t('tui.msgpicker.more_below', ['count' => count($hits) - $to]), $width));
        }

        $box = Style::new()
            ->border(Border::rounded()->withTitle(' ' . Lang::t('tui.msgpicker.box_title') . ' '))
            ->borderForeground($theme->shellPrimary)
            ->padding(0, 1)
            ->width($width);

        $title = Style::new()->foreground($theme->shellPrimary)->bold()
            ->render(self::fit(' ' . Lang::t('tui.msgpicker.title'), $width + 4));
        $rule = Style::new()->foreground($theme->border)->render(str_repeat('─', max(0, $width + 4)));
        $caret = self::fit(self::clipFromRight($this->query . '▏', max(1, $width + 1)), max(1, $width + 1));
        $queryLine = Style::new()->foreground($theme->shellPrimary)->render(' ' . $caret);
        $footer = Style::new()->foreground($theme->shellMuted)
            ->render(self::fit(' ' . Lang::t('tui.msgpicker.hints'), $width + 4));

        return $title . "\n" . $rule . "\n" . $queryLine . "\n"
            . $box->render(implode("\n", $lines)) . "\n"
            . $footer;
    }

    /**
     * The overlay box geometry, the same rule as the other Chat overlays
     * ({@see \SugarCraft\Code\Tui\HistorySearch::overlayGeometry()}).
     *
     * @return array{0: int, 1: int}
     */
    public static function overlayGeometry(int $cols, int $rows, int $shellChromeCols): array
    {
        $inner = max(20, $cols - $shellChromeCols);

        return [max(16, min($inner - 4, 76)), max(8, $rows - 4)];
    }

    /** @return array{0: self, 1: ?MessagePickerAction} */
    private function accept(): array
    {
        $stepsBack = $this->selectedStepsBack();

        return $stepsBack === null ? [$this, null] : [$this, MessagePickerAction::accept($stepsBack)];
    }

    /** Re-derive the engine for a new query: the highlight restarts at the top. */
    private function withQuery(string $query): self
    {
        return new self($this->rows, $query, 0, self::engine($this->rows, $query));
    }

    /** Move the highlight with wrap; vacuous on an empty hit list. */
    private function select(int $index): self
    {
        $count = count($this->matches());
        if ($count === 0) {
            return $this;
        }

        return new self($this->rows, $this->query, (($index % $count) + $count) % $count, $this->pick);
    }

    /**
     * The window of rows the body shows: a centered slice around $selected of
     * at most $body rows, as [from, to) — the history search's rule.
     *
     * @return array{0: int, 1: int}
     */
    private static function window(int $count, int $selected, int $body): array
    {
        if ($count <= $body) {
            return [0, $count];
        }
        $from = max(0, min($selected - intdiv($body, 2), $count - $body));

        return [$from, $from + $body];
    }

    /** Cut $text to $width cells with a trailing ellipsis; control bytes out. */
    private static function fit(string $text, int $width): string
    {
        // Last seam before the frame: strip escapes/controls/Private-Use even if
        // a caller forgot. Leading indent is layout and survives.
        $lead = \strlen($text) - \strlen(ltrim($text, ' '));
        $text = str_repeat(' ', $lead) . PaneLabel::safe(substr($text, $lead));
        if ($width <= 0) {
            return '';
        }
        if (Width::string($text) > $width) {
            $out = '';
            foreach (mb_str_split($text) as $char) {
                if (Width::string($out . $char) > $width - 1) {
                    break;
                }
                $out .= $char;
            }
            $text = $out . '…';
        }

        return $text;
    }

    /** Keep the query's TAIL (where typing happens) inside $cells cells. */
    private static function clipFromRight(string $text, int $cells): string
    {
        if (Width::string($text) <= $cells) {
            return $text;
        }
        $keep = ltrim($text, ' ');
        while ($keep !== '' && Width::string('…' . $keep) > $cells) {
            $keep = mb_substr($keep, 1);
        }

        return $keep === '' ? '…' : '…' . $keep;
    }
}
