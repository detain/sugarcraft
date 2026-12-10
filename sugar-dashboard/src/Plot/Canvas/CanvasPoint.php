<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Plot\Canvas;
/**
 * Rematerialized per P4-era fusion reversal (owner ruling halt-4 2026-12-10):
 * was a class_alias shim to SugarCraft\Charts\Plot\Canvas\CanvasPoint, now a real Dashboard type
 * mirroring the current canonical implementation, behavior-identical.
 */

/**
 * Point in 2D space.
 */
final readonly class CanvasPoint
{
    public function __construct(
        public int $x,
        public int $y,
    ) {}
}
