<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

/**
 * One block of the permission modal's scrollable body — the command, the
 * diff, the hook's message — with how it shrinks and when.
 *
 * Sections shrink in ascending $order ({@see PermissionModalFrame::shrink()}),
 * so the order is the priority the gate gives each block: the agent's own
 * note about its call goes first, then the middle of the argument dump and
 * the diff, then the hook's message; the answers are never a section at all.
 *
 * A section that knows what matters inside it (the diff: its changed lines)
 * carries a $refit, which {@see PermissionModalFrame::shrink()} asks for the
 * section re-laid in fewer rows instead of slicing its middle blind.
 *
 * S-X06 (2026-12-17): {@see withRows()} hand-carries the five constructor
 * inputs (fewer than seven, so exempt from the mutate() sweep); the ruling and
 * its guard live in tests/Support/MutateDriftGuardTest.php.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final readonly class BodySection
{
    /**
     * @param list<string>  $rows   rendered rows, one terminal row each
     * @param SectionShrink $shrink how the section gives rows back
     * @param int           $order  lower shrinks first
     * @param bool          $spaced whether a blank row separates it from the section above
     * @param (\Closure(int): list<string>)|null $refit the section re-laid to aim at
     *        that many rows, keeping its own floor, so that a row counting what
     *        is hidden counts from the whole text; null: a Middle section's
     *        middle, or a Tail section's end, is sliced out instead
     */
    public function __construct(
        public array $rows,
        public SectionShrink $shrink = SectionShrink::Keep,
        public int $order = \PHP_INT_MAX,
        public bool $spaced = false,
        public ?\Closure $refit = null,
    ) {
    }

    /**
     * This section holding $rows instead.
     *
     * @param list<string> $rows
     */
    public function withRows(array $rows): self
    {
        return new self(array_values($rows), $this->shrink, $this->order, $this->spaced, $this->refit);
    }
}
