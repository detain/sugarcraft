<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Tty\PosixBackend;

/**
 * Render a {@see Frame} as ANSI-colored cells.
 *
 * Two presets:
 *   - `solid`    — every cell is a plain space painted with the cell's RGB
 *                  as its 24-bit background (48;2;m). Looks like a real
 *                  image; takes a wide terminal.
 *   - `density`  — pick a glyph from a luminance ramp (` .:-=+*#%@`).
 *                  Reads as ASCII art, easier on narrow windows.
 *
 * Sizing vocabulary (sugar-animation-002/-005): the public routes are
 * `Renderer::new()` (unbounded), `Renderer::adaptiveSize()` (TTY-queried,
 * with a documented non-TTY fallback) and the instance wither
 * `withSize()` (fixed budget). The receiver-less static `withConstraints()`
 * survives only as its `@internal` alias — `with*` names instance setters,
 * not constructors.
 *
 * S-X06 dated exemption (2026-12-17): two constructor inputs, so
 * `withSize()` hand-carries `new self(...)` instead of a named `mutate()` —
 * below the seven-input threshold, and a dropped field is an arity error.
 *
 * Mirrors nothing upstream — original SugarCraft work; the solid/density cell painting follows chafa's ANSI output idiom (2026-12-21).
 */
final class Renderer
{
    public const PRESET_SOLID   = 'solid';
    public const PRESET_DENSITY = 'density';

    private const RAMP = ' .:-=+*#%@';

    /** strlen(self::RAMP) - 1, hoisted for the per-cell hot path (SA-P3-2). */
    private const RAMP_MAX_INDEX = 9;

    /** Transparent-cell placeholder: default background + one space. */
    private const TRANSPARENT_CELL = Ansi::CSI . '49m ';

    /**
     * Documented non-TTY fallback budget (sugar-animation-057): the classic
     * conservative box — 80 columns, 24 rows minus the Player status line.
     * {@see self::adaptiveSize()} answers this instead of throwing when
     * STDOUT is not a terminal (pipe, cron, CI), so `app | less` degrades to
     * a clipped-but-legible render rather than dying. Same box the Player
     * seeds before its first WindowSizeMsg lands (src/Player.php).
     */
    public const FALLBACK_ROWS = 23;
    public const FALLBACK_COLS = 80;

    /** @var int<0, max>|null */
    private readonly ?int $adaptiveRows;

    /** @var int<0, max>|null */
    private readonly ?int $adaptiveCols;

    /**
     * @param int<0, max>|null $adaptiveRows  limit rows rendered to this many; null = unlimited
     * @param int<0, max>|null $adaptiveCols  limit cols rendered to this many; null = unlimited
     */
    private function __construct(
        ?int $adaptiveRows = null,
        ?int $adaptiveCols = null,
    ) {
        $this->adaptiveRows = $adaptiveRows;
        $this->adaptiveCols = $adaptiveCols;
    }

    /**
     * Return a Renderer that adapts its output to fit the current TTY dimensions.
     *
     * Queries the terminal size via ioctl(TIOCGWINSZ) — no shell-out to tput.
     * When adaptive size is set, the renderer clamps the output grid to the
     * available rows and columns, so rendered art is clipped to the viewport;
     * it never re-scales.
     *
     * ## What this asked about, and why it changed
     *
     * What it said: `SizeIoctl::query((int) STDOUT)`, under a `@throws` line
     * promising the exception means STDOUT is not a TTY.
     *
     * What is true: an `(int)` cast of a PHP stream yields its RESOURCE ID,
     * not its file descriptor. MEASURED, PHP 8.3.6, three takes, identical
     * every time: `(int) STDOUT` is **2**, and descriptor 2 is STDERR. So it
     * asked the kernel for STDERR's window size while its own doc-block
     * promised an answer about STDOUT.
     *
     * That is harmless only while stderr happens to be the same terminal.
     * Redirect stderr and keep stdout on the terminal — `php demo.php
     * 2>err.log`, an entirely routine invocation — and the two descriptors
     * stop naming the same thing. MEASURED under a real tty, PHP 8.3.6,
     * three takes, identical every time:
     *
     *     posix_isatty(1)  [real STDOUT] = true
     *     posix_isatty(2)  [real STDERR] = false
     *     queryWinsize(1) -> succeeds
     *     queryWinsize(2) -> RuntimeException: Cannot query size of non-tty fd
     *
     * — so the method threw on a live terminal, and the diagnostic a caller
     * saw pointed at STDOUT, which was demonstrably fine. Unlike the rest of
     * this cast family it needed no unusual process state, only a shell
     * redirection.
     *
     * WHY THE CAST IS NOT SIMPLY DELETED: `PosixBackend::queryWinsize()` takes an `int`
     * descriptor (it replaced `SizeIoctl::query()`, deleted by sugar-pty PTY-40) and there is no portable way to get one out of a PHP stream.
     * The defect was the wrong number, not the presence of a number. STDOUT's
     * descriptor is the literal 1, which is correct and total.
     *
     * ## Non-TTY fallback (sugar-animation-057)
     *
     * When STDOUT is not a terminal — a pipe, cron, CI, `app | less` — this
     * answers the documented {@see self::FALLBACK_ROWS} x
     * {@see self::FALLBACK_COLS} box instead of throwing: a defined
     * conservative budget beats a crash on the recommended path. A real TTY
     * whose ioctl nevertheless fails stays loud (fail-fast, the
     * RuntimeException from `PosixBackend::queryWinsize(1)` propagates).
     *
     * @throws \InvalidArgumentException if $reservedRows is negative
     */
    public static function adaptiveSize(int $reservedRows = 0): self
    {
        // Descriptor 1, spelled as the literal. NOT `(int) STDOUT`, which is
        // the resource id 2 and names STDERR. See the doc-block above.
        //
        // SA-P2 (audit 019): $reservedRows lets the seed mirror Player's own
        // WindowSizeMsg law — a host that paints a status line under the art
        // passes 1 so the first frame already fits rows-1, instead of
        // decoding to the full ioctl height and jumping when the first
        // WindowSizeMsg lands. Default 0 keeps the pure-adaptive shape.
        if ($reservedRows < 0) {
            throw new \InvalidArgumentException(
                'sugar-animation: Renderer::adaptiveSize() requires a non-negative reservedRows, got ' . $reservedRows,
            );
        }
        // sugar-animation-057: no TTY is a host, not an error. Degrade to the
        // documented box; the gate is on descriptor 1 itself, so the answer
        // never depends on what descriptor 2 is (the old cast defect's shape,
        // pinned by RendererAdaptiveSizeDescriptorTest).
        if (!\posix_isatty(1)) {
            return new self(self::FALLBACK_ROWS, self::FALLBACK_COLS);
        }
        $size = PosixBackend::queryWinsize(1);
        return new self(max(0, $size['rows'] - $reservedRows), $size['cols']);
    }

    /**
     * Return a fresh Renderer with no adaptive sizing (default).
     */
    public static function new(): self
    {
        return new self();
    }

    /**
     * Fix the render budget to an explicit rows x cols.
     *
     * The public route to a sized Renderer (sugar-animation-002): start from
     * {@see self::new()} and wither. An instance setter, so the `with*`
     * vocabulary is the correct one (sugar-animation-005 — the receiver-less
     * statics this replaces live in {@see self::withConstraints()}, now its
     * `@internal` alias).
     *
     * @param int<0, max> $rows
     * @param int<0, max> $cols
     * @throws \InvalidArgumentException if either limit is negative
     */
    public function withSize(int $rows, int $cols): self
    {
        // Mirror the doc'd int<0, max> contract in code, not just in types:
        // PHP does not enforce @param, and a negative limit reaches the
        // renderer as a silently degenerate canvas instead of a loud error.
        if ($rows < 0 || $cols < 0) {
            throw new \InvalidArgumentException(
                'sugar-animation: renderer constraints must not be negative (got rows=' . $rows . ', cols=' . $cols . ')',
            );
        }
        return new self($rows, $cols);
    }

    /**
     * @internal Creates a Renderer with explicit adaptive constraints.
     *
     * sugar-animation-002/-005 (2026-12-17): the public route is
     * {@see self::new()}->withSize(); this receiver-less static wore the
     * `with*` setter vocabulary and was the ONLY way to a fixed size while
     * labelled "do not build on this from outside" — a mislabelled public
     * API. It survives as this @internal alias for the stragglers still
     * outside the rename's locks (this lib's Player-test band and
     * candy-image's CLI); candy-gifview already migrated to withSize(). New
     * callers — inside or outside — must use the public shape; the alias
     * dies with the last straggler's migration.
     *
     * @param int<0, max> $rows
     * @param int<0, max> $cols
     * @throws \InvalidArgumentException if either limit is negative
     */
    public static function withConstraints(int $rows, int $cols): self
    {
        return self::new()->withSize($rows, $cols);
    }

    /**
     * The column budget art and overlays are clipped to, or null when this
     * renderer is unconstrained (the Player clamps its
     * status overlay against exactly this budget — one source of truth per
     * surface, so the overlay can never lie about the width the art got).
     */
    public function cols(): ?int
    {
        return $this->adaptiveCols;
    }

    /**
     * The row budget art is clipped to, or null when this renderer is
     * unconstrained — the symmetric partner of {@see self::cols()}
     * (sugar-animation-043): both budgets readable through bare accessors
     * after every construction route, no reflection needed to see the
     * row limit.
     */
    public function rows(): ?int
    {
        return $this->adaptiveRows;
    }

    /**
     * Shared unconstrained instance for {@see self::render()}. The renderer
     * is immutable and carries no per-call state, so allocating one per
     * frame was pure churn (SA-P3-2 allocation cut).
     */
    private static ?self $unconstrained = null;

    /**
     * Static-compatible render — delegates to a zero-sized (unconstrained) instance.
     *
     * @deprecated sugar-animation-042 (2026-12-21): the receiver-less door
     *             mutates a shared static singleton behind an otherwise
     *             immutable class, and IDEs/phpstan cannot tell it apart
     *             from live API. The replacement is
     *             {@see self::new()}->renderFrame() (or
     *             {@see self::withSize()} for a bounded canvas); zero
     *             in-tree callers outside this lib's own tests, so removal
     *             is scheduled for 1.0.0 — the pre-1.0 grace ends at that
     *             release. This lib's tests keep driving the door behind
     *             the marker until it goes.
     */
    public static function render(Frame $f, Preset|string $preset = self::PRESET_SOLID): string
    {
        return (self::$unconstrained ??= new self())->renderFrame($f, $preset);
    }

    /**
     * Render a frame. When adaptive dimensions are set (via {@see adaptiveSize()}
     * or {@see withSize()}),
     * the output grid is clamped to fit within them.
     *
     * Adjacent cells with identical RGB values share a single SGR escape
     * sequence, reducing the byte count for visually uniform regions.
     *
     * sugar-animation-001: the preset is coerced through {@see Preset::normalize()}
     * at this door — a `Preset` instance passes through, a string must be one
     * of the two spelled presets or the house fail-fast throws. Before the
     * door, anything that was not exactly `density` silently painted solid.
     */
    public function renderFrame(Frame $f, Preset|string $preset = self::PRESET_SOLID): string
    {
        $preset  = Preset::normalize($preset);
        $maxRows = $this->adaptiveRows;
        $maxCols = $this->adaptiveCols;
        $reset = Ansi::reset();
        $rows = [];
        foreach ($f->cells as $rowIndex => $row) {
            if ($maxRows !== null && $rowIndex >= $maxRows) {
                break;
            }
            $line = '';
            $lastColor = -1; // packed rgb of the active run; -1 = no active color
            foreach ($row as $colIndex => $cell) {
                if ($maxCols !== null && $colIndex >= $maxCols) {
                    break;
                }
                if ($cell === null) {
                    // Transparent cell: resets background and breaks any active run.
                    $line .= self::TRANSPARENT_CELL;
                    $lastColor = -1;
                } else {
                    // Packed-int run compare: no per-cell list destructuring and
                    // no [r,g,b] array allocation per run (SA-P3-2 allocation cut).
                    $packed = ($cell[0] << 16) | ($cell[1] << 8) | $cell[2];
                    if ($lastColor === $packed) {
                        // Same color as previous cell — append glyph without new SGR.
                        $line .= $this->glyphOnly($cell[0], $cell[1], $cell[2], $preset);
                    } else {
                        // New color — emit full SGR + glyph and start a new run.
                        $line .= $this->cell($cell[0], $cell[1], $cell[2], $preset);
                        $lastColor = $packed;
                    }
                }
            }
            $rows[] = $line . $reset;
        }
        return implode("\n", $rows);
    }

    private function cell(int $r, int $g, int $b, Preset $preset): string
    {
        if ($preset->isDensity()) {
            return Ansi::CSI . '38;2;' . $r . ';' . $g . ';' . $b . 'm' . $this->rampGlyph($r, $g, $b);
        }
        // Solid block — full-cell color fill via 24-bit truecolor escape.
        // Concatenation emits the same bytes sprintf(%d) did for int args
        // (SA-P3-2: no per-cell format parse).
        return Ansi::CSI . '48;2;' . $r . ';' . $g . ';' . $b . 'm ';
    }

    /**
     * Density ramp glyph for a color. 0.299r + 0.587g + 0.114b is the
     * standard luminance weight; the arithmetic is byte-identical to the
     * pre-SA-P3-2 inline form (same float ops, same round, same ramp).
     */
    private function rampGlyph(int $r, int $g, int $b): string
    {
        $lum = (int) (0.299 * $r + 0.587 * $g + 0.114 * $b);
        $idx = (int) round($lum / 255 * self::RAMP_MAX_INDEX);
        return self::RAMP[$idx] ?? ' ';
    }

    /**
     * Emit just the glyph for a cell whose SGR is already active
     * (run coalescing — no new escape sequence needed).
     */
    private function glyphOnly(int $r, int $g, int $b, Preset $preset): string
    {
        if ($preset->isDensity()) {
            return $this->rampGlyph($r, $g, $b);
        }
        // Solid: just a space (color is already set by the active SGR).
        return ' ';
    }
}
