<?php

declare(strict_types=1);

namespace SugarCraft\SshLauncher;

use SugarCraft\QuickPick\Item;

/**
 * Carries an Endpoint through the QuickPick item pipeline (SSHLPICKER D12
 * leg, 2026-12-11): the model sees number + display value; the picker host
 * reads the endpoint back off selected() at Enter.
 */
final class EndpointItem implements Item
{
    public function __construct(
        private readonly Endpoint $endpoint,
        private readonly int $number,
        private readonly string $value,
    ) {
    }

    public function number(): int
    {
        return $this->number;
    }

    public function value(): string
    {
        return $this->value;
    }

    public function endpoint(): Endpoint
    {
        return $this->endpoint;
    }
}
