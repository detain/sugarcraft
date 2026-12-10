<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Form;

use SugarCraft\QuickPick\Item as QuickPickItem;

/**
 * Bridges one dashboard palette command onto the sugar-quickpick item
 * contract: {@see value()} carries the matchable label, {@see number()} the
 * 1-based corpus ordinal, and {@see command()} the full command array so the
 * palette can hand its caller back exactly what {@see CommandPalette::withCommands()}
 * was given.
 *
 * P3-12 Leg-2: the palette's filter list is engine-owned
 * ({@see \SugarCraft\QuickPick\QuickPick}); this is the payload wrapper the
 * engine replays per survivor.
 */
final class PaletteItem implements QuickPickItem
{
    /**
     * @param array{label: string, icon?: string, shortcut?: string, action?: string} $command
     */
    private function __construct(
        private readonly array $command,
        private readonly int $ordinal,
    ) {}

    /**
     * @param array{label: string, icon?: string, shortcut?: string, action?: string} $command
     */
    public static function new(array $command, int $ordinal): self
    {
        return new self($command, $ordinal);
    }

    public function number(): int
    {
        return $this->ordinal;
    }

    public function value(): string
    {
        // The engine walks the corpus eagerly at construction (install-time
        // memos), while the pre-delegation palette only read 'label' once a
        // non-empty query arrived — a corpus entry without a label used to
        // sit untouched until render. Keep the engine pass tolerant with the
        // same observable filtering: an absent label matches nothing, exactly
        // as str_contains('', $query) === false did before.
        return (string) ($this->command['label'] ?? '');
    }

    /**
     * @return array{label: string, icon?: string, shortcut?: string, action?: string}
     */
    public function command(): array
    {
        return $this->command;
    }
}
