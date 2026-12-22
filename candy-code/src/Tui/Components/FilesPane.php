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
use SugarCraft\Code\ToolCall;

/**
 * The shell's left sidebar list of files this session is working on
 * (§5 E7, the MERGE branch — the pane layer is kept and fed
 * real data rather than retired).
 *
 * Two sources, in this order: the files explicitly attached to the shell
 * ({@see App::$contextFiles}), then the files the hosted {@see
 * \SugarCraft\Code\Chat}'s transcript shows a tool actually touching.
 *
 * That second source is MODEL-authored (a tool call's `file_path` argument),
 * unlike the operator-supplied first one, so every path label crosses
 * {@see PaneLabel::of()} before reaching the terminal.
 */
final class FilesPane
{
    /** Rows the rounded border's own top and bottom edges cost. */
    private const CHROME_ROWS = 2;

    /** What {@see hasFiles()} looks for in a transcript. */
    private static ?TranscriptScan $touched = null;

    public static function render(App $a, int $width, int $rows): string
    {
        return self::prepare($a, $width, $rows)($rows)[1]();
    }

    /**
     * The pane's walk for every height up to $maxRows, done once, and a
     * planner that answers, for any of those heights, how many rows the pane
     * paints there and the paint itself, exactly as {@see render()} would: a
     * stacked side sizes each pane before it paints it once. Exact because
     * the walk for a shorter pane is a prefix of this one — it collects the
     * same paths in the same order and stops sooner.
     *
     * @return \Closure(int): array{0: int, 1: \Closure(): string}
     */
    public static function prepare(App $a, int $width, int $maxRows): \Closure
    {
        $files = self::recentFiles($a, max(1, $maxRows - self::CHROME_ROWS));

        return static function (int $rows) use ($a, $width, $maxRows, $files): array {
            if ($rows > $maxRows) {
                return self::prepare($a, $width, $rows)($rows);
            }
            $shown = array_slice($files, 0, max(1, $rows - self::CHROME_ROWS));

            return [PaneFrame::height(count($shown)), static fn (): string => self::paint($a, $width, $shown)];
        };
    }

    /**
     * @param list<string> $files
     */
    private static function paint(App $a, int $width, array $files): string
    {
        $theme = $a->theme();

        if ($files === []) {
            $body = Style::new()->foreground($theme->shellMuted)
                ->render(Lang::t('tui.files.empty'));
        } else {
            $lines = [];
            foreach ($files as $file) {
                $lines[] = Style::new()
                    ->foreground($theme->shellForeground)
                    ->render(RowElide::text(
                        '📄 ' . PaneLabel::of(basename($file)),
                        // Style::width() is the CONTENT width — the border and padding paint
                        // outside it — so the whole request is text budget.
                        max(1, $width),
                    ));
            }
            $body = PaneFrame::body($lines);
        }

        $st = Style::new()
            ->border(Border::rounded()->withTitle(' ' . ScreenReaderMode::paneIcon(Pane::Files) . ' ' . Lang::t('tui.pane.title.files') . ' '))
            ->padding(0, 1)
            ->width($width);

        $st = $a->pane === \SugarCraft\Code\Tui\Pane::Files
            ? $st->borderForeground($theme->shellPrimary)
            : $st->borderForeground($theme->border);

        return PaneFrame::render($st, $body, $theme->border);
    }

    /**
     * At most $budget distinct paths, most-recently-touched FIRST.
     *
     * Both halves of that sentence are load-bearing, and an earlier attempt
     * at this pane got both wrong:
     *
     * - BOUNDED. The transcript walk stops the moment $budget distinct paths
     *   are collected, so its cost follows the pane's height, not the
     *   session's length. Emitting one row per file the transcript had EVER
     *   touched measured 83ms per FRAME — i.e. per keystroke — at 1000 files.
     *   For the same reason nothing here touches the filesystem: an `is_dir()`
     *   per recorded call per frame is a syscall storm, so a search ROOT is
     *   told apart from a file by the call's own argument shape instead (see
     *   {@see pathArgument()}).
     * - NEWEST FIRST. {@see \SugarCraft\Code\Tui\Renderer} clips an over-tall
     *   sidebar with `clipHead()`, which keeps the TOP. Appending
     *   first-seen-first therefore froze the pane on the OLDEST files once a
     *   session passed the pane's height, never showing what it just touched.
     *
     * No "+N more" footer for the same reason: knowing the true total means
     * walking the whole history, which is exactly the walk this avoids.
     *
     * @return list<string>
     */
    private static function recentFiles(App $a, int $budget): array
    {
        $seen = [];

        foreach ($a->contextFiles as $file) {
            $path = (string) $file;
            if ($path === '' || isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            if (count($seen) >= $budget) {
                return array_keys($seen);
            }
        }

        $history = $a->chat?->history ?? [];
        for ($i = count($history) - 1; $i >= 0; $i--) {
            foreach (array_reverse($history[$i]->toolCalls) as $call) {
                if (!$call instanceof ToolCall) {
                    continue;
                }
                $path = self::pathArgument($call->arguments);
                if ($path === null || isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;
                if (count($seen) >= $budget) {
                    return array_keys($seen);
                }
            }
        }

        return array_keys($seen);
    }

    /**
     * Whether the pane would list anything (CL-2 FIX 1 auto-enable
     * predicate): one touched file is enough. Attachments ride this pane.
     */
    public static function hasFiles(App $a): bool
    {
        foreach ($a->contextFiles as $file) {
            if ((string) $file !== '') {
                return true;
            }
        }
        self::$touched ??= TranscriptScan::new(static function (Message $message): bool {
            foreach ($message->toolCalls as $call) {
                if ($call instanceof ToolCall && self::pathArgument($call->arguments) !== null) {
                    return true;
                }
            }

            return false;
        });

        return self::$touched->holds($a->chat?->history ?? []);
    }

    /**
     * The file a tool call touched, or null when it touched none.
     *
     * `file_path` is what every file-shaped built-in ({@see
     * \SugarCraft\Code\Tools\BuiltIn\Read}, {@see
     * \SugarCraft\Code\Tools\BuiltIn\Edit}) names its target. A bare `path`
     * is accepted too, for tools using the shorter name — except on a
     * search-shaped call, where `path` is the DIRECTORY being searched rather
     * than a file: {@see \SugarCraft\Code\Tools\BuiltIn\Glob} and {@see
     * \SugarCraft\Code\Tools\BuiltIn\Grep} both require a `pattern` next to
     * it, so that key is the tell — and reading it costs nothing where
     * probing the path on disk would cost a syscall per frame.
     *
     * @param array<string, mixed> $arguments
     */
    private static function pathArgument(array $arguments): ?string
    {
        $filePath = $arguments['file_path'] ?? null;
        if (is_string($filePath) && $filePath !== '') {
            return $filePath;
        }

        if (isset($arguments['pattern'])) {
            return null;
        }

        $path = $arguments['path'] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
    }
}
