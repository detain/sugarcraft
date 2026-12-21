<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Modal;

use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\Item;
use SugarCraft\Charts\Plot\Foundation\SizedItem;
use SugarCraft\Charts\Plot\Foundation\Sizer;
use SugarCraft\Dashboard\Components\Feedback\EmptyState;

/**
 * A modal dialog that displays a list of items.
 *
 * S44 (finding sugar-dashboard-126): the component is a pure renderer, per
 * the "Keyboard, focus, mouse and resize contract" in the README — the host
 * owns keys, so the edit/delete hint text is host-supplied (withEditHint()
 * / withDeleteHint(), Modal's withCloseHint() precedent: a default would
 * advertise a binding this component does not enforce) and the old
 * hardcoded '[E]dit'/'[D]elete' literals are gone. An empty list paints the
 * Feedback EmptyState instead of silence; a clipped window announces the
 * rows it hides with '▲ +N' / '▼ +N' indicator rows and an 'n/m' count row
 * (the '… +N rows' idiom Modal landed); and a width-clipped row ends in an
 * ellipsis instead of losing its tail to a silent hard cut.
 */
final class ListModal implements Item, SizedItem
{
    /** @var list<string> */
    private array $items;
    private ?int $selectedIndex = null;
    private ?int $width = null;
    private ?int $height = null;

    /**
     * @param list<string> $items
     * @param callable|null $onEdit Callback(item, index) for edit action
     * @param callable|null $onDelete Callback(item, index) for delete action
     * @param string|null $editHint Host-supplied label for the edit action
     * @param string|null $deleteHint Host-supplied label for the delete action
     */
    public function __construct(
        array $items = [],
        private readonly ?string $title = null,
        private mixed $onEdit = null,
        private mixed $onDelete = null,
        private readonly ?string $editHint = null,
        private readonly ?string $deleteHint = null,
    ) {
        $this->items = $items;
    }

    /**
     * @param list<string> $items
     */
    public static function new(array $items, ?string $title = null): self
    {
        return new self(items: $items, title: $title);
    }

    public function withSelectedIndex(?int $index): self
    {
        $clone = clone $this;
        $clone->selectedIndex = $index;
        return $clone;
    }

    public function withOnEdit(callable $onEdit): self
    {
        // D-69 (finding 064): rebuild-through-new-self dropped the stored
        // allocation AND the cursor (D-56/D-67/D-77 drop-class screened);
        // carry the whole internal state, not just the ctor args.
        $next = new self(
            items: $this->items,
            title: $this->title,
            onEdit: $onEdit,
            onDelete: $this->onDelete,
            editHint: $this->editHint,
            deleteHint: $this->deleteHint,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        $next->selectedIndex = $this->selectedIndex;
        return $next;
    }

    public function withOnDelete(callable $onDelete): self
    {
        $next = new self( // D-69 state carry (finding 064)
            items: $this->items,
            title: $this->title,
            onEdit: $this->onEdit,
            onDelete: $onDelete,
            editHint: $this->editHint,
            deleteHint: $this->deleteHint,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        $next->selectedIndex = $this->selectedIndex;
        return $next;
    }

    /**
     * Set the host's label for the edit action (e.g. '[E]dit'). Painted in
     * the hints row only while an edit callback is wired; null (the
     * default) paints no key claim — the binding belongs to the host.
     */
    public function withEditHint(?string $hint): self
    {
        $next = new self(
            items: $this->items,
            title: $this->title,
            onEdit: $this->onEdit,
            onDelete: $this->onDelete,
            editHint: $hint,
            deleteHint: $this->deleteHint,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        $next->selectedIndex = $this->selectedIndex;
        return $next;
    }

    /**
     * Set the host's label for the delete action (e.g. '[D]elete'). Same
     * law as withEditHint(): wired action + host label, or no row.
     */
    public function withDeleteHint(?string $hint): self
    {
        $next = new self(
            items: $this->items,
            title: $this->title,
            onEdit: $this->onEdit,
            onDelete: $this->onDelete,
            editHint: $this->editHint,
            deleteHint: $hint,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        $next->selectedIndex = $this->selectedIndex;
        return $next;
    }

    public function setSize(int $width, int $height): Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * @return array{0:int,1:int} the windowed box this list paints (D-70:
     *     mirrors the render budget math - header rows plus the visible
     *     item window when a height is allocated). S44: the body leg is
     *     the shared linesBody() builder, so the box cannot drift from
     *     the bytes (empty state and window chrome included).
     */
    public function innerSize(): array
    {
        $lines = array_merge($this->headerLines(), $this->linesBody($this->bodyBudget()));
        $naturalWidth = $lines === [] ? 0 : max(array_map(
            static fn(string $l): int => Width::string($l),
            $lines,
        ));
        return [$this->width ?? $naturalWidth, count($lines)];
    }

    /**
     * Render the list, honoring the allocated box (finding sugar-dashboard-
     * 064: setSize used to be stored and never read).
     *
     * With no positive allocation the plain-list bytes are what the class
     * always emitted (host-labelled hints aside, S44). With a height budget
     * the items window around a valid selection (header rows are subtracted
     * first; a selection past the end shows no cursor and never crashes)
     * gains '▲ +N' / '▼ +N' indicators and an 'n/m' count row when the
     * window clips the list; with a width budget every emitted row is
     * cell-truncated to it, unpadded, with an ellipsis marking a cut tail.
     */
    public function render(): string
    {
        $allocW = $this->width !== null && $this->width > 0 ? $this->width : 0;

        $lines = array_merge($this->headerLines(), $this->linesBody($this->bodyBudget()));

        if ($allocW > 0) {
            // S44 (finding 126): the old truncateAnsi leg cut over-wide rows
            // silently. truncateEllipsis returns a fitting row untouched
            // (ANSI kept); a clipped row loses inline ANSI, the documented
            // trade Modal disclosed for its content rows.
            $lines = array_map(
                static fn(string $line): string => Width::truncateEllipsis($line, $allocW, Width::ELLIPSIS),
                $lines,
            );
        }

        return implode("\n", $lines);
    }

    /**
     * Title row plus the host-labelled action-hint row. A hint paints only
     * when its action is wired AND the host supplied a label — an unwired
     * action has no key to advertise, and a wired one without a label paints
     * no binding claim (README keyboard contract: the host owns keys).
     *
     * @return list<string>
     */
    private function headerLines(): array
    {
        $lines = [];
        if ($this->title !== null) {
            $lines[] = $this->title;
        }
        $hints = [];
        if ($this->onEdit !== null && $this->editHint !== null && $this->editHint !== '') {
            $hints[] = $this->editHint;
        }
        if ($this->onDelete !== null && $this->deleteHint !== null && $this->deleteHint !== '') {
            $hints[] = $this->deleteHint;
        }
        if ($hints !== []) {
            $lines[] = implode(' ', $hints);
        }
        return $lines;
    }

    /**
     * Rows left for the body under the height allocation; 0 = unwindowed.
     * The max(1,·) floor is the house law that one body row survives even
     * a too-small allocation (Drawer/Modal tail-drop precedent).
     */
    private function bodyBudget(): int
    {
        $allocH = $this->height !== null && $this->height > 0 ? $this->height : 0;
        return $allocH > 0 ? max(1, $allocH - count($this->headerLines())) : 0;
    }

    /**
     * The item window (or the empty state), with the chrome a clipped
     * window paints. Shared by render() and innerSize() so the box stays
     * honest about the bytes.
     *
     * @return list<string>
     */
    private function linesBody(int $budget): array
    {
        $count = count($this->items);
        if ($count === 0) {
            $empty = EmptyState::new();
            if ($this->width !== null && $this->width > 0) {
                $empty = $empty->setSize($this->width, 0);
            }
            $lines = explode("\n", $empty->render());
            return $budget > 0 ? array_slice($lines, 0, $budget) : $lines;
        }

        $hasCursor = $this->selectedIndex !== null
            && $this->selectedIndex >= 0
            && $this->selectedIndex < $count;
        $top = 0;
        $visible = $count;
        $topInd = 0;
        $botInd = 0;
        $countRow = 0;

        if ($budget > 0) {
            if ($count > $budget) {
                // Clipped: shrink the window until its chrome (indicator
                // rows + count row) fits beside it; stop at the one-row
                // floor, where the overflow is the sanctioned survivor.
                for ($visible = min($budget, $count); $visible >= 1; $visible--) {
                    [$top, $below] = $this->windowEdges($visible, $count, $hasCursor);
                    $topInd = $top > 0 ? 1 : 0;
                    $botInd = $below > 0 ? 1 : 0;
                    $countRow = 1;
                    if ($visible + $topInd + $botInd + $countRow <= $budget || $visible === 1) {
                        break;
                    }
                }
            } else {
                [$top] = $this->windowEdges($count, $count, $hasCursor);
            }
        }

        $lines = [];
        if ($topInd > 0) {
            $lines[] = '▲ +' . $top;
        }
        for ($i = $top; $i < $top + $visible; $i++) {
            $lines[] = ($this->selectedIndex === $i ? '> ' : '  ') . $this->items[$i];
        }
        if ($botInd > 0) {
            $lines[] = '▼ +' . ($count - $top - $visible);
        }
        if ($countRow > 0) {
            $lines[] = $visible . '/' . $count;
        }
        return $lines;
    }

    /**
     * Window placement for a given visible count: the selection-centered
     * top index (D-69 law, unchanged) and how many rows it leaves hidden
     * below.
     *
     * @return array{0:int,1:int} [top, below]
     */
    private function windowEdges(int $visible, int $count, bool $hasCursor): array
    {
        $top = 0;
        if ($visible > 0 && $hasCursor) {
            $top = max(0, min($this->selectedIndex - intdiv($visible - 1, 2), $count - $visible));
        }
        return [$top, $count - $top - $visible];
    }
}
