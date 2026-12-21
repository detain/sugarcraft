<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Diff;

use SugarCraft\CellBuffer\Style;

/**
 * Transition the active SGR (Select Graphic Rendition) style
 * before the next cell write.
 *
 * When $style is null, emits SGR reset (\x1b[0m).
 * The emitted SGR is a full reset plus restatement of the pen
 * (Support\SgrEmitter policy), not a minimal delta; the encoder skips the op
 * entirely when the active style has not changed.
 *
 * @readonly
 */
final class SetStyleOp extends DiffOp
{
    public function __construct(
        /**
         * @deprecated the accessors are the canonical read surface (AGENTS.md
         * bare-accessor house law); these stay published readonly for
         * byte-compat with hand-built op streams. Use {@see self::style()}.
         */
        public readonly ?Style $style,
    ) {}

    /** Pen style to transition to (null = SGR reset). */
    public function style(): ?Style { return $this->style; }
}
