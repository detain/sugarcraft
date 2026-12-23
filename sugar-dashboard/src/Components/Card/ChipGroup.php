<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Card;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;

/**
 * A group of chips displayed in a row.
 *
 * Features:
 * - Display multiple chips in a horizontal row
 * - Configurable gap between chips
 * - Support wrapping to multiple lines
 * - Support for selected/active states
 *
 * Mirrors chip-group UI concepts adapted to PHP with wither-style immutable setters.
 */
final class ChipGroup implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /** @var list<Chip> */
    private readonly array $chips;

    /**
     * @param list<Chip> $chips
     *
     * @throws \InvalidArgumentException on a non-Chip element
     */
    public function __construct(
        array $chips = [],
        private readonly int $gap = 1,
        private readonly bool $wrap = false,
    ) {
        $this->chips = self::parseChips($chips);
    }

    /**
     * Parse the chip list at the boundary (audit family of finding #2,
     * re-audit at 7860dbba9): renderWrapped()/calculateNaturalWidth()/
     * calculateWrappedSize() call innerSize() on every element, trusting
     * the list<Chip> docblock. Chip itself implements SizedItem natively, so
     * an instanceof gate here is the whole fix — a bare-Sizer element can
     * never reach those reads.
     *
     * @param array<array-key, mixed> $chips
     *
     * @return list<Chip>
     */
    private static function parseChips(array $chips): array
    {
        foreach ($chips as $index => $chip) {
            if (!$chip instanceof Chip) {
                throw new \InvalidArgumentException(sprintf(
                    'ChipGroup expects every element to be a Chip, %s given at index %d.',
                    get_debug_type($chip),
                    $index,
                ));
            }
        }

        return $chips;
    }

    /**
     * Create a new chip group from a list of labels.
     *
     * @param list<string> $labels
     */
    public static function fromLabels(array $labels): self
    {
        $chips = array_map(
            fn(string $label): Chip => Chip::new($label),
            $labels
        );

        return new self(
            chips: $chips,
            gap: 1,
            wrap: false,
        );
    }

    /**
     * Create a styled chip group with primary chips.
     *
     * @param list<string> $labels
     */
    public static function primary(array $labels): self
    {
        $chips = array_map(
            fn(string $label): Chip => Chip::primary($label),
            $labels
        );

        return new self(
            chips: $chips,
            gap: 1,
            wrap: false,
        );
    }

    /**
     * Create a styled chip group with success chips.
     *
     * @param list<string> $labels
     */
    public static function success(array $labels): self
    {
        $chips = array_map(
            fn(string $label): Chip => Chip::success($label),
            $labels
        );

        return new self(
            chips: $chips,
            gap: 1,
            wrap: false,
        );
    }

    /**
     * Create a styled chip group with warning chips.
     *
     * @param list<string> $labels
     */
    public static function warning(array $labels): self
    {
        $chips = array_map(
            fn(string $label): Chip => Chip::warning($label),
            $labels
        );

        return new self(
            chips: $chips,
            gap: 1,
            wrap: false,
        );
    }

    /**
     * Create a styled chip group with danger chips.
     *
     * @param list<string> $labels
     */
    public static function danger(array $labels): self
    {
        $chips = array_map(
            fn(string $label): Chip => Chip::danger($label),
            $labels
        );

        return new self(
            chips: $chips,
            gap: 1,
            wrap: false,
        );
    }

    /**
     * Set the allocated dimensions for this chip group.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the chip group as a string.
     */
    public function render(): string
    {
        if ($this->chips === []) {
            return '';
        }

        if ($this->wrap) {
            return $this->renderWrapped();
        }

        return $this->renderLinear();
    }

    /**
     * Render chips in a single horizontal row.
     */
    private function renderLinear(): string
    {
        $result = '';

        $chipCount = count($this->chips);
        for ($i = 0; $i < $chipCount; $i++) {
            $result .= $this->chips[$i]->render();

            if ($i < $chipCount - 1) {
                $result .= str_repeat(' ', max(0, $this->gap));
            }
        }

        return $result;
    }

    /**
     * Render chips with wrapping to multiple lines.
     */
    private function renderWrapped(): string
    {
        $availableWidth = $this->width ?? $this->calculateNaturalWidth();
        $result = '';
        $currentLine = '';
        $currentLineWidth = 0;
        $isFirstChipOnLine = true;
        $chipCount = count($this->chips);
        for ($i = 0; $i < $chipCount; $i++) {
            $chip = $this->chips[$i];
            [$chipWidth, ] = $chip->innerSize();
            $chipRendered = $chip->render();

            // Check if we need to wrap to a new line
            if (!$isFirstChipOnLine && $currentLineWidth + $this->gap + $chipWidth > $availableWidth) {
                // Finish current line
                $result .= $currentLine . "\n";
                $currentLine = '';
                $currentLineWidth = 0;
                $isFirstChipOnLine = true;
            }

            // Add gap before chip (except for first chip on line)
            if (!$isFirstChipOnLine) {
                $currentLine .= str_repeat(' ', max(0, $this->gap));
                $currentLineWidth += $this->gap;
            }

            $currentLine .= $chipRendered;
            $currentLineWidth += $chipWidth;
            $isFirstChipOnLine = false;
        }

        // Append the last line
        if ($currentLine !== '') {
            $result .= $currentLine;
        }

        // Trim trailing newline
        return rtrim($result, "\n");
    }

    /**
     * Calculate the natural width without wrapping.
     */
    private function calculateNaturalWidth(): int
    {
        if ($this->chips === []) {
            return 0;
        }

        $totalWidth = 0;
        for ($i = 0; $i < count($this->chips); $i++) {
            [$w, ] = $this->chips[$i]->innerSize();
            $totalWidth += $w;
            if ($i < count($this->chips) - 1) {
                $totalWidth += $this->gap;
            }
        }

        return $totalWidth;
    }

    /**
     * Calculate the natural dimensions of this chip group.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        if ($this->chips === []) {
            return [0, 0];
        }

        if ($this->wrap) {
            return $this->calculateWrappedSize();
        }

        $width = $this->calculateNaturalWidth();
        $height = 1; // Chips are always single-line

        return [$width, $height];
    }

    /**
     * Calculate size when wrapping is enabled.
     *
     * @return array{0:int,1:int} [width, height]
     */
    private function calculateWrappedSize(): array
    {
        $availableWidth = $this->width ?? $this->calculateNaturalWidth();
        $lineCount = 1;
        $currentLineWidth = 0;
        $maxLineWidth = 0;
        $isFirstChipOnLine = true;

        for ($i = 0; $i < count($this->chips); $i++) {
            [$w, ] = $this->chips[$i]->innerSize();

            if (!$isFirstChipOnLine && $currentLineWidth + $this->gap + $w > $availableWidth) {
                $maxLineWidth = max($maxLineWidth, $currentLineWidth);
                $lineCount++;
                $currentLineWidth = $w;
                $isFirstChipOnLine = false;
            } else {
                if (!$isFirstChipOnLine) {
                    $currentLineWidth += $this->gap;
                }
                $currentLineWidth += $w;
                $isFirstChipOnLine = false;
            }
        }

        $maxLineWidth = max($maxLineWidth, $currentLineWidth);

        return [$maxLineWidth, $lineCount];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the chips in this group.
     *
     * @param list<Chip> $chips
     */
    public function withChips(array $chips): self
    {
        $next = new self(
            chips: $chips,
            gap: $this->gap,
            wrap: $this->wrap,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Add a chip to this group.
     */
    public function withAppended(Chip $chip): self
    {
        $next = new self(
            chips: [...$this->chips, $chip],
            gap: $this->gap,
            wrap: $this->wrap,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the gap between chips.
     */
    public function withGap(int $gap): self
    {
        $next = new self(
            chips: $this->chips,
            gap: max(0, $gap),
            wrap: $this->wrap,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the wrap behavior.
     */
    public function withWrap(bool $wrap): self
    {
        $next = new self(
            chips: $this->chips,
            gap: $this->gap,
            wrap: $wrap,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
