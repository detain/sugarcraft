<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Interactive;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Core\View;
use SugarCraft\Charts\Support\UntrustedText;

use function implode;
use function max;
use function min;
use function sprintf;
use function str_repeat;

/**
 * TEA model turning any renderable chart into an interactive one: a cursor
 * over N selectable entries, driven by key messages, with the wrapped
 * chart's own render as the body of the view.
 *
 * Original work — the package's first Model-contract citizen (the sugar-core
 * init/update/view/subscriptions shape), answering the upstream plan's
 * "TEA model for interactive charts" leg. Design decisions, all pinned:
 *
 *  - The state is immutable: `update()` returns a NEW instance for handled
 *    keys and the SAME instance for anything it does not consume, so callers
 *    can assert identity on pass-through.
 *  - Edges are NORMALISED, never thrown: count clamps to >= 0 and the
 *    cursor into [0, count-1] (0 when empty). An out-of-range selection is a
 *    UI fact, not a caller contract breach, so there is no new guard prose.
 *  - Only Left/Right/Home/End are consumed; every other KeyMsg (and every
 *    other Msg type) passes through untouched — composition, not takeover.
 *  - `view()` = wrapped chart's view + a dot-strip selection row, optionally
 *    prefixed by the entry label at the cursor when labels were supplied.
 *    Pure glyphs and caller data; zero new lang keys.
 *
 * The wrapped chart is any object exposing `view(): string` (duck-typed on
 * purpose: the family's members — Chart subclasses and the standalone bar/
 * sparkline/heatmap classes — share exactly that one door).
 */
final class InteractiveChart implements Model
{
    public readonly int $count;

    public readonly int $cursor;

    /** @var list<string> */
    public readonly array $labels;

    /** @param list<string> $labels */
    private function __construct(
        public readonly object $chart,
        int $count,
        int $cursor = 0,
        array $labels = [],
    ) {
        // Non-promoted so the normalisation below is the single initialization
        // (PHP forbids re-assigning an already-promoted readonly property).
        // SC-HH02: the entry label at the cursor is painted raw into view()
        // (:104-108); sweep every label at this single choke.
        $this->labels = array_map(UntrustedText::guard(...), array_values($labels));
        $this->count = max(0, $count);
        $this->cursor = $this->count === 0 ? 0 : max(0, min($cursor, $this->count - 1));
    }

    /** @param list<string> $labels */
    public static function new(object $chart, int $count, array $labels = [], int $cursor = 0): self
    {
        return new self($chart, $count, $cursor, $labels);
    }

    public function init(): ?\Closure
    {
        return null;
    }

    public function subscriptions(): ?Subscriptions
    {
        return null;
    }

    /**
     * @return array{0: Model, 1: ?\Closure}
     */
    public function update(Msg $msg): array
    {
        if (!$msg instanceof KeyMsg) {
            return [$this, null];
        }

        return match ($msg->type) {
            KeyType::Left => [$this->withCursor(max(0, $this->cursor - 1)), null],
            KeyType::Right => [$this->withCursor(min(max(0, $this->count - 1), $this->cursor + 1)), null],
            KeyType::Home => [$this->withCursor(0), null],
            KeyType::End => [$this->withCursor(max(0, $this->count - 1)), null],
            default => [$this, null],
        };
    }

    public function view(): string|View
    {
        $row = '';
        if ($this->count > 0) {
            $dots = [];
            for ($i = 0; $i < $this->count; $i++) {
                $dots[] = $i === $this->cursor ? '▶' : str_repeat('·', 1);
            }
            $row = implode(' ', $dots);
            if ($this->labels !== []) {
                $row = ($this->labels[$this->cursor] ?? sprintf('#%d', $this->cursor)) . ' ' . $row;
            }
        }

        return $this->chart->view() . "\n" . $row;
    }

    private function withCursor(int $cursor): self
    {
        return new self($this->chart, $this->count, $cursor, $this->labels);
    }
}
