<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

/**
 * How a {@see BodySection} gives rows back when the collapsed permission
 * modal is taller than its pane ({@see PermissionModalFrame::shrink()}).
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
enum SectionShrink
{
    /** The whole section goes: an aside the answer does not depend on. */
    case Drop;

    /**
     * The middle goes, behind a row counting it: the head says what starts and
     * the tail is where `| sh` or the last hunk would be.
     */
    case Middle;

    /** The end goes, behind a row counting it: prose reads from the top. */
    case Tail;

    /** Never shrunk; when even the rest is cut to the bone it scrolls instead. */
    case Keep;
}
