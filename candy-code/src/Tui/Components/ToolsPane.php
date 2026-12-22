<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\DisplayPath;
use SugarCraft\Code\Tui\ToolRowTarget;

/**
 * The shell's tool-activity sidebar, fed from the hosted {@see
 * \SugarCraft\Code\Chat}'s transcript (§1 E6: "wire
 * `ToolsPane::render()` to read from `Chat::history` and actually reach it
 * from the live path" — the wire-it branch of that recommendation, taken
 * because §5 E7's MERGE branch keeps the pane layer alive).
 *
 * A finished call reaches the transcript as a message carrying {@see
 * ToolResult}s; a call still executing is a {@see
 * \SugarCraft\Code\Message::toolRunning()} placeholder, which carries no
 * result yet and is recognised by its `pendingToolCallId`.
 *
 * `Task` delegations themselves are left out — each run is listed by the
 * Agents pane ({@see AgentsPane}) — but the tool calls those runs make are
 * listed here, beside the session's own, labelled with their agent.
 *
 * Every label drawn here is model- or tool-authored, so it crosses
 * {@see PaneLabel::of()} before reaching the terminal.
 */
final class ToolsPane
{
    /** Rows the rounded border's own top and bottom edges cost. */
    private const CHROME_ROWS = 2;

    /** Cells a row's status mark and the space after it take. */
    private const MARK_CELLS = 2;

    /** The {@see App::paneScroll()} id this pane scrolls under. */
    public const SCROLL_ID = 'pane:tools';

    /** Lines of a call's output an expanded row shows. */
    private const DETAIL_OUTPUT_LINES = 5;

    /** Arguments an expanded row lists. */
    private const DETAIL_ARGUMENTS = 3;

    /** Rows {@see clip()} keeps before it starts over — a few panes' worth. */
    private const CLIP_MEMO_MAX = 512;

    /** @var array<string, string> {@see clip()}'s rows, by width and text */
    private static array $clipped = [];

    /**
     * The output head of a call, kept across frames by the result that
     * carries it: an expanded row would otherwise rescan its whole output
     * every frame — the line walk plus the count of everything after it,
     * megabytes per keystroke.
     */
    private static ?\WeakMap $headMemo = null;

    /**
     * A finished call's row label and its expanded detail lines, kept across
     * frames by the result that carries them, each for the last width it was
     * built at: {@see PaneLabel::head()} is bounded per value, but a value
     * dense with control bytes or escapes still costs it its whole bound, and
     * the pane paints the same rows every frame.
     *
     * @var \WeakMap<ToolResult, array{0: int, 1: string}>|null
     */
    private static ?\WeakMap $labelMemo = null;

    /** @var \WeakMap<ToolResult, array{0: int, 1: list<string>}>|null */
    private static ?\WeakMap $detailMemo = null;

    /** What {@see hasCalls()} looks for in a transcript. */
    private static ?TranscriptScan $called = null;

    /** Test seam — fired once per real output scan, never on a memo hit. */
    private static ?\Closure $scanObserver = null;

    /** Test seam — fired once per walk of the transcript for the pane's rows ({@see prepare()}). */
    private static ?\Closure $walkObserver = null;

    public static function render(App $a, int $width, int $rows): string
    {
        return self::layout($a, $width, $rows)[0];
    }

    /**
     * The pane, and the click key of each BODY line (null where a line is
     * not a row head) — what the shell turns into `siderow:tools:<key>`
     * click zones at the pane's position. A key is the transcript's own
     * expansion key ({@see \SugarCraft\Code\Chat::expanded()}), so a click
     * here and a click on the transcript row open the same call.
     *
     * The third slot is the furthest the pane can be scrolled (rows of
     * entries past the first), which the wheel clamps against.
     *
     * @return array{0: string, 1: list<?string>, 2: int}
     */
    public static function layout(App $a, int $width, int $rows): array
    {
        return self::prepare($a, $width, $rows)($rows)[1]();
    }

    /**
     * The pane's walk for every height up to $maxRows, done once, and a
     * planner that answers, for any of those heights, how many rows the pane
     * paints there and the paint itself, exactly as {@see layout()} would. A
     * stacked side sizes each pane from its rows at the whole stack's height
     * and then paints it once, at its share ({@see
     * \SugarCraft\Code\Tui\Renderer}'s `fitStack()`).
     *
     * Exact because each list the walk builds is a prefix of the same list
     * built for a taller pane — the session's calls stop at the budget,
     * newest first, and a run's calls are sorted before they are cut — and
     * the merge runs per height, over the prefixes that height would have
     * fetched. A height past $maxRows walks afresh.
     *
     * @return \Closure(int): array{0: int, 1: \Closure(): array{0: string, 1: list<?string>, 2: int}}
     */
    public static function prepare(App $a, int $width, int $maxRows): \Closure
    {
        $theme = $a->theme();
        // Style::width() is the CONTENT width — the border and padding paint
        // outside it — so the whole request is text budget.
        $inner = max(1, $width);
        $wanted = $a->paneScroll(self::SCROLL_ID);
        // One entry past the window is fetched so the wheel knows there is
        // more below; the walk stays bounded by what is on screen.
        $fetch = max(1, $maxRows - self::CHROME_ROWS) + $wanted + 1;
        if (self::$walkObserver !== null) {
            (self::$walkObserver)();
        }
        $own = self::sessionCalls($a, $fetch, $theme, $inner);
        $delegated = self::delegatedCalls($a, $fetch, $theme, $inner);
        $expanded = $a->chat?->expanded() ?? [];
        // The shell's settled row cursor (W7-B) — empty while none is settled.
        // Inside a paint the App answers this from the frame's own read.
        $focusKeys = $a->focusedToolRowKeys();

        return static function (int $rows) use ($a, $width, $maxRows, $theme, $inner, $wanted, $own, $delegated, $expanded, $focusKeys): array {
            if ($rows > $maxRows) {
                return self::prepare($a, $width, $rows)($rows);
            }
            $budget = max(1, $rows - self::CHROME_ROWS);
            $take = $budget + $wanted + 1;

            return self::plan(
                $a,
                $width,
                $theme,
                $inner,
                $budget,
                $wanted,
                self::mergeCalls(array_slice($own, 0, $take), array_slice($delegated, 0, $take), $take),
                $expanded,
                $focusKeys,
            );
        };
    }

    /**
     * {@see layout()} over the entries a walk for this height found: the
     * rows it paints, counted without painting, and the paint.
     *
     * @param list<array{0: string, 1: \SugarCraft\Core\Util\Color, 2: ?string, 3: \Closure(int): list<string>}> $entries
     * @param array<string, bool> $expanded
     * @param list<string> $focusKeys
     * @return array{0: int, 1: \Closure(): array{0: string, 1: list<?string>, 2: int}}
     */
    private static function plan(
        App $a,
        int $width,
        Theme $theme,
        int $inner,
        int $budget,
        int $offset,
        array $entries,
        array $expanded,
        array $focusKeys,
    ): array {
        $maxOffset = max(0, count($entries) - 1);
        $offset = min($offset, $maxOffset);
        $entries = array_slice($entries, $offset);
        $muted = Style::new()->foreground($theme->shellMuted);

        // Each row is laid out here and styled only in the paint.
        /** @var list<array{0: Style, 1: string, 2: bool}> $rows [style, text, clipped to the row] */
        $rows = [];
        $keys = [];
        if ($entries === []) {
            $rows[] = [$muted, Lang::t('tui.tools.empty'), false];
            $keys[] = null;
        } else {
            if ($offset > 0) {
                $rows[] = [$muted, Width::truncate(Lang::t('tui.tools.newer', ['count' => $offset]), $inner), false];
                $keys[] = null;
            }
            foreach ($entries as [$label, $color, $key, $detail]) {
                if (count($rows) >= $budget) {
                    break;
                }
                // W7-B: the settled Ctrl+F cursor paints its rows here too —
                // same BOLD vocabulary as the transcript head (the pane's
                // rows carry status colours already, so bold is the active
                // delta that survives every colour profile), on the same
                // span, zero added cells.
                $entry = Style::new()->foreground($color);
                if ($key !== null && in_array($key, $focusKeys, true)) {
                    $entry = $entry->bold();
                }
                $rows[] = [$entry, $label, true];
                $keys[] = $key;
                // `=== true`: under `expandToolOutput` a `false` entry is a
                // call the user closed (Chat::isToolOutputExpanded()).
                if ($key === null || ($expanded[$key] ?? false) !== true) {
                    continue;
                }
                foreach ($detail($inner) as $line) {
                    if (count($rows) >= $budget) {
                        break;
                    }
                    $rows[] = [$muted, '  ' . $line, true];
                    $keys[] = null;
                }
            }
        }

        return [PaneFrame::height(count($rows)), static function () use ($a, $width, $theme, $inner, $rows, $keys, $maxOffset): array {
            $body = PaneFrame::body(array_map(
                static fn (array $row): string => $row[0]->render($row[2] ? self::clip($row[1], $inner) : $row[1]),
                $rows,
            ));

            $st = Style::new()
                ->border(Border::rounded()->withTitle(' ' . ScreenReaderMode::paneIcon(Pane::Tools) . ' ' . Lang::t('tui.pane.title.tools') . ' '))
                ->padding(0, 1)
                ->width($width);

            $st = $a->pane === \SugarCraft\Code\Tui\Pane::Tools
                ? $st->borderForeground($theme->shellPrimary)
                : $st->borderForeground($theme->border);

            return [PaneFrame::render($st, $body, $theme->border), $keys, $maxOffset];
        }];
    }

    /**
     * `Width::truncate($text, $cells)`, kept across frames: the pane paints
     * the same rows frame after frame, and measuring a row's clusters is
     * most of what the pane costs.
     */
    private static function clip(string $text, int $cells): string
    {
        $key = $cells . "\0" . $text;
        if (isset(self::$clipped[$key])) {
            return self::$clipped[$key];
        }
        if (count(self::$clipped) >= self::CLIP_MEMO_MAX) {
            self::$clipped = [];
        }

        return self::$clipped[$key] = Width::truncate($text, $cells);
    }

    /**
     * What an expanded row shows under its head: the call's arguments, then
     * the head of its output (or its error) — bounded, one row each, every
     * value through {@see PaneLabel::head()}, which flattens only what a row
     * of $cells can show.
     *
     * Built only for a row the user expanded ({@see deferredDetail()}): a
     * session's newest calls carry whole file bodies and command outputs, and
     * reading them for rows that paint no detail cost most of a frame.
     *
     * @param array<string, mixed> $arguments
     * @param ToolResult|null $carrier The result whose identity keys the output head's memo
     * @return list<string>
     */
    private static function detail(array $arguments, string $output, int $cells, ?ToolResult $carrier = null): array
    {
        [$head, $more] = self::outputHead($output, $carrier);
        if ($carrier !== null && (self::$detailMemo[$carrier][0] ?? null) === $cells) {
            $lines = self::$detailMemo[$carrier][1];
        } else {
            $lines = [];
            foreach (array_slice($arguments, 0, self::DETAIL_ARGUMENTS, true) as $name => $value) {
                if ($name === 'description') {
                    continue;
                }
                $shown = is_string($value) ? $value : (json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '');
                $lines[] = PaneLabel::head((string) $name, $cells) . ': ' . PaneLabel::head($shown, $cells);
            }
            foreach ($head as $line) {
                $lines[] = '│ ' . PaneLabel::head($line, $cells);
            }
            if ($carrier !== null) {
                self::$detailMemo ??= new \WeakMap();
                self::$detailMemo[$carrier] = [$cells, $lines];
            }
        }
        // The Lang rows are built fresh: the locale may change under a memo.
        if ($more > 0) {
            $lines[] = Lang::t('tui.tools.more_lines', ['count' => $more]);
        }

        return $lines === [] ? [Lang::t('tui.tools.no_output')] : $lines;
    }

    /**
     * The first {@see DETAIL_OUTPUT_LINES} non-blank lines of $output, and
     * how many non-blank lines follow them — without splitting the whole
     * output into an array of lines. Kept across frames under
     * {@see $headMemo} while the call's result object is known; a fresh
     * result — or a pending row, which has none — is walked.
     *
     * @return array{0: list<string>, 1: int}
     */
    private static function outputHead(string $raw, ?ToolResult $carrier): array
    {
        if ($carrier !== null) {
            self::$headMemo ??= new \WeakMap();
            if (isset(self::$headMemo[$carrier])) {
                return self::$headMemo[$carrier];
            }
        }

        if (self::$scanObserver !== null) {
            (self::$scanObserver)();
        }

        $output = str_replace("\r", '', $raw);
        $head = [];
        $at = 0;
        $length = strlen($output);
        while ($at <= $length && count($head) < self::DETAIL_OUTPUT_LINES) {
            $end = strpos($output, "\n", $at);
            $line = substr($output, $at, ($end === false ? $length : $end) - $at);
            if (trim($line) !== '') {
                $head[] = $line;
            }
            if ($end === false) {
                $result = [$head, 0];
                if ($carrier !== null) {
                    self::$headMemo[$carrier] = $result;
                }

                return $result;
            }
            $at = $end + 1;
        }

        // trim()'s blank set, less the line break that ends a line.
        $rest = substr($output, $at);
        $count = $rest === '' ? 0 : (preg_match_all('/^[ \t\x00\x0B]*[^ \t\x00\x0B\n]/m', $rest) ?: 0);
        $result = [$head, $count];
        if ($carrier !== null) {
            self::$headMemo[$carrier] = $result;
        }

        return $result;
    }

    /**
     * {@see detail()} for a row, built only when the pane paints it open.
     *
     * @param array<string, mixed> $arguments
     * @param ToolResult|null $carrier The result whose identity keys the output head's memo; a pending row has none
     * @return \Closure(int): list<string>
     */
    private static function deferredDetail(array $arguments, string $output, ?ToolResult $carrier = null): \Closure
    {
        // Kept per row for the frame: a stacked pane plans the row at two
        // heights, and a pending row has no carrier to memo its scan by.
        $built = null;

        return static function (int $cells) use ($arguments, $output, $carrier, &$built): array {
            if ($built === null || $built[0] !== $cells) {
                $built = [$cells, self::detail($arguments, $output, $cells, $carrier)];
            }

            return $built[1];
        };
    }

    /**
     * At most $budget tool rows, NEWEST first.
     *
     * Bounded and reversed for the same two reasons {@see
     * FilesPane::recentFiles()} documents: the walk must not cost more as the
     * session grows (it runs once per frame, i.e. per keystroke), and {@see
     * \SugarCraft\Code\Tui\Renderer} clips an over-tall sidebar from the
     * BOTTOM (`clipHead()` keeps the top), so the rows that survive clipping
     * have to be the recent ones.
     *
     * Labels are flattened only as far as a row of $cells can show
     * ({@see PaneLabel::head()}).
     *
     * @return list<array{0: string, 1: \SugarCraft\Core\Util\Color, 2: ?string, 3: \Closure(int): list<string>}> [label, color, click key, expanded detail]
     */
    private static function recentCalls(App $a, int $budget, Theme $theme, int $cells): array
    {
        return self::mergeCalls(
            self::sessionCalls($a, $budget, $theme, $cells),
            self::delegatedCalls($a, $budget, $theme, $cells),
            $budget,
        );
    }

    /**
     * The newest $budget of the session's calls and its runs' calls, as one
     * list — see {@see recentCalls()}.
     *
     * @param list<array{0: string, 1: \SugarCraft\Core\Util\Color, 2: int, 3: int, 4: ?string, 5: \Closure(int): list<string>}> $own
     * @param list<array{0: string, 1: \SugarCraft\Core\Util\Color, 2: int, 3: int, 4: ?string, 5: \Closure(int): list<string>}> $delegated
     * @return list<array{0: string, 1: \SugarCraft\Core\Util\Color, 2: ?string, 3: \Closure(int): list<string>}>
     */
    private static function mergeCalls(array $own, array $delegated, int $budget): array
    {
        if ($delegated === []) {
            return array_map(static fn (array $e): array => [$e[0], $e[1], $e[4], $e[5]], $own);
        }

        // One list for the one pane: the session's calls and every run's,
        // newest first by when each started. A tie keeps the session's call
        // first — at one-second resolution a run's call and the Task call
        // that launched it routinely share a timestamp.
        $merged = [...$own, ...$delegated];
        // Rank 0 is a session call; a run's calls rank 1.. in call order.
        usort($merged, static fn (array $x, array $y): int => [$y[2], $x[3] === 0 ? 0 : 1, $y[3]] <=> [$x[2], $y[3] === 0 ? 0 : 1, $x[3]]);

        return array_map(
            static fn (array $e): array => [$e[0], $e[1], $e[4], $e[5]],
            array_slice($merged, 0, $budget),
        );
    }

    /**
     * Whether the pane would list anything (CL-2 FIX 1 auto-enable
     * predicate): one row of recent call activity is enough.
     */
    public static function hasCalls(App $a): bool
    {
        foreach ($a->chat?->agentManager()?->runs() ?? [] as $run) {
            if ($run->recentCalls !== []) {
                return true;
            }
        }
        self::$called ??= TranscriptScan::new(static function (Message $message): bool {
            if ($message->pendingToolCallId !== null) {
                return $message->pendingToolName !== TaskTool::NAME;
            }
            foreach ($message->toolResults as $result) {
                if ($result instanceof ToolResult && $result->name !== TaskTool::NAME) {
                    return true;
                }
            }

            return false;
        });

        return self::$called->holds($a->chat?->history ?? []);
    }

    /**
     * Test seam: arm (or disarm with null) an observer fired once per real
     * output walk — every detail() build performs exactly one, so the count
     * tells a test which rows had their detail built, and a memo hit tells
     * it which did not.
     */
    public static function observeOutputScansForTesting(?\Closure $observer): void
    {
        self::$scanObserver = $observer;
    }

    /**
     * Test seam: arm (or disarm with null) an observer fired once per walk
     * {@see prepare()} makes for the pane's rows — a stacked pane sized and
     * painted at its share walks once.
     */
    public static function observeWalksForTesting(?\Closure $observer): void
    {
        self::$walkObserver = $observer;
    }

    /**
     * The session's own calls, newest first, each with when it happened and
     * a tie-break rank — see {@see recentCalls()}.
     *
     * @return list<array{0: string, 1: \SugarCraft\Core\Util\Color, 2: int, 3: int, 4: ?string, 5: \Closure(int): list<string>}>
     */
    private static function sessionCalls(App $a, int $budget, Theme $theme, int $cells): array
    {
        $entries = [];
        $history = $a->chat?->history ?? [];
        $paths = DisplayPath::new($a->chat?->projectRoot() ?? '');

        for ($i = count($history) - 1; $i >= 0 && count($entries) < $budget; $i--) {
            $message = $history[$i];

            // A placeholder stands in for a call that has not returned yet;
            // its content is the same model-authored one-liner the transcript
            // shows (see Message::describeToolCall()).
            if ($message->pendingToolCallId !== null) {
                if ($message->pendingToolName === TaskTool::NAME) {
                    continue;
                }
                $entries[] = [
                    '◌ ' . (self::target((string) $message->pendingToolName, $message->pendingToolArguments, $cells, $paths)
                        ?? PaneLabel::head($message->content, $cells)), $theme->shellWarning, $message->createdAt, 0,
                    $message->pendingToolCallId, self::deferredDetail($message->pendingToolArguments, ''),
                ];

                continue;
            }

            foreach (array_reverse($message->toolResults) as $result) {
                if (!$result instanceof ToolResult || $result->name === TaskTool::NAME) {
                    continue;
                }
                $key = $result->id ?? $result->name;
                $detail = self::deferredDetail($result->arguments, $result->isError() ? (string) $result->error : $result->result, $result);
                $entries[] = [
                    self::rowLabel($result, $cells, $paths), $result->isError() ? $theme->shellError : $theme->shellSuccess,
                    $message->createdAt, 0, $key, $detail,
                ];
                if (count($entries) >= $budget) {
                    break;
                }
            }
        }

        return $entries;
    }

    /**
     * The tool calls of every delegated run the session knows of, labelled
     * with the agent that made them (`reviewer › Read(path: "x")`) — the
     * session has one Tools pane, so a sub-agent's calls belong in it too.
     * At most $budget of the newest, so the per-frame cost stays bounded by
     * the pane, not by how many runs a session has had.
     *
     * @return list<array{0: string, 1: \SugarCraft\Core\Util\Color, 2: int, 3: int, 4: ?string, 5: \Closure(int): list<string>}>
     */
    private static function delegatedCalls(App $a, int $budget, Theme $theme, int $cells): array
    {
        $manager = $a->chat?->agentManager();
        if ($manager === null) {
            return [];
        }

        $entries = [];
        $none = static fn (int $cells): array => [];
        foreach ($manager->runs() as $run) {
            $agent = PaneLabel::head($run->agent->name, $cells);
            foreach ($run->recentCalls as $order => $call) {
                $label = $agent . ' › ' . PaneLabel::head($call['label'], $cells);
                // Not clickable: a run's calls cross the wire as labels only,
                // so there is nothing more to expand them into.
                $entries[] = match ($call['state']) {
                    SubAgentActivity::CALL_RUNNING => ['◌ ' . $label, $theme->shellWarning, $call['at'], 1 + $order, null, $none],
                    SubAgentActivity::CALL_ERROR => ['✖ ' . $label, $theme->shellError, $call['at'], 1 + $order, null, $none],
                    default => ['✔ ' . $label, $theme->shellSuccess, $call['at'], 1 + $order, null, $none],
                };
            }
        }

        usort($entries, static fn (array $x, array $y): int => [$y[2], $y[3]] <=> [$x[2], $x[3]]);

        return array_slice($entries, 0, $budget);
    }

    /**
     * A finished call's whole row label — its status mark, {@see label()},
     * and for a failed call the head of its error — kept in
     * {@see $labelMemo} for the width it was last built at.
     */
    private static function rowLabel(ToolResult $result, int $cells, DisplayPath $paths): string
    {
        self::$labelMemo ??= new \WeakMap();
        if ((self::$labelMemo[$result][0] ?? null) === $cells) {
            return self::$labelMemo[$result][1];
        }
        $name = self::label($result, $cells, $paths);
        $label = $result->isError()
            ? '✖ ' . $name . ' — ' . PaneLabel::head((string) $result->error, $cells)
            : '✔ ' . $name;
        self::$labelMemo[$result] = [$cells, $label];

        return $label;
    }

    /**
     * A finished call's label: what it did, not only which tool — the same
     * text the transcript's row carries. That is the model's own summary
     * after the tool's name (`Bash: List files`), else what the call acted on
     * (`Read src/x.php`, {@see target()}), else the argument dump, which
     * names the tool itself (`Todo(…)`), else the bare name.
     */
    private static function label(ToolResult $result, int $cells, DisplayPath $paths): string
    {
        $target = self::target($result->name, $result->arguments, $cells, $paths);
        if ($target !== null) {
            return $target;
        }

        $name = PaneLabel::head($result->name, $cells);
        $described = PaneLabel::head((string) $result->description, $cells);
        if ($described === '' || $described === $name) {
            return $name;
        }

        return str_starts_with($described, $name . '(') ? $described : $name . ': ' . $described;
    }

    /**
     * `Read src/x.php`, `Bash $ ls`: the tool and what it acted on, a path
     * cut so that its file name stays on the row. Null when the model
     * described the call, or the tool has no target a row knows how to show.
     *
     * @param array<string, mixed> $arguments
     */
    private static function target(string $tool, array $arguments, int $cells, DisplayPath $paths): ?string
    {
        $described = $arguments['description'] ?? null;
        if (is_string($described) && trim($described) !== '') {
            return null;
        }
        $target = ToolRowTarget::of($tool, $arguments, $paths);
        if ($target === null) {
            return null;
        }
        $name = PaneLabel::head($tool, $cells) . ' ';
        if (!ToolRowTarget::isPath($tool, $arguments)) {
            return $name . PaneLabel::head($target, $cells);
        }

        // Flattened whole, not by its head: the file name is at the end.
        return $name . DisplayPath::fit(PaneLabel::of($target), max(1, $cells - self::MARK_CELLS - Width::of($name)));
    }
}
