<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\MessagePicker;

use SugarCraft\QuickPick\Item;

/**
 * One message-picker row as a sugar-quickpick item (CC2-PICKERS plan :202):
 * the checkpoint prompt is the filterable value and the rewind position is
 * the payload the filter must not move. The number is the row's store
 * position — steps back from the live tip — so an accept reports where the
 * checkpoint sits in the store even while a query hides every row above it.
 */
final class MessageRowItem implements Item
{
    public function __construct(
        private readonly int $stepsBack,
        private readonly string $prompt,
    ) {
    }

    public function number(): int
    {
        return $this->stepsBack;
    }

    public function value(): string
    {
        return $this->prompt;
    }

    /** @return array{stepsBack: int, prompt: string} the row shape the picker reports */
    public function row(): array
    {
        return ['stepsBack' => $this->stepsBack, 'prompt' => $this->prompt];
    }
}
