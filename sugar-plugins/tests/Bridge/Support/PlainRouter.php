<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge\Support;

use SugarCraft\Plugins\Bridge\ConversationRouterCore;

/**
 * A concrete router for the core suite. The core declares channelFaces()
 * and asLiteral() without a default (each bundle owns its copy), so the suite
 * supplies bodies of its own.
 */
class PlainRouter extends ConversationRouterCore
{
    protected function channelFaces(): array
    {
        $seen = [];
        foreach ($this->channels as $face) {
            $seen[\spl_object_id($face)] = $face;
        }

        return \array_values($seen);
    }

    /** Marks what a bundle would escape. */
    protected function asLiteral(array $ref, string $text): array
    {
        return [$ref, \addcslashes($text, '`*[]()')];
    }
}
