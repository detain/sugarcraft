<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Modal;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A modal dialog overlay component.
 *
 * Features:
 * - Centered overlay dialog. The "backdrop" is plain-space padding: the
 *   component paints blank cells around the box and does NOT dim, blur or
 *   otherwise touch what is underneath — compositing over real content is
 *   the host's seam (finding sugar-dashboard-256 docblock-truth leg).
 * - Optional title header with border
 * - Main content area
 * - Optional close glyph (×). The library renders the affordance but never
 *   dispatches it: dismissal is host-bound and the house convention is Esc
 *   (or the glyph's own key) closing the dialog. withCloseHint() paints an
 *   actionable hint row inside the box so the glyph is not left bare — the
 *   hint text is host-supplied because a default would advertise a binding
 *   this component does not enforce (README: the Esc convention belongs to
 *   the app).
 * - Content that outgrows the box drops INTERIOR rows from the tail and
 *   announces the drop with a '… +N rows' marker row; rows over the content
 *   width are cell-truncated with an ellipsis instead of losing their tail
 *   (and the right wall) to a silent hard cut (finding sugar-dashboard-124).
 * - Customizable border style (single, double, rounded, bold)
 * - Customizable border and background colors
 * - Centered positioning within allocated dimensions
 *
 * Mirrors modal dialog UI concepts adapted to PHP with wither-style immutable setters.
 */
final class Modal implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        private readonly \SugarCraft\Charts\Plot\Foundation\Item|string $content,
        private readonly ?string $title = null,
        private readonly ?Color $borderColor = null,
        private readonly ?Color $bgColor = null,
        private readonly string $style = 'single',
        private readonly bool $showClose = true,
        private readonly string $closeLabel = '×',
        private readonly ?string $closeHint = null,
    ) {}

    /**
     * Create a new modal with default styling.
     *
     * Default: single border style, purple border color, close button visible.
     */
    public static function new(\SugarCraft\Charts\Plot\Foundation\Item|string $content): self
    {
        return new self(
            content: $content,
            title: null,
            borderColor: Color::hex('#874BFD'),
            bgColor: Color::hex('#1E1E2E'),
            style: 'single',
            showClose: true,
            closeLabel: '×',
        );
    }

    /**
     * Create a modal with a title.
     */
    public static function titled(\SugarCraft\Charts\Plot\Foundation\Item|string $content, string $title): self
    {
        return new self(
            content: $content,
            title: $title,
            borderColor: Color::hex('#874BFD'),
            bgColor: Color::hex('#1E1E2E'),
            style: 'single',
            showClose: true,
            closeLabel: '×',
        );
    }

    /**
     * Set the allocated dimensions for this modal.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Get the style characters for the modal border.
     *
     * @return array{0:string, 1:string, 2:string, 3:string, 4:string, 5:string} top-left, top-right, bottom-left, bottom-right, horizontal, vertical
     */
    private function getStyleChars(): array
    {
        return match ($this->style) {
            'double' => ['╔', '╗', '╚', '╝', '═', '║'],
            'rounded' => ['╭', '╮', '╰', '╯', '─', '│'],
            'single' => ['┌', '┐', '└', '┘', '─', '│'],
            'bold' => ['┏', '┓', '┗', '┛', '━', '┃'],
            'empty' => [' ', ' ', ' ', ' ', ' ', ' '],
            default => ['┌', '┐', '└', '┘', '─', '│'],
        };
    }

    /**
     * Render the modal as a string.
     */
    public function render(): string
    {
        $allocW = $this->width ?? 40;
        $allocH = $this->height ?? 10;

        // Modal takes 80% of available space, minimum 20 chars wide
        $modalW = max(20, (int) floor($allocW * 0.8));
        $modalH = max(5, (int) floor($allocH * 0.8));

        // Center the modal
        $offsetY = (int) floor(($allocH - $modalH) / 2);

        [$tl, $tr, $bl, $br, $h, $v] = $this->getStyleChars();

        // Finding sugar-dashboard-061 (D-67): the border color opened ONCE
        // for the whole box, so every pad row and frame row shared a single
        // SGR span - a consumer slicing rows (overflow, scrollback capture)
        // lost or smeared the color mid-box. The color now opens and resets
        // INSIDE every painted frame row. An uncolored modal emits exactly
        // the same bytes as before (both parts collapse to '').
        $borderSgr = $this->borderColor !== null ? $this->borderColor->toFg(ColorMode::profile()) : '';
        $rowEnd = $this->borderColor !== null ? Ansi::reset() : '';

        // Finding sugar-dashboard-063 (D-68): bgColor was a public knob with
        // zero effect - stored, defaulted by new()/titled(), propagated by
        // every wither, never consulted. It now paints the INTERIOR content
        // rows cell-accurately: opened after the left wall, reset before the
        // right wall, so the bg spans exactly the padded cells of the line.
        // Frame rows stay the border color's scope. A null bgColor collapses
        // both parts to '' and the interior bytes are identical to before.
        $bgSgr = $this->bgColor !== null ? $this->bgColor->toBg(ColorMode::profile()) : '';
        $bgEnd = $bgSgr !== '' ? Ansi::reset() : '';

        // Top border with title or centered
        $topRow = $borderSgr . $tl;
        if ($this->title !== null) {
            // Finding sugar-dashboard-060 (D-66): the dash padding around an
            // embedded title was unclamped arithmetic - a long title (or a
            // close label) at a floor width made the counts negative and
            // str_repeat threw ValueError. Truncate the title to the
            // interior budget first, then clamp every pad non-negative. At
            // healthy widths both legs are byte no-ops.
            $closeWidth = $this->showClose ? Width::string($this->closeLabel) : 0;
            $titleBudget = max(0, $modalW - 2 - $closeWidth - 3);
            $title = $this->title;
            $titleWidth = Width::string($title);
            if ($titleWidth > $titleBudget) {
                $title = Width::truncateAnsi($title, $titleBudget);
                $titleWidth = Width::string($title);
            }
            $paddingWidth = max(0, $modalW - 2 - $titleWidth - ($this->showClose ? $closeWidth + 1 : 0));
            $leftPad = (int) floor($paddingWidth / 2);
            $rightPad = $paddingWidth - $leftPad;

            $topRow .= str_repeat($h, $leftPad);
            $topRow .= ' ' . $title . ' ';
            if ($this->showClose) {
                $topRow .= str_repeat($h, max(0, $rightPad - $closeWidth - 1));
                $topRow .= $this->closeLabel;
            } else {
                $topRow .= str_repeat($h, $rightPad);
            }
        } else {
            if ($this->showClose) {
                // Finding sugar-dashboard-166 (D-67): the dash run reserved a
                // one-cell label no matter the real closeLabel, so any wider
                // label pushed the frame row past the modal budget (and the
                // build-loop truncation then ate the label's tail). Reserve
                // the label's CELLS so the assembled row is exactly modalW.
                $closeCells = Width::string($this->closeLabel);
                $topRow .= str_repeat($h, max(0, $modalW - 4 - $closeCells));
                $topRow .= ' ' . $this->closeLabel . ' ';
            } else {
                $topRow .= str_repeat($h, max(0, $modalW - 2));
            }
        }
        $topRow .= $tr . $rowEnd;

        // Content lines. S41 (findings 124/262): the box is built as ROWS,
        // not as one imploded string that is exploded again two legs later,
        // and every interior row is clamped to the content budget HERE -
        // before the walls wrap it - so an over-wide row loses its tail to
        // an ellipsis, never the right wall to the build-loop hard cut.
        $contentWidth = $modalW - 2;
        $contentLines = $this->renderContentLines($contentWidth);

        // Finding sugar-dashboard-256: the close hint is chrome, like the
        // frame itself, so it keeps a reserved slot above the bottom border
        // and survives content overflow.
        $hint = ($this->showClose && $this->closeHint !== null)
            ? $this->fitContentLine($this->closeHint, $contentWidth)
            : null;

        // Finding sugar-dashboard-124: tail-drop is now ANNOUNCED. Rows past
        // the interior budget are dropped from the tail and the last kept
        // slot carries a '… +N rows' marker instead of silence. modalH has a
        // floor of 5, so the budget is always >= 2 with the hint reserved and
        // at least one content row survives next to the marker.
        $interiorBudget = $modalH - 2 - ($hint === null ? 0 : 1);
        if (count($contentLines) > $interiorBudget) {
            $dropped = count($contentLines) - ($interiorBudget - 1);
            $marker = '… +' . $dropped . ($dropped === 1 ? ' row' : ' rows');
            $contentLines = array_merge(
                array_slice($contentLines, 0, $interiorBudget - 1),
                [$this->fitContentLine($marker, $contentWidth)]
            );
        }

        $wrap = static function (string $line) use ($borderSgr, $v, $bgSgr, $bgEnd, $rowEnd): string {
            return $borderSgr . $v . $bgSgr . $line . $bgEnd . $borderSgr . $v . $rowEnd;
        };

        $box = [$topRow];
        foreach ($contentLines as $line) {
            $box[] = $wrap($line);
        }
        if ($hint !== null) {
            $box[] = $wrap($hint);
        }
        $box[] = $borderSgr . $bl . str_repeat($h, $modalW - 2) . $br . $rowEnd . Ansi::reset();

        // Finding sugar-dashboard-262: the pad-to-height loop used to
        // array_unshift one '' row at a time inside a while - O(pad x lines)
        // memmove per repaint. One array_fill + merge now, single pass.
        if (count($box) < $modalH) {
            $box = array_merge(array_fill(0, $modalH - count($box), ''), $box);
        }

        // Build the full output with centering
        $blank = str_repeat(' ', $allocW);
        $output = array_fill(0, max(0, $offsetY), $blank);

        foreach ($box as $line) {
            $lineWidth = Width::string($line);
            // Finding sugar-dashboard-061 (D-67): this cell width was read
            // and then DISCARDED - byte str_pad let a CJK row overrun the
            // modal budget by one cell per wide glyph, desyncing every
            // following column. Truncate over-wide rows to the cell budget
            // first, then pad by cells (Width::padRight is ANSI-aware);
            // ASCII rows stay byte-identical to the old str_pad. After the
            // S41 content-level clamp this net is unreachable for rows this
            // method assembles; it stays as the frame's last width guard.
            if ($lineWidth > $modalW) {
                $line = Width::truncateAnsi($line, $modalW);
                $lineWidth = $modalW;
            }
            // Finding sugar-dashboard-166 (D-66): with modalW at its 20-cell
            // floor inside an allocation narrower than 25, the centering
            // left pad and the residual gap both went negative - another
            // ValueError from str_repeat. Both clamped; healthy widths are
            // byte-identical. (Row-overflow TRUTH is D-67's cell budget leg.)
            $leftPad = max(0, (int) floor(($allocW - $modalW) / 2));
            $padding = str_repeat(' ', $leftPad);
            $output[] = $padding . Width::padRight($line, $modalW) . str_repeat(' ', max(0, $allocW - $leftPad - $modalW));
        }

        if (count($output) < $allocH) {
            $output = array_merge($output, array_fill(0, $allocH - count($output), $blank));
        }

        return implode("\n", array_slice($output, 0, $allocH));
    }

    /**
     * Render content and return lines.
     *
     * @return list<string>
     */
    private function renderContentLines(int $contentWidth): array
    {
        if ($this->content instanceof \SugarCraft\Charts\Plot\Foundation\Item) {
            $contentToRender = $this->content;
            if ($contentToRender instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
                $contentToRender = $contentToRender->setSize($contentWidth, 0);
            }
            $rendered = $contentToRender->render();

            if ($rendered === '') {
                return [str_repeat(' ', $contentWidth)];
            }

            return array_map(
                fn(string $line): string => $this->fitContentLine($line, $contentWidth),
                explode("\n", $rendered)
            );
        }

        // String content - simple word wrap
        if ($this->content === '') {
            return [str_repeat(' ', $contentWidth)];
        }

        $wrapped = $this->wrapText($this->content, $contentWidth);

        return array_map(
            fn(string $line): string => $this->fitContentLine($line, $contentWidth),
            $wrapped
        );
    }

    /**
     * Clamp one interior text to the content budget and pad it to exactly
     * that many cells.
     *
     * Finding sugar-dashboard-124: over-wide rows used to sail through
     * unclamped and get hard-cut (walls and all) by the build loop, and the
     * wrapText long-word path dropped its tail silently. Width::truncateEllipsis
     * bounds the TEXT to the budget with a visible marker instead; the cut
     * drops inline ANSI on that row (documented truncateEllipsis behavior) -
     * a row that did not fit was already losing its tail before.
     */
    private function fitContentLine(string $line, int $contentWidth): string
    {
        $lineWidth = Width::string($line);
        if ($lineWidth > $contentWidth) {
            $line = Width::truncateEllipsis($line, $contentWidth, Width::ELLIPSIS);
            $lineWidth = Width::string($line);
        }
        if ($lineWidth < $contentWidth) {
            $line .= str_repeat(' ', $contentWidth - $lineWidth);
        }
        return $line;
    }

    /**
     * Wrap text to fit within a given width.
     *
     * @return list<string>
     */
    private function wrapText(string $text, int $width): array
    {
        if ($width <= 0) {
            return [$text];
        }

        if ($text === '') {
            return [''];
        }

        $result = [];
        $words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $currentLine = '';
        $currentWidth = 0;

        foreach ($words as $word) {
            $wordWidth = Width::string($word);

            if ($currentWidth > 0 && $currentWidth + 1 + $wordWidth > $width) {
                $result[] = $currentLine;
                $currentLine = $word;
                $currentWidth = $wordWidth;
            } else {
                if ($currentLine !== '') {
                    $currentLine .= ' ';
                    $currentWidth++;
                }
                $currentLine .= $word;
                $currentWidth += $wordWidth;
            }
        }

        if ($currentLine !== '') {
            $result[] = $currentLine;
        }

        return $result === [] ? [''] : $result;
    }

    /**
     * Calculate the natural dimensions of this modal.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $w = $this->width ?? 40;
        $h = $this->height ?? 10;

        return [max(20, (int) floor($w * 0.8)), max(5, (int) floor($h * 0.8))];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the modal content.
     */
    public function withContent(\SugarCraft\Charts\Plot\Foundation\Item|string $content): self
    {
        $next = new self(
            content: $content,
            title: $this->title,
            borderColor: $this->borderColor,
            bgColor: $this->bgColor,
            style: $this->style,
            showClose: $this->showClose,
            closeLabel: $this->closeLabel,
            closeHint: $this->closeHint,
        );
        // Finding sugar-dashboard-166 (D-67): withers rebuilt through the
        // constructor dropped the setSize allocation - the D-56/D-77
        // allocation-drop class, screened here per the D-96/D-98 doctrine.
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the modal title.
     */
    public function withTitle(?string $title): self
    {
        $next = new self(
            content: $this->content,
            title: $title,
            borderColor: $this->borderColor,
            bgColor: $this->bgColor,
            style: $this->style,
            showClose: $this->showClose,
            closeLabel: $this->closeLabel,
            closeHint: $this->closeHint,
        );
        $next->width = $this->width; // D-67 allocation carry (finding 166)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the border color.
     */
    public function withBorderColor(?Color $color): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            borderColor: $color,
            bgColor: $this->bgColor,
            style: $this->style,
            showClose: $this->showClose,
            closeLabel: $this->closeLabel,
            closeHint: $this->closeHint,
        );
        $next->width = $this->width; // D-67 allocation carry (finding 166)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the background color.
     */
    public function withBackgroundColor(?Color $color): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            borderColor: $this->borderColor,
            bgColor: $color,
            style: $this->style,
            showClose: $this->showClose,
            closeLabel: $this->closeLabel,
            closeHint: $this->closeHint,
        );
        $next->width = $this->width; // D-67 allocation carry (finding 166)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Legacy spelling of {@see self::withBackgroundColor()}.
     *
     * @deprecated 2026-12-23 (sugar-dashboard-STEP-52, finding
     *             sugar-dashboard-135) — the color-wither vocabulary is
     *             one family in this package,
     *             `withBackgroundColor()` and `withBorderColor()`;
     *             `Bg` was the second name the same knob answered to, so
     *             no chain spelled across the library. Same-behaviour
     *             delegation, pinned by ColorWitherVocabularyTest and
     *             removable one release after this lands. Docblock-only
     *             notice, no runtime E_USER_DEPRECATED (the house in-lib
     *             window precedent).
     */
    public function withBgColor(?Color $color): self
    {
        return $this->withBackgroundColor($color);
    }

    /**
     * Set the border style.
     */
    public function withStyle(string $style): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            borderColor: $this->borderColor,
            bgColor: $this->bgColor,
            style: $style,
            showClose: $this->showClose,
            closeLabel: $this->closeLabel,
            closeHint: $this->closeHint,
        );
        $next->width = $this->width; // D-67 allocation carry (finding 166)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Show or hide the close button.
     */
    public function withShowClose(bool $show): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            borderColor: $this->borderColor,
            bgColor: $this->bgColor,
            style: $this->style,
            showClose: $show,
            closeLabel: $this->closeLabel,
            closeHint: $this->closeHint,
        );
        $next->width = $this->width; // D-67 allocation carry (finding 166)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the close button label.
     */
    public function withCloseLabel(string $label): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            borderColor: $this->borderColor,
            bgColor: $this->bgColor,
            style: $this->style,
            showClose: $this->showClose,
            closeLabel: $label,
            closeHint: $this->closeHint,
        );
        $next->width = $this->width; // D-67 allocation carry (finding 166)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the close-hint row painted inside the box, above the bottom
     * border (null: no hint row - the default).
     *
     * Finding sugar-dashboard-256: the × glyph shipped with zero actionable
     * hint. The hint text is host-supplied, not defaulted: this component
     * renders the affordance but dismissal is host dispatch, so a built-in
     * "press Esc" row would advertise a binding the library does not own.
     */
    public function withCloseHint(?string $hint): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            borderColor: $this->borderColor,
            bgColor: $this->bgColor,
            style: $this->style,
            showClose: $this->showClose,
            closeLabel: $this->closeLabel,
            closeHint: $hint,
        );
        $next->width = $this->width; // D-67 allocation carry (finding 166)
        $next->height = $this->height;
        return $next;
    }
}
