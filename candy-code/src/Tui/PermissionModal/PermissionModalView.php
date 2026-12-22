<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

/**
 * The permission modal's content rows as one frame lays them out, plus how
 * far its body can scroll — what the renderer boxes and what the scroll keys
 * clamp against.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final readonly class PermissionModalView
{
    /**
     * @param list<string> $rows      content rows, at most the geometry's row budget
     * @param int          $maxScroll the largest body scroll that still shows rows; 0 when the body fits
     * @param int          $page      body rows one screenful shows (what PgUp/PgDn move)
     * @param int          $inner     the box's content width the rows were laid out at
     * @param bool         $padded    whether the box keeps its blank padding rows
     *        ({@see PermissionModalGeometry::tightRowBudget()})
     */
    public function __construct(
        public array $rows,
        public int $maxScroll = 0,
        public int $page = 1,
        public int $inner = PermissionModalGeometry::MIN_INNER,
        public bool $padded = true,
    ) {
    }
}
