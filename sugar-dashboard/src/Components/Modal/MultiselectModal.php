<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Modal;

use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\Item;
use SugarCraft\Charts\Plot\Foundation\SizedItem;
use SugarCraft\Style\Style;

/**
 * A modal dialog for selecting multiple items from a list.
 */
final class MultiselectModal implements Item, SizedItem
{
    /** @var list<string> */
    private array $options;
    /** @var list<int> */
    private array $selectedIndices;
    private ?int $width = null;
    private ?int $height = null;
    /**
     * The focus row the cursor is parked on; null while the host has not
     * parked it, in which case cursorRow() rides its derived default.
     */
    private ?int $cursorIndex = null;
    /**
     * Emphasis painted on the cursor row (finding sugar-dashboard-125:
     * the selection marker was a bare '>' with no bold/bg). The shared
     * sugar-style VO is the house carrier; default bold, and a host may
     * swap in any Style — Style::new() restores the plain bytes.
     */
    private Style $selectionStyle;

    /**
     * @param list<string> $options
     * @param list<int> $selectedIndices
     */
    public function __construct(
        array $options = [],
        array $selectedIndices = [],
        private readonly ?string $title = null,
    ) {
        $this->options = $options;
        $this->selectedIndices = $selectedIndices;
        $this->selectionStyle = Style::new()->bold();
    }

    /**
     * @param list<string> $options
     */
    public static function new(array $options, ?string $title = null): self
    {
        return new self(options: $options, title: $title);
    }

    public function withSelectedIndices(array $indices): self
    {
        $clone = clone $this;
        $clone->selectedIndices = $indices;
        return $clone;
    }

    /**
     * Park the cursor on a row (focus), independently of what is checked.
     * Null releases the park and the cursor rides its derived default
     * again (the first selected row, else no cursor).
     */
    public function withCursor(?int $index): self
    {
        if ($index !== null && ($index < 0 || $index >= count($this->options))) {
            throw new \InvalidArgumentException(sprintf(
                'cursor row %d is outside the %d option row(s) of this modal',
                $index,
                count($this->options),
            ));
        }
        $clone = clone $this;
        $clone->cursorIndex = $index;
        return $clone;
    }

    /**
     * Swap the emphasis VO painted on the cursor row (finding
     * sugar-dashboard-125: selection emphasis was bare). Style::new()
     * restores the pre-fix plain bytes.
     */
    public function withSelectionStyle(Style $style): self
    {
        $clone = clone $this;
        $clone->selectionStyle = $style;
        return $clone;
    }

    public function toggle(int $index): self
    {
        $clone = clone $this;
        // S45 (finding sugar-dashboard-125): toggling must never move the
        // cursor. Park it where it stands — its current derived default
        // included — before the selection set changes underneath it.
        if ($clone->cursorIndex === null && $clone->selectedIndices !== []) {
            $clone->cursorIndex = min($clone->selectedIndices);
        }
        if (in_array($index, $clone->selectedIndices, true)) {
            $clone->selectedIndices = array_values(array_filter($clone->selectedIndices, fn($i) => $i !== $index));
        } else {
            $clone->selectedIndices[] = $index;
        }
        return $clone;
    }

    public function setSize(int $width, int $height): static
    {
        $clone = clone $this;
        if ($width > 0) {
            $clone->width = $width;
        }
        if ($height > 0) {
            $clone->height = $height;
        }
        return $clone;
    }

    /**
     * @return array{0:int,1:int} the box this dialog paints (finding
     *     sugar-dashboard-069: the SizedItem channel layout hosts measure).
     */
    public function innerSize(): array
    {
        $rows = $this->naturalRows();
        // An empty modal (no options, no title) has no row to take the max
        // of and PHP 8's max() throws ValueError on the empty list; the
        // sibling ListModal::innerSize() guard (its :118) answers zero
        // instead — same SizedItem contract, same empty-state posture
        // (sugar-dashboard-006).
        $naturalWidth = $rows === [] ? 0 : max(array_map(static fn(string $r): int => Width::string($r), $rows));
        return [
            $this->width ?? $naturalWidth,
            $this->height ?? count($rows),
        ];
    }

    /**
     * The cursor tracks focus, not the minimum selection (S45, finding
     * sugar-dashboard-125, superseding the earlier first-selected-row
     * deferral): an explicit withCursor() park wins; otherwise the cursor
     * rides its derived default — the first selected row, or none while
     * nothing is selected. toggle() parks the cursor before it edits the
     * selection, so the marker never jumps.
     */
    private function cursorRow(): int
    {
        if ($this->cursorIndex !== null) {
            return $this->cursorIndex;
        }
        return $this->selectedIndices === [] ? -1 : min($this->selectedIndices);
    }

    /**
     * @return list<string>
     */
    private function naturalRows(): array
    {
        $rows = [];
        if ($this->title !== null) {
            $rows[] = $this->title;
        }
        $cursor = $this->cursorRow();
        foreach ($this->options as $i => $option) {
            $checked = in_array($i, $this->selectedIndices, true);
            $row = ($i === $cursor ? '> ' : '  ') . ($checked ? '[x] ' : '[ ] ') . $option;
            $rows[] = $i === $cursor ? $this->selectionStyle->render($row) : $row;
        }
        return $rows;
    }

    public function render(): string
    {
        $rows = $this->naturalRows();
        if ($this->height !== null && $this->height > 0) {
            $headerCount = $this->title !== null ? 1 : 0;
            $budget = max(1, $this->height - $headerCount);
            $count = count($this->options);
            $visible = min($budget, $count);
            $cursor = $this->cursorRow();
            $top = $cursor >= 0
                ? max(0, min($cursor - intdiv(max(0, $visible - 1), 2), $count - $visible))
                : 0;
            $kept = array_slice($rows, 0, $headerCount);
            foreach (range($top, $top + $visible - 1) as $i) {
                if ($i < $count) {
                    $kept[] = $rows[$headerCount + $i];
                }
            }
            $rows = $kept;
        }
        if ($this->width !== null && $this->width > 0) {
            $maxW = $this->width;
            $rows = array_map(
                static fn(string $r): string => Width::string($r) > $maxW ? Width::truncateAnsi($r, $maxW) : $r,
                $rows,
            );
        }
        return implode("\n", $rows);
    }
}
