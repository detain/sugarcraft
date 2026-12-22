<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Core\View;

/**
 * The cells of a frame that move by themselves: spinner glyphs and the
 * elapsed figures of work that is still going.
 *
 * WHY. Everything animated steps ten times a second while work runs
 * ({@see \SugarCraft\Code\Chat\AnimationClock}). Laying the whole shell out
 * for one turned glyph would cost a full frame each time. So while the App
 * paints, an animated cell is written as a placeholder of the same width, and
 * {@see resolve()} puts the current glyph or digit in on the way to the
 * screen. A later tick resolves the same painted frame again: no layout, no
 * transcript walk.
 *
 * WHY CONTENT CANNOT FORGE ONE. A placeholder is a private-use character
 * followed by the paint's {@see $seal}: zero-width marks drawn at random when
 * the paint begins, about 129 bits of them. Everything a frame shows was
 * written before that, so no reply, tool output or command can hold the
 * seal, and only sealed characters are ever replaced. The same private-use
 * character in content (an icon font's glyph) is left as it is, wherever it
 * is painted. The marks are combining, so every width, wrap and cut that
 * works by grapheme cluster keeps a placeholder whole.
 *
 * HOW TO DRAW ONE. Nothing outside a paint changes: every method then returns
 * the plain text, so a renderer called on its own needs no setup.
 *  - A spinner: {@see AgentLiveRegistry::spinnerGlyph()}.
 *  - A duration that counts from a moment on the registry's clock:
 *    {@see since()}, with {@see AgentLiveRegistry::animatedNow()} as "now".
 *  - An age already measured in seconds on the wall clock: {@see age()}.
 * A formatter must print one-cell characters. When its text changes length
 * (9:59 to 10:00) the layout may move with it, so {@see pending()} asks for a
 * full render instead.
 *
 * WHAT ARMS THE CLOCK. {@see countsWork()} answers whether the last frame
 * showed a figure that belongs to running work, which keeps the clock going
 * for work the live registry holds no run for (a `/bg` session, a shell). A
 * figure that ages whether or not anything runs passes `work: false`: it
 * moves on whatever tick comes, and never asks for one.
 *
 * Process-wide like the paint notes of {@see AgentLiveRegistry}: one terminal
 * shows one frame.
 */
final class AnimatedCells
{
    /** Nothing animated differs from what is on screen. */
    public const STILL = 0;

    /** Only animated cells differ: the painted frame can be resolved again. */
    public const CELLS = 1;

    /** A figure outgrew its cells: the frame must be laid out again. */
    public const LAYOUT = 2;

    /** The last code points of plane 16; the figures' cells count up from its start. */
    private const SPINNER = "\u{10FFFD}";

    private const FIRST_CELL = 0x100000;

    private const LAST_CELL = 0x10FFFC;

    /** Marks in a seal, each one of {@see SEAL_MARKS}. */
    private const SEAL_LENGTH = 19;

    /**
     * The combining diacritical marks, U+0300 to U+036F: zero-width, and part
     * of the cluster they follow for every splitter a frame goes through
     * (sugar-overlay's knows these and U+FE00 to U+FE2F only).
     */
    private const FIRST_SEAL_MARK = 0x0300;

    private const SEAL_MARKS = 112;

    /** What marks this paint's placeholders as ours; '' before the first paint. */
    private static string $seal = '';

    private static ?AgentLiveRegistry $clock = null;

    private static bool $painting = false;

    /**
     * The figures of the last painted frame, by where they start and what
     * they said, so one drawn twice (a frame laid out twice) keeps its cells.
     *
     * @var array<string, array{first: int, since: float, format: \Closure(float): string, cells: int, work: bool}>
     */
    private static array $figures = [];

    private static int $nextCell = self::FIRST_CELL;

    /** Whether the frame on screen holds a spinner, and the step it shows. */
    private static ?int $shownFrame = null;

    /** @var array<string, string> figure key → the text on screen, for those that reached it */
    private static array $shownText = [];

    private function __construct()
    {
    }

    /** Start a frame whose animated cells follow $clock. */
    public static function beginPaint(AgentLiveRegistry $clock): void
    {
        self::$clock = $clock;
        self::$painting = true;
        self::$seal = self::newSeal();
        self::$figures = [];
        self::$nextCell = self::FIRST_CELL;
        self::$shownFrame = null;
        self::$shownText = [];
    }

    public static function endPaint(): void
    {
        self::$painting = false;
    }

    /** The spinner's placeholder during a paint; null means draw the glyph itself. */
    public static function spinner(): ?string
    {
        return self::$painting ? self::SPINNER . self::$seal : null;
    }

    /**
     * The seconds from $since to $now, printed by $format.
     *
     * @param \Closure(float): string $format
     * @param bool $work whether it times work that is still going
     */
    public static function since(float $since, float $now, \Closure $format, bool $work = true): string
    {
        $text = $format(max(0.0, $now - $since));
        if (!self::$painting) {
            return $text;
        }

        $key = $since . '|' . $text;
        $cells = mb_strlen($text);
        if (!isset(self::$figures[$key])) {
            if ($cells === 0 || self::$nextCell + $cells - 1 > self::LAST_CELL) {
                return $text;
            }
            self::$figures[$key] = ['first' => self::$nextCell, 'since' => $since, 'format' => $format, 'cells' => $cells, 'work' => $work];
            self::$nextCell += $cells;
        }
        $first = self::$figures[$key]['first'];

        return implode('', array_map(static fn (int $cell): string => mb_chr($cell) . self::$seal, range($first, $first + $cells - 1)));
    }

    /**
     * An age of $seconds as of this frame, counting on from here.
     *
     * @param \Closure(float): string $format
     */
    public static function age(float $seconds, \Closure $format, bool $work = true): string
    {
        if (!self::$painting || self::$clock === null) {
            return $format($seconds);
        }
        $now = self::$clock->animatedNow();

        return self::since($now - $seconds, $now, $format, $work);
    }

    /** $view with every placeholder replaced by what it shows now. */
    public static function resolve(View $view): View
    {
        self::$shownFrame = null;
        self::$shownText = [];
        $body = self::text($view->body, true);

        return $body === $view->body ? $view : new View(
            $body,
            cursor: $view->cursor,
            windowTitle: $view->windowTitle,
            progressBar: $view->progressBar,
            foregroundColor: $view->foregroundColor,
            backgroundColor: $view->backgroundColor,
            mouseMode: $view->mouseMode,
            reportFocus: $view->reportFocus,
            bracketedPaste: $view->bracketedPaste,
            images: $view->images,
        );
    }

    /**
     * $text with every placeholder replaced: for text taken out of a frame
     * (a selection to copy), which must never carry one.
     */
    public static function plain(string $text): string
    {
        return self::text($text, false);
    }

    /** What the clock's moves since the last {@see resolve()} ask of the screen: one of the three constants. */
    public static function pending(): int
    {
        if (self::$clock === null) {
            return self::STILL;
        }
        $pending = self::$shownFrame !== null && self::$shownFrame !== self::$clock->spinnerFrame() ? self::CELLS : self::STILL;
        $now = self::$clock->animatedNow();
        foreach (self::$shownText as $key => $shown) {
            $figure = self::$figures[$key];
            $text = $figure['format'](max(0.0, $now - $figure['since']));
            if (mb_strlen($text) !== $figure['cells']) {
                return self::LAYOUT;
            }
            if ($text !== $shown) {
                $pending = self::CELLS;
            }
        }

        return $pending;
    }

    /** Whether the frame on screen, painted on $clock, counts the seconds of work still going. */
    public static function countsWork(AgentLiveRegistry $clock): bool
    {
        if (self::$clock !== $clock) {
            return false;
        }
        foreach (self::$shownText as $key => $_) {
            if (self::$figures[$key]['work']) {
                return true;
            }
        }

        return false;
    }

    /** Forget the last frame: the suite's isolation seam. */
    public static function reset(): void
    {
        self::$clock = null;
        self::$painting = false;
        self::$seal = '';
        self::$figures = [];
        self::$nextCell = self::FIRST_CELL;
        self::$shownFrame = null;
        self::$shownText = [];
    }

    private static function newSeal(): string
    {
        $seal = '';
        for ($i = 0; $i < self::SEAL_LENGTH; ++$i) {
            $seal .= mb_chr(self::FIRST_SEAL_MARK + random_int(0, self::SEAL_MARKS - 1));
        }

        return $seal;
    }

    private static function text(string $text, bool $note): string
    {
        if (self::$clock === null || self::$seal === '' || !str_contains($text, self::$seal)) {
            return $text;
        }

        $frame = self::$clock->spinnerFrame();
        $now = self::$clock->animatedNow();
        $glyphs = [self::SPINNER => AgentLiveRegistry::glyphAt($frame)];
        $keyOf = [];
        foreach (self::$figures as $key => $figure) {
            $current = $figure['format'](max(0.0, $now - $figure['since']));
            foreach (mb_str_split(mb_substr(mb_str_pad($current, $figure['cells']), 0, $figure['cells'])) as $i => $char) {
                $glyphs[mb_chr($figure['first'] + $i)] = $char;
                $keyOf[mb_chr($figure['first'] + $i)] = [$key, $current];
            }
        }

        return (string) preg_replace_callback(
            '/(\xF4[\x80-\x8F][\x80-\xBF]{2})' . self::$seal . '/',
            static function (array $match) use ($glyphs, $keyOf, $note, $frame): string {
                if ($note && isset($glyphs[$match[1]])) {
                    if ($match[1] === self::SPINNER) {
                        self::$shownFrame = $frame;
                    } else {
                        [$key, $current] = $keyOf[$match[1]];
                        self::$shownText[$key] = $current;
                    }
                }

                return $glyphs[$match[1]] ?? ' ';
            },
            $text,
        );
    }
}
