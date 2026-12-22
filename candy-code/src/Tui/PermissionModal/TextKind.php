<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

/** How a text on a permission prompt is read, which decides what may pass for something else in it ({@see LookAlikes}). */
enum TextKind: string
{
    /** A command, a path, a name: every character of it is taken at its word. */
    case Exact = 'exact';

    /** Something said, in any language. */
    case Prose = 'prose';

    /** What a file will hold: what it does is run, what it says may be in any language. */
    case Code = 'code';
}
