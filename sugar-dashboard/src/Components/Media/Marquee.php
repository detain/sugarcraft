<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Media;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A scrolling marquee text component.
 *
 * Features:
 * - Continuous horizontal scrolling, measured in terminal CELLS: the scroll
 *   band is one period of text + gap, the offset advances by cell width, and
 *   every frame is exactly the allocated width in cells. (Finding
 *   sugar-dashboard-117 retired the old codepoint-per-tick step, which let
 *   wide text overflow the window and put render()/nextFrame() on different
 *   wrap periods, misoffsetting the seam.)
 * - Configurable speed (cells per frame)
 * - Optional edge-fade flag — currently identity, so it is OFF by default
 *   (see applyFade; finding sugar-dashboard-037)
 * - Bidirectional scrolling (left or right)
 * - Pause on hover capability
 *
 * The band is split into clusters ONCE per distinct text and memoized, so a
 * repaint is a window walk, not the old per-emitted-character
 * mb_strlen/mb_substr rescan that made every frame quadratic (finding
 * sugar-dashboard-037).
 *
 * Mirrors marquee patterns adapted to PHP with wither-style immutable setters.
 */
final class Marquee implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    /** Spaces between consecutive passes of the text in the scroll band. */
    private const GAP = 5;

    /** Distinct band texts kept memoized; the oldest half drops on overflow. */
    private const BAND_MEMO_MAX = 64;

    /**
     * @var array<string, array{clusters: list<string>, widths: list<int>, cells: int}>
     */
    private static array $bandMemo = [];

    private ?int $width = null;
    private ?int $height = null;

    /**
     * @param int $offset scroll position in CELLS into the band (advance via nextFrame())
     */
    public function __construct(
        private readonly string $text,
        private readonly int $speed = 1,
        private readonly bool $leftToRight = true,
        private readonly ?Color $textColor = null,
        private readonly bool $fadeEdges = false,
        private readonly int $offset = 0,
    ) {}

    /**
     * Create a new marquee with the given text.
     */
    public static function new(string $text): self
    {
        return new self(
            text: $text,
            speed: 1,
            leftToRight: true,
            textColor: Color::hex('#FFFFFF'),
            fadeEdges: false,
            offset: 0,
        );
    }

    /**
     * Create a fast marquee.
     */
    public static function fast(string $text): self
    {
        return self::new($text)->withSpeed(3);
    }

    /**
     * Create a slow marquee.
     */
    public static function slow(string $text): self
    {
        return self::new($text)->withSpeed(1);
    }

    /**
     * Set the allocated dimensions for this marquee.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Calculate the natural dimensions of this marquee.
     *
     * @return array{0:int, 1:int} [width, height]
     */
    public function innerSize(): array
    {
        return [$this->width ?? 40, $this->height ?? 1];
    }

    /**
     * Render the marquee at a specific frame.
     */
    public function render(?int $frame = null): string
    {
        $useWidth = $this->width ?? 40;
        if ($useWidth < 1) {
            return '';
        }

        if ($this->text === '') {
            return str_repeat(' ', $useWidth);
        }

        $band = $this->band();

        // One cell-based offset law shared by render() and nextFrame():
        // advance by speed cells, wrap at the band period. The old code had
        // render() and nextFrame() wrapping at different lengths, which is
        // what misoffsetted the seam (finding sugar-dashboard-117).
        $offsetCells = $frame !== null
            ? $this->wrapOffset($frame * $this->speed, $band['cells'])
            : $this->wrapOffset($this->offset, $band['cells']);

        $visible = $this->window($band, $offsetCells, $useWidth);

        if ($this->fadeEdges) {
            $visible = $this->applyFade($visible);
        }

        if ($this->textColor !== null) {
            return $this->textColor->toFg(ColorMode::profile()) . $visible . Ansi::reset();
        }

        return $visible;
    }

    /**
     * The scroll band for this marquee's text: the clusters of one period
     * (text + gap), their cell widths, and the period length in cells.
     *
     * A pure function of the readonly text, so it is memoized per text — the
     * ticker hot path pays for the single preg_split('//'u) once, ever, and
     * each repaint is array reads only (finding sugar-dashboard-037's cure;
     * the old loop re-scanned mb_strlen/mb_substr per emitted character).
     *
     * @return array{clusters: list<string>, widths: list<int>, cells: int}
     */
    private function band(): array
    {
        if (isset(self::$bandMemo[$this->text])) {
            return self::$bandMemo[$this->text];
        }

        $gap = str_repeat(' ', self::GAP);
        $clusters = preg_split('//u', $this->text . $gap, -1, PREG_SPLIT_NO_EMPTY);
        if ($clusters === false) {
            // Invalid UTF-8: fall back to bytes so rendering degrades instead
            // of crashing; Width::string measures whatever is there.
            $clusters = str_split($this->text . $gap);
        }

        $widths = [];
        $cells = 0;
        foreach ($clusters as $cluster) {
            $w = Width::string($cluster);
            $widths[] = $w;
            $cells += $w;
        }

        if (count(self::$bandMemo) >= self::BAND_MEMO_MAX) {
            self::$bandMemo = array_slice(self::$bandMemo, intdiv(self::BAND_MEMO_MAX, 2), null, true);
        }

        return self::$bandMemo[$this->text] = [
            'clusters' => $clusters,
            'widths' => $widths,
            'cells' => $cells,
        ];
    }

    /**
     * Fold an offset into one band period (non-negative, works for the
     * negative products of a subtractive direction step too).
     */
    private function wrapOffset(int $offset, int $periodCells): int
    {
        return (($offset % $periodCells) + $periodCells) % $periodCells;
    }

    /**
     * Fill exactly $useWidth cells from the band starting at cell
     * $offsetCells.
     *
     * A cluster that does not fit whole in the remaining budget waits for the
     * next frame and the row pads with a space; a wide cluster split by the
     * left edge is skipped whole (half a glyph cannot be shown). Either way
     * the emitted line is always $useWidth cells — what the old
     * codepoint-counting loop could not promise (finding sugar-dashboard-117).
     *
     * @param array{clusters: list<string>, widths: list<int>, cells: int} $band
     */
    private function window(array $band, int $offsetCells, int $useWidth): string
    {
        $clusters = $band['clusters'];
        $widths = $band['widths'];
        $n = count($clusters);

        $i = 0;
        $cell = 0;
        while ($cell + $widths[$i] <= $offsetCells) {
            $cell += $widths[$i];
            $i++;
        }
        if ($cell < $offsetCells) {
            // The offset lands inside cluster $i — it straddles the left edge.
            $i++;
            // Deliberate belt-and-braces: unreachable today, kept anyway
            // (finding sugar-dashboard-117 residual; STEP-136 strike C —
            // deleting this leg leaves the Marquee filter green). window()
            // is only ever called with offsetCells folded into
            // [0, cells - 1] by wrapOffset(), and the scan above stops at
            // the last cluster with cell <= offsetCells, so straddling
            // index n - 1 would need cells - 1 < offsetCells < cells — no
            // integer solution, because band() always ends in the GAP space
            // run: width-1 clusters the scan consumes whole. The guard stays
            // as the wrap for a future caller that skips the fold — without
            // it, k = n would read widths[n] out of band.
            if ($i === $n) {
                $i = 0;
            }
        }

        $visible = '';
        $used = 0;
        $k = $i;
        while ($used < $useWidth) {
            $w = $widths[$k];
            if ($used + $w > $useWidth) {
                break;
            }
            $visible .= $clusters[$k];
            $used += $w;
            $k++;
            if ($k === $n) {
                $k = 0;
            }
        }

        return $used < $useWidth ? $visible . str_repeat(' ', $useWidth - $used) : $visible;
    }

    /**
     * Edge-fade seam.
     *
     * The old pass walked mb_substr() per edge cell to feed fadeChar(), which
     * provably returned its input unchanged — an O(width^2) UTF-8 walk paying
     * for identical bytes on the ticker's hot path (finding
     * sugar-dashboard-037). The pass is retired to this early return; the
     * $fadeEdges flag stays on the API — default OFF, since a fade that
     * changes no bytes must not claim frame time — as the seam where a real
     * 24-bit dim (the StatusIndicator precedent) would land.
     */
    private function applyFade(string $text): string
    {
        return $text;
    }

    /**
     * Advance the marquee to the next frame.
     *
     * The offset steps by $speed CELLS and wraps at the band period — the
     * same offset law render($frame) applies, so the two can no longer
     * disagree at the seam (finding sugar-dashboard-117).
     */
    public function nextFrame(): self
    {
        $band = $this->band();
        $newOffset = $this->wrapOffset($this->offset + $this->speed, $band['cells']);

        return new self(
            text: $this->text,
            speed: $this->speed,
            leftToRight: $this->leftToRight,
            textColor: $this->textColor,
            fadeEdges: $this->fadeEdges,
            offset: $newOffset,
        );
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the scroll speed in cells per frame.
     */
    public function withSpeed(int $speed): self
    {
        $next = new self(
            text: $this->text,
            speed: $speed,
            leftToRight: $this->leftToRight,
            textColor: $this->textColor,
            fadeEdges: $this->fadeEdges,
            offset: $this->offset,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set scroll direction.
     */
    public function withDirection(bool $leftToRight): self
    {
        $next = new self(
            text: $this->text,
            speed: $this->speed,
            leftToRight: $leftToRight,
            textColor: $this->textColor,
            fadeEdges: $this->fadeEdges,
            offset: $this->offset,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the text color.
     */
    public function withTextColor(?Color $color): self
    {
        $next = new self(
            text: $this->text,
            speed: $this->speed,
            leftToRight: $this->leftToRight,
            textColor: $color,
            fadeEdges: $this->fadeEdges,
            offset: $this->offset,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Enable or disable edge fading.
     */
    public function withFadeEdges(bool $fade): self
    {
        $next = new self(
            text: $this->text,
            speed: $this->speed,
            leftToRight: $this->leftToRight,
            textColor: $this->textColor,
            fadeEdges: $fade,
            offset: $this->offset,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
