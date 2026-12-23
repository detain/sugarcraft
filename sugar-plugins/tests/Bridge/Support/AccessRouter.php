<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge\Support;

use SugarCraft\Plugins\Bridge\AccessLine;
use SugarCraft\Plugins\Bridge\PlatformFace;
use SugarCraft\Plugins\Bridge\ProgressLine;

/** A router whose bundle has texts for access control, as their names. */
final class AccessRouter extends PlainRouter
{
    protected function commandsForAll(): array
    {
        return ['whoami'];
    }

    protected function sayAccess(PlatformFace $channel, array $ref, AccessLine $line, array $params = [], ?ProgressLine $progress = null): void
    {
        $this->deliver($channel, $ref, \implode(' ', ['access', $line->value, ...\array_values($params)]));
    }
}
