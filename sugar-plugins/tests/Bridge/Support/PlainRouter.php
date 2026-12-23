<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge\Support;

use SugarCraft\Plugins\Bridge\ConversationRouterCore;

/**
 * A concrete router for the core suite. The core declares channelFaces(),
 * commandResultText() and asLiteral() without a default (each bundle owns its
 * copy), so the suite supplies bodies of its own.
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

    protected function commandResultText(array $result): string
    {
        $parts = [];
        foreach ((array) ($result['rows'] ?? []) as $row) {
            if (!\is_array($row) || (bool) ($row['uiOnly'] ?? false)) {
                continue;
            }
            $content = \trim((string) ($row['content'] ?? ''));
            if ($content !== '') {
                $parts[] = $content;
            }
        }
        $text = \implode("\n\n", $parts);

        return $text === '' ? 'Done.' : $text;
    }
}
