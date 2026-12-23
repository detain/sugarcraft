<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge\Support;

use SugarCraft\Plugins\Host\RefusedCall;

final class FakeRefusedCall extends \RuntimeException implements RefusedCall
{
    public function __construct(private readonly string $kind, string $message = 'refused')
    {
        parent::__construct($message);
    }

    public function refusalKind(): string
    {
        return $this->kind;
    }

    public function refusalData(): array
    {
        return [];
    }
}
