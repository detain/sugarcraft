<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Layout;

use InvalidArgumentException;

/**
 * Which panes are on screen, which one holds focus, and how much room each
 * claims — one immutable value object.
 *
 * The focus cycle steps over VISIBLE panes only: hiding a pane never leaves
 * focus stranded on it, it glides to the neighbour that would have been next.
 * Size ratios are per-pane preferences (1.0 by default); callers multiply them
 * into whatever split algorithm the layout already runs, so this object stays
 * free of geometry. Nothing here arms timers or emits commands — the caller's
 * tick decides when (and how often) the picture changes.
 */
final class PaneManager
{
    public const DEFAULT_RATIO = 1.0;

    /** @var list<string> */
    private readonly array $panes;

    /** @var list<string> */
    private readonly array $hidden;

    /** @var array<string, float> */
    private readonly array $ratios;

    /**
     * @param list<string>         $panes   pane ids in registration order
     * @param ?string              $focused pane id, or null when nothing is focused
     * @param list<string>         $hidden  subset of $panes currently off screen
     * @param array<string, float> $ratios  per-pane size preferences
     */
    private function __construct(
        array $panes,
        private readonly ?string $focused,
        array $hidden,
        array $ratios,
    ) {
        $this->panes = $panes;
        $this->hidden = $hidden;
        $this->ratios = $ratios;
    }

    /**
     * Start from no panes at all.
     */
    public static function new(): self
    {
        return new self([], null, [], []);
    }

    /**
     * Register a pane. The first visible pane to arrive takes focus when the
     * ring is otherwise empty; registration order is preserved and drives the
     * focus cycle. Re-registering a known id is a no-op.
     */
    public function withPane(string $id, bool $hidden = false): self
    {
        if ($id === '') {
            throw new InvalidArgumentException('Pane ids cannot be empty.');
        }

        if (\in_array($id, $this->panes, true)) {
            return $this;
        }

        $panes = $this->panes;
        $panes[] = $id;
        $hiddenList = $this->hidden;

        if ($hidden) {
            $hiddenList[] = $id;
        }

        return new self(
            $panes,
            $this->focused ?? (!$hidden ? $id : null),
            $hiddenList,
            $this->ratios,
        );
    }

    /**
     * @param list<string> $ids
     */
    public function withPanes(array $ids): self
    {
        $manager = $this;

        foreach ($ids as $id) {
            $manager = $manager->withPane($id);
        }

        return $manager;
    }

    /**
     * Move focus to a known pane; hiding it first is refused because focus
     * may never rest on an off-screen pane.
     */
    public function withFocused(?string $id): self
    {
        if ($id === null) {
            return new self($this->panes, null, $this->hidden, $this->ratios);
        }

        $this->requirePane($id);

        if (\in_array($id, $this->hidden, true)) {
            throw new InvalidArgumentException("Pane '{$id}' is hidden and cannot hold focus.");
        }

        return new self($this->panes, $id, $this->hidden, $this->ratios);
    }

    /**
     * Step forward over visible panes, wrapping around the ring. A lone
     * visible pane keeps the focus; an empty ring is inert.
     */
    public function focusNext(): self
    {
        return $this->step(+1);
    }

    /**
     * Step backward over visible panes, wrapping around the ring.
     */
    public function focusPrevious(): self
    {
        return $this->step(-1);
    }

    public function hide(string $id): self
    {
        $this->requirePane($id);

        if (\in_array($id, $this->hidden, true)) {
            return $this;
        }

        $hidden = $this->hidden;
        $hidden[] = $id;
        $focused = $this->focused;

        if ($focused === $id) {
            // The hidden pane surrenders focus to the neighbour that would
            // have been next in registration order (wrapping); when nothing
            // else stays visible, focus goes empty.
            $index = \array_search($id, $this->panes, true);
            $ahead = \array_merge(
                \array_slice($this->panes, $index + 1),
                \array_slice($this->panes, 0, $index + 1),
            );
            $focused = null;

            foreach ($ahead as $candidate) {
                if (!\in_array($candidate, $hidden, true)) {
                    $focused = $candidate;
                    break;
                }
            }
        }

        return new self($this->panes, $focused, $hidden, $this->ratios);
    }

    public function show(string $id): self
    {
        $this->requirePane($id);

        if (!\in_array($id, $this->hidden, true)) {
            return $this;
        }

        $hidden = array_values(\array_filter(
            $this->hidden,
            static fn(string $pane): bool => $pane !== $id,
        ));

        return new self(
            $this->panes,
            $this->focused ?? $id,
            $hidden,
            $this->ratios,
        );
    }

    public function toggle(string $id): self
    {
        return \in_array($id, $this->hidden, true) ? $this->show($id) : $this->hide($id);
    }

    /**
     * Replace the hidden set wholesale; every id must be a registered pane.
     *
     * @param list<string> $ids
     */
    public function withHidden(array $ids): self
    {
        foreach ($ids as $id) {
            $this->requirePane($id);
        }

        $hidden = array_values(array_unique($ids));
        $focused = $this->focused;

        if ($focused !== null && \in_array($focused, $hidden, true)) {
            $surrendering = $focused;
            $remaining = array_values(array_filter(
                $this->panes,
                static fn(string $pane): bool => !\in_array($pane, $hidden, true),
            ));
            $focused = null;

            if ($remaining !== []) {
                $index = \array_search($surrendering, $this->panes, true);
                $ahead = \array_merge(
                    \array_slice($this->panes, (int) $index + 1),
                    \array_slice($this->panes, 0, (int) $index + 1),
                );

                foreach ($ahead as $candidate) {
                    if (\in_array($candidate, $remaining, true)) {
                        $focused = $candidate;
                        break;
                    }
                }
            }
        }

        return new self($this->panes, $focused, $hidden, $this->ratios);
    }

    public function focused(): ?string
    {
        return $this->focused;
    }

    public function isFocused(string $id): bool
    {
        return $this->focused === $id;
    }

    /**
     * @return list<string> every pane, registration order
     */
    public function panes(): array
    {
        return $this->panes;
    }

    /**
     * @return list<string> panes currently on screen, registration order
     */
    public function visiblePanes(): array
    {
        return array_values(array_filter(
            $this->panes,
            fn(string $pane): bool => !\in_array($pane, $this->hidden, true),
        ));
    }

    /**
     * @return list<string> panes currently off screen, registration order
     */
    public function hidden(): array
    {
        return array_values(array_filter(
            $this->panes,
            fn(string $pane): bool => \in_array($pane, $this->hidden, true),
        ));
    }

    public function isHidden(string $id): bool
    {
        $this->requirePane($id);

        return \in_array($id, $this->hidden, true);
    }

    /**
     * Set a pane's size preference. Ratios must be positive; the object keeps
     * them verbatim rather than silently coercing a nonsense split.
     */
    public function withSizeRatio(string $id, float $ratio): self
    {
        $this->requirePane($id);

        if (!( $ratio > 0.0)) {
            throw new InvalidArgumentException(
                "Size ratio for pane '{$id}' must be greater than zero, got {$ratio}.",
            );
        }

        $ratios = $this->ratios;
        $ratios[$id] = $ratio;

        return new self($this->panes, $this->focused, $this->hidden, $ratios);
    }

    public function sizeRatio(string $id): float
    {
        $this->requirePane($id);

        return $this->ratios[$id] ?? self::DEFAULT_RATIO;
    }

    private function requirePane(string $id): void
    {
        if (!\in_array($id, $this->panes, true)) {
            throw new InvalidArgumentException("No pane named '{$id}' is registered.");
        }
    }

    /**
     * @return list<string>
     */
    private function visibleRing(): array
    {
        return $this->visiblePanes();
    }

    private function step(int $direction): self
    {
        $ring = $this->visibleRing();

        if ($ring === []) {
            return $this;
        }

        if ($this->focused === null) {
            return new self($this->panes, $ring[0], $this->hidden, $this->ratios);
        }

        $index = \array_search($this->focused, $ring, true);
        $size = \count($ring);
        $next = $ring[((((int) $index) + $direction) % $size + $size) % $size];

        if ($next === $this->focused) {
            return $this;
        }

        return new self($this->panes, $next, $this->hidden, $this->ratios);
    }
}
