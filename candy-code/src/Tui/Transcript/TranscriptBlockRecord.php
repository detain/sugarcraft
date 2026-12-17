<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

/**
 * One rendered transcript block as {@see TranscriptBlockCache} keeps it.
 *
 * Valid only while every input it was rendered under still holds: the
 * frame-wide $context string must match exactly, and each entry of $deps
 * must still get the answer it got then. A dependency is a list whose first
 * element names the question:
 *
 *  - `['x', id, bool]`        is row id expanded;
 *  - `['f', key, bool]`       is the row key focused by the row cursor;
 *  - `['o', key, bool]`       is key the frame's Ctrl+O thought target;
 *  - `['b', result, ?string]` the context ledger's badge for a tool result;
 *  - `['a', callId, runs]`    the delegated runs registered under the call,
 *                              as the registry's (immutable) states.
 */
final class TranscriptBlockRecord
{
    /**
     * @param string                                     $context the frame-wide inputs and the block's own flags
     * @param list<array{0: string, 1: mixed, 2?: mixed}> $deps    see the class docblock
     * @param string                                     $bytes   the rendered block
     * @param list<array{0: string, 1: mixed, 2?: string}> $writes  the frame writes the render made
     */
    public function __construct(
        public readonly string $context,
        public readonly array $deps,
        public readonly string $bytes,
        public readonly array $writes,
    ) {
    }
}
